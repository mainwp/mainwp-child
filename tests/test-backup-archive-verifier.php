<?php
/**
 * Bounded archive verification regressions.
 *
 * @package MainWP\Child
 */

use MainWP\Child\MainWP_Child_Backup_Archive_Verifier;

class BackupArchiveVerifierTest extends WP_UnitTestCase {
    private $path;

    public function set_up() {
        parent::set_up();
        $this->path = tempnam( sys_get_temp_dir(), 'mwp-verify-' );
    }

    public function tear_down() {
        if ( file_exists( $this->path ) ) {
            unlink( $this->path );
        }
        parent::tear_down();
    }

    private function verifier() {
        $this->assertTrue( class_exists( MainWP_Child_Backup_Archive_Verifier::class ), 'A bounded archive verifier is required.' );
        return new MainWP_Child_Backup_Archive_Verifier();
    }

    public function test_digest_survives_json_checkpoints_at_every_block_boundary() {
        foreach ( array( '', 'abc', random_bytes( 55 ), random_bytes( 56 ), random_bytes( 63 ), random_bytes( 64 ), random_bytes( 65 ), random_bytes( 131127 ) ) as $payload ) {
            file_put_contents( $this->path, $payload );
            $cursor = array();
            $expected = hash( 'sha256', $payload );
            $calls = 0;
            do {
                $result = $this->verifier()->verify_slice( $this->path, $expected, $cursor, microtime( true ) + 10, 63 );
                $this->assertNull( $result['error'] );
                $cursor = json_decode( json_encode( $result['cursor'] ), true );
                $this->assertIsArray( $cursor );
                $this->assertLessThan( 3000, strlen( json_encode( $cursor ) ) );
                $this->assertLessThan( 3000, ++$calls );
            } while ( ! $result['done'] );
            $this->assertSame( strlen( $payload ), $cursor['offset'] );
            $this->assertSame( $expected, $cursor['digest'] );
            $this->assertTrue( $this->verifier()->verify_slice( $this->path, $expected, $cursor, microtime( true ) - 1 )['done'] );
        }
    }

    public function test_expired_deadline_yields_without_consuming_input() {
        file_put_contents( $this->path, random_bytes( 131072 ) );
        $result = $this->verifier()->verify_slice( $this->path, hash_file( 'sha256', $this->path ), array(), microtime( true ) - 1 );
        $this->assertFalse( $result['done'] );
        $this->assertNull( $result['error'] );
        $this->assertSame( 0, $result['cursor']['offset'] );
    }

    public function test_another_client_device_id_can_resume_but_changed_inode_refuses() {
        file_put_contents( $this->path, random_bytes( 65537 ) );
        $expected = hash_file( 'sha256', $this->path );
        $first = $this->verifier()->verify_slice( $this->path, $expected, array(), microtime( true ) + 10, 8192 );
        $this->assertNull( $first['error'] );
        $cursor = $first['cursor'];
        ++$cursor['identity']['dev'];
        $resumed = $this->verifier()->verify_slice( $this->path, $expected, $cursor, microtime( true ) + 10 );
        $this->assertNull( $resumed['error'], 'A client-local device number must not invalidate the shared staging receipt.' );
        $this->assertTrue( $resumed['done'] );
        $this->assertSame( $expected, $resumed['cursor']['digest'] );
        $cursor = $first['cursor'];
        ++$cursor['identity']['ino'];
        $changed = $this->verifier()->verify_slice( $this->path, $expected, $cursor, microtime( true ) + 10 );
        $this->assertNotNull( $changed['error'] );
    }

    public function test_wrong_or_missing_expected_digest_refuses() {
        file_put_contents( $this->path, 'actual archive bytes' );
        foreach ( array( '', false, str_repeat( 'a', 64 ) ) as $expected ) {
            $result = $this->verifier()->verify_slice( $this->path, $expected, array(), microtime( true ) + 10 );
            $this->assertFalse( $result['done'] );
            $this->assertNotNull( $result['error'] );
        }
    }

    public function test_source_replacement_and_expected_digest_changes_refuse() {
        file_put_contents( $this->path, str_repeat( 'source', 1000 ) );
        $expected = hash_file( 'sha256', $this->path );
        $result = $this->verifier()->verify_slice( $this->path, $expected, array(), microtime( true ) + 10, 31 );
        $this->assertNull( $result['error'] );
        $changed_expected = $this->verifier()->verify_slice( $this->path, str_repeat( 'b', 64 ), $result['cursor'], microtime( true ) + 10 );
        $this->assertNotNull( $changed_expected['error'] );
        $replacement = $this->path . '.new';
        file_put_contents( $replacement, str_repeat( 'source', 1000 ) );
        rename( $replacement, $this->path );
        $replaced = $this->verifier()->verify_slice( $this->path, $expected, $result['cursor'], microtime( true ) + 10 );
        $this->assertNotNull( $replaced['error'] );
        $this->assertFalse( $replaced['done'] );
    }

    public function test_malformed_context_or_offset_cannot_resume() {
        file_put_contents( $this->path, random_bytes( 1024 ) );
        $expected = hash_file( 'sha256', $this->path );
        $result = $this->verifier()->verify_slice( $this->path, $expected, array(), microtime( true ) + 10, 31 );
        foreach ( array( 'offset', 'hash' ) as $key ) {
            $cursor = $result['cursor'];
            $cursor[ $key ] = 'not a checkpoint';
            $bad = $this->verifier()->verify_slice( $this->path, $expected, $cursor, microtime( true ) + 10 );
            $this->assertFalse( $bad['done'] );
            $this->assertNotNull( $bad['error'] );
        }
    }
    public function test_changed_source_invalidates_a_completed_receipt() {
        file_put_contents( $this->path, 'verified archive' );
        $expected = hash_file( 'sha256', $this->path );
        $result = $this->verifier()->verify_slice( $this->path, $expected, array(), microtime( true ) + 10 );
        $this->assertTrue( $result['done'] );
        file_put_contents( $this->path, 'modified archive' );
        touch( $this->path, time() + 2 );
        $changed = $this->verifier()->verify_slice( $this->path, $expected, $result['cursor'], microtime( true ) + 10 );
        $this->assertFalse( $changed['done'] );
        $this->assertNotNull( $changed['error'] );
    }

    public function test_native_checkpoint_only_imports_matching_sha256_state() {
        if ( ! method_exists( hash_init( 'sha256' ), '__serialize' ) ) {
            $this->markTestSkipped( 'Native hash serialization is unavailable on this PHP runtime.' );
        }
        file_put_contents( $this->path, random_bytes( 1024 ) );
        $expected = hash_file( 'sha256', $this->path );
        $result = $this->verifier()->verify_slice( $this->path, $expected, array(), microtime( true ) + 10, 31 );
        foreach ( array( 'algorithm', 'flags', 'count', 'buffer', 'runtime' ) as $fault ) {
            $cursor = $result['cursor'];
            if ( 'algorithm' === $fault ) { $cursor['hash']['state'][0] = 'md5'; }
            if ( 'flags' === $fault ) { $cursor['hash']['state'][1] = HASH_HMAC; }
            if ( 'count' === $fault ) { ++$cursor['hash']['state'][2][8]; }
            if ( 'buffer' === $fault ) { $cursor['hash']['state'][2][10] = str_repeat( 'g', 128 ); }
            if ( 'runtime' === $fault ) { --$cursor['hash']['runtime']; }
            $bad = $this->verifier()->verify_slice( $this->path, $expected, $cursor, microtime( true ) + 10 );
            $this->assertFalse( $bad['done'], $fault );
            $this->assertNotNull( $bad['error'], $fault );
        }
    }

}
