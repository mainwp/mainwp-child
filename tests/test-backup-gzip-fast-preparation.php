<?php
/**
 * Native gzip preparation and portable locking regressions.
 *
 * @package Mainwp_Child
 */

namespace MainWP\Child;

	function function_exists( $name ) {
		return 'flock' === $name && 'unavailable' === GzipNativePreparationProbe::$lock_mode ? false : \function_exists( $name );
	}

	function flock( $handle, $operation, &$would_block = null ) {
		if ( LOCK_UN === $operation && GzipNativePreparationProbe::$lock_mode ) {
			++GzipNativePreparationProbe::$unlocks;
		}
		if ( ( LOCK_EX | LOCK_NB ) === $operation && GzipNativePreparationProbe::$lock_mode ) {
			$would_block = 'contention' === GzipNativePreparationProbe::$lock_mode ? 1 : 0;
			if ( 'warning' === GzipNativePreparationProbe::$lock_mode ) {
				trigger_error( 'Lock service unavailable (simulated).', E_USER_WARNING );
			}
			if ( 'exception' === GzipNativePreparationProbe::$lock_mode ) {
				throw new \RuntimeException( 'Lock operation failed (simulated).' );
			}
			return false;
		}
		return \flock( $handle, $operation, $would_block );
	}

	function error_log( $message, $type = 0, $destination = null, $headers = null ) {
		if ( GzipNativePreparationProbe::$observe ) {
			GzipNativePreparationProbe::$warnings[] = $message;
			return true;
		}
		return \error_log( $message, $type, $destination, $headers );
	}

	function inflate_init( $encoding, $options = array() ) {
		if ( GzipNativePreparationProbe::$observe ) {
			++GzipNativePreparationProbe::$initializations;
		}
		return \inflate_init( $encoding, $options );
	}

	function inflate_get_read_len( $context ) {
		$length = \inflate_get_read_len( $context );
		return GzipNativePreparationProbe::$wrap_counter ? ( $length + 0xfffff000 ) & 0xffffffff : $length;
	}

	class GzipNativePreparationProbe {
		public static $observe = false;
		public static $initializations = 0;
		public static $wrap_counter = false;
		public static $lock_mode = null;
		public static $warnings = array();
		public static $unlocks = 0;
	}

	class SmallPreparationBudgetRestorer extends MainWP_Child_Backup_File_Restorer {
		protected function gzip_preparation_budget() { return 16384; }
	}

	class SmallVerificationBudgetRestorer extends SmallPreparationBudgetRestorer {
		protected function archive_verification_budget() { return 8192; }
	}

	class UnLockablePreparationRestorer extends MainWP_Child_Backup_File_Restorer {
		protected function open_preparation_lock( $path ) { return fopen( 'php://memory', 'c+b' ); }
	}

	class GzipFastPreparationTest extends \WP_UnitTestCase {
		private $directory;

		public function set_up() {
			parent::set_up();
			$this->directory = sys_get_temp_dir() . '/mainwp-gzip-fast-' . bin2hex( random_bytes( 8 ) );
			mkdir( $this->directory, 0700 );
			mkdir( $this->directory . '/target', 0700 );
			GzipNativePreparationProbe::$initializations = 0;
			GzipNativePreparationProbe::$observe = true;
			GzipNativePreparationProbe::$warnings = array();
			GzipNativePreparationProbe::$unlocks = 0;
		}

		public function tear_down() {
			GzipNativePreparationProbe::$observe = false;
			GzipNativePreparationProbe::$wrap_counter = false;
			GzipNativePreparationProbe::$lock_mode = null;
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->directory, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $iterator as $file ) {
				$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
			}
			rmdir( $this->directory );
			parent::tear_down();
		}

		private function archive( $contents, $members = false ) {
			$path = $this->directory . '/fixture.tar';
			$tar = new \PharData( $path );
			$tar->addFromString( 'payload.txt', $contents );
			unset( $tar );
			$bytes = file_get_contents( $path );
			file_put_contents( $path . '.gz', $members ? gzencode( substr( $bytes, 0, 700 ) ) . gzencode( substr( $bytes, 700 ) ) : gzencode( $bytes ) );
			return $path . '.gz';
		}

		private function config( $path ) {
			return array( 'parts' => array( $path ), 'hashes' => array( basename( $path ) => hash_file( 'sha256', $path ) ), 'extract_to' => $this->directory . '/target', 'temp_owner' => '2556abcd' );
		}

		/** @dataProvider host_preparation_cases */
		public function test_host_restrictions_and_failure_cleanup( $mode, $disabled, $error ) {
			$this->archive( random_bytes( 131072 ) );
			file_put_contents( $this->directory . '/foreign.keep', 'another task' );
			$command = array( PHP_BINARY );
			if ( $disabled ) { $command = array_merge( $command, array( '-d', 'disable_functions=disk_free_space' ) ); }
			$command = array_merge( $command, array( __DIR__ . '/standalone/gzip-preparation-host.php', $this->directory, $mode ) );
			$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			$this->assertIsResource( $process );
			$output = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			fclose( $pipes[1] ); fclose( $pipes[2] );
			$this->assertSame( 0, proc_close( $process ), $stderr . $output );
			$this->assertSame( '', $stderr );
			$proof = json_decode( $output, true );
			$this->assertIsArray( $proof, $output );
			$this->assertSame( ! $disabled, $proof['disk_function_available'] );
			$this->assertTrue( $proof['lock_released'] );
			$this->assertSame( 'another task', $proof['foreign'] );
			$this->assertSame( array(), $proof['entries'] );
			if ( null !== $error ) {
				$this->assertStringContainsString( $error, $proof['result']['error'] );
				$this->assertSame( array(), $proof['partials'] );
				$this->assertArrayNotHasKey( 'tar_preparation', $proof['result']['cursor'] );
			} elseif ( 'complete-disabled' === $mode ) {
				$this->assertNull( $proof['result']['error'] );
				$this->assertSame( array(), $proof['partials'] );
				$this->assertSame( hash_file( 'sha256', $this->directory . '/fixture.tar' ), $proof['plain_hash'] );
			} else {
				$this->assertNull( $proof['result']['error'] );
				$this->assertCount( 1, $proof['partials'] );
				$this->assertGreaterThan( 0, $proof['result']['cursor']['tar_preparation']['written'] );
			}
			if ( 'resume-error' === $mode ) {
				$this->assertNull( $proof['first']['error'] );
				$this->assertGreaterThan( 0, $proof['first']['cursor']['tar_preparation']['written'] );
			}
		}

		public function host_preparation_cases() {
			return array(
				'disabled function' => array( 'normal', true, null ),
				'disabled function completes' => array( 'complete-disabled', true, null ),
				'unknown space' => array( 'unknown', false, null ),
				'null space' => array( 'null', false, null ),
				'actual low space' => array( 'low', false, 'Insufficient disk space' ),
				'native write Error' => array( 'error', false, 'Preparation probe write failure.' ),
				'resumed write Error' => array( 'resume-error', false, 'Preparation probe write failure.' ),
			);
		}

		public function test_source_reader_lock_does_not_block_preparation() {
			$path = $this->archive( 'native lock compatibility' );
			$reader = fopen( $path, 'rb' );
			$this->assertTrue( flock( $reader, LOCK_SH | LOCK_NB ) );
			try {
				$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $this->config( $path ), microtime( true ) + 10 );
				$this->assertNull( $result['error'] );
				$this->assertCount( 1, glob( $this->directory . '/*.plain.tar' ), 'Preparation must not request an exclusive source lock.' );
			} finally {
				flock( $reader, LOCK_UN );
				fclose( $reader );
			}
		}

		public function test_verification_yields_before_any_preparation_or_entry_write() {
			$path = $this->archive( random_bytes( 131072 ) );
			$result = ( new SmallVerificationBudgetRestorer() )->restore_slice( array(), $this->config( $path ), microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertFalse( $result['done'] );
			$this->assertArrayHasKey( 'archive_verification', $result['cursor'] );
			$this->assertSame( 8192, $result['cursor']['archive_verification']['offset'] );
			$this->assertArrayNotHasKey( 'tar_preparation', $result['cursor'] );
			$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
			$this->assertFileDoesNotExist( $this->directory . '/target/payload.txt' );
		}

		public function test_preparation_contention_yields_then_resumes() {
			$path = $this->archive( 'wait for the preparation owner' );
			$alias = new \ReflectionMethod( MainWP_Child_Backup_File_Restorer::class, 'phar_safe_tar_path' );
			$alias->setAccessible( true );
			$lock = fopen( $alias->invoke( null, $path ) . '.prepare.lock', 'c+b' );
			$this->assertTrue( flock( $lock, LOCK_EX | LOCK_NB ) );
			try {
				$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $this->config( $path ), microtime( true ) + 10 );
				$this->assertNull( $result['error'] );
				$this->assertFalse( $result['done'] );
				$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
			} finally {
				flock( $lock, LOCK_UN );
				fclose( $lock );
			}
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( $result['cursor'], $this->config( $path ), microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertCount( 1, glob( $this->directory . '/*.plain.tar' ) );
		}

		public function test_operational_lock_failure_warns_and_restores() {
			$path = $this->archive( 'unsupported filesystem locking' );
			$config = $this->config( $path );
			$result = ( new UnLockablePreparationRestorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertCount( 1, GzipNativePreparationProbe::$warnings );
			$this->assertStringContainsString( 'flock returned false without contention', GzipNativePreparationProbe::$warnings[0] );
			$result = ( new UnLockablePreparationRestorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
			$this->assertTrue( $result['done'] );
			$this->assertSame( 'unsupported filesystem locking', file_get_contents( $config['extract_to'] . '/payload.txt' ) );
			$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
		}

		/** @dataProvider preparation_lock_failures */
		public function test_lock_failures_continue_with_one_warning_but_contention_waits( $mode, $reason ) {
			$contents = random_bytes( 65536 );
			$path = $this->archive( $contents );
			$config = $this->config( $path );
			GzipNativePreparationProbe::$lock_mode = $mode;
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertSame( 0, GzipNativePreparationProbe::$unlocks, 'Do not unlock when no lock was acquired.' );
			if ( 'contention' === $mode ) {
				$this->assertFalse( $result['done'] );
				$this->assertSame( array(), GzipNativePreparationProbe::$warnings );
				$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
				$this->assertSame( array(), glob( $this->directory . '/*.plain.tar' ) );
				$this->assertSame( 0, GzipNativePreparationProbe::$initializations );
				GzipNativePreparationProbe::$lock_mode = null;
				$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
			} else {
				$this->assertCount( 1, GzipNativePreparationProbe::$warnings );
				$this->assertStringContainsString( $reason, GzipNativePreparationProbe::$warnings[0] );
			}
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
			$this->assertTrue( $result['done'] );
			$this->assertSame( $contents, file_get_contents( $config['extract_to'] . '/payload.txt' ) );
		}

		public function preparation_lock_failures() {
			return array(
				'unavailable function' => array( 'unavailable', 'flock is unavailable' ),
				'failure without detail' => array( 'false', 'flock returned false without contention' ),
				'lock service warning' => array( 'warning', 'Lock service unavailable (simulated).' ),
				'lock operation exception' => array( 'exception', 'Lock operation failed (simulated).' ),
				'actual contention signal' => array( 'contention', null ),
			);
		}

		public function test_unlocked_preparation_resumes_without_replaying_the_native_attempt() {
			$contents = random_bytes( 131072 );
			$path = $this->archive( $contents );
			$config = $this->config( $path );
			GzipNativePreparationProbe::$lock_mode = 'false';
			$result = ( new SmallPreparationBudgetRestorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertGreaterThan( 0, $result['cursor']['tar_preparation']['written'] );
			$attempts = GzipNativePreparationProbe::$initializations;
			$this->assertGreaterThan( 0, $attempts );
			for ( $slice = 0; ! $result['done'] && $slice < 30; ++$slice ) {
				$previous = $result['cursor']['tar_preparation']['written'] ?? null;
				$result = ( new SmallPreparationBudgetRestorer() )->restore_slice( json_decode( json_encode( $result['cursor'] ), true ), $config, microtime( true ) + 10 );
				$this->assertNull( $result['error'] );
				$this->assertSame( $attempts, GzipNativePreparationProbe::$initializations );
				if ( isset( $result['cursor']['tar_preparation'] ) ) {
					$this->assertGreaterThan( $previous, $result['cursor']['tar_preparation']['written'] );
				}
			}
			$this->assertTrue( $result['done'] );
			$this->assertSame( $contents, file_get_contents( $config['extract_to'] . '/payload.txt' ) );
			$this->assertSame( 0, GzipNativePreparationProbe::$unlocks );
			$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
		}

		public function test_native_corrupt_second_member_is_refused_before_entries() {
			$path = $this->archive( random_bytes( 131072 ), true );
			$bytes = file_get_contents( $path );
			$bytes[ strlen( $bytes ) - 8 ] = chr( ord( $bytes[ strlen( $bytes ) - 8 ] ) ^ 1 );
			file_put_contents( $path, $bytes );
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $this->config( $path ), microtime( true ) + 10 );
			$this->assertNotNull( $result['error'] );
			$this->assertGreaterThanOrEqual( 2, GzipNativePreparationProbe::$initializations );
			$this->assertSame( array(), glob( $this->directory . '/*.tmp' ) );
			$this->assertFileDoesNotExist( $this->directory . '/target/payload.txt' );
		}

		public function test_verified_receipt_survives_preparation_and_rejects_source_change() {
			$path = $this->archive( random_bytes( 131072 ) );
			$config = $this->config( $path );
			$result = array( 'cursor' => array() );
			for ( $slice = 0; $slice < 40; ++$slice ) {
				$result = ( new SmallVerificationBudgetRestorer() )->restore_slice( json_decode( json_encode( $result['cursor'] ), true ), $config, microtime( true ) + 10 );
				$this->assertNull( $result['error'] );
				if ( isset( $result['cursor']['tar_preparation'] ) ) { break; }
			}
			$this->assertArrayHasKey( 'archive_verification', $result['cursor'] );
			$this->assertTrue( $result['cursor']['archive_verification']['done'] );
			$this->assertArrayHasKey( 'tar_preparation', $result['cursor'] );
			touch( $path, time() + 5 );
			$result = ( new SmallVerificationBudgetRestorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
			$this->assertNotNull( $result['error'] );
			$this->assertFileDoesNotExist( $config['extract_to'] . '/payload.txt' );
		}

		public function test_common_archive_uses_native_decoder_and_restores_exactly() {
			$contents = random_bytes( 262144 );
			$path = $this->archive( $contents, true );
			$config = $this->config( $path );
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertGreaterThanOrEqual( 2, GzipNativePreparationProbe::$initializations, 'Both gzip members should use native decoding.' );
			$this->assertFileDoesNotExist( $config['extract_to'] . '/payload.txt' );
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
			$this->assertTrue( $result['done'] );
			$this->assertSame( $contents, file_get_contents( $config['extract_to'] . '/payload.txt' ) );
		}

		public function test_native_counter_wrap_preserves_member_boundaries() {
			$contents = random_bytes( 65536 );
			$path = $this->archive( $contents, true );
			$config = $this->config( $path );
			GzipNativePreparationProbe::$wrap_counter = true;
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'], 'Native zlib input counters can wrap at 32 bits on a 64-bit host.' );
			$result = ( new MainWP_Child_Backup_File_Restorer() )->restore_slice( $result['cursor'], $config, microtime( true ) + 10 );
			$this->assertTrue( $result['done'] );
			$this->assertSame( $contents, file_get_contents( $config['extract_to'] . '/payload.txt' ) );
		}

		public function test_exhausted_native_attempt_is_not_replayed_on_resume() {
			$contents = random_bytes( 262144 );
			$path = $this->archive( $contents );
			$config = $this->config( $path );
			$result = ( new SmallPreparationBudgetRestorer() )->restore_slice( array(), $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertGreaterThan( 0, GzipNativePreparationProbe::$initializations, 'The bounded native attempt must run first.' );
			$this->assertGreaterThan( 0, $result['cursor']['tar_preparation']['written'] );
			$attempts = GzipNativePreparationProbe::$initializations;
			$written = $result['cursor']['tar_preparation']['written'];
			$result = ( new SmallPreparationBudgetRestorer() )->restore_slice( json_decode( json_encode( $result['cursor'] ), true ), $config, microtime( true ) + 10 );
			$this->assertNull( $result['error'] );
			$this->assertSame( $attempts, GzipNativePreparationProbe::$initializations, 'A persisted decoder cursor must never repeat the native prefix attempt.' );
			$this->assertGreaterThan( $written, $result['cursor']['tar_preparation']['written'] );
		}
	}
