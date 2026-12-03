<?php
/**
 * Request-independent gzip decoder regressions.
 *
 * @package Mainwp_Child
 */

use MainWP\Child\MainWP_Child_Backup_Gzip_Decoder;

class BackupGzipDecoderTest extends WP_UnitTestCase {
    private $artifact;

    public function set_up() {
        parent::set_up();
        $this->artifact = tempnam( sys_get_temp_dir(), 'mwp-gzip-decoder-' );
    }

    public function tear_down() {
        if ( is_file( $this->artifact ) ) {
            unlink( $this->artifact );
        }
        parent::tear_down();
    }

    private function decode( $gzip, $allowance = 8192 ) {
        file_put_contents( $this->artifact, $gzip );
        $state = array();
        $output = '';
        $slices = 0;
        do {
            $decoder = new MainWP_Child_Backup_Gzip_Decoder( $this->artifact, $state );
            $result = $decoder->read_slice(
                microtime( true ) + 10,
                function ( $bytes ) use ( &$output ) {
                    $this->assertLessThanOrEqual( 65793, strlen( $bytes ) );
                    $output .= $bytes;
                },
                $allowance
            );
            $state = json_decode( json_encode( $result['state'] ), true );
            $this->assertIsArray( $state );
            $this->assertLessThan( 100000, strlen( json_encode( $state ) ) );
            $this->assertSame( strlen( $output ), $state['total'] );
            ++$slices;
            $this->assertLessThan( 1000, $slices, 'Decoder must make durable progress.' );
        } while ( ! $result['done'] );
        return array( $output, $slices );
    }

    public function test_all_block_types_resume_from_serialized_symbol_state() {
        $payload = str_repeat( 'abcde12345', 30000 ) . random_bytes( 40000 );
        foreach ( array( ZLIB_DEFAULT_STRATEGY, ZLIB_FIXED ) as $strategy ) {
            $deflater = deflate_init( ZLIB_ENCODING_GZIP, array( 'strategy' => $strategy ) );
            list( $decoded, $slices ) = $this->decode( deflate_add( $deflater, $payload, ZLIB_FINISH ) );
            $this->assertSame( $payload, $decoded );
            $this->assertGreaterThan( 1, $slices );
        }
        list( $decoded, $slices ) = $this->decode( gzencode( $payload, 0 ) );
        $this->assertSame( $payload, $decoded );
        $this->assertGreaterThan( 1, $slices );
    }

    public function test_optional_headers_and_concatenated_members() {
        $payload = str_repeat( 'second-member', 2000 );
        $gzip = gzencode( $payload );
        $header = substr_replace( substr( $gzip, 0, 10 ), chr( 30 ), 3, 1 ) . pack( 'v', 4 ) . 'abcd' . "filename\0comment\0";
        $header .= pack( 'v', crc32( $header ) & 65535 );
        list( $decoded ) = $this->decode( gzencode( '' ) . gzencode( 'first-member' ) . $header . substr( $gzip, 10 ) );
        $this->assertSame( 'first-member' . $payload, $decoded );
    }

    public function test_partial_member_headers_survive_json_checkpoints() {
        $payload = 'header checkpoint payload';
        file_put_contents( $this->artifact, gzencode( $payload ) );
        $header = new ReflectionMethod( MainWP_Child_Backup_Gzip_Decoder::class, 'read_header' );
        $header->setAccessible( true );
        for ( $prefix = 1; $prefix < 10; ++$prefix ) {
            $decoder = new MainWP_Child_Backup_Gzip_Decoder( $this->artifact );
            // Concatenated members can reach the deadline in the fixed header.
            for ( $byte = 0; $byte < $prefix; ++$byte ) {
                $header->invoke( $decoder );
            }
            $paused = $decoder->read_slice( microtime( true ) - 1, function () { $this->fail( 'An expired budget must not emit bytes.' ); } );
            $json = json_encode( $paused['state'] );
            $this->assertIsString( $json, 'Every partial gzip header must be JSON-safe.' );
            $resumed = new MainWP_Child_Backup_Gzip_Decoder( $this->artifact, json_decode( $json, true ) );
            $output = '';
            $result = $resumed->read_slice( microtime( true ) + 10, static function ( $bytes ) use ( &$output ) { $output .= $bytes; } );
            $this->assertTrue( $result['done'] );
            $this->assertSame( $payload, $output );
        }
    }

    public function test_rejects_corrupted_member_crc() {
        $gzip = gzencode( str_repeat( 'content', 1000 ) );
        $gzip[ strlen( $gzip ) - 8 ] = chr( ord( $gzip[ strlen( $gzip ) - 8 ] ) ^ 1 );
        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'checksum or size' );
        $this->decode( $gzip );
    }

    public function test_rejects_truncated_member() {
        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'truncated' );
        $this->decode( substr( gzencode( 'payload' ), 0, -1 ) );
    }

    public function test_rejects_trailing_nonmember_data() {
        $this->expectException( RuntimeException::class );
        $this->decode( gzencode( 'payload' ) . 'garbage' );
    }

    public function test_rejects_corrupted_optional_header_crc() {
        $gzip = gzencode( 'payload' );
        $header = substr_replace( substr( $gzip, 0, 10 ), chr( 2 ), 3, 1 );
        $header .= pack( 'v', ( crc32( $header ) ^ 1 ) & 65535 );
        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'header checksum' );
        $this->decode( $header . substr( $gzip, 10 ) );
    }

    public function test_output_failure_does_not_return_a_committed_checkpoint() {
        file_put_contents( $this->artifact, gzencode( str_repeat( 'content', 10000 ) ) );
        $decoder = new MainWP_Child_Backup_Gzip_Decoder( $this->artifact );
        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'output failed' );
        $decoder->read_slice( microtime( true ) + 10, function () { throw new RuntimeException( 'output failed' ); } );
    }
}
