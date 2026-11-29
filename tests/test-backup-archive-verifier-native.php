<?php
/**
 * Native hashing with an older runtime's context capabilities.
 *
 * @package MainWP\Child
 */

namespace MainWP\Child;

class VerificationPrefixIoProbe {
    public static $slow = false;
    public static $calls = 0;

    public static function after_read( $path ) {
        if ( self::$slow && 'part001.zip' === basename( $path ) && false !== strpos( $path, '/restore-' ) ) {
            ++self::$calls;
            usleep( 2100000 );
        }
    }
}

function hash_file( $algorithm, $path, $binary = false ) {
    $digest = \hash_file( $algorithm, $path, $binary );
    VerificationPrefixIoProbe::after_read( $path );
    return $digest;
}

function fread( $handle, $length ) {
    $bytes = \fread( $handle, $length );
    if ( VerificationPrefixIoProbe::$slow ) {
        $caller = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 )[1] ?? array();
        if ( MainWP_Child_Backup_Archive_Verifier::class === ( $caller['class'] ?? '' ) ) {
            $metadata = stream_get_meta_data( $handle );
            VerificationPrefixIoProbe::after_read( $metadata['uri'] ?? '' );
        }
    }
    return $bytes;
}

function method_exists( $object, $method ) {
    if ( ArchiveVerifierCapabilityProbe::$older_runtime && $object instanceof \HashContext && in_array( $method, array( '__serialize', '__unserialize' ), true ) ) {
        return false;
    }
    return \method_exists( $object, $method );
}

function hash_update( $context, $bytes ) {
    if ( ArchiveVerifierCapabilityProbe::$older_runtime ) {
        ++ArchiveVerifierCapabilityProbe::$updates;
    }
    return \hash_update( $context, $bytes );
}

class ArchiveVerifierCapabilityProbe {
    public static $older_runtime = false;
    public static $updates = 0;
}

class BackupArchiveVerifierNativeTest extends \WP_UnitTestCase {
    private $path;

    public function set_up() {
        parent::set_up();
        $this->path = tempnam( sys_get_temp_dir(), 'mwp-native-hash-' );
        ArchiveVerifierCapabilityProbe::$older_runtime = true;
        ArchiveVerifierCapabilityProbe::$updates = 0;
    }

    public function tear_down() {
        ArchiveVerifierCapabilityProbe::$older_runtime = false;
        unlink( $this->path );
        parent::tear_down();
    }

    public function test_native_hash_finishes_common_input_without_serializable_context() {
        file_put_contents( $this->path, random_bytes( 131072 ) );
        $expected = hash_file( 'sha256', $this->path );
        $result = ( new MainWP_Child_Backup_Archive_Verifier() )->verify_slice( $this->path, $expected, array(), microtime( true ) + 10 );
        $this->assertNull( $result['error'] );
        $this->assertTrue( $result['done'] );
        $this->assertSame( $expected, $result['cursor']['digest'] );
        $this->assertGreaterThan( 0, ArchiveVerifierCapabilityProbe::$updates, 'Common inputs must retain native hash performance.' );
    }

    public function test_unfinished_native_hash_transitions_once_to_portable_checkpoints() {
        file_put_contents( $this->path, random_bytes( 65537 ) );
        $expected = hash_file( 'sha256', $this->path );
        $result = ( new MainWP_Child_Backup_Archive_Verifier() )->verify_slice( $this->path, $expected, array(), microtime( true ) + 10, 16384 );
        $this->assertNull( $result['error'] );
        $this->assertFalse( $result['done'] );
        $this->assertSame( 0, $result['cursor']['offset'] );
        $this->assertTrue( $result['cursor']['native_attempted'] );
        $this->assertSame( 'portable', $result['cursor']['hash']['kind'] );
        $updates = ArchiveVerifierCapabilityProbe::$updates;
        $this->assertGreaterThan( 0, $updates );
        for ( $slice = 0; ! $result['done'] && $slice < 10; ++$slice ) {
            $previous = $result['cursor']['offset'];
            $result = ( new MainWP_Child_Backup_Archive_Verifier() )->verify_slice( $this->path, $expected, json_decode( json_encode( $result['cursor'] ), true ), microtime( true ) + 10, 16384 );
            $this->assertNull( $result['error'] );
            $this->assertGreaterThan( $previous, $result['cursor']['offset'] );
            $this->assertSame( $updates, ArchiveVerifierCapabilityProbe::$updates, 'Later slices must never repeat the discarded native hash prefix.' );
        }
        $this->assertTrue( $result['done'] );
        $this->assertSame( $expected, $result['cursor']['digest'] );
    }
}
