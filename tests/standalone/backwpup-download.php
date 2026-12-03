<?php
/**
 * BackWPup download output regression checks without a WordPress installation.
 *
 * Run with: php tests/standalone/backwpup-download.php
 *
 * @package MainWP\Child
 */

use MainWP\Child\MainWP_Child_Back_WP_Up;

if ( 'cli' !== PHP_SAPI ) {
    exit;
}

// Stand in for WordPress hooks and the companion plugin; use the real Child constructor and helper.
$mainwp_backwpup_hooks   = array();
$mainwp_backwpup_active  = array();
$mainwp_backwpup_checks  = 0;
$mainwp_backwpup_fixture = sys_get_temp_dir() . '/mainwp-backwpup-download-' . bin2hex( random_bytes( 8 ) );

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['mainwp_backwpup_hooks'][ $hook ][ $priority ][] = $callback;
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    add_action( $hook, $callback, $priority, $accepted_args );
}

function do_action( $hook ) {
    $callbacks = isset( $GLOBALS['mainwp_backwpup_hooks'][ $hook ] ) ? $GLOBALS['mainwp_backwpup_hooks'][ $hook ] : array();
    ksort( $callbacks );
    foreach ( $callbacks as $priority_callbacks ) {
        foreach ( $priority_callbacks as $callback ) {
            call_user_func( $callback );
        }
    }
}

function is_plugin_active( $plugin ) {
    return in_array( $plugin, $GLOBALS['mainwp_backwpup_active'], true );
}

function trailingslashit( $path ) {
    return rtrim( $path, '/\\' ) . '/';
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( $value ) );
}

function wp_unslash( $value ) {
    return stripslashes( $value );
}

class BackWPup {
    public static function get_instance() {}
}

function mainwp_backwpup_check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    ++$GLOBALS['mainwp_backwpup_checks'];
}

function mainwp_backwpup_capture( $callback ) {
    ob_start();
    try {
        $callback();
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

mkdir( $mainwp_backwpup_fixture . '/wp-admin/includes', 0700, true );
mkdir( $mainwp_backwpup_fixture . '/plugins/backwpup', 0700, true );
mkdir( $mainwp_backwpup_fixture . '/plugins/backwpup-pro/inc/Pro', 0700, true );
foreach ( array( '/wp-admin/includes/plugin.php', '/plugins/backwpup/backwpup.php', '/plugins/backwpup-pro/backwpup.php', '/plugins/backwpup-pro/inc/Pro/class-pro.php' ) as $file ) {
    file_put_contents( $mainwp_backwpup_fixture . $file, '<?php' );
}

define( 'ABSPATH', $mainwp_backwpup_fixture . '/' );
define( 'WP_PLUGIN_DIR', $mainwp_backwpup_fixture . '/plugins' );
require dirname( __DIR__, 2 ) . '/class/class-mainwp-helper.php';
require dirname( __DIR__, 2 ) . '/class/class-mainwp-child-back-wp-up.php';

// Missing parameters and malformed query values must never produce warnings or output.
set_error_handler(
    static function ( $severity, $message, $file, $line ) {
        throw new ErrorException( $message, 0, $severity, $file, $line );
    }
);

try {
    $inactive = new MainWP_Child_Back_WP_Up();
    mainwp_backwpup_check( ! $inactive->is_backwpup_installed && empty( $mainwp_backwpup_hooks ), 'Inactive BackWPup registered integration hooks.' );

    foreach ( array( 'backwpup', 'backwpup-pro' ) as $edition ) {
        $mainwp_backwpup_hooks  = array();
        $mainwp_backwpup_active = array( $edition . '/backwpup.php' );
        $child                 = new MainWP_Child_Back_WP_Up();
        mainwp_backwpup_check( $child->is_backwpup_installed, $edition . ': companion was not detected.' );
        mainwp_backwpup_check( ( 'backwpup-pro' === $edition ) === $child->is_backwpup_pro, $edition . ': incorrect companion edition.' );

        $_GET = array( 'page' => 'backwpupbackups', 'download_click_id' => '7' );
        $early_output = mainwp_backwpup_capture( static function () { do_action( 'admin_init' ); } );
        mainwp_backwpup_check( '' === $early_output, $edition . ': valid Dashboard request produced output before download handling.' );

        $requests = array(
            'missing page'          => array( 'download_click_id' => '7' ),
            'unrelated page'        => array( 'page' => 'plugins', 'download_click_id' => '7' ),
            'array page'            => array( 'page' => array( 'backwpupbackups' ), 'download_click_id' => '7' ),
            'missing click ID'      => array( 'page' => 'backwpupbackups' ),
            'null click ID'         => array( 'page' => 'backwpupbackups', 'download_click_id' => null ),
            'empty click ID'        => array( 'page' => 'backwpupbackups', 'download_click_id' => '' ),
            'zero click ID'         => array( 'page' => 'backwpupbackups', 'download_click_id' => '0' ),
            'negative click ID'     => array( 'page' => 'backwpupbackups', 'download_click_id' => '-7' ),
            'decimal click ID'      => array( 'page' => 'backwpupbackups', 'download_click_id' => '7.5' ),
            'exponent click ID'     => array( 'page' => 'backwpupbackups', 'download_click_id' => '7e2' ),
            'nonnumeric click ID'   => array( 'page' => 'backwpupbackups', 'download_click_id' => 'invalid' ),
            'partial click ID'      => array( 'page' => 'backwpupbackups', 'download_click_id' => '7invalid' ),
            'array click ID'        => array( 'page' => 'backwpupbackups', 'download_click_id' => array( '7' ) ),
            'overflowing click ID'  => array( 'page' => 'backwpupbackups', 'download_click_id' => PHP_INT_MAX . '0' ),
            'JavaScript injection' => array( 'page' => 'backwpupbackups', 'download_click_id' => '7;alert(1)' ),
        );
        foreach ( $requests as $name => $query ) {
            $_GET   = $query;
            $output = mainwp_backwpup_capture( static function () { do_action( 'admin_footer' ); } );
            mainwp_backwpup_check( '' === $output, $edition . ': ' . $name . ' emitted the auto-click helper.' );
        }

        foreach ( array( '1', '7', (string) PHP_INT_MAX ) as $job_id ) {
            $_GET   = array( 'page' => 'backwpupbackups', 'download_click_id' => $job_id );
            $output = mainwp_backwpup_capture( static function () { do_action( 'admin_footer' ); } );
            mainwp_backwpup_check( 1 === substr_count( $output, '<script' ), $edition . ': valid click ID did not render exactly one helper.' );
            mainwp_backwpup_check( false !== strpos( $output, 'var download_click_id = ' . $job_id . ';' ), $edition . ': auto-click helper selected the wrong job.' );
            mainwp_backwpup_check( false !== strpos( $output, 'a.backup-download-link' ) && false !== strpos( $output, 'button.js-backwpup-download-backup' ), $edition . ': legacy or modern auto-click selector was lost.' );
        }

        // Model a binary response that exits during page loading, before WordPress renders the footer.
        // No buffer is cleared: even a server that cannot discard early output must get identical bytes.
        foreach ( array( array(), array( 'download_click_id' => '7' ) ) as $extra ) {
            $_GET = array_merge( array( 'page' => 'backwpupbackups', 'action' => 'downloadfolder', 'jobid' => '7', 'file' => 'fixture.tar' ), $extra );
            $archive = "fixture.txt\0" . str_repeat( "\0", 1012 );
            $response = mainwp_backwpup_capture(
                static function () use ( $archive ) {
                    do_action( 'admin_init' );
                    echo $archive;
                }
            );
            mainwp_backwpup_check( hash( 'sha256', $archive ) === hash( 'sha256', $response ), $edition . ': direct download was contaminated by early output.' );

            if ( empty( $extra ) ) {
                $output = mainwp_backwpup_capture( array( $child, 'init_download_backup' ) );
                mainwp_backwpup_check( '' === $output, $edition . ': direct download without a click ID emitted the helper.' );
            }
        }
    }

    echo 'Passed ' . $mainwp_backwpup_checks . " BackWPup download regression checks.\n";
} finally {
    restore_error_handler();
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $mainwp_backwpup_fixture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $files as $file ) {
        if ( $file->isDir() ) {
            rmdir( $file->getPathname() );
        } else {
            unlink( $file->getPathname() );
        }
    }
    rmdir( $mainwp_backwpup_fixture );
}
