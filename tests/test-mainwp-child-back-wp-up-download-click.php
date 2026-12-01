<?php
/**
 * Tests for the BackWPup download auto-click script.
 *
 * @package Mainwp_Child
 */

use MainWP\Child\MainWP_Child_Back_WP_Up;

/**
 * BackWPup integration without loading the BackWPup plugin.
 */
class Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture extends MainWP_Child_Back_WP_Up {

	/**
	 * Avoid loading BackWPup.
	 */
	public function __construct() {
	}
}

/**
 * Class Test_MainWP_Child_Back_WP_Up_Download_Click
 */
class Test_MainWP_Child_Back_WP_Up_Download_Click extends WP_UnitTestCase {

	/**
	 * Saved query string.
	 *
	 * @var array
	 */
	private $saved_get = array();

	/**
	 * Save the query string.
	 */
	public function set_up() {
		parent::set_up();
		$this->saved_get = $_GET;
	}

	/**
	 * Restore the query string.
	 */
	public function tear_down() {
		$_GET = $this->saved_get;
		parent::tear_down();
	}

	/**
	 * Run init_download_backup() as admin_init would and capture what it prints.
	 *
	 * @param array                                                $get     Query string.
	 * @param Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture $backwpup Instance under test.
	 * @return string Output.
	 */
	private function run_admin_init( $get, $backwpup ) {
		$_GET = $get;
		ob_start();
		$backwpup->init_download_backup();
		return ob_get_clean();
	}

	/**
	 * Capture what the footer callback prints.
	 *
	 * @param Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture $backwpup Instance under test.
	 * @return string Output.
	 */
	private function run_footer( $backwpup ) {
		ob_start();
		$backwpup->print_download_backup_script();
		return ob_get_clean();
	}

	/**
	 * A BackWPup download request must not receive any output from admin_init (#518).
	 */
	public function test_backwpup_download_request_gets_no_output_during_admin_init() {
		$backwpup = new Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture();

		$output = $this->run_admin_init(
			array(
				'page'       => 'backwpupbackups',
				'action'     => 'downloadfolder',
				'jobid'      => '1',
				'local_file' => 'backwpup_backup.tar',
				'_wpnonce'   => 'abc',
			),
			$backwpup
		);

		$this->assertSame( '', $output );
		$this->assertFalse( has_action( 'admin_footer', array( $backwpup, 'print_download_backup_script' ) ) );
	}

	/**
	 * Opening the backups page without a download_click_id prints nothing.
	 */
	public function test_backups_page_without_click_id_prints_nothing() {
		$backwpup = new Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture();

		$this->assertSame( '', $this->run_admin_init( array( 'page' => 'backwpupbackups' ), $backwpup ) );
		$this->assertFalse( has_action( 'admin_footer', array( $backwpup, 'print_download_backup_script' ) ) );
		$this->assertSame( '', $this->run_footer( $backwpup ) );
	}

	/**
	 * Invalid download_click_id values are ignored.
	 */
	public function test_invalid_click_id_is_ignored() {
		foreach ( array( '0', '-3', 'abc', '' ) as $click_id ) {
			$backwpup = new Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture();
			$output   = $this->run_admin_init(
				array(
					'page'              => 'backwpupbackups',
					'download_click_id' => $click_id,
				),
				$backwpup
			);

			$this->assertSame( '', $output, 'download_click_id=' . $click_id );
			$this->assertFalse( has_action( 'admin_footer', array( $backwpup, 'print_download_backup_script' ) ), 'download_click_id=' . $click_id );
		}
	}

	/**
	 * A non-scalar or non-decimal download_click_id never selects a job (an array would intval() to 1).
	 */
	public function test_malformed_click_id_is_ignored() {
		foreach ( array( array( '7' ), array( 'a' => '1' ), '7abc', '1.5', ' 7' ) as $click_id ) {
			$backwpup = new Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture();
			$label    = 'download_click_id=' . wp_json_encode( $click_id );
			$output   = $this->run_admin_init(
				array(
					'page'              => 'backwpupbackups',
					'download_click_id' => $click_id,
				),
				$backwpup
			);

			$this->assertSame( '', $output, $label );
			$this->assertFalse( has_action( 'admin_footer', array( $backwpup, 'print_download_backup_script' ) ), $label );
			$this->assertSame( '', $this->run_footer( $backwpup ), $label );
		}
	}

	/**
	 * Other admin pages are left alone.
	 */
	public function test_other_pages_are_ignored() {
		$backwpup = new Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture();

		$output = $this->run_admin_init(
			array(
				'page'              => 'backwpupjobs',
				'download_click_id' => '7',
			),
			$backwpup
		);

		$this->assertSame( '', $output );
		$this->assertFalse( has_action( 'admin_footer', array( $backwpup, 'print_download_backup_script' ) ) );
	}

	/**
	 * A Dashboard download click is deferred to the page footer and keeps the requested job ID.
	 */
	public function test_dashboard_click_prints_script_in_footer() {
		$backwpup = new Test_MainWP_Child_Back_WP_Up_Download_Click_Fixture();

		$output = $this->run_admin_init(
			array(
				'page'              => 'backwpupbackups',
				'download_click_id' => '7',
			),
			$backwpup
		);

		$this->assertSame( '', $output );
		$this->assertSame( 10, has_action( 'admin_footer', array( $backwpup, 'print_download_backup_script' ) ) );

		$footer = $this->run_footer( $backwpup );
		$this->assertStringContainsString( 'var download_click_id = 7;', $footer );
		$this->assertStringContainsString( 'a.backup-download-link[data-jobid="${download_click_id}"]', $footer );
		$this->assertStringContainsString( 'button.js-backwpup-download-backup[data-jobid="${download_click_id}"]', $footer );

		remove_action( 'admin_footer', array( $backwpup, 'print_download_backup_script' ) );
	}
}
