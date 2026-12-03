<?php
/**
 * Resumable compressed restore preparation.
 *
 * @package Mainwp_Child
 */

use MainWP\Child\MainWP_Child_Backup_File_Restorer;

class ShortGzipPreparationRestorer extends MainWP_Child_Backup_File_Restorer {

	protected function gzip_preparation_budget() {
		return 16384;
	}
}

class BackupGzipPreparationTest extends WP_UnitTestCase {

	private $directory;
	public function set_up() {
		parent::set_up();
		$this->directory = sys_get_temp_dir() . '/mainwp-gzip-preparation-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->directory, 0700 );
		mkdir( $this->directory . '/target', 0700 );
	}

	public function tear_down() {
		$this->remove( $this->directory );
		parent::tear_down();
	}

	private function remove( $directory ) {
		foreach ( array_diff( scandir( $directory ), array( '.', '..' ) ) as $name ) {
			$path = $directory . '/' . $name;
			if ( is_dir( $path ) ) {
				$this->remove( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $directory );
	}

	private function archive( $contents ) {
		$path = $this->directory . '/fixture.tar';
		$tar = new PharData( $path );
		$tar->addFromString( 'payload.txt', $contents );
		unset( $tar );
		$compressed = $path . '.gz';
		file_put_contents( $compressed, gzencode( file_get_contents( $path ), 1 ) );
		return $compressed;
	}

	private function config( $path ) {
		return array(
			'parts' => array( $path ),
			'hashes' => array( basename( $path ) => hash_file( 'sha256', $path ) ),
			'extract_to' => $this->directory . '/target',
			'temp_owner' => '2556abcd',
		);
	}

	public function test_preparation_resumes_in_fresh_instances_and_truncates_uncommitted_output() {
		$contents = random_bytes( 262144 );
		$path = $this->archive( $contents );
		$config = $this->config( $path );
		$result = ( new ShortGzipPreparationRestorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
		$this->assertNull( $result['error'] );
		$this->assertFalse( $result['done'] );
		$this->assertGreaterThan( 0, $result['cursor']['tar_preparation']['written'] );
		$this->assertFileDoesNotExist( $config['extract_to'] . '/payload.txt' );
		$partials = glob( $this->directory . '/*.tmp' );
		$this->assertCount( 1, $partials );
		$inode = fileinode( $partials[0] );
		file_put_contents( $partials[0], 'uncommitted tail', FILE_APPEND );
		$previous = $result['cursor']['tar_preparation']['written'];
		$cursor = json_decode( json_encode( $result['cursor'] ), true );
		$result = ( new ShortGzipPreparationRestorer() )->restore_slice( $cursor, $config, microtime( true ) + 10 );
		$this->assertNull( $result['error'] );
		$this->assertGreaterThan( $previous, $result['cursor']['tar_preparation']['written'] );
		$this->assertSame( $inode, fileinode( $partials[0] ) );
		for ( $slice = 0; ! $result['done'] && $slice < 100; ++$slice ) {
			$cursor = json_decode( json_encode( $result['cursor'] ), true );
			$result = ( new ShortGzipPreparationRestorer() )->restore_slice( $cursor, $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
		}
		$this->assertTrue( $result['done'] );
		$this->assertSame( $contents, file_get_contents( $config['extract_to'] . '/payload.txt' ) );
		$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
		$this->assertArrayNotHasKey( 'tar_preparation', $result['cursor'] );
		$this->assertSame( $config['hashes'][ basename( $path ) ], hash_file( 'sha256', $path ) );
	}

	public function test_bad_gzip_crc_never_applies_prepared_entries() {
		$path = $this->archive( random_bytes( 65536 ) );
		$bytes = file_get_contents( $path );
		$bytes[ strlen( $bytes ) - 8 ] = chr( ord( $bytes[ strlen( $bytes ) - 8 ] ) ^ 1 );
		file_put_contents( $path, $bytes );
		$config = $this->config( $path );
		$result = array( 'cursor' => array(), 'done' => false, 'error' => null );
		for ( $slice = 0; ! $result['done'] && null === $result['error'] && $slice < 100; ++$slice ) {
			$result = ( new ShortGzipPreparationRestorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
		}
		$this->assertNotNull( $result['error'] );
		$this->assertFileDoesNotExist( $config['extract_to'] . '/payload.txt' );
		$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
	}

	public function test_missing_partial_refuses_instead_of_promoting_incomplete_output() {
		$path = $this->archive( random_bytes( 131072 ) );
		$config = $this->config( $path );
		$result = ( new ShortGzipPreparationRestorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
		$this->assertNull( $result['error'] );
		$this->assertFalse( $result['done'] );
		foreach ( glob( $this->directory . '/*.tmp' ) as $partial ) {
			unlink( $partial );
		}
		$result = ( new ShortGzipPreparationRestorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
		$this->assertStringContainsString( 'Could not resume prepared archive.', $result['error'] );
		$this->assertFileDoesNotExist( $config['extract_to'] . '/payload.txt' );
		$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
	}

	public function test_completed_preparation_yields_before_applying_entries() {
		$contents = random_bytes( 1024 );
		$path = $this->archive( $contents );
		$config = $this->config( $path );
		$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
		$this->assertNull( $result['error'] );
		$this->assertFalse( $result['done'], 'Extraction needs its own work budget after preparation.' );
		$this->assertCount( 1, glob( $this->directory . '/*.plain.tar' ) );
		$this->assertFileDoesNotExist( $config['extract_to'] . '/payload.txt' );
		$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
		$this->assertNull( $result['error'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( $contents, file_get_contents( $config['extract_to'] . '/payload.txt' ) );
		$this->assertSame( array(), glob( $this->directory . '/*.plain.tar' ) );
	}

	public function test_empty_gzip_payload_is_refused_without_an_endless_preparation_loop() {
		$path = $this->directory . '/empty.tar.gz';
		file_put_contents( $path, gzencode( '' ) );
		$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $this->config( $path ), microtime( true ) + 10 );
		$this->assertNotNull( $result['error'] );
		$this->assertFalse( $result['done'] );
		$this->assertSame( array(), glob( $this->directory . '/*.plain.tar' ) );
		$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
	}
}
