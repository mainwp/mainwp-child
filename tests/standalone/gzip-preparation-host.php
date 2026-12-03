<?php
/**
 * Exercise preparation with process-level host restrictions.
 *
 * @package Mainwp_Child
 */

namespace MainWP\Child {
    if ( 'cli' !== PHP_SAPI ) {
        exit;
    }

    class MainWP_Helper {
        public static function protect_backup_path( $path, $create = null ) {
            return null !== $create ? $create() : null;
        }
    }
    class MainWP_Backup_Error {
        const ERR_FILE_CORRUPT = 'file_corrupt';
        const ERR_RESTORE_EXTRACT = 'restore_extract';
        const ERR_RESTORE_TARGET_NOT_WRITABLE = 'not_writable';
        public static function message( $code ) { return $code; }
    }
    class MainWP_Child_Backup_Task_Runner { const LEASE_TTL_SECONDS = 180; }
    class MainWP_Exception extends \Exception {}

    function disk_free_space( $path ) {
        switch ( $GLOBALS['preparation_probe_mode'] ) {
            case 'error': throw new \TypeError( 'Preparation probe write failure.' );
            case 'low': return 0;
            case 'unknown': return false;
            case 'null': return null;
            default: return \disk_free_space( $path );
        }
    }
}

namespace {
    define( 'ABSPATH', '/' );
    function wp_delete_file( $path ) { unlink( $path ); }
    function esc_html( $text ) { return $text; }
    $root = dirname( __DIR__, 2 );
    foreach ( array( 'gzip-decoder', 'archive-verifier', 'file-restorer' ) as $component ) {
        require $root . '/class/class-mainwp-child-backup-' . $component . '.php';
    }
    class PreparationProbeRestorer extends \MainWP\Child\MainWP_Child_Backup_File_Restorer {
        protected function gzip_preparation_budget() { return 16384; }
    }
    $GLOBALS['preparation_probe_mode'] = $argv[2];
    $directory = $argv[1];
    $path = $directory . '/fixture.tar.gz';
    $config = array( 'parts' => array( $path ), 'hashes' => array( basename( $path ) => hash_file( 'sha256', $path ) ), 'extract_to' => $directory . '/target', 'temp_owner' => '2556abcd' );
    $restorer = 'complete-disabled' === $argv[2] ? new \MainWP\Child\MainWP_Child_Backup_File_Restorer() : new PreparationProbeRestorer();
    $first = $restorer->restore_slice( array(), $config, microtime( true ) + 10 );
    $result = $first;
    if ( 'resume-error' === $argv[2] ) {
        $GLOBALS['preparation_probe_mode'] = 'error';
        $result = ( new PreparationProbeRestorer() )->restore_slice( json_decode( json_encode( $first['cursor'] ), true ), $config, microtime( true ) + 10 );
    }
    $locks = glob( $directory . '/*.prepare.lock' );
    $released = false;
    if ( $locks ) {
        $handle = fopen( $locks[0], 'c+b' );
        $released = flock( $handle, LOCK_EX | LOCK_NB );
        if ( $released ) { flock( $handle, LOCK_UN ); }
        fclose( $handle );
    }
    $plain = glob( $directory . '/*.plain.tar' );
    echo json_encode( array( 'php' => PHP_VERSION, 'disk_function_available' => function_exists( 'disk_free_space' ), 'first' => $first, 'result' => $result, 'partials' => glob( $directory . '/*.tmp' ), 'plain_hash' => $plain ? hash_file( 'sha256', $plain[0] ) : null, 'lock_released' => $released, 'foreign' => file_get_contents( $directory . '/foreign.keep' ), 'entries' => glob( $directory . '/target/*' ) ) );
}
