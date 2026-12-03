<?php
/**
 * Class BackupRestoreSiteConfigTest
 *
 * @package Mainwp_Child
 */

use MainWP\Child\MainWP_Child_Backup_File_Restorer;

require_once __DIR__ . '/includes/trait-tar-entry-fixture.php';

/**
 * Records every extraction temp the restorer would create.
 */
class Site_Config_Recording_Restorer extends MainWP_Child_Backup_File_Restorer {

	/**
	 * Temp paths handed out.
	 *
	 * @var string[]
	 */
	public $temps = array();

	/**
	 * Record the temp before it is created.
	 *
	 * @param string $target Validated target path.
	 * @return string Temp path.
	 */
	protected function entry_temp_path( $target ) {
		$temp          = parent::entry_temp_path( $target );
		$this->temps[] = $temp;
		return $temp;
	}
}

/**
 * Restoring a backup's root wp-config.php onto this site or onto a recreated install.
 */
class BackupRestoreSiteConfigTest extends WP_UnitTestCase {
	use Tar_Entry_Fixture;

	const PASSWORD_SENTINEL = 'pw-sentinel-7f3c19';

	/**
	 * Scratch dir.
	 *
	 * @var string
	 */
	protected $dir;

	/**
	 * Site root.
	 *
	 * @var string
	 */
	protected $site;

	/**
	 * Live config bytes.
	 *
	 * @var string
	 */
	protected $live = "<?php /* destination config */\n";

	public function set_up() {
		parent::set_up();
		$this->dir  = sys_get_temp_dir() . '/mainwp-site-config-' . uniqid();
		$this->site = $this->dir . '/site';
		mkdir( $this->site, 0777, true );
		file_put_contents( $this->site . '/wp-config.php', $this->live );
		chmod( $this->site . '/wp-config.php', 0640 );
		touch( $this->site . '/wp-config.php', 1600000000 );
	}

	public function tear_down() {
		$this->rrmdir( $this->dir );
		parent::tear_down();
	}

	protected function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$this->rrmdir( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $dir );
	}

	/**
	 * Config text with this test site's own database settings, unless overridden.
	 *
	 * @param array  $over  Constant => replacement define() line.
	 * @param string $extra Extra text appended.
	 * @return string
	 */
	public static function config_text( $over = array(), $extra = '' ) {
		$lines = array(
			'DB_NAME'     => "define( 'DB_NAME', '" . DB_NAME . "' );",
			'DB_USER'     => "define( 'DB_USER', '" . DB_USER . "' );",
			'DB_PASSWORD' => "define( 'DB_PASSWORD', '" . self::PASSWORD_SENTINEL . "' );",
			'DB_HOST'     => "define( 'DB_HOST', '" . DB_HOST . "' );",
		);
		foreach ( $over as $name => $line ) {
			$lines[ $name ] = $line;
		}
		return "<?php\n" . implode( "\n", array_filter( $lines, 'strlen' ) ) . "\n\$table_prefix = 'other_';\n" . $extra;
	}

	protected function make_zip( $name, $entries ) {
		$path = $this->dir . '/' . $name;
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE );
		foreach ( $entries as $relpath => $content ) {
			$zip->addFromString( $relpath, $content );
		}
		$zip->close();
		return $path;
	}

	protected function make_tar( $name, $entries, $gzip = false ) {
		$bytes = '';
		foreach ( $entries as $relpath => $content ) {
			$bytes .= $this->tar_entry_bytes( $relpath, $content );
		}
		$bytes .= str_repeat( "\0", 1024 );
		$path   = $this->dir . '/' . $name . ( $gzip ? '.gz' : '' );
		file_put_contents( $path, $gzip ? gzencode( $bytes ) : $bytes );
		return $path;
	}

	protected function config( $parts, $check = true ) {
		$hashes = array();
		foreach ( $parts as $part ) {
			$hashes[ basename( $part ) ] = hash_file( 'sha256', $part );
		}
		return array(
			'parts'             => $parts,
			'hashes'            => $hashes,
			'extract_to'        => $this->site,
			'check_site_config' => $check,
		);
	}

	/**
	 * Run to completion, one fresh restorer per slice when sliced.
	 */
	protected function run_restore( $config, $restorer = null, $sliced = false, $cursor = array() ) {
		$restorer = $restorer ? $restorer : new MainWP_Child_Backup_File_Restorer();
		$guard    = 0;
		do {
			if ( $sliced && $guard > 0 ) {
				$restorer = new MainWP_Child_Backup_File_Restorer();
			}
			$result = $restorer->restore_slice( $cursor, $config, $sliced ? 0 : microtime( true ) + 3600 );
			$cursor = $result['cursor'];
			++$guard;
		} while ( ! $result['done'] && null === $result['error'] && $guard < 100 );
		$result['slices'] = $guard;
		return $result;
	}

	protected function config_state() {
		$path = $this->site . '/wp-config.php';
		clearstatcache( true, $path );
		return array( hash_file( 'sha256', $path ), filemtime( $path ), fileperms( $path ) & 0777, fileinode( $path ) );
	}

	protected function assert_no_temps() {
		$this->assertSame( array(), glob( $this->site . '/.mainwp-restore-*' ) );
	}

	public static function differing_settings() {
		return array(
			'DB_NAME' => array( 'DB_NAME', "define( 'DB_NAME', 'other_database' );" ),
			'DB_USER' => array( 'DB_USER', "define( 'DB_USER', 'other_user' );" ),
			'DB_HOST' => array( 'DB_HOST', "define( 'DB_HOST', 'db.other.example' );" ),
		);
	}

	/** @dataProvider differing_settings */
	public function test_archived_config_for_another_database_does_not_match( $name, $line ) {
		$this->assertTrue( MainWP_Child_Backup_File_Restorer::archived_config_matches_site( self::config_text() ) );
		$this->assertFalse( MainWP_Child_Backup_File_Restorer::archived_config_matches_site( self::config_text( array( $name => $line ) ) ) );
	}

	public static function unreadable_settings() {
		return array(
			'missing'           => array( array( 'DB_HOST' => '' ) ),
			'duplicated'        => array( array(), "define( 'DB_NAME', '" . DB_NAME . "' );\n" ),
			'commented copy'    => array( array(), "// define( 'DB_USER', 'old' );\n" ),
			'getenv'            => array( array( 'DB_NAME' => "define( 'DB_NAME', getenv( 'DB_NAME' ) );" ) ),
			'concatenation'     => array( array( 'DB_USER' => "define( 'DB_USER', '" . DB_USER . "' . '' );" ) ),
			'constant'          => array( array( 'DB_HOST' => "define( 'DB_HOST', DB_HOST );" ) ),
			'dollar in double'  => array( array( 'DB_NAME' => 'define( "DB_NAME", "$name" );' ) ),
			'escape in double'  => array( array( 'DB_NAME' => 'define( "DB_NAME", "a\\x41" );' ) ),
			'escape in single'  => array( array( 'DB_USER' => "define( 'DB_USER', 'a\\'b' );" ) ),
			'lowercase name'    => array( array( 'DB_NAME' => "define( 'db_name', '" . DB_NAME . "' );" ) ),
			'not a php literal' => array( array( 'DB_HOST' => "define( 'DB_HOST', '" . DB_HOST . "', true );" ) ),
		);
	}

	/** @dataProvider unreadable_settings */
	public function test_settings_that_are_not_one_plain_literal_do_not_match( $over, $extra = '' ) {
		$this->assertFalse( MainWP_Child_Backup_File_Restorer::archived_config_matches_site( self::config_text( $over, $extra ) ) );
	}

	public function test_double_quoted_plain_literals_match() {
		$text = self::config_text(
			array(
				'DB_NAME' => 'define("DB_NAME","' . DB_NAME . '");',
				'DB_HOST' => 'DEFINE ( "DB_HOST" , "' . DB_HOST . '" ) ;',
			)
		);
		$this->assertTrue( MainWP_Child_Backup_File_Restorer::archived_config_matches_site( $text ) );
	}

	public function test_password_never_affects_or_leaves_the_matcher() {
		$text = self::config_text();
		$this->assertTrue( MainWP_Child_Backup_File_Restorer::archived_config_matches_site( $text ) );
		$this->assertTrue( MainWP_Child_Backup_File_Restorer::archived_config_matches_site( self::config_text( array( 'DB_PASSWORD' => "define( 'DB_PASSWORD', getenv( 'X' ) );" ) ) ) );
		$this->assertTrue( MainWP_Child_Backup_File_Restorer::archived_config_matches_site( self::config_text( array( 'DB_PASSWORD' => '' ) ) ) );
		$source = file_get_contents( dirname( __DIR__ ) . '/class/class-mainwp-child-backup-file-restorer.php' );
		$this->assertStringNotContainsString( 'DB_PASSWORD', $source );
	}

	public function test_same_site_zip_config_is_restored_as_today() {
		$text   = self::config_text();
		$part   = $this->make_zip( 'part.zip', array( 'wp-config.php' => $text, 'a.txt' => 'a' ) );
		$result = $this->run_restore( $this->config( array( $part ) ) );
		$this->assertNull( $result['error'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( $text, file_get_contents( $this->site . '/wp-config.php' ) );
		$this->assertSame( 0640, fileperms( $this->site . '/wp-config.php' ) & 0777 );
		$this->assertFalse( $result['cursor']['config_kept'] );
		$this->assertTrue( $result['cursor']['config_replaced'] );
	}

	public static function kept_formats() {
		return array(
			'zip'             => array( 'zip', 'wp-config.php' ),
			'zip dot alias'   => array( 'zip', './wp-config.php' ),
			'tar'             => array( 'tar', 'wp-config.php' ),
			'tar.gz'          => array( 'tar.gz', 'wp-config.php' ),
		);
	}

	/** @dataProvider kept_formats */
	public function test_recreated_install_keeps_config_without_any_temp( $format, $member ) {
		$before   = $this->config_state();
		$entries  = array( $member => self::config_text( array( 'DB_NAME' => "define( 'DB_NAME', 'other_database' );" ) ), 'wp-content/a.txt' => 'restored' );
		$part     = 'zip' === $format ? $this->make_zip( 'part.zip', $entries ) : $this->make_tar( 'part.tar', $entries, 'tar.gz' === $format );
		$restorer = new Site_Config_Recording_Restorer();
		$result   = $this->run_restore( $this->config( array( $part ) ), $restorer );
		$this->assertNull( $result['error'] );
		$this->assertTrue( $result['done'] );
		$this->assertTrue( $result['cursor']['config_kept'] );
		$this->assertSame( $before, $this->config_state() );
		$this->assertSame( 'restored', file_get_contents( $this->site . '/wp-content/a.txt' ) );
		$this->assertCount( 1, $restorer->temps );
		$this->assertSame( $this->site . '/wp-content', dirname( $restorer->temps[0] ) );
		$this->assert_no_temps();
		$this->assertStringNotContainsString( self::PASSWORD_SENTINEL, wp_json_encode( $result ) );
	}

	public function test_backslash_name_is_not_treated_as_the_site_config() {
		$part   = $this->make_zip( 'part.zip', array( '.\\wp-config.php' => 'literal name', 'wp-config.php' => self::config_text( array( 'DB_USER' => "define( 'DB_USER', 'other' );" ) ) ) );
		$result = $this->run_restore( $this->config( array( $part ) ) );
		$this->assertNull( $result['error'] );
		$this->assertSame( 'literal name', file_get_contents( $this->site . '/.\\wp-config.php' ) );
		$this->assertSame( $this->live, file_get_contents( $this->site . '/wp-config.php' ) );
	}

	public function test_nested_config_and_unflagged_extraction_are_unchanged() {
		$other  = self::config_text( array( 'DB_HOST' => "define( 'DB_HOST', 'elsewhere' );" ) );
		$part   = $this->make_zip( 'part.zip', array( 'sub/wp-config.php' => $other, 'wp-config.php' => $other ) );
		$result = $this->run_restore( $this->config( array( $part ), false ) );
		$this->assertNull( $result['error'] );
		$this->assertSame( $other, file_get_contents( $this->site . '/wp-config.php' ) );
		$this->assertSame( $other, file_get_contents( $this->site . '/sub/wp-config.php' ) );
		$this->assertArrayNotHasKey( 'config_kept', $result['cursor'] );
	}

	public function test_oversized_config_is_kept() {
		$before = $this->config_state();
		$part   = $this->make_zip( 'part.zip', array( 'wp-config.php' => self::config_text( array(), str_repeat( '/* pad */', 120000 ) ) ) );
		$result = $this->run_restore( $this->config( array( $part ) ) );
		$this->assertNull( $result['error'] );
		$this->assertTrue( $result['cursor']['config_kept'] );
		$this->assertSame( $before, $this->config_state() );
	}

	public function test_each_part_config_is_decided_on_its_own_across_slices() {
		$before = $this->config_state();
		$first  = $this->make_tar( 'part1.tar', array( 'a.txt' => 'a', 'wp-config.php' => self::config_text( array( 'DB_USER' => "define( 'DB_USER', 'other' );" ) ), 'z.txt' => 'z' ) );
		$result = $this->run_restore( $this->config( array( $first ) ), null, true );
		$this->assertNull( $result['error'] );
		$this->assertGreaterThan( 1, $result['slices'] );
		$this->assertTrue( $result['cursor']['config_kept'] );
		$this->assertSame( $before, $this->config_state() );

		// A later part whose settings match this site is restored, as a same-site chain would be.
		$matching = self::config_text();
		$second   = $this->make_zip( 'part2.zip', array( 'wp-config.php' => $matching, 'b.txt' => 'b' ) );
		$result   = $this->run_restore( $this->config( array( $first, $second ) ), null, true );
		$this->assertNull( $result['error'] );
		$this->assertTrue( $result['done'] );
		$this->assertFalse( $result['cursor']['config_kept'] );
		$this->assertTrue( $result['cursor']['config_replaced'] );
		$this->assertSame( $matching, file_get_contents( $this->site . '/wp-config.php' ) );
		$this->assertSame( 'b', file_get_contents( $this->site . '/b.txt' ) );
		$this->assert_no_temps();
	}

	public function test_tombstone_keeps_a_kept_config_and_still_deletes_it_otherwise() {
		$list = $this->dir . '/tombstones.list';
		file_put_contents( $list, "./wp-config.php\nstale.txt\n" );
		file_put_contents( $this->site . '/stale.txt', 'stale' );
		$restorer = new MainWP_Child_Backup_File_Restorer();
		$cursor   = array( 'config_kept' => true );
		$outcome  = $restorer->apply_tombstones( $list, $this->site, array(), $cursor );
		$this->assertNull( $outcome['error'] );
		$this->assertSame( 1, $outcome['deleted'] );
		$this->assertSame( $this->live, file_get_contents( $this->site . '/wp-config.php' ) );
		$this->assertFileDoesNotExist( $this->site . '/stale.txt' );

		$cursor  = array();
		$outcome = $restorer->apply_tombstones( $list, $this->site, array(), $cursor );
		$this->assertNull( $outcome['error'] );
		$this->assertFileDoesNotExist( $this->site . '/wp-config.php' );
	}
}
