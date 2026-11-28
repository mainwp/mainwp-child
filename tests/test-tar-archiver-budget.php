<?php
/**
 * Class TarArchiverBudgetTest
 *
 * @package Mainwp_Child
 */

use MainWP\Child\MainWP_Backup;
use MainWP\Child\MainWP_Backup_Budget_Exception;
use MainWP\Child\Tar_Archiver;

/**
 * A chunk-buffering archiver: the buffered write path only runs with debug
 * on, so the plain and bzip2 branches of write_chunk() have no other cover.
 */
class Chunked_Tar_Archiver extends Tar_Archiver {

	/**
	 * Buffer through write_chunk() with a small chunk so several flushes run.
	 *
	 * @param object $backup MainWP_Backup instance.
	 * @param string $type   Archive type.
	 */
	public function __construct( $backup, $type = 'tar' ) {
		parent::__construct( $backup, $type );
		$this->debug     = true;
		$this->chunkSize = 1024;
	}
}

/**
 * Tests for the tar archiver slice time budget.
 *
 * A bounded continuation slice needs the file traversal to stop near its
 * deadline and leave a structurally valid archive on disk that a later
 * append run can extend. Without a deadline the archiver must behave
 * exactly as before.
 */
class TarArchiverBudgetTest extends WP_UnitTestCase {

	/**
	 * Fixture directory inside the uploads tree (the traversal guards
	 * reject paths outside ABSPATH/WP_CONTENT_DIR).
	 *
	 * @var string
	 */
	protected $fixture_dir;

	/**
	 * Archive scratch path.
	 *
	 * @var string
	 */
	protected $archive_path;

	/**
	 * Fixture file names, in creation order.
	 *
	 * @var string[]
	 */
	protected $fixture_files = array();

	/**
	 * Build a flat fixture dir with several small files.
	 */
	public function set_up() {
		parent::set_up();
		$uploads           = wp_upload_dir();
		$this->fixture_dir = $uploads['basedir'] . '/tar-budget-fixture-' . uniqid();
		mkdir( $this->fixture_dir, 0777, true );

		$this->fixture_files = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$name = sprintf( 'file-%d.txt', $i );
			file_put_contents( $this->fixture_dir . '/' . $name, str_repeat( "content-$i\n", 50 ) ); // phpcs:ignore -- test fixture.
			$this->fixture_files[] = $name;
		}

		$this->archive_path = $uploads['basedir'] . '/tar-budget-' . uniqid() . '.tar';
	}

	/**
	 * Remove fixtures and archives.
	 */
	public function tear_down() {
		foreach ( (array) glob( $this->fixture_dir . '/*' ) as $file ) {
			unlink( $file );
		}
		if ( is_dir( $this->fixture_dir ) ) {
			rmdir( $this->fixture_dir );
		}
		if ( file_exists( $this->archive_path ) ) {
			unlink( $this->archive_path );
		}
		parent::tear_down();
	}

	/**
	 * List entry names from a tar file by walking its 512-byte headers.
	 *
	 * @param string $path Tar file path.
	 *
	 * @return string[] Entry names.
	 */
	protected function list_tar_entries( $path ) {
		$entries = array();
		$fh      = fopen( $path, 'rb' ); // phpcs:ignore -- test reader.
		while ( ! feof( $fh ) ) {
			$header = fread( $fh, 512 );
			if ( false === $header || strlen( $header ) < 512 ) {
				break;
			}
			$name = rtrim( substr( $header, 0, 100 ), "\0 " );
			if ( '' === $name ) {
				break;
			}
			$size      = octdec( trim( substr( $header, 124, 12 ) ) );
			$entries[] = $name;
			if ( $size > 0 ) {
				fseek( $fh, (int) ( ceil( $size / 512 ) * 512 ), SEEK_CUR );
			}
		}
		fclose( $fh );
		return $entries;
	}

	/**
	 * The buffered (chunked) write path emits the chunk bytes, not the byte
	 * count: the plain branch used to write the decimal digits of the length
	 * instead of the buffer, producing an unreadable archive that still
	 * reported success.
	 */
	public function test_chunked_writes_emit_the_buffer_not_its_length() {
		$archiver = new Chunked_Tar_Archiver( MainWP_Backup::get(), 'tar' );
		$archiver->create( $this->archive_path );
		$archiver->add_dir( $this->fixture_dir, array() );
		$archiver->close();

		$entries = $this->list_tar_entries( $this->archive_path );
		foreach ( $this->fixture_files as $name ) {
			$this->assertContains( str_replace( ABSPATH, '', $this->fixture_dir ) . '/' . $name, $entries );
		}

		$reader = new Tar_Archiver( MainWP_Backup::get(), 'tar' );
		$reader->read( $this->archive_path );
		$content = $reader->get_from_name( str_replace( ABSPATH, '', $this->fixture_dir ) . '/file-2.txt' );
		$reader->close();

		$this->assertSame( str_repeat( "content-2\n", 50 ), $content );
	}

	/**
	 * Without a budget the traversal archives every file - legacy behavior
	 * is untouched.
	 */
	public function test_no_budget_archives_everything() {
		$archiver = new Tar_Archiver( MainWP_Backup::get(), 'tar' );
		$archiver->create( $this->archive_path );
		$archiver->add_dir( $this->fixture_dir, array() );
		$archiver->close();

		$entries = $this->list_tar_entries( $this->archive_path );
		foreach ( $this->fixture_files as $name ) {
			$this->assertContains( str_replace( ABSPATH, '', $this->fixture_dir ) . '/' . $name, $entries );
		}
	}

	/**
	 * An expired deadline stops the traversal after at least one entry -
	 * never zero (a slice always makes forward progress) and never all of
	 * them - and the on-disk archive stays a readable prefix.
	 */
	public function test_expired_deadline_stops_after_partial_progress() {
		$archiver = new Tar_Archiver( MainWP_Backup::get(), 'tar' );
		$archiver->create( $this->archive_path );
		$archiver->set_budget_deadline( time() );

		try {
			$archiver->add_dir( $this->fixture_dir, array() );
			$this->fail( 'Expected the slice budget to interrupt the traversal' );
		} catch ( MainWP_Backup_Budget_Exception $e ) {
			$this->assertNotEmpty( $e->getMessage() );
		}

		$entries = $this->list_tar_entries( $this->archive_path );
		$files   = array_filter(
			$entries,
			function ( $name ) {
				return false !== strpos( $name, 'file-' );
			}
		);
		$this->assertGreaterThanOrEqual( 1, count( $files ), 'A slice must make forward progress before bailing' );
		$this->assertLessThan( count( $this->fixture_files ), count( $files ), 'The expired budget must stop the traversal early' );
	}

	/**
	 * The archive left behind by a budget bail is structurally valid: every
	 * archived entry is complete and readable by the archiver itself.
	 */
	public function test_bailed_archive_is_a_readable_prefix() {
		$archiver = new Tar_Archiver( MainWP_Backup::get(), 'tar' );
		$archiver->create( $this->archive_path );
		$archiver->set_budget_deadline( time() );

		try {
			$archiver->add_dir( $this->fixture_dir, array() );
		} catch ( MainWP_Backup_Budget_Exception $e ) {
			unset( $e );
		}

		$entries = $this->list_tar_entries( $this->archive_path );
		$first   = null;
		foreach ( $entries as $name ) {
			if ( false !== strpos( $name, 'file-' ) ) {
				$first = $name;
				break;
			}
		}
		$this->assertNotNull( $first );

		$reader  = new Tar_Archiver( MainWP_Backup::get(), 'tar' );
		$reader->read( $this->archive_path );
		$content = $reader->get_from_name( $first );
		$reader->close();

		$index = (int) substr( basename( $first ), 5, 1 );
		$this->assertSame( str_repeat( "content-$index\n", 50 ), $content );
	}

	public function test_resumed_tar_gz_with_expired_deadline_adds_new_entry_then_yields() {
		$this->archive_path .= '.gz';
		$nested = $this->fixture_dir . '/nested';
		mkdir( $nested );
		$contents = array();
		foreach ( $this->fixture_files as $i => $name ) {
			$contents[ $this->fixture_dir . '/' . $name ] = str_repeat( "content-$i\n", 50 );
		}
		for ( $i = 0; $i < 3; ++$i ) {
			$path = $nested . '/prior-' . $i . '.txt';
			$contents[ $path ] = 'prior nested entry ' . $i;
			file_put_contents( $path, $contents[ $path ] );
		}
		$paths = array();
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->fixture_dir ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $iterator as $path ) {
			if ( $path->isFile() ) {
				$paths[] = $path->__toString();
			}
		}
		// Leave a missing suffix in the same order the resume traversal uses.
		$new_paths = array_slice( $paths, -2 );
		$excludes = array_map( function ( $path ) { return str_replace( ABSPATH, '', $path ); }, $new_paths );
		$archiver = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$reader = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		try {
			$archiver->create( $this->archive_path );
			$archiver->add_dir( $this->fixture_dir, $excludes );
			$archiver->close();
			$prefix = gzdecode( file_get_contents( $this->archive_path ) );
			foreach ( $contents as $path => $content ) {
				file_put_contents( $path, in_array( $path, $new_paths, true ) ? 'new entry' : 'must not replace the archived entry' );
			}

			$archiver = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
			$mode = new ReflectionProperty( Tar_Archiver::class, 'mode' );
			$mode->setAccessible( true );
			$mode->setValue( $archiver, Tar_Archiver::APPEND );
			$archive_path = new ReflectionProperty( Tar_Archiver::class, 'archivePath' );
			$archive_path->setAccessible( true );
			$archive_path->setValue( $archiver, $this->archive_path );
			$archiver->set_budget_deadline( time() - 1 );
			$archiver->prepare_append( $this->archive_path );
			$caught = null;
			try {
				$archiver->add_dir( $this->fixture_dir, array() );
			} catch ( MainWP_Backup_Budget_Exception $e ) {
				$caught = $e;
			}
			$this->assertInstanceOf( MainWP_Backup_Budget_Exception::class, $caught, 'An expired resumed slice must yield after a real add.' );
			$archiver->close();
			$stream = gzopen( $this->archive_path, 'rb' );
			$finished = stream_get_contents( $stream );
			gzclose( $stream );
			$this->assertSame( $prefix, substr( $finished, 0, strlen( $prefix ) ), 'Archived files and directory headers must survive unchanged.' );

			$reader->read( $this->archive_path );
			foreach ( $contents as $path => $content ) {
				if ( ! in_array( $path, $new_paths, true ) ) {
					$this->assertSame( $content, $reader->get_from_name( str_replace( ABSPATH, '', $path ) ) );
				}
			}
			$added = array();
			foreach ( $new_paths as $path ) {
				$content = $reader->get_from_name( str_replace( ABSPATH, '', $path ) );
				if ( false !== $content ) {
					$this->assertSame( 'new entry', $content );
					$added[] = $path;
				}
			}
			$this->assertCount( 1, $added, 'A resumed slice must write one new entry before yielding.' );
			$this->assertSame( strlen( $prefix ) + 1024, strlen( $finished ), 'Only one new header and padded file may be appended.' );
		} finally {
			$archiver->close();
			$reader->close();
			foreach ( (array) glob( $nested . '/*' ) as $path ) {
				unlink( $path );
			}
			rmdir( $nested );
		}
	}

	public function test_native_gzip_checkpoint_rewinds_an_uncommitted_member() {
		$this->archive_path .= '.gz';
		$a = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$a->set_gzip_checkpoint( array() );
		$a->create( $this->archive_path );
		$add = new ReflectionMethod( Tar_Archiver::class, 'add_file_from_string' );
		$add->setAccessible( true );
		$add->invoke( $a, 'first.txt', 'first contents' );
		$a->close();
		$checkpoint = $a->get_gzip_checkpoint();
		$this->assertSame( 1, $checkpoint['tar_position'] );
		$this->assertSame( filesize( $this->archive_path ), $checkpoint['offset'] );
		$prefix = file_get_contents( $this->archive_path );
		file_put_contents( $this->archive_path, substr( gzencode( 'unfinished member' ), 0, -8 ), FILE_APPEND );
		$b = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$b->set_gzip_checkpoint( $checkpoint );
		$b->prepare_append( $this->archive_path );
		$this->assertSame( $prefix, file_get_contents( $this->archive_path ) );
		$add->invoke( $b, 'first.txt', 'must not replace first' );
		$add->invoke( $b, 'second.txt', 'second contents' );
		$b->close();
		$this->assertSame( 2, $b->get_gzip_checkpoint()['tar_position'] );
		$reader = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$reader->read( $this->archive_path );
		try {
			$this->assertSame( 'first contents', $reader->get_from_name( 'first.txt' ) );
			$this->assertSame( 'second contents', $reader->get_from_name( 'second.txt' ) );
		} finally {
			$reader->close();
		}
	}

	/** @dataProvider checkpoint_tail_cases */
	public function test_native_gzip_replays_only_committed_entries( $tail ) {
		$this->archive_path .= '.gz';
		$add = new ReflectionMethod( Tar_Archiver::class, 'add_file_from_string' );
		$add->setAccessible( true );
		$a = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$a->set_gzip_checkpoint( array() );
		$a->create( $this->archive_path );
		$add->invoke( $a, 'first.txt', 'original' );
		$this->assertSame( 0, $a->get_gzip_checkpoint()['tar_position'], 'An open member must not advance committed state.' );
		$a->close();
		$checkpoint = $a->get_gzip_checkpoint();
		$prefix = file_get_contents( $this->archive_path );
		$add_tail = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$add_tail->append( $this->archive_path );
		$add->invoke( $add_tail, 'second.txt', 'uncommitted contents' );
		$add_tail->close();
		if ( 'partial' === $tail ) {
			$handle = fopen( $this->archive_path, 'r+b' );
			ftruncate( $handle, filesize( $this->archive_path ) - 8 );
			fclose( $handle );
		}
		$b = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$b->set_gzip_checkpoint( $checkpoint );
		$b->prepare_append( $this->archive_path );
		$this->assertSame( $prefix, file_get_contents( $this->archive_path ), 'A closed but unpublished member must also be replayed.' );
		$add->invoke( $b, 'first.txt', 'must not replace original' );
		$add->invoke( $b, 'second.txt', 'replayed contents' );
		$b->close();
		$this->assertSame( 2, $b->get_gzip_checkpoint()['tar_position'] );
		$reader = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$reader->read( $this->archive_path );
		try {
			$this->assertSame( 'original', $reader->get_from_name( 'first.txt' ) );
			$this->assertSame( 'replayed contents', $reader->get_from_name( 'second.txt' ) );
		} finally { $reader->close(); }
	}

	public static function checkpoint_tail_cases() {
		return array( 'partial gzip tail' => array( 'partial' ), 'closed before state save' => array( 'closed' ) );
	}

	public function test_native_gzip_without_checkpoint_restarts_an_existing_archive() {
		$this->archive_path .= '.gz';
		file_put_contents( $this->archive_path, gzencode( 'old incomplete archive' ) );
		$a = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$a->set_gzip_checkpoint( array() );
		$a->prepare_append( $this->archive_path );
		$add = new ReflectionMethod( Tar_Archiver::class, 'add_file_from_string' );
		$add->setAccessible( true );
		$add->invoke( $a, 'new.txt', 'rebuilt' );
		$a->close();
		$this->assertSame( 1, $a->get_gzip_checkpoint()['tar_position'] );
		$decoded = gzdecode( file_get_contents( $this->archive_path ) );
		$this->assertStringNotContainsString( 'old incomplete archive', $decoded );
		$this->assertSame( 'new.txt', rtrim( substr( $decoded, 0, 100 ), "\0" ) );
	}

	public function test_native_gzip_completion_still_rejects_a_damaged_committed_prefix() {
		$this->archive_path .= '.gz';
		$backup = new class( $this->fixture_dir ) {
			private $root;
			public function __construct( $root ) { $this->root = $root; }
			public function glob_backup_nodes( $root ) { return array( $this->root ); }
			public function get_or_create_db_dump_files( $prefix, $archiver ) { return array(); }
			public function db_dump_prefix( $directory ) { return $directory . '/unused'; }
			public function is_native_task() { return false; }
			public function heartbeat() {}
		};
		$a = new Tar_Archiver( $backup, 'tar.gz' );
		$a->set_gzip_checkpoint( array() );
		$a->create( $this->archive_path );
		$add = new ReflectionMethod( Tar_Archiver::class, 'add_file_from_string' );
		$add->setAccessible( true );
		$add->invoke( $a, 'captured.txt', 'captured contents' );
		$a->close();
		$checkpoint = $a->get_gzip_checkpoint();
		$bytes = file_get_contents( $this->archive_path );
		$bytes[ strlen( $bytes ) - 8 ] = chr( ord( $bytes[ strlen( $bytes ) - 8 ] ) ^ 1 );
		file_put_contents( $this->archive_path, $bytes );
		$b = new Tar_Archiver( $backup, 'tar.gz' );
		$b->set_gzip_checkpoint( $checkpoint );
		try {
			$b->create_full_backup( $this->archive_path, array(), false, true, false, false, true );
			$this->fail( 'A damaged committed prefix must not become a completed backup.' );
		} catch ( \MainWP\Child\MainWP_Exception $error ) {
			$this->assertSame( \MainWP\Child\MainWP_Backup_Error::ERR_FILE_CORRUPT, $error->get_message_error_code() );
		} finally {
			if ( file_exists( $this->archive_path . '.log' ) ) { unlink( $this->archive_path . '.log' ); }
		}
	}

	public function test_native_gzip_keeps_whitespace_filename_twins_across_slices() {
		$this->archive_path .= '.gz';
		$add = new ReflectionMethod( Tar_Archiver::class, 'add_file_from_string' );
		$add->setAccessible( true );
		$a = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$a->set_gzip_checkpoint( array() );
		$a->create( $this->archive_path );
		$add->invoke( $a, 'photo.jpg', 'first' );
		$add->invoke( $a, 'photo.jpg ', 'second' );
		$a->close();
		$this->assertSame( 2, $a->get_gzip_checkpoint()['tar_position'] );
		$b = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$b->set_gzip_checkpoint( $a->get_gzip_checkpoint() );
		$b->prepare_append( $this->archive_path );
		$add->invoke( $b, 'photo.jpg', 'must not replace' );
		$add->invoke( $b, 'photo.jpg ', 'must not replace either' );
		$b->close();
		$this->assertSame( 2, $b->get_gzip_checkpoint()['tar_position'] );
		$handle = gzopen( $this->archive_path, 'rb' );
		$bytes = stream_get_contents( $handle );
		gzclose( $handle );
		$this->assertSame( 'photo.jpg', rtrim( substr( $bytes, 0, 100 ), "\0" ) );
		$this->assertSame( 'photo.jpg ', rtrim( substr( $bytes, 1024, 100 ), "\0" ) );
		$this->assertSame( 'second', substr( $bytes, 1536, 6 ) );
	}

	public function test_native_gzip_keeps_prepared_dump_until_completion_state_is_saved() {
		$this->archive_path .= '.gz';
		$dump = $this->fixture_dir . '/prepared.sql';
		file_put_contents( $dump, 'SELECT 1;' );
		$backup = new class( $dump ) {
			private $dump;
			public function __construct( $dump ) { $this->dump = $dump; }
			public function glob_backup_nodes( $root ) { return array(); }
			public function get_or_create_db_dump_files( $prefix, $archiver ) { return array( $this->dump ); }
			public function db_dump_prefix( $directory ) { return $directory . '/unused'; }
			public function is_native_task() { return false; }
			public function heartbeat() {}
		};
		try {
			for ( $i = 0; $i < 2; ++$i ) {
				$a = new Tar_Archiver( $backup, 'tar.gz' );
				$a->set_gzip_checkpoint( array() );
				$this->assertTrue( $a->create_full_backup( $this->archive_path, array(), false, true, false, false, true ) );
				$this->assertFileExists( $dump, 'A lost archive_done save must still be able to replay its prepared dump.' );
			}
		} finally {
			if ( file_exists( $this->archive_path . '.log' ) ) { unlink( $this->archive_path . '.log' ); }
		}
	}

	/** @dataProvider captured_gzip_writer_cases */
	public function test_captured_gzip_entries_renew_liveness_without_new_progress( $writer ) {
		$this->archive_path .= '.gz';
		$add = new ReflectionMethod( Tar_Archiver::class, 'add_file_from_string' );
		$add->setAccessible( true );
		$a = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$a->set_gzip_checkpoint( array() );
		$a->create( $this->archive_path );
		$add->invoke( $a, 'captured', 'saved contents' );
		$a->close();
		$b = new Tar_Archiver( MainWP_Backup::get(), 'tar.gz' );
		$b->set_gzip_checkpoint( $a->get_gzip_checkpoint() );
		$b->prepare_append( $this->archive_path );
		$calls = 0;
		$b->set_progress_callback( function () use ( &$calls ) { ++$calls; } );
		$b->set_budget_deadline( time() - 1 );
		$method = new ReflectionMethod( Tar_Archiver::class, $writer );
		$method->setAccessible( true );
		try {
			$args = 'add_file' === $writer ? array( 'missing-source', 'captured' ) : ( 'add_empty_directory' === $writer ? array( 'captured', 0, 0, 0, 0 ) : array( 'captured', 'must not replace' ) );
			$this->assertTrue( $method->invokeArgs( $b, $args ) );
			$this->assertSame( 1, $calls, 'A captured entry must still run the throttled lease callback.' );
			$progress = new ReflectionProperty( Tar_Archiver::class, 'budgetProgress' );
			$progress->setAccessible( true );
			$this->assertFalse( $progress->getValue( $b ), 'Liveness must not count a captured entry as new work.' );
			$this->assertSame( 1, $b->get_gzip_checkpoint()['tar_position'] );
		} finally { $b->close(); }
	}

	public static function captured_gzip_writer_cases() {
		return array( 'file' => array( 'add_file' ), 'directory' => array( 'add_empty_directory' ), 'generated string' => array( 'add_file_from_string' ) );
	}

	/**
	 * Clearing the deadline (null) restores unbounded traversal.
	 */
	public function test_null_deadline_disables_budget() {
		$archiver = new Tar_Archiver( MainWP_Backup::get(), 'tar' );
		$archiver->create( $this->archive_path );
		$archiver->set_budget_deadline( time() );
		$archiver->set_budget_deadline( null );
		$archiver->add_dir( $this->fixture_dir, array() );
		$archiver->close();

		$entries = $this->list_tar_entries( $this->archive_path );
		$files   = array_filter(
			$entries,
			function ( $name ) {
				return false !== strpos( $name, 'file-' );
			}
		);
		$this->assertCount( count( $this->fixture_files ), $files );
	}
}
