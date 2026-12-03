<?php
/**
 * Tests for MainWP_Child_Updates.
 *
 * @package Mainwp_Child
 */

use MainWP\Child\MainWP_Child_Updates;

class Test_MainWP_Child_Updates extends WP_UnitTestCase {

    /**
     * Updates handler instance.
     *
     * @var MainWP_Child_Updates
     */
    private $updates;

    /**
     * Set up the test.
     */
    public function setUp(): void {
        parent::setUp();

        // Avoid running the class constructor and its unrelated hooks.
        $reflection  = new ReflectionClass( MainWP_Child_Updates::class );
        $this->updates = $reflection->newInstanceWithoutConstructor();

        delete_site_transient( 'update_plugins' );
        delete_site_transient( 'mainwp_update_plugins_cached' );
    }

    /**
     * Clean up after the test.
     */
    protected function tearDown(): void {
        remove_filter(
            'pre_site_transient_update_plugins',
            array( $this->updates, 'set_cached_update_plugins' ),
            10
        );

        delete_site_transient( 'update_plugins' );
        delete_site_transient( 'mainwp_update_plugins_cached' );

        parent::tearDown();
    }

    /**
     * Register the cached update filter.
     */
    private function register_update_filter() {
        add_filter(
            'pre_site_transient_update_plugins',
            array( $this->updates, 'set_cached_update_plugins' ),
            10,
            2
        );
    }

    /**
     * Create a plugin update object.
     *
     * @param string       $slug         Plugin slug.
     * @param string       $new_version  New plugin version.
     * @param string|false $requires     Required WordPress version, or no declared minimum.
     * @param string|false $requires_php Required PHP version, or no declared minimum.
     *
     * @return object
     */
    private function create_plugin_update( $slug, $new_version, $requires = '6.2', $requires_php = '7.4' ) {
        return (object) array(
            'slug'         => $slug,
            'new_version'  => $new_version,
            'requires'     => $requires,
            'requires_php' => $requires_php,
        );
    }

    /**
     * Retrieve the merged plugin update transient.
     *
     * @param object|false $live_updates   Live update transient.
     * @param array        $cached_updates Cached premium updates.
     *
     * @return object|false
     */
    private function get_merged_updates( $live_updates, $cached_updates ) {
        if ( false !== $live_updates ) {
            set_site_transient( 'update_plugins', $live_updates );
        }

        set_site_transient( 'mainwp_update_plugins_cached', $cached_updates );

        $this->register_update_filter();

        return get_site_transient( 'update_plugins' );
    }

    /**
     * Test merging live and cached updates.
     */
    public function test_merge_live_and_cached_updates() {
        $live_update = $this->create_plugin_update( 'plugin-a', '2.0' );
        $cached_update = $this->create_plugin_update( 'plugin-b', '3.0' );

        $live_updates = (object) array(
            'response' => array(
                'plugin-a/plugin-a.php' => $live_update,
            ),
        );

        $cached_updates = array(
            'plugin-b/plugin-b.php' => (object) array(
                'update' => $cached_update,
            ),
        );

        $result = $this->get_merged_updates( $live_updates, $cached_updates );

        $this->assertIsObject( $result );
        $this->assertArrayHasKey( 'plugin-a/plugin-a.php', $result->response );
        $this->assertArrayHasKey( 'plugin-b/plugin-b.php', $result->response );

        $this->assertEquals( $live_update, $result->response['plugin-a/plugin-a.php'] );
        $this->assertEquals( $cached_update, $result->response['plugin-b/plugin-b.php'] );
    }

    /**
     * Test that cached updates do not overwrite existing live updates.
     */
    public function test_live_update_is_not_overwritten_by_cached_update() {
        $live_update = $this->create_plugin_update( 'plugin-a', '2.0' );
        $cached_update = $this->create_plugin_update( 'plugin-a', '3.0' );

        $live_updates = (object) array(
            'response' => array(
                'plugin-a/plugin-a.php' => $live_update,
            ),
        );

        $cached_updates = array(
            'plugin-a/plugin-a.php' => (object) array(
                'update' => $cached_update,
            ),
        );

        $result = $this->get_merged_updates( $live_updates, $cached_updates );

        $this->assertEquals(
            $live_update,
            $result->response['plugin-a/plugin-a.php']
        );

        $this->assertSame(
            '2.0',
            $result->response['plugin-a/plugin-a.php']->new_version
        );
    }

    /**
     * Test that multiple cached updates are merged.
     */
    public function test_merge_multiple_cached_updates() {
        $live_update = $this->create_plugin_update( 'plugin-a', '2.0' );
        $cached_update_b = $this->create_plugin_update( 'plugin-b', '3.0' );
        $cached_update_c = $this->create_plugin_update( 'plugin-c', '4.0' );

        $live_updates = (object) array(
            'response' => array(
                'plugin-a/plugin-a.php' => $live_update,
            ),
        );

        $cached_updates = array(
            'plugin-b/plugin-b.php' => (object) array(
                'update' => $cached_update_b,
            ),
            'plugin-c/plugin-c.php' => (object) array(
                'update' => $cached_update_c,
            ),
        );

        $result = $this->get_merged_updates( $live_updates, $cached_updates );

        $this->assertCount( 3, $result->response );
        $this->assertArrayHasKey( 'plugin-a/plugin-a.php', $result->response );
        $this->assertArrayHasKey( 'plugin-b/plugin-b.php', $result->response );
        $this->assertArrayHasKey( 'plugin-c/plugin-c.php', $result->response );
    }

    /**
     * Test that cached updates are available without an existing live transient.
     */
    public function test_cached_updates_are_available_without_live_transient() {
        $cached_update = $this->create_plugin_update( 'plugin-b', '3.0' );

        $cached_updates = array(
            'plugin-b/plugin-b.php' => (object) array(
                'update' => $cached_update,
            ),
        );

        $result = $this->get_merged_updates( false, $cached_updates );

        $this->assertIsObject( $result );
        $this->assertArrayHasKey( 'plugin-b/plugin-b.php', $result->response );

        $this->assertEquals(
            $cached_update,
            $result->response['plugin-b/plugin-b.php']
        );
    }

    /**
     * Test that an empty cache does not replace the live transient.
     */
    public function test_empty_cache_preserves_live_updates() {
        $live_update = $this->create_plugin_update( 'plugin-a', '2.0' );

        $live_updates = (object) array(
            'response' => array(
                'plugin-a/plugin-a.php' => $live_update,
            ),
        );

        $result = $this->get_merged_updates( $live_updates, array() );

        $this->assertEquals(
            $live_update,
            $result->response['plugin-a/plugin-a.php']
        );

        $this->assertCount( 1, $result->response );
    }

    /**
     * Test that malformed cached entries are ignored.
     */
    public function test_invalid_cached_entries_are_ignored() {
        $live_update = $this->create_plugin_update( 'plugin-a', '2.0' );

        $live_updates = (object) array(
            'response' => array(
                'plugin-a/plugin-a.php' => $live_update,
            ),
        );

        $cached_updates = array(
            'plugin-b/plugin-b.php' => (object) array(),
            'plugin-c/plugin-c.php' => null,
        );

        $result = $this->get_merged_updates( $live_updates, $cached_updates );

        $this->assertIsObject( $result );
        $this->assertCount( 1, $result->response );
        $this->assertArrayHasKey( 'plugin-a/plugin-a.php', $result->response );
    }

    /**
     * Requirement values accepted by WordPress.org and malformed provider values.
     *
     * @return array
     */
    public static function pending_requirement_values() {
        return array(
            'missing'               => array( array(), true, true, '' ),
            'null'                  => array( array( 'requires' => null, 'requires_php' => null ), true, true, '' ),
            'empty strings'         => array( array( 'requires' => '', 'requires_php' => '' ), true, true, '' ),
            'both false'            => array( array( 'requires' => false, 'requires_php' => false ), true, true, '' ),
            'EU VAT offer'          => array( array( 'requires' => '6.1', 'requires_php' => false ), true, true, '' ),
            'Product Labels offer'  => array( array( 'requires' => '4.9', 'requires_php' => false ), true, true, '' ),
            'false WordPress'       => array( array( 'requires' => false, 'requires_php' => '7.4' ), true, true, '' ),
            'compatible minimums'   => array( array( 'requires' => '6.2', 'requires_php' => '7.4' ), true, true, '' ),
            'false PHP newer WP'    => array( array( 'requires' => '999.0', 'requires_php' => false ), true, false, 'incompatible_wp_required_version' ),
            'false WP newer PHP'    => array( array( 'requires' => false, 'requires_php' => '999.0' ), false, true, 'incompatible_php_required_version' ),
            'both newer'            => array( array( 'requires' => '999.0', 'requires_php' => '999.0' ), false, false, 'incompatible_wp_required_version' ),
            'PHP array'             => array( array( 'requires_php' => array( '7.4' ) ), false, true, 'mainwp_invalid_plugin_update_requirements' ),
            'WordPress object'      => array( array( 'requires' => (object) array( 'minimum' => '6.2' ) ), true, false, 'mainwp_invalid_plugin_update_requirements' ),
            'PHP true'              => array( array( 'requires_php' => true ), false, true, 'mainwp_invalid_plugin_update_requirements' ),
            'WordPress true'        => array( array( 'requires' => true ), true, false, 'mainwp_invalid_plugin_update_requirements' ),
            'PHP zero'              => array( array( 'requires_php' => 0 ), false, true, 'mainwp_invalid_plugin_update_requirements' ),
            'WordPress zero'        => array( array( 'requires' => 0 ), true, false, 'mainwp_invalid_plugin_update_requirements' ),
            'false PHP invalid WP'  => array( array( 'requires' => array( '6.2' ), 'requires_php' => false ), true, false, 'mainwp_invalid_plugin_update_requirements' ),
            'false WP invalid PHP'  => array( array( 'requires' => false, 'requires_php' => (object) array( 'minimum' => '7.4' ) ), false, true, 'mainwp_invalid_plugin_update_requirements' ),
        );
    }

    /**
     * Sync flags and single/batch guards agree on undeclared and invalid minimums.
     *
     * @dataProvider pending_requirement_values
     *
     * @param array  $requirements   Candidate requirements.
     * @param bool   $php_compatible Expected PHP compatibility.
     * @param bool   $wp_compatible  Expected WordPress compatibility.
     * @param string $error_code     Expected rejection code, or an empty string.
     */
    public function test_pending_update_requirement_values( $requirements, $php_compatible, $wp_compatible, $error_code ) {
        $offer = (object) array_merge( array( 'new_version' => '2.0' ), $requirements );

        $this->assertSame(
            array( 'php_compatible' => $php_compatible, 'wp_compatible' => $wp_compatible ),
            MainWP_Child_Updates::get_plugin_update_compatibility( $offer )
        );

        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! function_exists( 'get_plugin_updates' ) ) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }

        $previous_cache = wp_cache_get( 'plugins', 'plugins' );
        wp_cache_set( 'plugins', array( '' => array( 'requirements.php' => array( 'Version' => '1.0' ) ) ), 'plugins' );
        set_site_transient( 'update_plugins', (object) array( 'response' => array( 'requirements.php' => $offer ) ) );

        try {
            $guard = new ReflectionMethod( MainWP_Child_Updates::class, 'check_update_requires' );
            if ( PHP_VERSION_ID < 80100 ) {
                $guard->setAccessible( true );
            }

            $rejected = array();
            $eligible = $guard->invokeArgs( $this->updates, array( array( 'requirements.php' ), true, &$rejected ) );

            if ( '' === $error_code ) {
                $this->assertSame( array( 'requirements.php' ), $eligible );
                $this->assertSame( array(), $rejected );
                $this->assertSame(
                    array( 'requirements.php' ),
                    $guard->invokeArgs( $this->updates, array( array( 'requirements.php' ), false, &$rejected ) )
                );
            } else {
                $this->assertSame( array(), $eligible );
                $this->assertSame( $error_code, $rejected['requirements.php']->get_error_code() );
                $this->expectException( \MainWP\Child\MainWP_Exception::class );
                $this->expectExceptionMessage( $rejected['requirements.php']->get_error_message() );
                $guard->invokeArgs( $this->updates, array( array( 'requirements.php' ), false, &$rejected ) );
            }
        } finally {
            if ( false === $previous_cache ) {
                wp_cache_delete( 'plugins', 'plugins' );
            } else {
                wp_cache_set( 'plugins', $previous_cache, 'plugins' );
            }
        }
    }

    /**
     * Undeclared PHP minimums also remain eligible when offers come from the cache.
     */
    public function test_cached_offers_with_false_php_requirements_are_eligible() {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! function_exists( 'get_plugin_updates' ) ) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }

        $cached_updates = array(
            'eu-vat-for-woocommerce/eu-vat-for-woocommerce.php' => (object) array(
                'update' => $this->create_plugin_update( 'eu-vat-for-woocommerce', '4.8.3', '6.1', false ),
            ),
            'aco-product-labels-for-woocommerce/start.php' => (object) array(
                'update' => $this->create_plugin_update( 'aco-product-labels-for-woocommerce', '1.5.18', '4.9', false ),
            ),
        );

        $previous_cache = wp_cache_get( 'plugins', 'plugins' );
        $installed      = array_fill_keys( array_keys( $cached_updates ), array( 'Version' => '1.0' ) );
        wp_cache_set( 'plugins', array( '' => $installed ), 'plugins' );

        try {
            $merged = $this->get_merged_updates( false, $cached_updates );
            $this->assertCount( 2, $merged->response );

            $guard = new ReflectionMethod( MainWP_Child_Updates::class, 'check_update_requires' );
            if ( PHP_VERSION_ID < 80100 ) {
                $guard->setAccessible( true );
            }

            $rejected = array();
            $eligible = $guard->invokeArgs( $this->updates, array( array_keys( $cached_updates ), true, &$rejected ) );

            $this->assertSame( array_keys( $cached_updates ), $eligible );
            $this->assertSame( array(), $rejected );
        } finally {
            if ( false === $previous_cache ) {
                wp_cache_delete( 'plugins', 'plugins' );
            } else {
                wp_cache_set( 'plugins', $previous_cache, 'plugins' );
            }
        }
    }

    /**
     * A mixed batch keeps eligible plugins and retains errors for incompatible or malformed offers.
     */
    public function test_pending_requirements_keep_a_rejection_for_each_ineligible_plugin() {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! function_exists( 'get_plugin_updates' ) ) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }

        $offers = array(
            'php.php'           => $this->create_plugin_update( 'php', '2.0', '', '999.0' ),
            'wp.php'            => $this->create_plugin_update( 'wp', '2.0', '999.0', '' ),
            'malformed-php.php' => (object) array(
                'new_version'  => '2.0',
                'requires_php' => array( '8.3' ),
            ),
            'malformed-wp.php'  => (object) array(
                'new_version' => '2.0',
                'requires'    => (object) array( 'minimum' => '7.1' ),
            ),
            'compatible.php'    => (object) array( 'new_version' => '2.0' ),
            'undeclared.php'    => (object) array( 'new_version' => '2.0', 'requires_php' => false, 'requires' => false ),
        );

        $installed = array_fill_keys(
            array_keys( $offers ),
            array(
                'Version'     => '1.0',
                'RequiresPHP' => '7.4',
                'RequiresWP'  => '6.2',
            )
        );

        $previous_cache = wp_cache_get( 'plugins', 'plugins' );
        wp_cache_set( 'plugins', array( '' => $installed ), 'plugins' );
        set_site_transient( 'update_plugins', (object) array( 'response' => $offers ) );

        try {
            $guard = new ReflectionMethod( MainWP_Child_Updates::class, 'check_update_requires' );
            if ( PHP_VERSION_ID < 80100 ) {
                $guard->setAccessible( true );
            }

            $rejected = array();
            $eligible = $guard->invokeArgs( $this->updates, array( array_keys( $offers ), true, &$rejected ) );

            $this->assertSame( array( 'compatible.php', 'undeclared.php' ), $eligible );
            $this->assertSame(
                array(
                    'php.php'           => 'incompatible_php_required_version',
                    'wp.php'            => 'incompatible_wp_required_version',
                    'malformed-php.php' => 'mainwp_invalid_plugin_update_requirements',
                    'malformed-wp.php'  => 'mainwp_invalid_plugin_update_requirements',
                ),
                array_map(
                    static function ( $error ) {
                        return $error->get_error_code();
                    },
                    $rejected
                )
            );

            // A premium plugin can be removed from the batch before the guard runs.
            $rejected = array();
            $eligible = $guard->invokeArgs( $this->updates, array( array( 'php.php' ), true, &$rejected ) );
            $this->assertSame( array(), $eligible );
            $this->assertSame( 'incompatible_php_required_version', $rejected['php.php']->get_error_code() );
        } finally {
            if ( false === $previous_cache ) {
                wp_cache_delete( 'plugins', 'plugins' );
            } else {
                wp_cache_set( 'plugins', $previous_cache, 'plugins' );
            }
        }
    }

    /**
     * Test that the filter is restored after retrieving the original transient.
     */
    public function test_update_filter_is_restored_after_execution() {
        $live_updates = (object) array(
            'response' => array(),
        );

        $cached_updates = array(
            'plugin-b/plugin-b.php' => (object) array(
                'update' => $this->create_plugin_update( 'plugin-b', '3.0' ),
            ),
        );

        $this->get_merged_updates( $live_updates, $cached_updates );

        $this->assertSame(
            10,
            has_filter(
                'pre_site_transient_update_plugins',
                array( $this->updates, 'set_cached_update_plugins' )
            )
        );
    }
}
