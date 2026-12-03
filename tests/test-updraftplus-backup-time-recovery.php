<?php
/**
 * Recovery of missing UpdraftPlus backup times.
 *
 * @package MainWP_Child
 */

namespace MainWP\Child\Tests;

/** Provider options API, including its multisite/filter boundary. */
class Updraftplus_Recovery_Options {
    /**
     * Read the provider record.
     *
     * @param string $option Option name.
     * @return mixed Stored value.
     */
    public static function get_updraft_option( $option ) {
        return get_option( $option );
    }
}

class_alias( Updraftplus_Recovery_Options::class, 'UpdraftPlus_Options' );

/** Test the reader used by Child sync with real WordPress options. */
class Test_Updraftplus_Backup_Time_Recovery extends \WP_UnitTestCase {
    /**
     * Missing tracking values recover only from successful provider records.
     *
     * @dataProvider recovery_cases
     * @param mixed $record Provider record.
     * @param int   $stored MainWP value, or -1 for missing.
     * @param int   $expected Expected timestamp.
     */
    public function test_recovery( $record, $stored, $expected ) {
        update_option( 'active_plugins', array( 'updraftplus/updraftplus.php' ) );
        delete_option( 'mainwp_lasttime_backup_updraftplus' );
        if ( -1 !== $stored ) {
            update_option( 'mainwp_lasttime_backup_updraftplus', $stored );
        }
        update_option( 'updraft_last_backup', $record );
        $activity = did_action( 'updraftplus_backup' );
        $this->assertSame( $expected, \MainWP\Child\MainWP_Utility::get_lasttime_backup( 'updraftplus' ) );
        $this->assertSame( $expected, (int) get_option( 'mainwp_lasttime_backup_updraftplus', 0 ) );
        $this->assertSame( $activity, did_action( 'updraftplus_backup' ), 'Recovery must not log another backup.' );
        $this->assertSame( $record, get_option( 'updraft_last_backup' ), 'Provider evidence stays unchanged.' );
    }

    /** @return array Cases for success, failure, age and existing tracking. */
    public static function recovery_cases() {
        return array(
            'missing-success' => array( array( 'backup_time' => 1700000000, 'success' => 1 ), -1, 1700000000 ),
            'zero-success' => array( array( 'backup_time' => 1700000000, 'success' => 1 ), 0, 1700000000 ),
            'old-success-reports-true-age' => array( array( 'backup_time' => 100, 'success' => 1 ), -1, 100 ),
            'newer-mainwp' => array( array( 'backup_time' => 100, 'success' => 1 ), 200, 200 ),
            'failed' => array( array( 'backup_time' => 1700000000, 'success' => 0 ), -1, 0 ),
            'history-only' => array( array( 'backup_time' => 1700000000, 'backup_array' => array( 'db' => 'archive.gz' ) ), -1, 0 ),
            'missing' => array( false, -1, 0 ),
            'malformed' => array( 'invalid', -1, 0 ),
            'no-time' => array( array( 'success' => 1 ), -1, 0 ),
            'invalid-time' => array( array( 'success' => 1, 'backup_time' => array( 100 ) ), -1, 0 ),
            'zero-time' => array( array( 'success' => 1, 'backup_time' => 0 ), -1, 0 ),
            'future-time' => array( array( 'success' => 1, 'backup_time' => PHP_INT_MAX ), -1, 0 ),
        );
    }

    /** Other providers and inactive UpdraftPlus retain their existing behavior. */
    public function test_other_provider_and_inactive_plugin() {
        update_option( 'updraft_last_backup', array( 'backup_time' => 1700000000, 'success' => 1 ) );
        update_option( 'active_plugins', array( 'backwpup/backwpup.php' ) );
        delete_option( 'mainwp_lasttime_backup_backwpup' );
        $this->assertSame( 0, \MainWP\Child\MainWP_Utility::get_lasttime_backup( 'backwpup' ) );
        $this->assertFalse( \MainWP\Child\MainWP_Utility::get_lasttime_backup( 'updraftplus' ) );
    }
}
