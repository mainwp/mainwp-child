<?php
/**
 * MainWP Updates
 *
 * Manage updates on the site.
 *
 * @package MainWP\Child
 */

namespace MainWP\Child;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

//phpcs:disable Generic.Metrics.CyclomaticComplexity -- Current complexity is the only way to achieve desired results, pull request solutions appreciated.

/**
 * Class MainWP_Child_Updates
 *
 * Manage updates on the site.
 */
class MainWP_Child_Updates { //phpcs:ignore -- NOSONAR - multi methods.

    /**
     * Public static variable to hold the single instance of the class.
     *
     * @var mixed Default null
     */
    protected static $instance = null;

    /**
     * Private variable to filter update transients without last_checked and checked fields.
     *
     * @var object Filter update transients.
     */
    private $filterFunction = null;

    /**
     * Timeout ceiling in seconds for premium update discovery HTTP calls.
     *
     * Applied to the http_request_timeout filter while detect_premium_themesplugins_updates()
     * is running, so that a single slow or unreachable premium update server cannot stall the
     * entire PHP worker.
     */
    private const PREMIUM_UPDATE_HTTP_TIMEOUT = 5.0;

    /**
     * Holds the active HTTP timeout guard closure so it can be removed reliably.
     *
     * @var \Closure|null
     */
    private $http_timeout_guard = null;


    /**
     * Method get_class_name()
     *
     * Get class name.
     *
     * @return string __CLASS__ Class name.
     */
    public static function get_class_name() {
        return __CLASS__;
    }

    /**
     * MainWP_Child_Updates constructor.
     *
     * Run any time class is called.
     */
    public function __construct() {
        $this->filterFunction = function ( $a ) {
            if ( empty( $a ) ) {
                return false;
            }
            if ( is_object( $a ) && property_exists( $a, 'last_checked' ) && ! property_exists( $a, 'checked' ) ) {
                return false;
            }
            return $a;
        };
    }

    /**
     * Method get_instance()
     *
     * Create a public static instance.
     *
     * @return mixed Class instance.
     */
    public static function get_instance() {
        if ( null === static::$instance ) {
            static::$instance = new self();
        }

        return static::$instance;
    }

    /**
     * Method include_updates()
     *
     * Include WP Core files required for performing updates.
     */
    private function include_updates() {
        include_once ABSPATH . '/wp-admin/includes/class-wp-upgrader.php'; // NOSONAR -- WP compatible.

        if ( file_exists( ABSPATH . '/wp-admin/includes/screen.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/screen.php'; // NOSONAR -- WP compatible.
        }
        if ( file_exists( ABSPATH . '/wp-admin/includes/template.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/template.php'; // NOSONAR -- WP compatible.
        }
        if ( file_exists( ABSPATH . '/wp-admin/includes/misc.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/misc.php'; // NOSONAR -- WP compatible.
        }
        include_once ABSPATH . '/wp-admin/includes/file.php'; // NOSONAR -- WP compatible.
        include_once ABSPATH . '/wp-admin/includes/plugin.php'; // NOSONAR -- WP compatible.
        include_once ABSPATH . '/wp-admin/includes/plugin-install.php'; // NOSONAR -- WP compatible.
    }

    /**
     * Method upgrade_plugin_theme()
     *
     * Fire off plugins and themes updates and write feedback to the synchronization information.
     *
     * @uses \MainWP\Child\MainWP_Child_Updates::upgrade_plugin() Execute plugins updates.
     * @uses \MainWP\Child\MainWP_Child_Updates::upgrade_theme() Execute themes updates.
     * @uses \MainWP\Child\MainWP_Child_Stats::get_site_stats()
     * @uses \MainWP\Child\MainWP_Helper::get_wp_filesystem()
     * @uses \MainWP\Child\MainWP_Helper::instance()->error()
     * @uses \MainWP\Child\MainWP_Helper::write()
     */
    public function upgrade_plugin_theme() {

        /**
         * Action before update plugin, theme.
         *
         * @since 4.3
         */
        do_action( 'mainwp_child_before_update_plugin_theme' );

        MainWP_Helper::maybe_set_doing_cron();

        MainWP_Helper::get_wp_filesystem();

        $this->include_updates();

        $information                     = array();
        $information['upgrades']         = array();
        $information['other_data']       = array();
        $mwp_premium_updates_to_do       = array();
        $mwp_premium_updates_to_do_slugs = array();
        $premiumUpgrader                 = false;

        $hooks = array(
            'upgrader_pre_install',
        );
        MainWP_Child_Actions::get_instance()->init_custom_hooks( $hooks );

        static::enable_pre_auto_rollback_hooking();

        $plugin_update = false;

        $update_locked   = false;
        $gate_locked     = false;
        $update_lock_key = 'mainwp_child:mainwp_child_premium_update_lock';
        $gate_lock_key   = 'mainwp_child:mainwp_child_premium_update_gate_lock';

        try {
            // phpcs:disable WordPress.Security.NonceVerification
            if ( isset( $_POST['type'] ) && 'plugin' === $_POST['type'] ) {
                $gate_locked = static::acquire_premium_update_visit_lock( $gate_lock_key );
                if ( ! $gate_locked ) {
                    self::premium_update_locked_error();
                    return;
                }

                $visit_lock_key = 'mainwp_child:mainwp_child_premium_update_visit_lock';
                $nested_visit   = mainwp_child_is_dashboard_premium_update_request();
                $is_locked      = ! $nested_visit && static::is_premium_update_locked( $visit_lock_key );
                if ( $is_locked ) {
                    self::premium_update_locked_error();
                    return;
                }

                // Ordinary update: acquire the lock ourselves.
                $update_locked = static::acquire_premium_update_visit_lock( $update_lock_key );
                if ( ! $update_locked ) {
                    self::premium_update_locked_error();
                    return;
                }

                if ( $gate_locked ) {
                    $gate_locked = false;
                    self::release_premium_update_visit_lock( $gate_lock_key );
                }

                $this->upgrade_plugin( $information, $mwp_premium_updates_to_do, $mwp_premium_updates_to_do_slugs, $premiumUpgrader );
                $plugin_update = true;
            } elseif ( isset( $_POST['type'] ) && 'theme' === $_POST['type'] ) {
                $this->upgrade_theme( $information, $mwp_premium_updates_to_do, $mwp_premium_updates_to_do_slugs, $premiumUpgrader );
            } else {
                MainWP_Helper::instance()->error( esc_html__( 'Invalid request!', 'mainwp-child' ) );
            }

            if ( count( $mwp_premium_updates_to_do ) > 0 ) {
                $this->update_premiums_to_do( $information, $premiumUpgrader, $mwp_premium_updates_to_do, $mwp_premium_updates_to_do_slugs );
            }
        } finally {
            if ( $update_locked ) {
                self::release_premium_update_visit_lock( $update_lock_key );
            }
            if ( $gate_locked ) {
                self::release_premium_update_visit_lock( $gate_lock_key );
            }
        }

        /**
         * WP-Rocket auto cache purge.
         *
         * Purge cache after updates.
         *
         * @params $information.
         */
        MainWP_Child_Cache_Purge::instance()->auto_purge_cache();

        if ( ! $plugin_update ) {
            // Save Status results.
            $information['sync'] = MainWP_Child_Stats::get_instance()->get_site_stats( array(), false ); // causing sync plugins updates info are not correct.
        } else {
            $information['sync_partial'] = array(
                'plugins' => MainWP_Child_Stats::get_instance()->get_all_plugins_int( false, '', '', false, false, array( 'site_stats' => false ) ),
            );
        }

        // ** Send data to MainWP Dashboard. **//

        // Send last purged time stamp to MainWP Dashboard.
        $information['mainwp_cache_control_last_purged'] = get_option( 'mainwp_cache_control_last_purged', 0 );
        // Send active cache solution to MainWP Dashboard.
        $information['mainwp_cache_control_cache_solution'] = get_option( 'mainwp_cache_control_cache_solution', 0 );
        // Send data for Cache Control Logs.
        $information['mainwp_cache_control_logs'] = get_option( 'mainwp_cache_control_log', '' );

        $send_exit = ! isset( $_POST['send_exit'] ) || true === $_POST['send_exit'] ? true : false;
        if ( $send_exit ) {
            MainWP_Helper::write( $information );
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions
    }


    /**
     * Method upgrade_plugin()
     *
     * Initiate the plugin update process.
     *
     * @param array $information                    An array containing the synchronization information.
     * @param array $mwp_premium_updates_to_do       An array containing the list of premium plugins to update.
     * @param array $mwp_premium_updates_to_do_slugs An array containing the list of premium plugins slugs to update.
     * @param bool  $premiumUpgrader                If true, use premium upgrader.
     *
     * @uses MainWP_Child_Updates::to_upgrade_plugins() Complete the plugins update process.
     * @uses \MainWP\Child\MainWP_Helper::instance()->error()
     * @uses get_plugin_updates() The WordPress Core get plugin updates function.
     * @see https://developer.wordpress.org/reference/functions/get_plugin_updates/
     *
     * @used-by MainWP_Child_Updates::upgrade_plugin_theme() Fire off plugins and themes updates and write feedback to the synchronization information.
     */
    private function upgrade_plugin( &$information, &$mwp_premium_updates_to_do, &$mwp_premium_updates_to_do_slugs, &$premiumUpgrader ) { //phpcs:ignore -- NOSONAR - complex.

        include_once ABSPATH . '/wp-admin/includes/update.php'; // NOSONAR -- WP compatible.
        if ( null !== $this->filterFunction ) {
            add_filter( 'pre_site_transient_update_plugins', $this->filterFunction, 99 );
        }
        // phpcs:disable WordPress.Security.NonceVerification
        // to fix conflict.
        MainWP_Utility::remove_filters_by_hook_name( 'update_plugins_oxygenbuilder.com', 10 );
        // phpcs:disable WordPress.Security.NonceVerification
        $plugins = isset( $_POST['list'] ) ? explode( ',', urldecode( wp_unslash( $_POST['list'] ) ) ) : array(); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        /**
         * WordPress current filter.
         *
         * @global array $wp_current_filter WordPress current filter.
         */
        global $wp_current_filter;

        $wp_current_filter[] = 'load-plugins.php'; // phpcs:ignore -- Required for custom plugin installations, pull request solutions appreciated.
        wp_update_plugins();

        // prevent premium plugins re-create update info.
        remove_all_filters( 'pre_set_site_transient_update_plugins' );

        // support cached premium plugins update info, hooking in the bulk_upgrade().
        add_filter( 'pre_site_transient_update_plugins', array( $this, 'set_cached_update_plugins' ), 10, 2 );

        $information['plugin_updates'] = get_plugin_updates();

        // phpcs:enable WordPress.WP.AlternativeFunctions

        $is_batch       = count( $plugins ) > 1;
        $premiumPlugins = array();
        $premiumUpdates = get_option( 'mainwp_premium_updates' );
        if ( is_array( $premiumUpdates ) ) {
            $newPlugins = array();
            foreach ( $plugins as $plugin ) {
                if ( in_array( $plugin, $premiumUpdates ) ) {
                    $premiumPlugins[] = $plugin;
                } else {
                    $newPlugins[] = $plugin;
                }
            }
            $plugins = $newPlugins;
        }

        $rejected_plugins = array();

        try {
            $plugins = $this->check_update_requires( $plugins, $is_batch, $rejected_plugins );
        } catch ( MainWP_Exception $e ) {
            $message = $e->getMessage();
            MainWP_Helper::instance()->error( $message );
        }

        if ( ! empty( $plugins ) || ! empty( $rejected_plugins ) ) {
            $this->to_update_plugins( $information, $plugins, $rejected_plugins );
        }

        // support cached premium plugins update info, hooking in the bulk_upgrade().
        remove_filter( 'pre_site_transient_update_plugins', array( $this, 'set_cached_update_plugins' ), 10 );
        delete_site_transient( 'mainwp_update_plugins_cached' ); // fix cached update info.

        if ( ! empty( $premiumPlugins ) ) {
            $mwp_premium_updates = apply_filters( 'mwp_premium_perform_update', array() );
            if ( is_array( $mwp_premium_updates ) && is_array( $premiumPlugins ) ) {
                foreach ( $premiumPlugins as $premiumPlugin ) {
                    foreach ( $mwp_premium_updates as $key => $update ) {
                        $slug = ( isset( $update['slug'] ) ? $update['slug'] : $update['Name'] );
                        if ( 0 === strcmp( $slug, $premiumPlugin ) ) {
                            $mwp_premium_updates_to_do[ $key ] = $update;
                            $mwp_premium_updates_to_do_slugs[] = $premiumPlugin;
                        }
                    }
                }
            }
            unset( $mwp_premium_updates );
            // fix updates for Yithemes premium plugins that hook into upgrader_pre_download.
            $url             = 'update.php?action=update-selected&amp;plugins=' . rawurlencode( implode( ',', $plugins ) );
            $nonce           = 'bulk-update-plugins';
            $premiumUpgrader = new \Plugin_Upgrader( new \Bulk_Plugin_Upgrader_Skin( compact( 'nonce', 'url' ) ) );
        }

        if ( empty( $plugins ) && empty( $premiumPlugins ) && empty( $rejected_plugins ) ) {
            MainWP_Helper::instance()->error( esc_html__( 'Invalid request!', 'mainwp-child' ) );
        }

        if ( null !== $this->filterFunction ) {
            remove_filter( 'pre_site_transient_update_plugins', $this->filterFunction, 99 );
        }
    }

    /**
     * Check the requirements supplied with a pending plugin update.
     *
     * Missing requirements and WordPress.org's false values mean no minimum.
     * Other unexpected types make the offer incompatible and must not reach the upgrader.
     *
     * @param object|null $update Pending plugin update metadata.
     * @return array PHP and WordPress compatibility flags.
     */
    public static function get_plugin_update_compatibility( $update ) {
        $requires_php = $update->requires_php ?? null;
        $requires_wp  = $update->requires ?? null;

        return array(
            'php_compatible' => null === $requires_php || false === $requires_php || ( is_string( $requires_php ) && is_php_version_compatible( $requires_php ) ),
            'wp_compatible'  => null === $requires_wp || false === $requires_wp || ( is_string( $requires_wp ) && is_wp_version_compatible( $requires_wp ) ),
        );
    }

    /**
     * Keep eligible updates and record the reason for each rejected plugin in a batch.
     *
     * @param array $plugins          Plugin files requested for update.
     * @param bool  $is_batch         Whether the original request included multiple plugins.
     * @param array $rejected_plugins Per-plugin errors for rejected requests.
     * @return array Plugin files eligible for update.
     * @throws MainWP_Exception When a single requested plugin is incompatible.
     */
    private function check_update_requires( $plugins, $is_batch, &$rejected_plugins ) {
        if ( ! function_exists( 'is_php_version_compatible' ) || ! function_exists( 'is_wp_version_compatible' ) || ! is_array( $plugins ) ) {
            return $plugins;
        }

        $plugin_updates = get_plugin_updates();
        if ( ! is_array( $plugin_updates ) ) {
            $plugin_updates = array();
        }

        $eligible = array();

        foreach ( $plugins as $plugin ) {
            $update        = $plugin_updates[ $plugin ]->update ?? null;
            $compatibility = self::get_plugin_update_compatibility( $update );

            if ( $compatibility['php_compatible'] && $compatibility['wp_compatible'] ) {
                $eligible[] = $plugin;
                continue;
            }

            $requires_php = $update->requires_php ?? null;
            $requires_wp  = $update->requires ?? null;
            $invalid_php  = null !== $requires_php && false !== $requires_php && ! is_string( $requires_php );
            $invalid_wp   = null !== $requires_wp && false !== $requires_wp && ! is_string( $requires_wp );
            if ( $invalid_php || $invalid_wp ) {
                $code    = 'mainwp_invalid_plugin_update_requirements';
                $message = __( 'The plugin update provides invalid PHP or WordPress version requirements.', 'mainwp-child' );
            } elseif ( ! $compatibility['wp_compatible'] ) {
                $code    = 'incompatible_wp_required_version';
                $message = __( 'The new plugin version requires a newer version of WordPress.', 'mainwp-child' );
            } else {
                $code    = 'incompatible_php_required_version';
                $message = __( 'The new plugin version requires a newer version of PHP.', 'mainwp-child' );
            }

            if ( ! $is_batch ) {
                throw new MainWP_Exception( esc_html( $message ) );
            }

            $rejected_plugins[ $plugin ] = new \WP_Error( $code, $message );
        }

        return $eligible;
    }

    /**
     * Run eligible plugin updates and report the results for all requested plugins.
     *
     * @param array $information      An array containing the synchronization information.
     * @param array $plugins          Plugin files eligible for update.
     * @param array $rejected_plugins Per-plugin errors from the compatibility check.
     * @uses \MainWP\Child\MainWP_Helper::instance()->error()
     *
     * @used-by MainWP_Child_Updates::upgrade_plugin() Initiate the plugin update process.
     */
    private function to_update_plugins( &$information, $plugins, $rejected_plugins ) { //phpcs:ignore -- NOSONAR - complex.
        $failed = true;
        $result = $rejected_plugins;

        if ( ! empty( $plugins ) ) {
            // Fix updates for Yithemes premium plugins that hook into upgrader_pre_download.
            $url   = 'update.php?action=update-selected&amp;plugins=' . rawurlencode( implode( ',', $plugins ) );
            $nonce = 'bulk-update-plugins';

            do_action( 'mainwp_child_before_update', 'plugin', $plugins );

            $upgrader       = new \Plugin_Upgrader( new \Bulk_Plugin_Upgrader_Skin( compact( 'nonce', 'url' ) ) );
            $upgrade_result = $upgrader->bulk_upgrade( $plugins );

            do_action( 'mainwp_child_after_update', 'plugin', $upgrade_result, $plugins );

            if ( is_array( $upgrade_result ) ) {
                $result += $upgrade_result;
            } elseif ( ! empty( $rejected_plugins ) ) {
                // Keep the batch result complete when the upgrader cannot start.
                foreach ( $plugins as $plugin ) {
                    $result[ $plugin ] = new \WP_Error( 'mainwp_plugin_update_failed', __( 'The plugin update could not be started.', 'mainwp-child' ) );
                }
            }
        }

        if ( ! empty( $result ) ) {

            $plugins_info = MainWP_Child_Actions::get_instance()->get_current_plugins_info();

            $updated_plugins     = array();
            $updated_error_codes = array();
            foreach ( $result as $plugin => $info ) {
                $success            = false;
                $problematic_update = false;
                $error              = '';
                $up_errors_codes    = '';
                if ( empty( $info ) ) {
                    $up_errors_codes                    = 'undefined_error';
                    $information['upgrades'][ $plugin ] = false;
                    $api                                = apply_filters( 'plugins_api', false, 'plugin_information', array( 'slug' => $plugin ) );
                    if ( is_wp_error( $api ) ) {
                        $error                                    = $api->get_error_message();
                        $information['upgrades_error'][ $plugin ] = $error;
                        $up_errors_codes                          = $api->get_error_codes();
                    }
                    if ( ! is_wp_error( $api ) && ! empty( $api ) && isset( $api->download_link ) ) {
                        $res = $upgrader->install( $api->download_link );
                        if ( ! is_wp_error( $res ) && ! ( is_null( $res ) ) ) {
                            $information['upgrades'][ $plugin ] = true;
                            $success                            = true;
                        }
                        if ( is_wp_error( $res ) ) {
                            $error                                    = $api->get_error_message();
                            $information['upgrades_error'][ $plugin ] = $error;
                            $up_errors_codes                          = $api->get_error_codes();
                        }
                    }
                } elseif ( is_wp_error( $info ) ) {
                    $error                                    = $info->get_error_message();
                    $information['upgrades_error'][ $plugin ] = $error;
                    $errors_codes                             = $info->get_error_codes();
                    $up_errors_codes                          = $errors_codes;
                    if ( is_array( $errors_codes ) && in_array( 'mainwp_update_error_code', $errors_codes ) ) {
                        $problematic_update = true;
                    }
                } else {
                    $information['upgrades'][ $plugin ] = true;
                    $success                            = true;
                }

                if ( ! empty( $up_errors_codes ) && is_array( $up_errors_codes ) ) {
                    $up_errors_codes = implode( ',', $up_errors_codes );
                }

                $old_info = isset( $plugins_info[ $plugin ] ) ? $plugins_info[ $plugin ] : array();
                if ( ! is_array( $old_info ) ) {
                    $old_info = array();
                }
                $info = array(
                    'name'        => isset( $old_info['Name'] ) ? $old_info['Name'] : '',
                    'old_version' => isset( $old_info['Version'] ) ? $old_info['Version'] : '',
                    'slug'        => $plugin,
                    'success'     => $success ? 1 : 0,
                );

                if ( ! empty( $error ) ) {
                    $info['error'] = $error;
                }

                if ( $problematic_update ) {
                    $info['rollback'] = 1;
                }

                $current_info = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin );
                if ( ! is_array( $current_info ) ) {
                    $current_info = array();
                }
                if ( ! empty( $current_info['Version'] ) ) {
                    $info['version'] = $current_info['Version'];
                }

                if ( empty( $info['name'] ) && ! empty( $current_info['Name'] ) ) {
                    $info['name'] = $current_info['Name'];
                }

                $updated_plugins[ $plugin ] = $info;

                if ( ! empty( $up_errors_codes ) ) {
                    $updated_error_codes[ $plugin ] = $up_errors_codes;
                }
            }
            $information['other_data']['updated_data'] = $updated_plugins;
            if ( ! empty( $updated_error_codes ) ) {
                $information['other_data']['upgrade_error_codes'] = $updated_error_codes;
            }
            $failed = false;
        }

        if ( $failed ) {
            MainWP_Helper::instance()->error( esc_html__( 'Invalid request!', 'mainwp-child' ) );
        }
    }

    /**
     * Method upgrade_theme()
     *
     * Execute themes updates.
     *
     * @param array $information                    An array containing the synchronization information.
     * @param array $mwp_premium_updates_to_do       An array containing the list of premium themes to update.
     * @param array $mwp_premium_updates_to_do_slugs An array containing the list of premium themes slugs to update.
     * @param bool  $premiumUpgrader                If true, use premium upgrader.
     *
     * @uses \MainWP\Child\MainWP_Child_Updates::to_upgrade_themes() Complete the themes update process.
     * @uses \MainWP\Child\MainWP_Child_Updates::upgrade_get_theme_updates() Get theme updates information.
     * @uses \MainWP\Child\MainWP_Helper::instance()->error()
     *
     * @used-by \MainWP\Child\MainWP_Child_Updates::upgrade_plugin_theme() Fire off plugins and themes updates and write feedback to the synchronization information.
     */
    private function upgrade_theme( &$information, &$mwp_premium_updates_to_do, &$mwp_premium_updates_to_do_slugs, &$premiumUpgrader ) { //phpcs:ignore -- NOSONAR - complex.

        include_once ABSPATH . '/wp-admin/includes/update.php'; // NOSONAR -- WP compatible.
        if ( null !== $this->filterFunction ) {
            add_filter( 'pre_site_transient_update_themes', $this->filterFunction, 99 );
        }

        wp_update_themes();

        $last_update = get_site_transient( 'update_themes' );

        include_once ABSPATH . '/wp-admin/includes/theme.php'; // NOSONAR -- WP compatible.

        // to support cached premium themes update info, hooking in the bulk_upgrade().
        add_filter( 'pre_site_transient_update_themes', array( $this, 'set_cached_update_themes' ) );

        $information['theme_updates'] = $this->upgrade_get_theme_updates();
        // phpcs:disable WordPress.Security.NonceVerification
        $themes = isset( $_POST['list'] ) ? explode( ',', wp_unslash( $_POST['list'] ) ) : array(); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        // phpcs:enable WordPress.WP.AlternativeFunctions
        $premiumThemes  = array();
        $premiumUpdates = get_option( 'mainwp_premium_updates' );
        if ( is_array( $premiumUpdates ) ) {
            $newThemes = array();
            foreach ( $themes as $theme ) {
                if ( in_array( $theme, $premiumUpdates ) ) {
                    $premiumThemes[] = $theme;
                } else {
                    $newThemes[] = $theme;
                }
            }
            $themes = $newThemes;
        }

        if ( count( $themes ) > 0 ) {
            $this->to_upgrade_themes( $information, $themes, $last_update );
        }

        remove_filter( 'pre_site_transient_update_themes', array( $this, 'set_cached_update_themes' ), 10 );
        delete_site_transient( 'mainwp_update_themes_cached' ); // fix cached update info.

        if ( ! empty( $premiumThemes ) ) {
            $mwp_premium_updates             = apply_filters( 'mwp_premium_perform_update', array() );
            $mwp_premium_updates_to_do       = array();
            $mwp_premium_updates_to_do_slugs = array();
            if ( is_array( $premiumThemes ) && is_array( $mwp_premium_updates ) ) {
                foreach ( $premiumThemes as $premiumTheme ) {
                    foreach ( $mwp_premium_updates as $key => $update ) {
                        $slug = ( isset( $update['slug'] ) ? $update['slug'] : $update['Name'] );
                        if ( 0 === strcmp( $slug, $premiumTheme ) ) {
                            $mwp_premium_updates_to_do[ $key ] = $update;
                            $mwp_premium_updates_to_do_slugs[] = $slug;
                        }
                    }
                }
            }
            unset( $mwp_premium_updates );
            $premiumUpgrader = new \Theme_Upgrader( new \Bulk_Theme_Upgrader_Skin( compact( 'nonce', 'url' ) ) );
        }
        if ( empty( $themes ) && empty( $premiumThemes ) ) {
            MainWP_Helper::instance()->error( esc_html__( 'Invalid request!', 'mainwp-child' ) );
        }

        if ( null !== $this->filterFunction ) {
            remove_filter( 'pre_site_transient_update_themes', $this->filterFunction, 99 );
        }
    }

    /**
     * Method to_upgrade_themes()
     *
     * Complete the themes update process.
     *
     * @param array  $information An array containing the synchronization information.
     * @param array  $themes      An array containing themes to be updated.
     * @param string $last_update Contains the last update timestamp.
     *
     * @uses get_site_transient() Retrieves the value of a site transient.
     * @see https://developer.wordpress.org/reference/functions/get_site_transient/
     *
     * @uses set_site_transient() Sets/updates the value of a site transient.
     * @see https://developer.wordpress.org/reference/functions/set_site_transient/
     *
     * @used-by \MainWP\Child\MainWP_Child_Updates::upgrade_theme() Initiate the theme update process.
     *
     * @uses \MainWP\Child\MainWP_Helper::instance()->error()
     */
    private function to_upgrade_themes( &$information, $themes, $last_update ) { //phpcs:ignore -- NOSONAR - complex.
        $addFilterToFixUpdate_optimizePressTheme = false;
        if ( in_array( 'optimizePressTheme', $themes ) ) {
            $addFilterToFixUpdate_optimizePressTheme = true;
            add_filter( 'site_transient_update_themes', array( $this, 'hook_fix_optimize_press_theme_update' ), 99 );
        }

        $url   = 'update.php?action=update-selected&amp;themes=' . rawurlencode( implode( ',', $themes ) );
        $nonce = 'bulk-update-themes';

        if ( null !== $this->filterFunction ) {
            remove_filter( 'pre_site_transient_update_plugins', $this->filterFunction, 99 );
        }

        $last_update2 = get_site_transient( 'update_themes' );
        set_site_transient( 'update_themes', $last_update );

        do_action( 'mainwp_child_before_update', 'theme', $themes );

        $failed   = true;
        $upgrader = new \Theme_Upgrader( new \Bulk_Theme_Upgrader_Skin( compact( 'nonce', 'url' ) ) );
        $result   = $upgrader->bulk_upgrade( $themes );

        do_action( 'mainwp_child_after_update', 'theme', $result, $themes );

        if ( ! empty( $result ) ) {
            wp_clean_themes_cache();
            $themes_info         = MainWP_Child_Actions::get_instance()->get_current_themes_info();
            $updated_themes      = array();
            $updated_error_codes = array();
            foreach ( $result as $theme => $value ) {
                $success            = false;
                $error              = '';
                $problematic_update = false;
                $up_error_codes     = '';
                if ( empty( $value ) ) {
                    $information['upgrades'][ $theme ] = false;
                    $up_error_codes                    = 'undefined_error';
                } elseif ( is_wp_error( $value ) ) {
                    $error                             = $value->get_error_message();
                    $information['upgrades'][ $theme ] = false;
                    $errors_codes                      = $value->get_error_codes();
                    if ( is_array( $errors_codes ) && in_array( 'mainwp_update_error_code', $errors_codes ) ) {
                        $problematic_update = true;
                    }
                    $up_error_codes = $errors_codes;
                } else {
                    $information['upgrades'][ $theme ] = true;
                    $success                           = true;
                }

                if ( ! empty( $up_error_codes ) && is_array( $up_error_codes ) ) {
                    $up_error_codes = implode( ',', $up_error_codes );
                }

                $old_info = isset( $themes_info[ $theme ] ) ? $themes_info[ $theme ] : array();
                if ( ! is_array( $old_info ) ) {
                    $old_info = array();
                }
                $info = array(
                    'name'        => isset( $old_info['name'] ) ? $old_info['name'] : '',
                    'old_version' => isset( $old_info['version'] ) ? $old_info['version'] : '',
                    'slug'        => $theme,
                    'success'     => $success ? 1 : 0,
                );

                if ( $problematic_update ) {
                    $info['rollback'] = 1;
                }

                if ( ! empty( $error ) ) {
                    $info['error'] = $error;
                }

                $current_info = wp_get_theme( $theme );
                if ( ! is_array( $current_info ) ) {
                    $current_info = array();
                }

                $current_info = wp_get_theme( $theme );
                if ( is_object( $current_info ) ) {
                    $info['version'] = $current_info->display( 'Version', true, false );
                }

                $updated_themes[ $theme ] = $info;
                if ( ! empty( $up_error_codes ) ) {
                    $updated_error_codes[ $theme ] = $up_error_codes;
                }
            }
            $information['other_data']['updated_data'] = $updated_themes;
            if ( ! empty( $updated_error_codes ) ) {
                $information['other_data']['upgrade_error_codes'] = $updated_error_codes;
            }

            $failed = false;
        }

        if ( $failed ) {
            MainWP_Helper::instance()->error( esc_html__( 'Invalid request!', 'mainwp-child' ) );
        }

        if ( null !== $this->filterFunction ) {
            add_filter( 'pre_site_transient_update_themes', $this->filterFunction, 99 );
        }

        set_site_transient( 'update_themes', $last_update2 );

        if ( $addFilterToFixUpdate_optimizePressTheme ) {
            remove_filter(
                'site_transient_update_themes',
                array(
                    $this,
                    'hook_fix_optimize_press_theme_update',
                ),
                99
            );
        }
    }

    /**
     * Method update_premiums_to_do()
     *
     * Update premium plugins.
     *
     * @param array $information                    An array containing the synchronization information.
     * @param bool  $premiumUpgrader                If true, use premium upgrader.
     * @param array $mwp_premium_updates_to_do       An array containing the list of premium themes to update.
     * @param array $mwp_premium_updates_to_do_slugs An array containing the list of premium themes slugs to update.
     */
    private function update_premiums_to_do( &$information, $premiumUpgrader, $mwp_premium_updates_to_do, $mwp_premium_updates_to_do_slugs ) { //phpcs:ignore -- NOSONAR - complex.

        if ( ! isset( $information['other_data']['updated_data'] ) ) {
            $information['other_data']['updated_data'] = array();
        }

        $plugins_info    = MainWP_Child_Actions::get_instance()->get_current_plugins_info();
        $updated_plugins = array();

        // Upgrade via WP.
        // @see wp-admin/update.php.
        $results = $premiumUpgrader->bulk_upgrade( $mwp_premium_updates_to_do_slugs );
        if ( ! empty( $results ) ) {
            foreach ( $results as $plugin => $result ) {
                if ( ! empty( $result ) ) {

                    if ( is_wp_error( $result ) ) {
                        $slug = $plugin;

                        $update_info = array();
                        if ( is_array( $mwp_premium_updates_to_do ) ) {
                            $update_info = array_filter(
                                $mwp_premium_updates_to_do,
                                function ( $e ) use ( $slug ) {
                                    return isset( $e['slug'] ) && $e['slug'] === $slug;
                                }
                            );
                            if ( $update_info ) {
                                $update_info = current( $update_info );
                            }
                            if ( ! is_array( $update_info ) ) {
                                $update_info = array();
                            }
                        }

                        $problematic_update = false;
                        $error              = $result->get_error_message();
                        $errors_codes       = $result->get_error_codes();
                        if ( is_array( $errors_codes ) && in_array( 'mainwp_update_error_code', $errors_codes ) ) {
                            $problematic_update = true;
                        }

                        $old_info = isset( $plugins_info[ $slug ] ) ? $plugins_info[ $slug ] : array();

                        if ( ! is_array( $old_info ) ) {
                            $old_info = array();
                        }
                        $name = isset( $old_info['Name'] ) ? $old_info['Name'] : '';

                        $info = array(
                            'name'        => $name,
                            'old_version' => isset( $old_info['Version'] ) ? $old_info['Version'] : '',
                            'slug'        => $slug,
                            'success'     => 0,
                        );

                        if ( empty( $info['old_version'] ) && ! empty( $update_info['Version'] ) ) {
                            $info['old_version'] = $update_info['Version'];
                        }

                        if ( $problematic_update ) {
                            $info['rollback'] = 1;
                        }

                        if ( ! empty( $error ) ) {
                            $info['error'] = $error;
                        }

                        $current_info = get_plugin_data( WP_PLUGIN_DIR . '/' . $slug );
                        if ( ! is_array( $current_info ) ) {
                            $current_info = array();
                        }

                        if ( ! empty( $current_info['Version'] ) ) {
                            $info['version'] = $current_info['Version'];
                        }

                        if ( empty( $info['name'] ) && ! empty( $current_info['Name'] ) ) {
                            $info['name'] = $current_info['Name'];
                        }

                        if ( empty( $info['name'] ) ) {
                            $info['name'] = $slug;
                        }

                        $information['other_data']['updated_data'][ $slug ] = $info;

                    } else {
                        $information['upgrades'][ $plugin ] = true;
                    }
                    $updated_plugins[ $slug ] = 1; // to prevent try next and incorrect.
                }
            }
        }

        // Upgrade via callback.
        foreach ( $mwp_premium_updates_to_do as $update ) {

            if ( isset( $update['slug'] ) && isset( $updated_plugins[ $update['slug'] ] ) ) {
                continue;
            }

            $slug = ( isset( $update['slug'] ) ? $update['slug'] : $update['Name'] );

            if ( isset( $update['url'] ) ) {

                $installer = new \WP_Upgrader();

                $hook_extra = array();

                if ( 'plugin' === $update['type'] && false !== strpos( $slug, '/' ) ) {
                    $hook_extra = array(
                        'plugin'      => $slug,
                        'temp_backup' => array(
                            'slug' => dirname( $slug ),
                            'src'  => WP_PLUGIN_DIR,
                            'dir'  => 'plugins',
                        ),
                    );
                }

                $result = $installer->run(
                    array(
                        'package'           => $update['url'],
                        'destination'       => ( 'plugin' === $update['type'] ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/themes' ),
                        'clear_destination' => true,
                        'clear_working'     => true,
                        'hook_extra'        => $hook_extra,
                    )
                );

                $success                          = ! is_wp_error( $result ) && ! empty( $result );
                $information['upgrades'][ $slug ] = $success;

                $problematic_update = false;

                $error = '';

                if ( is_wp_error( $result ) ) {
                    $error        = $result->get_error_message();
                    $errors_codes = $result->get_error_codes();
                    if ( is_array( $errors_codes ) && in_array( 'mainwp_update_error_code', $errors_codes ) ) {
                        $problematic_update = true;
                    }
                }

                $name = ! empty( $update['name'] ) ? $update['name'] : '';

                if ( empty( $name ) ) {
                    $name = ! empty( $update['Name'] ) ? $update['Name'] : '';
                }

                $old_info = array();

                if ( 'plugin' === $update['type'] ) {
                    $old_info = isset( $plugins_info[ $slug ] ) ? $plugins_info[ $slug ] : array();
                    if ( ! is_array( $old_info ) ) {
                        $old_info = array();
                    }
                }

                $info = array(
                    'name'        => $name,
                    'old_version' => isset( $old_info['version'] ) ? $old_info['version'] : '',
                    'slug'        => $slug,
                    'success'     => $success ? 1 : 0,
                );

                if ( $problematic_update ) {
                    $info['rollback'] = 1;
                }

                if ( ! empty( $error ) ) {
                    $info['error'] = $error;
                }

                if ( 'plugin' === $update['type'] ) {
                    $current_info = get_plugin_data( WP_PLUGIN_DIR . '/' . $slug );
                    if ( ! is_array( $current_info ) ) {
                        $current_info = array();
                    }

                    if ( ! empty( $current_info['Version'] ) ) {
                        $info['version'] = $current_info['Version'];
                    }

                    if ( empty( $info['name'] ) && ! empty( $current_info['Name'] ) ) {
                        $info['name'] = $current_info['Name'];
                    }
                }

                if ( empty( $info['version'] ) && ! empty( $update['version'] ) ) {
                    $info['version'] = $update['version'];
                }

                if ( empty( $info['name'] ) ) {
                    $info['name'] = $slug;
                }

                $information['other_data']['updated_data'][ $slug ] = $info;

            } elseif ( isset( $update['callback'] ) ) {
                if ( is_array( $update['callback'] ) && isset( $update['callback'][0] ) && isset( $update['callback'][1] ) ) {
                    $update_result                    = call_user_func(
                        array(
                            $update['callback'][0],
                            $update['callback'][1],
                        )
                    );
                    $information['upgrades'][ $slug ] = $update_result;
                } elseif ( is_string( $update['callback'] ) ) {
                    $update_result                    = call_user_func( $update['callback'] );
                    $information['upgrades'][ $slug ] = $update_result;
                } else {
                    $information['upgrades'][ $slug ] = false;
                }
            } else {
                $information['upgrades'][ $slug ] = false;
            }
        }
    }

    /**
     * Method upgrade_get_theme_updates()
     *
     * Get theme updates information.
     *
     * @return array An array of available theme updates information.
     *
     * @uses get_theme_updates() The WordPress Core get theme updates function.
     * @see https://developer.wordpress.org/reference/functions/get_theme_updates/
     *
     * @used-by \MainWP\Child\MainWP_Child_Updates::upgrade_theme() Execute themes updates.
     * @uses \MainWP\Child\MainWP_Helper::search()
     */
    public function upgrade_get_theme_updates() {
        $themeUpdates    = get_theme_updates();
        $newThemeUpdates = array();
        $theme_name      = wp_get_theme()->get( 'Name' );
        if ( is_array( $themeUpdates ) ) {
            foreach ( $themeUpdates as $slug => $themeUpdate ) {
                $newThemeUpdate            = array();
                $newThemeUpdate['update']  = $themeUpdate->update;
                $newThemeUpdate['Name']    = MainWP_Helper::search( $themeUpdate, 'Name' );
                $newThemeUpdate['Version'] = MainWP_Helper::search( $themeUpdate, 'Version' );
                $newThemeUpdate['active']  = ( $newThemeUpdate['Name'] === $theme_name ) ? 1 : 0;
                $newThemeUpdates[ $slug ]  = $newThemeUpdate;
            }
        }

        return $newThemeUpdates;
    }

    /**
     * Method hook_fix_optimize_press_theme_update()
     *
     * Cutom support for the Optimize Press theme.
     *
     * @param object $transient Object containig the update transient information.
     *
     * @used-by MainWP_Child_Update::to_upgrade_themes() Complete the themes update process.
     *
     * @return object $transient Object containig the update transient information.
     */
    public function hook_fix_optimize_press_theme_update( $transient ) {
        if ( ! defined( 'OP_FUNC' ) ) {
            return $transient;
        }

        $theme_slug = 'optimizePressTheme';

        if ( ! function_exists( 'op_sl_update' ) ) {
            require_once OP_FUNC . 'options.php'; // NOSONAR - WP compatible.
            require_once OP_FUNC . 'sl_api.php'; // NOSONAR - WP compatible.
        }
        $apiResponse = op_sl_update( 'theme' );

        if ( is_wp_error( $apiResponse ) ) {
            return $transient;
        }

        $obj              = new \stdClass();
        $obj->slug        = $theme_slug;
        $obj->new_version = $apiResponse->new_version;
        $obj->url         = $apiResponse->url;
        $obj->package     = $apiResponse->s3_package;
        $obj->sections    = array(
            'description' => $apiResponse->section->description,
            'changelog'   => $apiResponse->section->changelog,
        );

        $transient->response[ $theme_slug ] = (array) $obj;

        return $transient;
    }

    /**
     * Merge cached premium plugin updates with the existing plugin update transient.
     *
     * @param mixed  $false_value    Short-circuit value.
     * @param string $_transient_data Transient name.
     *
     * @return mixed Original short-circuit value or merged update transient.
     */
    public function set_cached_update_plugins( $false_value = false, $_transient_data = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the optional transient-name argument for callback compatibility.

        // Retrieve the original transient without triggering this filter again.
        remove_filter( 'pre_site_transient_update_plugins', array( $this, 'set_cached_update_plugins' ) );

        try {
            $update_plugins = get_site_transient( 'update_plugins' );
        } finally {
            add_filter( 'pre_site_transient_update_plugins', array( $this, 'set_cached_update_plugins' ), 10, 2 );
        }

        if ( ! is_object( $update_plugins ) ) {
            $update_plugins = new \stdClass();
        }

        if ( ! isset( $update_plugins->response ) || ! is_array( $update_plugins->response ) ) {
            $update_plugins->response = array();
        }

        $cached_update_info = get_site_transient( 'mainwp_update_plugins_cached' );

        if ( ! is_array( $cached_update_info ) || empty( $cached_update_info ) ) {
            return $false_value;
        }

        $pre = false;

        foreach ( $cached_update_info as $slug => $info ) {
            if ( ! isset( $update_plugins->response[ $slug ] ) && isset( $info->update ) ) {
                $update_plugins->response[ $slug ] = $info->update;
                $pre                               = true;
            }
        }

        if ( ! $pre ) {
            return $false_value;
        }

        return $update_plugins;
    }

    /**
     * Method set_cached_update_themes()
     *
     * Support cached premium themes update info, hooking in the bulk_upgrade().
     *
     * @param bool   $false_value true|false.
     * @param object $_transient_data Contains the transient data.
     *
     * @uses get_site_transient() Retrieves the value of a site transient.
     * @see https://developer.wordpress.org/reference/functions/get_site_transient/
     *
     * @return object $_transient_data Contains the updated transient data.
     */
    public function set_cached_update_themes( $false_value = false, $_transient_data = null ) {

        if ( ! is_object( $_transient_data ) ) {
            $_transient_data = new \stdClass();
        }

        $pre                = false;
        $cached_update_info = get_site_transient( 'mainwp_update_themes_cached' );
        if ( is_array( $cached_update_info ) && count( $cached_update_info ) > 0 ) {
            foreach ( $cached_update_info as $slug => $info ) {
                if ( ! isset( $_transient_data->response[ $slug ] ) && isset( $info->update ) ) {
                    $_transient_data->response[ $slug ] = $info->update;
                    $pre                                = true;
                }
            }
        }

        if ( false === $pre ) {
            return $false_value;
        }

        return $_transient_data;
    }

    /**
     * Method detect_premium_themesplugins_updates()
     *
     * Detect premium plugins and themes updates.
     *
     * @uses get_site_transient() Retrieves the value of a site transient.
     * @see https://developer.wordpress.org/reference/functions/get_site_transient/
     *
     * @uses set_site_transient() Sets/updates the value of a site transient.
     * @see https://developer.wordpress.org/reference/functions/set_site_transient/
     *
     * @uses \MainWP\Child\MainWP_Child_Callable::is_callable_function()
     * @uses \MainWP\Child\MainWP_Child_Callable::call_function()
     */
    public function detect_premium_themesplugins_updates() {// phpcs:ignore -- NOSONAR - complex.
        // phpcs:disable WordPress.Security.NonceVerification
        if ( isset( $_GET['_mainwp_premium_update_nonce_key'] ) && isset( $_GET['_mainwp_premium_update_nonce_hmac'] ) ) {
            $premium_update_nonce_key    = ! empty( $_GET['_mainwp_premium_update_nonce_key'] ) ? intval( $_GET['_mainwp_premium_update_nonce_key'] ) : '';
            $premium_update_nonce_hmac   = ! empty( $_GET['_mainwp_premium_update_nonce_hmac'] ) ? wp_unslash( $_GET['_mainwp_premium_update_nonce_hmac'] ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $premium_update_current_time = intval( time() );
            if ( ! ( $premium_update_current_time >= $premium_update_nonce_key && $premium_update_current_time <= ( $premium_update_nonce_key + 30 ) && strcmp( $premium_update_nonce_hmac, hash_hmac( 'sha256', $premium_update_nonce_key, wp_salt( 'nonce' ) ) ) === 0 ) ) {
                return;
            }
        } else {
            return;
        }

        $premium_action = ! empty( $_GET['_mainwp_premium_update_req'] ) ? sanitize_text_field( wp_unslash( $_GET['_mainwp_premium_update_req'] ) ) : '';

        $legacy_action = '';
        $legacy_type   = '';

        // Legacy process compatibility.
        // phpcs:disable WordPress.Security.NonceVerification
        if ( isset( $_GET['_detect_plugins_updates'] ) && 'yes' === $_GET['_detect_plugins_updates'] ) {
            $legacy_action = 'detect_plugin';
        } elseif ( isset( $_GET['_detect_themes_updates'] ) && 'yes' === $_GET['_detect_themes_updates'] ) {
            $legacy_action = 'detect_theme';
        }

        $legacy_type = isset( $_GET['_request_update_premiums_type'] ) ? sanitize_text_field( wp_unslash( $_GET['_request_update_premiums_type'] ) ) : '';

        if ( ! in_array( $premium_action, array( 'detect_plugin', 'detect_theme', 'update_plugin', 'update_theme' ), true ) && ! in_array( $legacy_action, array( 'detect_plugin', 'detect_theme' ), true ) && ! in_array( $legacy_type, array( 'plugin', 'theme' ), true ) ) {
            return;
        }

        if ( ( 'update_plugin' === $premium_action || 'plugin' === $legacy_type ) && MainWP_Helper::has_updraftplus_premium_addons() ) {
            MainWP_Child_Updraft_Plus_Backups::register_premium_update_guards();
        }

        // Legacy process compatibility.
        // phpcs:disable WordPress.Security.NonceVerification
        if ( 'detect_plugin' === $premium_action || 'detect_plugin' === $legacy_action ) {
            // to fix some premium plugins update notification.
            $current = get_site_transient( 'update_plugins' );
            set_site_transient( 'update_plugins', $current );

            add_filter( 'pre_site_transient_update_plugins', $this->filterFunction, 99 );
            $this->add_http_timeout_guard();

            try {
                $plugins = get_plugin_updates();
                set_site_transient( 'mainwp_update_plugins_cached', $plugins, DAY_IN_SECONDS );
            } finally {
                $this->remove_http_timeout_guard();
                remove_filter( 'pre_site_transient_update_plugins', $this->filterFunction, 99 );
            }
        }

        if ( 'detect_theme' === $premium_action || 'detect_theme' === $legacy_action ) {
            add_filter( 'pre_site_transient_update_themes', $this->filterFunction, 99 );
            $this->add_http_timeout_guard();

            try {
                $themes = get_theme_updates();
                set_site_transient( 'mainwp_update_themes_cached', $themes, DAY_IN_SECONDS );
            } finally {
                $this->remove_http_timeout_guard();
                remove_filter( 'pre_site_transient_update_themes', $this->filterFunction, 99 );
            }
        }

        if ( in_array( $premium_action, array( 'update_plugin', 'update_theme' ), true ) || in_array( $legacy_type, array( 'plugin', 'theme' ), true ) ) {
            $list = isset( $_GET['list'] ) ? wp_unslash( $_GET['list'] ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

            if ( ! empty( $list ) ) {

                $type = ! empty( $legacy_type ) ? $legacy_type : '';

                if ( 'update_plugin' === $premium_action ) {
                    $type = 'plugin';
                } elseif ( 'update_theme' === $premium_action ) {
                    $type = 'theme';
                }

                if ( ! empty( $type ) ) {
                    $_POST['type']                   = $type;
                    $_POST['list']                   = $list;
                    $_POST['send_exit']              = true;
                    $_POST['perform_premium_action'] = 'premium_update';

                    MainWP_Helper::start_runtime();

                    $function = 'upgradeplugintheme'; // to call function upgrade_plugin_theme().
                    if ( MainWP_Child_Callable::get_instance()->is_callable_function( $function ) ) {
                        ob_start();
                        MainWP_Child_Callable::get_instance()->call_function( $function );
                        $debug = ob_get_clean();
                        MainWP_Helper::log_debug( 'perform_premium_action :: ' . $debug );
                    }
                }
            }
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions
    }

    /**
     * Handle premium plugins and themes updates processing.
     *
     * @return mixed Result.
     */
    public function process_premium_updates() { // phpcs:ignore -- NOSONAR - complex.
        $type = MainWP_System::instance()->validate_params( 'premium_type' );
        if ( in_array( $type, array( 'plugin', 'theme' ), true ) ) {
            $perform = MainWP_System::instance()->validate_params( 'premium_perform' );
            $list    = isset( $_POST['list'] ) ? sanitize_text_field( wp_unslash( $_POST['list'] ) ) : '';

            $target_path    = '';
            $request_action = '';
            if ( in_array( $type, array( 'plugin', 'theme' ), true ) && ! empty( $perform ) ) {
                if ( 'detect_update' === $perform ) {
                    if ( 'plugin' === $type ) {
                        $target_path    = 'plugins.php';
                        $request_action = 'detect_plugin';
                    } else {
                        $target_path    = 'update-core.php';
                        $request_action = 'detect_theme';
                    }
                } elseif ( 'premium_update' === $perform ) {
                    if ( 'plugin' === $type ) {
                        $target_path    = 'plugins.php';
                        $request_action = 'update_plugin';
                    } else {
                        $target_path    = 'update-core.php';
                        $request_action = 'update_theme';
                    }
                }
            }

            if ( ! empty( $request_action ) ) {
                $get_args['_mainwp_premium_update_req']        = $request_action;
                $get_args['_mainwp_premium_update_nonce_key']  = intval( time() );
                $get_args['_mainwp_premium_update_nonce_hmac'] = hash_hmac( 'sha256', $get_args['_mainwp_premium_update_nonce_key'], wp_salt( 'nonce' ) );
                if ( 'premium_update' === $perform ) {
                    if ( empty( $list ) ) {
                        return array( 'error' => __( 'No items to update.', 'mainwp-child' ) );
                    }
                    $get_args['list'] = $list;

                }
                return MainWP_Utility::instance()->simulate_admin_visit( $target_path, $get_args, $perform, $type );
            }
        }

        return false;
    }

    /**
     * Build a site-specific premium update lock key.
     *
     * @param string $lock_key Logical lock name.
     *
     * @return string Site-specific lock key.
     */
    private static function get_premium_update_lock_key( $lock_key ) {
        global $wpdb;
        return md5( DB_NAME . $wpdb->prefix . $lock_key ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_md5 -- NOSONAR - MD5 is used only to generate a fixed-length lock key, not for cryptographic security.
    }

    /**
     * Acquire a lock for a simulated premium plugin update visit.
     *
     * @param string $lock_key Lock name.
     *
     * @return bool Whether the lock was acquired.
     */
    public static function acquire_premium_update_visit_lock( $lock_key = 'mainwp_child:mainwp_child_premium_update_visit_lock' ) {
        global $wpdb;

        $lock_key = self::get_premium_update_lock_key( $lock_key );

        $wpdb->last_error = '';
        $acquired         = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT GET_LOCK(%s, 0)',
                $lock_key
            )
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Named lock acquisition must be checked.

        return empty( $wpdb->last_error ) && '1' === (string) $acquired;
    }

    /**
     * Check whether a premium update lock is currently held.
     *
     * Uses MySQL's IS_USED_LOCK() to determine whether any connection currently
     * owns the named lock. This is a status check only; it does not acquire the
     * lock or guarantee that the lock remains held after this method returns.
     *
     * @param string $lock_key Lock name.
     *
     * @return bool Whether the lock is currently held and the query succeeded.
     */
    public static function is_premium_update_locked( $lock_key = 'mainwp_child:mainwp_child_premium_update_lock' ) {
        global $wpdb;

        $lock_key = self::get_premium_update_lock_key( $lock_key );

        $wpdb->last_error = '';
        $connection_id    = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT IS_USED_LOCK(%s)',
                $lock_key
            )
        );

        // If IS_USED_LOCK returns a connection ID, the lock is currently held.
        // If it returns null or 0, the lock is free.
        return empty( $wpdb->last_error ) && ! is_null( $connection_id );
    }

    /**
     * Release the named lock acquired by this database connection.
     *
     * @param string $lock_key Lock name.
     *
     * @return bool Whether the lock was released.
     */
    public static function release_premium_update_visit_lock( $lock_key = 'mainwp_child:mainwp_child_premium_update_visit_lock' ) {
        global $wpdb;

        $lock_key = self::get_premium_update_lock_key( $lock_key );

        $wpdb->last_error = '';
        $released         = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT RELEASE_LOCK(%s)',
                $lock_key
            )
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Named lock release must be checked.

        return empty( $wpdb->last_error ) && '1' === (string) $released;
    }

    /**
     * Handle the premium update lock error message.
     *
     * @param bool $display Whether to display the error message.
     *
     * @return string|null Error message when not displayed, otherwise null.
     */
    public static function premium_update_locked_error( bool $display = true ) {
        $message = esc_html__(
            'A premium update request or another update process is already in progress. Please try again later.',
            'mainwp-child'
        );

        if ( $display ) {
            MainWP_Helper::instance()->error( $message );
            return null;
        }

        return $message;
    }


    /**
     * Install a short-lived HTTP timeout guard before triggering premium update detection.
     *
     * Premium update servers can be slow or unreachable, which would otherwise let a single
     * synchronous detection request hang the entire PHP worker until the LSAPI/FCGI timeout
     * kicks in (commonly 120s+). The guard caps each outbound HTTP request to a few seconds
     * via the http_request_timeout filter, so the detection step degrades gracefully instead
     * of taking down the request.
     *
     * @return void
     */
    private function add_http_timeout_guard() {
        if ( null !== $this->http_timeout_guard ) {
            return;
        }

        $this->http_timeout_guard = static function ( $timeout ) {
            $timeout = is_numeric( $timeout ) ? (float) $timeout : self::PREMIUM_UPDATE_HTTP_TIMEOUT;
            return ( $timeout > 0 ) ? min( $timeout, self::PREMIUM_UPDATE_HTTP_TIMEOUT ) : self::PREMIUM_UPDATE_HTTP_TIMEOUT;
        };

        add_filter( 'http_request_timeout', $this->http_timeout_guard, PHP_INT_MAX );
    }

    /**
     * Remove the HTTP timeout guard installed by add_http_timeout_guard().
     *
     * @return void
     */
    private function remove_http_timeout_guard() {
        if ( null === $this->http_timeout_guard ) {
            return;
        }

        remove_filter( 'http_request_timeout', $this->http_timeout_guard, PHP_INT_MAX );

        $this->http_timeout_guard = null;
    }

    /**
     * Method upgrade_wp()
     *
     * Initiate the WordPress core files update.
     *
     * @uses \MainWP\Child\MainWP_Child_Updates::do_upgrade_wp() Run the WordPress Core update.
     * @uses \MainWP\Child\MainWP_Helper::get_wp_filesystem()
     * @uses \MainWP\Child\MainWP_Helper::write()
     */
    public function upgrade_wp() {

        MainWP_Helper::get_wp_filesystem();

        $information = array();

        include_once ABSPATH . '/wp-admin/includes/update.php'; // NOSONAR -- WP compatible.
        include_once ABSPATH . '/wp-admin/includes/class-wp-upgrader.php'; // NOSONAR -- WP compatible.

        if ( file_exists( ABSPATH . '/wp-admin/includes/screen.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/screen.php'; // NOSONAR -- WP compatible.
        }
        if ( file_exists( ABSPATH . '/wp-admin/includes/template.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/template.php'; // NOSONAR -- WP compatible.
        }
        include_once ABSPATH . '/wp-admin/includes/file.php'; // NOSONAR -- WP compatible.
        include_once ABSPATH . '/wp-admin/includes/misc.php'; // NOSONAR -- WP compatible.

        $locked = $this->check_core_updater_locked();
        if ( $locked ) {
            $information['error'] = esc_html__( 'Another update is currently in progress.', 'mainwp-child' );
            MainWP_Helper::write( $information );
        }

        /**
         * Action before update WP.
         *
         * @since 4.3
         */
        do_action( 'mainwp_child_before_update_wp' );

        if ( null !== $this->filterFunction ) {
            add_filter( 'pre_site_transient_update_core', $this->filterFunction, 99 );
        }
        if ( null !== $this->filterFunction ) {
            add_filter( 'pre_transient_update_core', $this->filterFunction, 99 );
        }
        $this->do_upgrade_wp( $information );

        if ( null !== $this->filterFunction ) {
            remove_filter( 'pre_site_transient_update_core', $this->filterFunction, 99 );
        }
        if ( null !== $this->filterFunction ) {
            remove_filter( 'pre_transient_update_core', $this->filterFunction, 99 );
        }

        /**
         * WP-Rocket auto cache purge.
         *
         * Purge cache after updates.
         *
         * @params $information.
         */
        MainWP_Child_Cache_Purge::instance()->auto_purge_cache();

        // Send last purged time stamp to MainWP Dashboard.
        $information['mainwp_cache_control_last_purged'] = get_option( 'mainwp_cache_control_last_purged', 0 );
        // Send active cache solution to MainWP Dashboard.
        $information['mainwp_cache_control_cache_solution'] = get_option( 'mainwp_cache_control_cache_solution', 0 );
        // Send data for Cache Control Logs.
        $information['mainwp_cache_control_logs'] = get_option( 'mainwp_cache_control_log', '' );

        MainWP_Helper::write( $information );
    }

    /**
     * Method do_upgrade_wp()
     *
     * Run the WordPress Core update.
     *
     * @param array $information An array containing the synchronization information.
     *
     * @used-by MainWP_Child_Updates::upgrade_wp() Initiate the WordPress core files update.
     */
    private function do_upgrade_wp( &$information ) { //phpcs:ignore -- NOSONAR - complex.
        // Check for new versions.
        MainWP_System::wp_mainwp_version_check();

        // Get WordPress version via the shared helper method for consistency.
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Using static access for centralized version retrieval
        $wp_ver = MainWP_Child_Server_Information_Base::get_wordpress_version();

        $core_updates = get_core_updates();
        if ( is_array( $core_updates ) && count( $core_updates ) > 0 ) {
            foreach ( $core_updates as $core_update ) {
                if ( 'latest' === $core_update->response ) {
                    $information['upgrade'] = 'SUCCESS';
                } elseif ( 'upgrade' === $core_update->response && get_locale() === $core_update->locale && version_compare( $wp_ver, $core_update->current, '<=' ) ) {
                    $old_ver     = $wp_ver;
                    $current_ver = $core_update->current;

                    // Upgrade!
                    $upgrade = false;
                    if ( class_exists( '\Core_Upgrader' ) ) {
                        $core    = new \Core_Upgrader();
                        $upgrade = $core->upgrade( $core_update );
                    }
                    // If this does not work - add code from /wp-admin/includes/class-wp-upgrader.php in the newer versions.
                    // So users can upgrade older versions too.
                    // 3rd option: 'wp_update_core'.

                    if ( ! is_wp_error( $upgrade ) ) {
                        $information['upgrade']     = 'SUCCESS';
                        $information['old_version'] = $old_ver;
                        $information['version']     = $current_ver;
                    } else {
                        $information['upgrade'] = 'WPERROR';
                    }
                    break;
                }
            }

            if ( ! isset( $information['upgrade'] ) ) {
                foreach ( $core_updates as $core_update ) {
                    if ( 'upgrade' === $core_update->response && version_compare( $wp_ver, $core_update->current, '<=' ) ) {
                        $old_ver     = $wp_ver;
                        $current_ver = $core_update->current;
                        // Upgrade!
                        $upgrade = false;
                        if ( class_exists( '\Core_Upgrader' ) ) {
                            $core    = new \Core_Upgrader();
                            $upgrade = $core->upgrade( $core_update );
                        }
                        // If this does not work - add code from /wp-admin/includes/class-wp-upgrader.php in the newer versions
                        // So users can upgrade older versions too.
                        // 3rd option: 'wp_update_core'.
                        if ( ! is_wp_error( $upgrade ) ) {
                            $information['upgrade']     = 'SUCCESS';
                            $information['old_version'] = $old_ver;
                            $information['version']     = $current_ver;
                        } else {
                            $information['upgrade'] = 'WPERROR';
                            $up_error_codes         = 'undefined_error';
                            if ( is_wp_error( $upgrade ) ) {
                                $up_error_codes = implode( ',', $upgrade->get_error_codes() );
                            }
                            if ( ! empty( $up_error_codes ) ) {
                                $information['other_data']['upgrade_error_codes'] = $up_error_codes;
                            }
                        }
                        break;
                    }
                }
            }
        } else {
            $information['upgrade'] = 'NORESPONSE';
        }
    }

    /**
     * Method check_core_updater_locked()
     *
     * Check core updater locked.
     *
     *  @return bool true locked.
     */
    private function check_core_updater_locked() {
        $lock_option = 'core_updater.lock';
        $lock_result = get_option( $lock_option );
        // There isn't a lock, bail.
        if ( ! $lock_result ) {
            return false;
        }

        $release_timeout = 15 * MINUTE_IN_SECONDS;
        // Check to see if the lock is still valid. If it is, bail.
        if ( $lock_result > ( time() - $release_timeout ) ) {
            return true;
        }
        return false;
    }


    /**
     * Method upgrade_translation()
     *
     * Update translations and set feedback to the sync information.
     *
     * @uses \MainWP\Child\MainWP_Child_Stats::get_site_stats()
     * @uses \MainWP\Child\MainWP_Helper::write()
     */
    public function upgrade_translation() { //phpcs:ignore -- NOSONAR - complex.
        MainWP_Helper::maybe_set_doing_cron();

        MainWP_Helper::get_wp_filesystem();
        include_once ABSPATH . '/wp-admin/includes/class-wp-upgrader.php'; // NOSONAR -- WP compatible.
        if ( file_exists( ABSPATH . '/wp-admin/includes/screen.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/screen.php'; // NOSONAR -- WP compatible.
        }
        if ( file_exists( ABSPATH . '/wp-admin/includes/template.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/template.php'; // NOSONAR -- WP compatible.
        }
        if ( file_exists( ABSPATH . '/wp-admin/includes/misc.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/misc.php'; // NOSONAR -- WP compatible.
        }
        include_once ABSPATH . '/wp-admin/includes/file.php'; // NOSONAR -- WP compatible.

        include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php'; // NOSONAR -- WP compatible.

        // to fix conflict.
        MainWP_Utility::remove_filters_by_hook_name( 'update_plugins_oxygenbuilder.com', 10 );

        MainWP_System::wp_mainwp_version_check();
        wp_update_themes();
        wp_update_plugins();
         // phpcs:disable WordPress.Security.NonceVerification
        $upgrader             = new \Language_Pack_Upgrader( new \Language_Pack_Upgrader_Skin( compact( 'url', 'nonce', 'title', 'context' ) ) );
        $translations         = isset( $_POST['list'] ) ? explode( ',', urldecode( wp_unslash( $_POST['list'] ) ) ) : array(); //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $all_language_updates = wp_get_translation_updates();
         // phpcs:enable WordPress.WP.AlternativeFunctions
        $language_updates = array();
        foreach ( $all_language_updates as $current_language_update ) {
            if ( in_array( $current_language_update->slug, $translations ) ) {
                $language_updates[] = $current_language_update;
            }
        }

        $updated_trans       = array();
        $updated_error_codes = array();

        $result = empty( $language_updates ) ? false : $upgrader->bulk_upgrade( $language_updates );
        if ( ! empty( $result ) ) {
            $count_result = count( $result );
            for ( $i = 0; $i < $count_result; $i++ ) {
                $success        = false;
                $up_error_codes = '';
                if ( empty( $result[ $i ] ) || is_wp_error( $result[ $i ] ) ) {
                    $up_error_codes = 'undefined_error';
                    if ( is_wp_error( $result[ $i ] ) ) {
                        $up_error_codes = implode( ',', $result[ $i ]->get_error_codes() );
                    }
                    $information['upgrades'][ $language_updates[ $i ]->slug ] = false;
                } else {
                    $information['upgrades'][ $language_updates[ $i ]->slug ] = true;
                    $success = true;
                }

                if ( ! empty( $up_error_codes ) ) {
                    $updated_error_codes[ $language_updates[ $i ]->slug ] = $up_error_codes;
                }

                if ( isset( $language_updates[ $i ] ) ) {
                    $array_item = (array) $language_updates[ $i ];
                    if ( isset( $array_item['slug'] ) ) {
                        $_slug = $array_item['slug'];
                        $name  = $upgrader->get_name_for_update( $language_updates[ $i ] );
                        if ( empty( $name ) || ! is_string( $name ) ) {
                            $name = $_slug;
                        }
                        $item            = array();
                        $item['name']    = $name;
                        $item['slug']    = $_slug;
                        $item['type']    = isset( $array_item['type'] ) ? $array_item['type'] : '';
                        $item['version'] = isset( $array_item['version'] ) ? $array_item['version'] : '';
                        $item['success'] = $success ? 1 : 0;

                        $updated_trans[ $language_updates[ $i ]->slug ] = $item;
                    }
                }
            }
        } else {
            $information['upgrades'] = array(); // Fix error message when translations updated.
        }
        $information['other_data']['updated_data'] = $updated_trans;
        if ( ! empty( $updated_error_codes ) ) {
            $information['other_data']['upgrade_error_codes'] = $updated_error_codes;
        }
        $information['sync'] = MainWP_Child_Stats::get_instance()->get_site_stats( array(), false );
        MainWP_Helper::write( $information );
    }


    /**
     * Method enable_pre_auto_rollback_hooking().
     */
    public static function enable_pre_auto_rollback_hooking() {
        add_filter( 'upgrader_install_package_result', array( static::get_class_name(), 'upgrader_auto_rollback_hooking' ), 99, 2 );
    }

    /**
     * Method upgrader_auto_rollback_hooking().
     *
     * @param array|WP_Error $result     Result from WP_Upgrader::install_package().
     * @param array          $hook_extra Extra arguments passed to hooked filters.
     */
    public static function upgrader_auto_rollback_hooking( $result, $hook_extra = array() ) {
        if ( is_wp_error( $result ) && is_array( $hook_extra ) && ! empty( $hook_extra['temp_backup'] ) ) {
            $result->add( 'mainwp_update_error_code', 'Update error.' );
        }
        return $result;
    }
}
