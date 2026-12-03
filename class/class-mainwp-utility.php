<?php
/**
 * MainWP Utility
 *
 * @package MainWP/Child
 */

namespace MainWP\Child;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, Generic.Metrics.CyclomaticComplexity -- Custom functions required to achieve desired results, pull request solutions appreciated.

/**
 * Class MainWP_Utility
 *
 * MainWP Utility
 */
class MainWP_Utility { //phpcs:ignore -- NOSONAR - multi methods.

    /**
     * Public static variable to hold the single instance of the class.
     *
     * @var mixed Default null
     */
    public static $instance = null;


    /**
     * Public variable to hold the mail from.
     *
     * @var mixed Default empty.
     */
    public $mail_from = '';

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
     * Method instance()
     *
     * Create a public static instance.
     *
     * @return mixed Class instance.
     */
    public static function instance() {
        if ( null === static::$instance ) {
            static::$instance = new self();
        }
        return static::$instance;
    }

    /**
     * Method run_saved_snippets()
     *
     * Fire off  MainWP Code Snippets Extension code snipets execution.
     *
     * @return void
     */
    public function run_saved_snippets() {
        // phpcs:disable WordPress.Security.NonceVerification
        if ( isset( $_POST['action'] ) && isset( $_POST['mainwpsignature'] ) ) {
            $action = MainWP_System::instance()->validate_params( 'action' );
            if ( 'run_snippet' === $action || 'save_snippet' === $action || 'delete_snippet' === $action ) {
                return;
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification
        if ( get_option( 'mainwp_ext_snippets_enabled' ) ) {
            $snippets = get_option( 'mainwp_ext_code_snippets' );
            if ( is_array( $snippets ) && count( $snippets ) > 0 ) {
                foreach ( $snippets as $code ) {
                    static::execute_snippet( $code );
                }
            }
        }
    }

    /**
     * Method execute_snippet()
     *
     * Execute MainWP Code Snippets Extension custom code snippets.
     *
     * @param string $code Custom code snippet code (content).
     *
     * @return array Array contaning result information.
     */
    public static function execute_snippet( $code ) {
        ob_start();
        $result = eval( $code ); // phpcs:ignore Squiz.PHP.Eval, Generic.PHP.ForbiddenFunctions.Found -- Required: executes user-defined PHP snippets stored in WordPress options by the MainWP Code Snippets Extension. Code is sourced from the database, not raw HTTP input; caller guards against execution during snippet management actions; output is buffered and errors handled via error_get_last(). No PHP alternative exists for dynamic code execution.
        $output = ob_get_contents();
        ob_end_clean();
        $return = array();
        $error  = error_get_last();
        if ( ( false === $result ) && $error ) {
            $return['status'] = 'FAIL';
            $return['result'] = $error['message'];
        } else {
            $return['status'] = 'SUCCESS';
            $return['result'] = $output;
        }
        return $return;
    }

    /**
     * Method fix_for_custom_themes()
     *
     * Custom fix for the Elegant Themes products compatibility.
     */
    public static function fix_for_custom_themes() {
        if ( file_exists( ABSPATH . '/wp-admin/includes/screen.php' ) ) {
            include_once ABSPATH . '/wp-admin/includes/screen.php'; // NOSONAR -- WP compatible.
        }
        if ( function_exists( 'et_register_updates_component' ) ) {
            et_register_updates_component();
        }
    }

    /**
     * Method send_wp_mail()
     *
     * Sends notification email.
     *
     * @param string|array $to          Array or comma-separated list of email addresses to send message.
     * @param string       $subject     Email subject.
     * @param string       $message     Message contents.
     * @param string|array $headers     Optional. Additional headers.
     *
     * @return bool Whether the email contents were sent successfully.
     */
    public function send_wp_mail( $to, $subject, $message, $headers = '' ) {
        return wp_mail(
            $to,
            $subject,
            $message,
            $headers
        );
    }


    /**
     * Method handle_shutdown()
     *
     * Handle fatal and compile errors.
     */
    public static function handle_shutdown() {
        $error = error_get_last();
        if ( isset( $error['type'] ) && isset( $error['message'] ) && ( E_ERROR === $error['type'] || E_COMPILE_ERROR === $error['type'] ) ) {
            MainWP_Helper::write( array( 'error' => 'MainWP_Child fatal error : ' . $error['message'] . ' Line: ' . $error['line'] . ' File: ' . $error['file'] ) );
        }
    }

    /**
     * Method handle_fatal_error()
     *
     * Handle fatal error for requests from the MainWP Dashboard.
     *
     * @uses \MainWP\Child\MainWP_Utility::handle_shutdown()
     */
    public static function handle_fatal_error() {
         // phpcs:disable WordPress.Security.NonceVerification
        if ( isset( $_POST['function'] ) && isset( $_POST['mainwpsignature'] ) && ( isset( $_POST['mwp_action'] ) || 'wordpress_seo' === $_POST['function'] ) ) {
            register_shutdown_function( '\MainWP\Child\MainWP_Utility::handle_shutdown' );
        }
        // phpcs:enable WordPress.Security.NonceVerification
    }

    /**
     * Method cron_active()
     *
     * Start job if in cron and run query args are set.
     *
     * @return void
     *
     * @uses \MainWP\Child\MainWP_Child::$version
     */
    public static function cron_active() {
        if ( ! defined( 'DOING_CRON' ) || ! DOING_CRON ) {
            return;
        }
        session_write_close();
        if ( ! headers_sent() ) {
            header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ), true );
            header( 'X-Robots-Tag: noindex, nofollow', true );
            header( 'X-MainWP-Child-Version: ' . MainWP_Child::$version, true );
            nocache_headers();
        }
        die( 'MainWP Test' );
    }


    /**
     * Method upload_file()
     *
     * Upload bacup fils to execute clone or restore proces.
     *
     * @param mixed $file Backup file.
     * @param int   $offset Offset value.
     *
     * @uses \MainWP\Child\MainWP_Helper::get_mainwp_dir()
     * @uses \MainWP\Child\MainWP_Helper::ends_with()
     */
    public function upload_file_backup( $file, $offset = 0 ) {
        if ( empty( $file ) || stristr( $file, '..' ) ) {
            return false;
        }
        // Randomized directory first, legacy backup/ fallback - pre-upgrade
        // backups stay downloadable.
        $fullpath = MainWP_Helper::locate_backup_file( basename( $file ) );
        if ( false === $fullpath ) {
            return false;
        }
        return $this->upload_file( basename( $fullpath ), dirname( $fullpath ) . DIRECTORY_SEPARATOR, $offset );
    }

    /**
     * Method resolve_download_availability()
     *
     * Decide whether a resolved backup file path is ready to stream. A file
     * that is missing or unexpectedly empty is the child's post-completion settle
     * window, so the refusal invites a retry; a wp-config path is a security
     * refusal and does not.
     *
     * @param string $fullpath Resolved path.
     *
     * @return array { ok: bool, status: int, retry_after: int|null }
     */
    public function resolve_download_availability( $fullpath ) {
        if ( false !== stripos( $fullpath, 'wp-config.php' ) ) {
            return array(
                'ok'          => false,
                'status'      => 403,
                'retry_after' => null,
            );
        }
        // No deletions produces a valid empty tombstones list; other empty artifacts are not ready.
        if ( ! file_exists( $fullpath ) || ( 0 === (int) filesize( $fullpath ) && MainWP_Child_Backup_Incremental_Diff::TOMBSTONES_LIST !== basename( $fullpath ) ) ) {
            return array(
                'ok'          => false,
                'status'      => 503,
                'retry_after' => 5,
            );
        }
        return array(
            'ok'          => true,
            'status'      => 200,
            'retry_after' => null,
        );
    }

    /**
     * Method emit_download_refusal()
     *
     * Stamp the availability verdict on the response so the wire carries
     * the real refusal: 403 for a security refusal, 503 + Retry-After for
     * the not-ready settle window. Without this the bail-out falls through
     * to refuse_unserved_download()'s blanket 503 and a security refusal
     * reads as retryable.
     *
     * @param array $availability Verdict from resolve_download_availability().
     */
    protected function emit_download_refusal( $availability ) {
        if ( headers_sent() ) {
            return;
        }
        http_response_code( (int) $availability['status'] );
        foreach ( $this->get_refusal_headers( $availability ) as $header_line ) {
            header( $header_line );
        }
    }

    /**
     * Method get_refusal_headers()
     *
     * Header lines for a download refusal: a retryable verdict carries its
     * Retry-After invitation, a security refusal carries nothing.
     *
     * @param array $availability Verdict from resolve_download_availability().
     *
     * @return string[] Header lines.
     */
    public function get_refusal_headers( $availability ) {
        $headers = array();
        if ( ! empty( $availability['retry_after'] ) ) {
            $headers[] = 'Retry-After: ' . (int) $availability['retry_after'];
        }
        return $headers;
    }

    /**
     * Method upload_file()
     *
     * Upload bacup fils to execute clone or restore proces.
     *
     * @param mixed       $file Backup file.
     * @param mixed|false $dir dir value.
     * @param int         $offset Offset value.
     *
     * @uses \MainWP\Child\MainWP_Helper::get_mainwp_dir()
     * @uses \MainWP\Child\MainWP_Helper::ends_with()
     */
    public function upload_file( $file, $dir = false, $offset = 0 ) {

        if ( empty( $file ) || stristr( $file, '..' ) ) {
            return false;
        }

        if ( empty( $dir ) ) {
            $fullpath = $file;
        } else {
            $fullpath = $dir . $file;
        }

        $availability = $this->resolve_download_availability( $fullpath );
        if ( ! $availability['ok'] ) {
            $this->emit_download_refusal( $availability );
            return false;
        }

        $file_size    = (int) filesize( $fullpath );
        $range_header = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : null;
        $range        = $this->resolve_download_range( $file_size, $range_header, $offset );

        // MWP-2286 diagnostic build 5814c3d8: response evidence only; authorization and range decisions stay unchanged.
        try {
            if ( defined( 'MAINWP_CHILD_DOWNLOAD_DIAGNOSTICS' ) && MAINWP_CHILD_DOWNLOAD_DIAGNOSTICS ) {
                $diagnostic_headers = $this->get_download_diagnostic_headers( $fullpath, $file_size, $range_header, $range );
                // A server-generated 413 can replace every response header; retain the same bounded evidence in the existing PHP log.
                error_log( '[MWP-2286] ' . wp_json_encode( $diagnostic_headers ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- temporary archive diagnostics, typed metadata only.
                foreach ( $diagnostic_headers as $header_line ) {
                    header( $header_line );
                }
            }
        } catch ( \Throwable $diagnostic_error ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement -- diagnostics must not affect archive delivery.
        }

        if ( ! headers_sent() ) {
            http_response_code( $range['status'] );
        }
        foreach ( $this->get_download_headers( basename( $file ), $file_size, $range ) as $header_line ) {
            header( $header_line );
        }
        if ( 416 === $range['status'] ) {
            return false;
        }
        while ( ob_get_level() ) {
            ob_end_clean();
        }
        if ( 0 < $file_size ) {
            $this->readfile_chunked( $fullpath, $range['start'], $range['end'] - $range['start'] + 1 );
        }
        return true;
    }

    /**
     * Describe the received range and the selected response without exposing download credentials.
     *
     * @param string      $fullpath Archive path, used only for a basename digest and stat.
     * @param int         $file_size Measured archive size.
     * @param string|null $range_header Received Range header.
     * @param array       $range Resolved response window.
     * @return array Diagnostic header lines.
     */
    private function get_download_diagnostic_headers( $fullpath, $file_size, $range_header, $range ) {
        $received = null === $range_header ? 'absent' : 'invalid';
        if ( is_string( $range_header ) && preg_match( '/^bytes=\d{0,20}-\d{0,20}$/D', $range_header ) ) {
            $received = $range_header;
        }
        $content_range = 'absent';
        $length        = 'absent';
        foreach ( $this->get_download_headers( basename( $fullpath ), $file_size, $range ) as $line ) {
            if ( 0 === strpos( $line, 'Content-Length: ' ) ) {
                $length = (int) substr( $line, 16 );
            } elseif ( 0 === strpos( $line, 'Content-Range: ' ) ) {
                $content_range = substr( $line, 15 );
            }
        }
        return array(
            'X-MainWP-Diag-Build: MWP-2286-5814c3d8',
            'X-MainWP-Diag-Range: ' . $received,
            'X-MainWP-Diag-Size: ' . (int) $file_size,
            'X-MainWP-Diag-Mtime: ' . (int) filemtime( $fullpath ),
            'X-MainWP-Diag-File: ' . hash( 'sha256', basename( $fullpath ) ),
            'X-MainWP-Diag-Status: ' . (int) $range['status'],
            'X-MainWP-Diag-Length: ' . $length,
            'X-MainWP-Diag-Content-Range: ' . $content_range,
        );
    }

    /**
     * Method resolve_download_range()
     *
     * Resolve an HTTP Range header (primary) or a legacy foffset value
     * (fallback for older Dashboards) into the byte window to stream.
     *
     * Only the single-range "bytes=START-END" form is accepted; multi-range
     * and suffix forms are rejected with 416. Values longer than PHP_INT_MAX
     * (19 digits on 64-bit builds) are rejected by string length before
     * casting. NOTE this guard does not help 32-bit PHP: there PHP_INT_MAX is
     * 10 digits, and filesize()/fseek() cannot handle files over 2GB anyway,
     * so on 32-bit builds (PHP_INT_SIZE === 4) range requests whose values
     * exceed the representable size are refused with 416.
     *
     * @param int         $file_size    Size of the file being served.
     * @param string|null $range_header Raw HTTP Range header value, null when absent.
     * @param int         $offset       Legacy foffset value, used only when no Range header is present.
     *
     * @return array{status:int,start:int,end:int} Resolved status (200/206/416) and byte window.
     */
    public function resolve_download_range( $file_size, $range_header, $offset = 0 ) {
        $file_size = (int) $file_size;
        $offset    = (int) $offset;

        // An empty tombstones list is a valid empty 200 only when nothing asked
        // for a byte window; an explicit range or resume offset against zero
        // bytes is unsatisfiable and falls through to the 416 below.
        if ( 0 === $file_size && 0 === $offset && ( null === $range_header || '' === $range_header ) ) {
            return array(
                'status' => 200,
                'start'  => 0,
                'end'    => -1,
            );
        }

        $unsatisfiable = array(
            'status' => 416,
            'start'  => 0,
            'end'    => 0,
        );

        if ( null !== $range_header && '' !== $range_header ) {
            // Single range only - multi-range, suffix and malformed forms are rejected.
            if ( ! preg_match( '/^bytes=(\d+)-(\d*)$/', $range_header, $matches ) ) {
                return $unsatisfiable;
            }
            // Reject values that cannot be represented as an integer on this build
            // instead of letting the cast clamp them silently.
            $int_max_digits = strlen( (string) PHP_INT_MAX );
            foreach ( array( $matches[1], $matches[2] ) as $value ) {
                if ( '' === $value ) {
                    continue;
                }
                if ( strlen( $value ) > $int_max_digits || ( strlen( $value ) === $int_max_digits && strcmp( $value, (string) PHP_INT_MAX ) > 0 ) ) {
                    return $unsatisfiable;
                }
            }
            $range_start = (int) $matches[1];
            $range_end   = ( '' !== $matches[2] ) ? (int) $matches[2] : $file_size - 1;
            if ( $range_end > $file_size - 1 ) {
                $range_end = $file_size - 1; // RFC 7233: clamp an end past EOF.
            }
            if ( $range_start >= $file_size || $range_end < $range_start ) {
                return $unsatisfiable;
            }
            return array(
                'status' => 206,
                'start'  => $range_start,
                'end'    => $range_end,
            );
        }

        // Legacy fallback: old Dashboards send foffset instead of a Range header.
        if ( $offset > 0 ) {
            if ( $offset >= $file_size ) {
                return $unsatisfiable; // No zero-byte responses for a seek past EOF.
            }
            return array(
                'status' => 206,
                'start'  => $offset,
                'end'    => $file_size - 1,
            );
        }

        return array(
            'status' => 200,
            'start'  => 0,
            'end'    => $file_size - 1,
        );
    }

    /**
     * Method get_download_headers()
     *
     * Build the response headers for a download from a resolved range. The
     * Content-Length always matches the number of bytes actually streamed -
     * mismatches are what corrupted resumed downloads historically. Backup
     * artifacts are sensitive, so caching is disabled at browsers, proxies
     * and CDNs.
     *
     * @param string $basename  File name for the Content-Disposition header.
     * @param int    $file_size Size of the file being served.
     * @param array  $range     Resolved range from resolve_download_range().
     *
     * @return string[] Header lines to emit.
     */
    public function get_download_headers( $basename, $file_size, $range ) {
        $file_size = (int) $file_size;
        $headers   = array(
            'Content-Description: File Transfer',
            'Content-Type: application/octet-stream',
            'Content-Disposition: attachment; filename="' . $basename . '"',
            'Accept-Ranges: bytes',
            'Cache-Control: no-store, private, max-age=0',
            'Pragma: no-cache',
            'Expires: 0',
            'X-Content-Type-Options: nosniff',
        );

        if ( 416 === $range['status'] ) {
            $headers[] = 'Content-Range: bytes */' . $file_size;
            return $headers;
        }

        if ( 206 === $range['status'] ) {
            $headers[] = 'Content-Range: bytes ' . $range['start'] . '-' . $range['end'] . '/' . $file_size;
        }
        $headers[] = 'Content-Length: ' . ( 0 === $file_size ? 0 : $range['end'] - $range['start'] + 1 );

        return $headers;
    }

    /**
     * Method readfile_chunked()
     *
     * Stream a file in chunks, starting at $offset, stopping after $length
     * bytes (or at EOF when $length is null). Streaming exactly the declared
     * byte count is what keeps resumed downloads from corrupting.
     *
     * @param string   $filename Backup file name.
     * @param int      $offset Offset value.
     * @param int|null $length Number of bytes to stream, null to stream to EOF.
     *
     * @return bool True on success, false on open/seek failure.
     */
    public function readfile_chunked( $filename, $offset, $length = null ) {
        //phpcs:disable WordPress.WP.AlternativeFunctions
        $chunksize = 65536; // 64KB chunks - balances memory use and request overhead.
        if ( ! is_readable( $filename ) ) {
            return false;
        }
        $handle = fopen( $filename, 'rb' );
        if ( false === $handle ) {
            return false;
        }
        if ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) {
            fclose( $handle );
            return false;
        }
        $remaining = null === $length ? null : (int) $length;
        while ( ! feof( $handle ) ) {
            if ( null !== $remaining ) {
                if ( $remaining <= 0 ) {
                    break;
                }
                $read_size = min( $chunksize, $remaining );
            } else {
                $read_size = $chunksize;
            }
            $buffer = fread( $handle, $read_size );
            if ( false === $buffer || '' === $buffer ) {
                break;
            }
            if ( null !== $remaining ) {
                $remaining -= strlen( $buffer );
            }
            echo $buffer; // phpcs:ignore WordPress.Security.EscapeOutput
            if ( ob_get_length() ) {
                ob_flush();
                flush();
            }
            $buffer = null;
        }
        return fclose( $handle );
        //phpcs:enable WordPress.WP.AlternativeFunctions
    }

    /**
     * Method upload_image()
     *
     * Upload images from the MainWP Dashboard while posting Posts and/or Pages.
     *
     * @param string $img_url Contains image URL.
     * @param array  $img_data Contains image data.
     * @param bool   $check_file_existed Does the file exist? True or false.
     * @param int    $parent_id Attachment parent post ID.
     *
     * @return null NULL
     * @throws MainWP_Exception Error message.
     *
     * @uses \MainWP\Child\MainWP_Helper::get_wp_filesystem()
     * @uses \MainWP\Child\MainWP_Helper::get_class_name()
     */
    public static function upload_image( $img_url, $img_data = array(), $check_file_existed = false, $parent_id = 0 ) { //phpcs:ignore -- NOSONAR - complex.
        if ( ! is_array( $img_data ) ) {
            $img_data = array();
        }

        /**
         * Global variable containing the instance of the (auto-)configured filesystem object after the filesystem "factory" has been run.
         *
         * @global object $wp_filesystem Filesystem object.
         */
        global $wp_filesystem;

        MainWP_Helper::get_wp_filesystem();

        include_once ABSPATH . 'wp-admin/includes/file.php'; // NOSONAR -- WP compatible.
        $upload_dir    = wp_upload_dir();
        $request_args  = static function ( $args, $url ) use ( $img_url ) {
            return $url === $img_url ? self::image_download_request_args( $args, $url ) : $args;
        };
        $safe_ports    = static function ( $ports, $host, $url ) {
            $home_host = wp_parse_url( get_option( 'home' ), PHP_URL_HOST );
            $url_host  = wp_parse_url( $url, PHP_URL_HOST );
            $port      = wp_parse_url( $url, PHP_URL_PORT );
            // Core checks external addresses before asking which ports are allowed.
            if ( $port && is_string( $url_host ) && ( ! is_string( $home_host ) || 0 !== strcasecmp( $home_host, $url_host ) ) ) {
                $ports[] = $port;
            }
            return $ports;
        };
        $external_host = static function ( $external, $host, $url ) {
            // Custom post imports can already have a broader request-wide host filter.
            return self::is_dashboard_image_url( $url );
        };
        $redirect      = static function ( $url, &$headers ) {
            if ( self::is_dashboard_image_url( $url ) ) {
                $args    = self::image_download_request_args( array( 'headers' => $headers ), $url );
                $headers = $args['headers'];
            } else {
                \WP_Http::validate_redirects( $url );
                foreach ( array_keys( $headers ) as $name ) {
                    if ( 0 === strcasecmp( $name, 'Authorization' ) ) {
                        unset( $headers[ $name ] );
                    }
                }
            }
        };
        add_filter( 'http_request_args', $request_args, 99, 2 );
        add_filter( 'http_allowed_safe_ports', $safe_ports, 99, 3 );
        add_filter( 'http_request_host_is_external', $external_host, 99, 3 );
        add_action( 'requests-requests.before_redirect', $redirect, 99, 2 );
        try {
            $temporary_file = download_url( $img_url );
        } finally {
            remove_filter( 'http_request_args', $request_args, 99 );
            remove_filter( 'http_allowed_safe_ports', $safe_ports, 99 );
            remove_filter( 'http_request_host_is_external', $external_host, 99 );
            remove_action( 'requests-requests.before_redirect', $redirect, 99 );
        }

        if ( is_wp_error( $temporary_file ) ) {
            throw new MainWP_Exception( 'Error: ' . esc_html( $temporary_file->get_error_message() ) );
        } else {
            $filename = basename( $img_url );

            $file_ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
            if ( empty( $file_ext ) && ! empty( $img_data['image_url'] ) ) { // to fix for gallery issue.
                $_filename = basename( $img_data['image_url'] );
                $_file_ext = strtolower( pathinfo( $_filename, PATHINFO_EXTENSION ) );
                $filename .= '.' . $_file_ext;
                $img_url   = $img_data['image_url']; // to fix issue create attachment media.
            }

            $local_img_path = $upload_dir['path'] . DIRECTORY_SEPARATOR . $filename;
            $local_img_url  = $upload_dir['url'] . '/' . basename( $local_img_path );

            // to fix issue with recreating new attachment.
            if ( $check_file_existed ) {
                $result = static::check_media_file_existed( $upload_dir, $filename, $temporary_file, $local_img_path, $local_img_url );
                if ( ! empty( $result ) ) {
                    return $result;
                }
            }

            // file exists, do not overwrite, generate unique file name.
            // this may causing of issue incorrect source of image in post content.
            if ( $wp_filesystem->exists( $local_img_path ) ) {
                $local_img_path = dirname( $local_img_path ) . '/' . wp_unique_filename( dirname( $local_img_path ), basename( $local_img_path ) );
                $local_img_url  = $upload_dir['url'] . '/' . basename( $local_img_path );
            }

            if ( static::instance()->check_image_file_name( $local_img_path ) ) {
                $moved = $wp_filesystem->move( $temporary_file, $local_img_path );
                if ( $moved ) {
                    return static::insert_attachment_media( $img_data, $img_url, $parent_id, $local_img_path, $local_img_url );
                }
            }
        }

        if ( $wp_filesystem->exists( $temporary_file ) ) {
            $wp_filesystem->delete( $temporary_file );
        }
        return null;
    }

    /**
     * Retains Dashboard download settings without sending its credentials elsewhere.
     *
     * @param array  $args HTTP request arguments.
     * @param string $url  Image URL.
     * @return array
     */
    private static function image_download_request_args( $args, $url ) {
        if ( self::is_dashboard_image_url( $url ) ) {
            return MainWP_Helper::reject_unsafe_urls( $args );
        }
        // phpcs:disable WordPress.Security.NonceVerification -- Supplied by the authenticated posting request.
        if ( isset( $_POST['sslVerify'] ) && '0' === $_POST['sslVerify'] ) {
            $args['sslverify'] = false;
        }
        // phpcs:enable WordPress.Security.NonceVerification
        return $args;
    }

    /**
     * Matches the connected Dashboard while allowing FORCE_SSL_ADMIN media URLs.
     *
     * @param string $url Image URL.
     * @return bool
     */
    private static function is_dashboard_image_url( $url ) {
        $server = MainWP_Child_Keys_Manager::get_encrypted_option( 'mainwp_child_server' );
        $server = is_string( $server ) ? wp_parse_url( $server ) : false;
        $image  = is_string( $url ) ? wp_parse_url( $url ) : false;
        foreach ( array( $server, $image ) as $parsed ) {
            if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || empty( $parsed['scheme'] ) || ! in_array( strtolower( $parsed['scheme'] ), array( 'http', 'https' ), true ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
                return false;
            }
        }
        if ( 0 !== strcasecmp( $server['host'], $image['host'] ) ) {
            return false;
        }
        // FORCE_SSL_ADMIN can change the scheme and its standard port for media.
        $server_default_port = 'https' === strtolower( $server['scheme'] ) ? 443 : 80;
        $image_default_port  = 'https' === strtolower( $image['scheme'] ) ? 443 : 80;
        $server_port         = isset( $server['port'] ) ? $server['port'] : $server_default_port;
        $image_port          = isset( $image['port'] ) ? $image['port'] : $image_default_port;
        return $server_port === $image_port || ( $server_default_port === $server_port && $image_default_port === $image_port );
    }

    /**
     * Method check_image_file_name()
     *
     * Check if the file image.
     *
     * @param string $filename Contains image (file) name.
     *
     * @return true|false valid name or not.
     */
    public function check_image_file_name( $filename ) {
        if ( validate_file( $filename ) ) {
            return false;
        }

        $allowed_files = array( 'jpg', 'jpeg', 'jpe', 'gif', 'png', 'bmp', 'tif', 'tiff', 'ico', 'avif', 'webp', 'heic' );
        $names         = explode( '.', $filename );
        $file_ext      = strtolower( end( $names ) );
        if ( ! in_array( $file_ext, $allowed_files ) ) {
            return false;
        }

        return true;
    }

    /**
     * Method check_media_file_existed()
     *
     * Check if the media file already exists.
     *
     * @param string   $upload_dir Contains upload directory path.
     * @param string   $filename Contains image (file) name.
     * @param resource $temporary_file Temporary file.
     * @param string   $local_img_path Local media file path.
     * @param string   $local_img_url Local media file URL.
     *
     * @return array Media file ID and URL.
     */
    private static function check_media_file_existed( $upload_dir, $filename, $temporary_file, &$local_img_path, $local_img_url ) { //phpcs:ignore -- NOSONAR - complex.

        /**
         * Global variable containing the instance of the (auto-)configured filesystem object after the filesystem "factory" has been run.
         *
         * @global object $wp_filesystem Filesystem object.
         */
        global $wp_filesystem;

        if ( $wp_filesystem->exists( $local_img_path ) ) {
            if ( filesize( $local_img_path ) === filesize( $temporary_file ) ) {
                $result = static::get_maybe_existed_attached_id( $local_img_url );
                if ( is_array( $result ) ) {
                    $attach = current( $result );
                    if ( is_object( $attach ) ) {
                        if ( $wp_filesystem->exists( $temporary_file ) ) {
                            $wp_filesystem->delete( $temporary_file );
                        }
                        return array(
                            'id'  => $attach->ID,
                            'url' => $local_img_url,
                        );
                    }
                }
            }
        } else {
            $result = static::get_maybe_existed_attached_id( $filename, false );
            if ( is_array( $result ) ) {
                $attach = current( $result );
                if ( is_object( $attach ) ) {
                    $basedir        = $upload_dir['basedir'];
                    $baseurl        = $upload_dir['baseurl'];
                    $local_img_path = str_replace( $baseurl, $basedir, $attach->guid );
                    if ( $wp_filesystem->exists( $local_img_path ) && ( $wp_filesystem->size( $local_img_path ) === $wp_filesystem->size( $temporary_file ) ) ) {
                        if ( $wp_filesystem->exists( $temporary_file ) ) {
                            $wp_filesystem->delete( $temporary_file );
                        }
                        return array(
                            'id'  => $attach->ID,
                            'url' => $attach->guid,
                        );
                    }
                }
            }
        }
    }

    /**
     * Method insert_attachment_media()
     *
     * Insterd attachment media.
     *
     * @param array  $img_data Array containing image data.
     * @param string $img_url Contains the media file URL.
     * @param int    $parent_id Attachment parent post ID.
     * @param string $local_img_path Contains the local media file path.
     * @param string $local_img_url Contains the local media file URL.
     *
     * @return array Media file ID and URL.
     */
    private static function insert_attachment_media( $img_data, $img_url, $parent_id, $local_img_path, $local_img_url ) {

        $wp_filetype = wp_check_filetype( basename( $img_url ), null ); // Get the filetype to set the mimetype.
        $attachment  = array(
            'post_mime_type' => $wp_filetype['type'],
            'post_title'     => isset( $img_data['title'] ) && ! empty( $img_data['title'] ) ? htmlspecialchars( $img_data['title'] ) : preg_replace( '/\.[^.]+$/', '', basename( $img_url ) ),
            'post_content'   => isset( $img_data['description'] ) && ! empty( $img_data['description'] ) ? $img_data['description'] : '',
            'post_excerpt'   => isset( $img_data['caption'] ) && ! empty( $img_data['caption'] ) ? static::esc_content( $img_data['caption'], 'mixed' ) : '',
            'post_status'    => 'inherit',
            'guid'           => $local_img_url,
        );

        // for post attachments, thumbnail.
        if ( $parent_id ) {
            $attachment['post_parent'] = $parent_id;
        }

        $attach_id = wp_insert_attachment( $attachment, $local_img_path ); // Insert the image in the database.
        require_once ABSPATH . 'wp-admin/includes/image.php'; // NOSONAR - WP compatible.
        $attach_data = wp_generate_attachment_metadata( $attach_id, $local_img_path );
        wp_update_attachment_metadata( $attach_id, $attach_data ); // Update generated metadata.
        if ( isset( $img_data['alt'] ) && ! empty( $img_data['alt'] ) ) {
            update_post_meta( $attach_id, '_wp_attachment_image_alt', $img_data['alt'] );
        }
        return array(
            'id'  => $attach_id,
            'url' => $local_img_url,
        );
    }

    /**
     * Method get_maybe_existed_attached_id()
     *
     * If the media file exists, get the attachment ID.
     *
     * @param string $filename Contains the media file name.
     * @param bool   $full_guid Full global unique identifier.
     *
     * @return int Attachment ID.
     */
    public static function get_maybe_existed_attached_id( $filename, $full_guid = true ) {

        /**
         * Object, providing access to the WordPress database.
         *
         * @global $wpdb WordPress Database instance.
         */
        global $wpdb;

        // Generate a unique cache key from parameters.
        $cache_key = 'attachment_' . md5( $filename . '|' . (int) $full_guid ); //phpcs:ignore --NOSONAR --safe for key.

        // Check cache first.
        $cached = wp_cache_get( $cache_key, 'mainwp_utility_attachments' );
        if ( false !== $cached ) {
            return $cached;
        }

        if ( $full_guid ) {
            $result = $wpdb->get_results( $wpdb->prepare( "SELECT ID,guid FROM $wpdb->posts WHERE post_type = 'attachment' AND guid = %s", $filename ) ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query required for attachment lookup; results cached for 1 hour to improve performance.
        } else {
            $result = $wpdb->get_results( $wpdb->prepare( "SELECT ID,guid FROM $wpdb->posts WHERE post_type = 'attachment' AND guid LIKE %s", '%/' . $wpdb->esc_like( $filename ) ) ); //phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query required for attachment lookup; results cached for 1 hour to improve performance.
        }

        // Cache the result for 1 hour.
        wp_cache_set( $cache_key, $result, 'mainwp_utility_attachments', 3600 );

        return $result;
    }

    /**
     * Method fetch_url()
     *
     * Fire off the m_fetch_url() to execute communication with the MainWP Dashboard.
     *
     * @param string $url Contains the URL.
     * @param array  $postdata Array containg the post request information.
     *
     * @throws string $e Error message.
     */
    public static function fetch_url( $url, $postdata ) {
        try {
            $tmpUrl = $url;
            if ( '/' !== substr( $tmpUrl, - 1 ) ) {
                $tmpUrl .= '/';
            }

            return static::m_fetch_url( $tmpUrl . 'wp-admin/', $postdata );
        } catch ( MainWP_Exception $e ) {
            try {
                return static::m_fetch_url( $url, $postdata );
            } catch ( MainWP_Exception $ex ) {
                throw $e;
            }
        }
    }

    /**
     * Method fetch_url()
     *
     * Execute communication with the MainWP Dashboard.
     *
     * @param string $url Contains the URL.
     * @param array  $postdata Array containg the post request information.
     *
     * @throws MainWP_Exception Error message.
     *
     * @uses \MainWP\Child\MainWP_Child::$version
     */
    public static function m_fetch_url( $url, $postdata ) {
        $agent = 'Mozilla/5.0 (compatible; MainWP-Child/' . MainWP_Child::$version . '; +http://mainwp.com)';

        if ( ! is_array( $postdata ) ) {
            $postdata = array();
        }

        // phpcs:disable WordPress.WP.AlternativeFunctions -- Custom functions required to achieve desired results, pull request solutions appreciated.
        $ch = curl_init();
        curl_setopt( $ch, CURLOPT_URL, $url );
        curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
        curl_setopt( $ch, CURLOPT_POST, true );
        curl_setopt( $ch, CURLOPT_POSTFIELDS, $postdata );
        curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 10 );
        curl_setopt( $ch, CURLOPT_USERAGENT, $agent );
        $data        = curl_exec( $ch );
        $http_status = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        $err         = curl_error( $ch );
        if ( 'resource' === gettype( $ch ) ) {
            curl_close( $ch );
        }

        if ( ( false === $data ) && ( 0 === (int) $http_status ) ) {
            throw new MainWP_Exception( 'Http Error: ' . esc_html( $err ) );
        } elseif ( preg_match( '/<mainwp>(.*)<\/mainwp>/', $data, $results ) > 0 ) {
            $result      = $results[1];
            $result_base = base64_decode( $result ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- base64_encode function is used for backwards compatibility.
            return json_decode( $result_base, true );
        } elseif ( '' === $data ) {
            throw new MainWP_Exception( esc_html__( 'Something went wrong while contacting the child site. Please check if there is an error on the child site. This error could also be caused by trying to clone or restore a site to large for your server settings.', 'mainwp-child' ) );
        } else {
            throw new MainWP_Exception( esc_html__( 'Child plugin is disabled or the security key is incorrect. Please resync with your main installation.', 'mainwp-child' ) );
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions
    }

    /**
     * Method validate_mainwp_dir()
     *
     * Check if the /mainwp/ directory is writable.
     *
     * @return bool $done Is the /mainwp/ directory writable? True or false.
     *
     * @uses \MainWP\Child\MainWP_Helper::get_mainwp_dir()
     * @uses \MainWP\Child\MainWP_Helper::get_wp_filesystem()
     * @uses \MainWP\Child\MainWP_Helper::check_dir()
     */
    public static function validate_mainwp_dir() {
        $done = false;
        try {
            $dir = MainWP_Helper::get_mainwp_dir();
        } catch ( MainWP_Exception $e ) {
            return false;
        }
        $dir = $dir[0];
        if ( MainWP_Helper::get_wp_filesystem() ) {

            /**
             * Global variable containing the instance of the (auto-)configured filesystem object after the filesystem "factory" has been run.
             *
             * @global object $wp_filesystem Filesystem object.
             */
            global $wp_filesystem;

            try {
                MainWP_Helper::check_dir( $dir, false );
            } catch ( MainWP_Exception $e ) {
                // ok!
            }
            if ( ! empty( $wp_filesystem ) && $wp_filesystem->is_writable( $dir ) ) {
                $done = true;
            }
        }

        //phpcs:disable WordPress.WP.AlternativeFunctions -- System functions required to achieve desired results, pull request solutions appreciated.
        if ( ! $done ) {
            if ( ! file_exists( $dir ) ) {
                mkdirs( $dir );
            }
            if ( is_writable( $dir ) ) {
                $done = true;
            }
        }
        //phpcs:enable WordPress.WP.AlternativeFunctions

        return $done;
    }

    /**
     * Method close_connection()
     *
     * Close connection.
     *
     * @param array $val Array containing connection information.
     * @param bool  $http2 http connection close.
     */
    public static function close_connection( $val = null, $http2 = false ) {

        $output = '<mainwp>' . base64_encode( wp_json_encode( $val ) ) . '</mainwp>'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

        // Clean any pre-existing buffers so we have total control over Content-Length.
        while ( ob_get_level() > 0 ) {
            ob_end_clean();
        }

        // Start a fresh buffer for our output.
        ob_start();
        echo $output; // phpcs:ignore WordPress.Security.EscapeOutput

        // Set headers if not already sent.
        if ( ! $http2 && ! headers_sent() ) {
            header( 'Content-Length: ' . ob_get_length() );
            header( 'Connection: close' );
            header( 'Content-Encoding: none' );
        }

        if ( session_id() ) {
            session_write_close();
        }

        // Flush our specific output buffer to the client.
        if ( ob_get_length() ) {
            ob_end_flush();
        }

        if ( function_exists( 'fastcgi_finish_request' ) ) {
            fastcgi_finish_request();
        } else {
            flush();
        }

        ignore_user_abort( true );
    }

    /**
     * Simulates an authenticated admin visit to execute an internal GET request.
     *
     * Generates temporary admin session cookies to perform an authenticated internal
     * GET request via `wp_remote_get()`.
     *
     * @since 6.2
     *
     * @param array  $target_path Target path.
     * @param array  $get_args Payload args.
     * @param string $perform Perform action.
     * @param string $type Action type.
     *
     * @return mixed|array {
     *     Result array indicating request success or failure state.
     *
     *     @type int    $success 1 on success.
     *     @type string $error   Error message describing what failed.
     *     @type string $content Raw HTML or JSON body returned by the target URL.
     * }
     */
    public function simulate_admin_visit( $target_path, $get_args, $perform, $type = 'plugin' ) { // phpcs:ignore -- NOSONAR - complex.

        if ( empty( $target_path ) || ! is_string( $target_path ) || strlen( $target_path ) < 2 ) {
            return array( 'error' => __( 'Missing or invalid url', 'mainwp-child' ) );
        }

        // Sanitize relative path safely.
        $path = ltrim( sanitize_text_field( $target_path ), '/' );

        // Generate Auth Cookies for Current Admin.
        $current_user = wp_get_current_user();
        $expiration   = time() + 3600; // 1 hour.
        $manager      = \WP_Session_Tokens::get_instance( $current_user->ID );
        $token        = $manager->create( $expiration );

        $secure           = is_ssl();
        $auth_cookie_name = $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE;
        $scheme           = $secure ? 'secure_auth' : 'auth';

        $auth_cookie      = wp_generate_auth_cookie( $current_user->ID, $expiration, $scheme, $token );
        $logged_in_cookie = wp_generate_auth_cookie( $current_user->ID, $expiration, 'logged_in', $token );

        // Configure Request Arguments for GET.
        $request_args = array(
            'redirection' => 5,
            'decompress'  => false,
            'timeout'     => 60,
            'cookies'     => array(
                new \WP_Http_Cookie(
                    array(
                        'name'  => $auth_cookie_name,
                        'value' => $auth_cookie,
                    )
                ),
                new \WP_Http_Cookie(
                    array(
                        'name'  => LOGGED_IN_COOKIE,
                        'value' => $logged_in_cookie,
                    )
                ),
            ),
        );

        if ( 'premium_update' === $perform ) {
            $request_args['timeout'] = 600;
        }

        // Build Final Target URL.
        $full_url = add_query_arg( $get_args, admin_url( '/' . $path ) );

        // The request timeout issue requires separate locks for the simulated visit and plugin update,
        // plus a shared gate lock to prevent race conditions when acquiring them.

        $update_lock_key = 'mainwp_child:mainwp_child_premium_update_lock';

        $locked         = false;
        $gate_locked    = false;
        $visit_lock_key = 'mainwp_child:mainwp_child_premium_update_visit_lock';
        $gate_lock_key  = 'mainwp_child:mainwp_child_premium_update_gate_lock';

        try {
            if ( 'plugin' === $type ) {

                $gate_locked = MainWP_Child_Updates::acquire_premium_update_visit_lock( $gate_lock_key );
                if ( ! $gate_locked ) {
                    return array( 'error' => MainWP_Child_Updates::premium_update_locked_error( false ) );
                }

                $is_locked = MainWP_Child_Updates::is_premium_update_locked( $update_lock_key );
                // If it IS locked, bail out with the error message.
                if ( $is_locked ) {
                    return array( 'error' => MainWP_Child_Updates::premium_update_locked_error( false ) );
                }

                $locked = MainWP_Child_Updates::acquire_premium_update_visit_lock( $visit_lock_key );
                if ( ! $locked ) {
                    return array( 'error' => MainWP_Child_Updates::premium_update_locked_error( false ) );
                }

                if ( $gate_locked ) {
                    $gate_locked = false;
                    MainWP_Child_Updates::release_premium_update_visit_lock( $gate_lock_key );
                }
            }
            add_filter( 'http_request_args', array( MainWP_Helper::get_class_name(), 'reject_unsafe_urls_child' ), 99, 2 );
            try {
                // Execute the synchronous request, including plugins.php inspection.
                $response = wp_remote_get( $full_url, $request_args );
            } finally {
                remove_filter(
                    'http_request_args',
                    array( MainWP_Helper::get_class_name(), 'reject_unsafe_urls_child' ),
                    99,
                    2
                );
            }
        } finally {
            if ( $locked ) {
                MainWP_Child_Updates::release_premium_update_visit_lock( $visit_lock_key );
            }
            if ( $gate_locked ) {
                MainWP_Child_Updates::release_premium_update_visit_lock( $gate_lock_key );
            }
        }

        if ( 'premium_update' === $perform && is_wp_error( $response ) ) {
            return array(
                'status'         => 'failed',
                'error'          => esc_html__( 'Premium update request failed. Please try again later.', 'mainwp-child' ),
                'error_code'     => 'PREMIUM_ACTION_FAILED',
                'rep_error'      => $response->get_error_message(),
                'rep_error_code' => $response->get_error_code(),
            );
        }

        $body = wp_remote_retrieve_body( $response );

        if ( preg_match( '/<mainwp>.*?<\/mainwp>/s', $body, $matches ) ) {
            return array(
                'success'          => 1,
                'updates_response' => $matches[0],
            );
        }

        $http_code = wp_remote_retrieve_response_code( $response );
        return array(
            'http_code' => $http_code,
            'error'     => esc_html__( 'Premium update request failed. Please try again later.', 'mainwp-child' ),
        );
    }

    /**
     * Method send_maintenance_alert()
     *
     * MainWP Maintenance Extension feature to send email notification for 404 (Page not found) errors.
     */
    public function send_maintenance_alert() {
        if ( ! is_404() ) {
            return;
        }

        if ( 1 !== (int) get_option( 'mainwp_maintenance_opt_alert_404' ) ) {
            return;
        }

        $email = get_option( 'mainwp_maintenance_opt_alert_404_email' );

        if ( empty( $email ) || ! preg_match( '/^[A-Z0-9_.+-]+@[A-Z0-9-]+\.[A-Z0-9-.]+$/is', $email ) ) {
            return;
        }

        // set status.
        header( 'HTTP/1.1 404 Not Found' );
        header( 'Status: 404 Not Found' );

        // site info.
        $blog = get_bloginfo( 'name' );
        $site = get_bloginfo( 'url' ) . '/';

        // referrer.
        $referer = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : 'undefined';

        $protocol = isset( $_SERVER['HTTPS'] ) && strcasecmp( sanitize_text_field( wp_unslash( $_SERVER['HTTPS'] ) ), 'off' ) ? 'https://' : 'http://';
        // request URI.
        $request = isset( $_SERVER['REQUEST_URI'] ) && isset( $_SERVER['HTTP_HOST'] ) ? $protocol . esc_url_raw( wp_unslash( $_SERVER['HTTP_HOST'] ) . wp_strip_all_tags( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : 'undefined';

        // query string.
        $string = isset( $_SERVER['QUERY_STRING'] ) ? sanitize_text_field( wp_strip_all_tags( wp_unslash( $_SERVER['QUERY_STRING'] ) ) ) : 'undefined';
        // IP address.
        $address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_strip_all_tags( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : 'undefined';

        // user agent.
        $agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_strip_all_tags( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : 'undefined';

        // identity.
        $remote = isset( $_SERVER['REMOTE_IDENT'] ) ? sanitize_text_field( wp_strip_all_tags( wp_unslash( $_SERVER['REMOTE_IDENT'] ) ) ) : 'undefined';

        // log time.
        $time = sanitize_text_field( wp_unslash( date( 'F jS Y, h:ia', time() ) ) ); // phpcs:ignore -- Use local time to achieve desired results, pull request solutions appreciated.

        $mail = '<div>404 alert</div><div></div>' .
                '<div>TIME: ' . $time . '</div>' .
                '<div>*404: ' . $request . '</div>' .
                '<div>SITE: ' . $site . '</div>' .
                '<div>REFERRER: ' . $referer . '</div>' .
                '<div>QUERY STRING: ' . $string . '</div>' .
                '<div>REMOTE ADDRESS: ' . $address . '</div>' .
                '<div>REMOTE IDENTITY: ' . $remote . '</div>' .
                '<div>USER AGENT: ' . $agent . '</div>';
        $this->send_wp_mail(
            $email,
            'MainWP - 404 Alert: ' . $blog,
            MainWP_Child_Format::format_email( $mail ),
            array(
                'content-type: text/html',
            )
        );
    }

    /**
     * Send support email.
     *
     * @return bool Return TRUE on success FALSE on failure.
     *
     * @uses \MainWP\Child\MainWP_Child_Branding::get_branding_options()
     */
    public function send_support_mail() {
        // phpcs:disable WordPress.Security.NonceVerification
        $opts    = MainWP_Child_Branding::instance()->get_branding_options();
        $email   = $opts['support_email'];
        $sub     = isset( $_POST['mainwp_branding_contact_message_subject'] ) ? wp_kses_post( nl2br( stripslashes( wp_unslash( $_POST['mainwp_branding_contact_message_subject'] ) ) ) ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $from    = isset( $_POST['mainwp_branding_contact_send_from'] ) ? trim( wp_unslash( $_POST['mainwp_branding_contact_send_from'] ) ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $subject = ! empty( $sub ) ? $sub : 'MainWP - Support Contact';
        $content = isset( $_POST['mainwp_branding_contact_message_content'] ) ? wp_kses_post( nl2br( stripslashes( wp_unslash( $_POST['mainwp_branding_contact_message_content'] ) ) ) ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $mail    = '';
        $headers = '';

        $from_page = isset( $_POST['mainwp_branding_send_from_page'] ) ? wp_unslash( $_POST['mainwp_branding_send_from_page'] ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

        if ( ! empty( $_POST['mainwp_branding_contact_message_content'] ) && ! empty( $email ) ) {

            /**
             * Current user global.
             *
             * @global string
             */
            global $current_user;

            $headers .= "Content-Type: text/html;charset=utf-8\r\n";
            if ( ! empty( $from ) ) {
                $headers .= 'From: "' . $from . '" <' . $from . ">\r\n";
            }

            $headers = apply_filters( 'mainwp_child_contact_support_mail_headers', $headers, $email, $from );

            $mail .= "<p>Support Email from: <a href='" . site_url() . "'>" . site_url() . "</a></p>\r\n\r\n";
            $mail .= '<p>Sent from WordPress page: ' . ( ! empty( $from_page ) ? "<a href='" . esc_url( $from_page ) . "'>" . esc_url( $from_page ) . "</a></p>\r\n\r\n" : '' );
            $mail .= '<p>Client Email: ' . $current_user->user_email . " </p>\r\n\r\n";
            $mail .= "<p>Support Text:</p>\r\n\r\n";
            $mail .= '<p>' . $content . "</p>\r\n\r\n";

            if ( ! empty( $from ) ) {
                $this->mail_from = $from;
            }

            add_filter( 'wp_mail_from', array( &$this, 'hook_wp_mail_from' ), 99 ); // to fix.
            $this->send_wp_mail( $email, $subject, $mail, $headers );
            remove_filter( 'wp_mail_from', array( &$this, 'hook_wp_mail_from' ), 99 );

            return true;
        }
        // phpcs:enable WordPress.Security.NonceVerification
        return false;
    }

    /**
     * Method hook_wp_mail_from()
     *
     * Hook hook_wp_mail.
     *
     * @param mixed $from_name From email.
     *
     * @return mixed $from_name From email.
     */
    public function hook_wp_mail_from( $from_name ) {
        if ( ! empty( $from_name ) && ! empty( $this->mail_from ) ) {
            $from_name = $this->mail_from;
        }
        return $from_name;
    }

    /**
     * Method create_nonce_without_session()
     *
     * Create nonce without session.
     *
     * @param mixed $action Action to perform.
     *
     * @return string Custom nonce.
     */
    public static function create_nonce_without_session( $action = - 1 ) {
        $user = wp_get_current_user();
        $uid  = (int) $user->ID;
        if ( ! $uid ) {
            $uid = apply_filters( 'nonce_user_logged_out', $uid, $action );
        }

        $i = wp_nonce_tick();

        return substr( wp_hash( $i . '|' . $action . '|' . $uid, 'nonce' ), - 12, 10 );
    }


    /**
     * Method verify_nonce_without_session()
     *
     * Verify nonce without session.
     *
     * @param string $nonce Nonce to verify.
     * @param mixed  $action Action to perform.
     *
     * @return mixed If verified return 1 or 2, if not return false.
     */
    public static function verify_nonce_without_session( $nonce, $action = - 1 ) { //phpcs:ignore -- NOSONAR - multi return.
        $nonce = (string) $nonce;
        $user  = wp_get_current_user();
        $uid   = (int) $user->ID;
        if ( ! $uid ) {
            $uid = apply_filters( 'nonce_user_logged_out', $uid, $action );
        }

        if ( empty( $nonce ) ) {
            return false;
        }

        $i = wp_nonce_tick();

        $expected = substr( wp_hash( $i . '|' . $action . '|' . $uid, 'nonce' ), - 12, 10 );
        if ( hash_equals( $expected, $nonce ) ) {
            return 1;
        }

        $expected = substr( wp_hash( ( $i - 1 ) . '|' . $action . '|' . $uid, 'nonce' ), - 12, 10 );
        if ( hash_equals( $expected, $nonce ) ) {
            return 2;
        }

        return false;
    }


    /**
     * Method hook_get_ping_nonce()
     *
     * Get mainwp ping nonce.
     *
     * @return string nonce.
     */
    public static function hook_get_ping_nonce() {
        return get_option( 'mainwp_child_pingnonce' );
    }

    /**
     * Method hook_create_nonce_action()
     *
     * Create nonce without session and user id.
     *
     * @param bool  $false_value Boolean value, it should always be FALSE.
     * @param mixed $action Action to perform.
     *
     * @return string Custom nonce.
     */
    public static function hook_create_nonce_action( $false_value, $action = - 1 ) {
        unset( $false_value );
        $data = array(
            'action' => $action,
            'nonce'  => static::create_nonce_action( $action ),
        );
        return rawurlencode( wp_json_encode( $data ) );
    }

    /**
     * Method create_nonce_action()
     *
     * Create nonce without session and user id.
     *
     * @param mixed $action Action to perform.
     *
     * @return string Custom nonce.
     */
    public static function create_nonce_action( $action = - 1 ) {
        $i = wp_nonce_tick();
        return substr( wp_hash( $i . '|' . $action, 'nonce' ), - 12, 10 );
    }


    /**
     * Method hook_verify_authed_action_nonce()
     *
     * Verify nonce without session and user id.
     *
     * @param bool   $false_value Boolean value, it should always be FALSE.
     * @param string $act_nonce Nonce action to verify.
     *
     * @return mixed If verified return 1 or 2, if not return false.
     */
    public static function hook_verify_authed_action_nonce( $false_value, $act_nonce = '' ) {
        unset( $false_value );
        return static::verify_action_nonce( $act_nonce );
    }

    /**
     * Method verify_action_nonce()
     *
     * Verify nonce without session and user id.
     *
     * @param string $act_nonce Nonce action to verify.
     *
     * @return mixed If verified return 1 or 2, if not return false.
     */
    public static function verify_action_nonce( $act_nonce = '' ) { //phpcs:ignore -- NOSONAR - multi return.

        if ( empty( $act_nonce ) || ! is_string( $act_nonce ) ) {
            return false;
        }

        if ( false !== stripos( $act_nonce, '\\\\\\' ) ) { // find "\\\" if existed.
            $act_nonce = wp_unslash( $act_nonce ); // unslash twice.
        }
        $data = rawurldecode( wp_unslash( $act_nonce ) );

        if ( empty( $data ) || ! is_string( $data ) ) {
            return false;
        }

        $data = json_decode( $data, true );

        if ( ! is_array( $data ) || empty( $data['action'] ) || empty( $data['nonce'] ) ) {
            return false;
        }

        return static::verify_authed_nonce( $data['nonce'], $data['action'] );
    }

    /**
     * Method verify_authed_nonce()
     *
     * Verify nonce without session and user id.
     *
     * @param string $nonce Nonce to verify.
     * @param mixed  $action Action to perform.
     *
     * @return mixed If verified return 1 or 2, if not return false.
     */
    public static function verify_authed_nonce( $nonce, $action = - 1 ) { //phpcs:ignore -- NOSONAR - multi return.
        $nonce = (string) $nonce;

        if ( empty( $nonce ) ) {
            return false;
        }

        $user = wp_get_current_user();
        $uid  = (int) $user->ID;
        if ( ! $uid ) {
            return false;
        }

        $i = wp_nonce_tick();

        $expected = substr( wp_hash( $i . '|' . $action, 'nonce' ), - 12, 10 );
        if ( hash_equals( $expected, $nonce ) ) {
            return 1;
        }

        $expected = substr( wp_hash( ( $i - 1 ) . '|' . $action, 'nonce' ), - 12, 10 );
        if ( hash_equals( $expected, $nonce ) ) {
            return 2;
        }
        return false;
    }

    /**
     * Method update_lasttime_backup()
     *
     * Update the last backup timestap.
     *
     * @param string $by Selected backup system.
     * @param string $time Time of the backup exacution.
     *
     * @return bool true|false If updated, return true, if the last backup time not updated, return false.
     */
    public static function update_lasttime_backup( $by, $time ) {
        $backup_by = array( 'backupbuddy', 'backupwordpress', 'backwpup', 'updraftplus', 'wptimecapsule', 'wpvivid' );
        if ( ! in_array( $by, $backup_by ) ) {
            return false;
        }

        $lasttime = get_option( 'mainwp_lasttime_backup_' . $by );
        if ( $time > $lasttime ) {
            update_option( 'mainwp_lasttime_backup_' . $by, $time );
        }

        return true;
    }

    /**
     * Method get_lasttime_backup()
     *
     * Get the last backup timestap.
     *
     * @param string $by Selected backup system.
     *
     * @return mixed If activated any of the supported backup systems, return the last backup timestamp.
     */
    public static function get_lasttime_backup( $by ) { // phpcs:ignore -- NOSONAR - required to achieve desired results, pull request solutions appreciated.
        if ( 'backupwp' === $by ) {
            $by = 'backupwordpress';
        }

        $activated = true;
        switch ( $by ) {
            case 'backupbuddy':
                if ( ! is_plugin_active( 'backupbuddy/backupbuddy.php' ) && ! is_plugin_active( 'Backupbuddy/backupbuddy.php' ) ) {
                    $activated = false;
                }
                break;
            case 'backupwordpress':
                if ( ! is_plugin_active( 'backupwordpress/backupwordpress.php' ) ) {
                    $activated = false;
                }
                break;
            case 'backwpup':
                if ( ! is_plugin_active( 'backwpup/backwpup.php' ) && ! is_plugin_active( 'backwpup-pro/backwpup.php' ) ) {
                    $activated = false;
                }
                break;
            case 'updraftplus':
                if ( ! is_plugin_active( 'updraftplus/updraftplus.php' ) ) {
                    $activated = false;
                }
                break;
            case 'wptimecapsule':
                if ( ! is_plugin_active( 'wp-time-capsule/wp-time-capsule.php' ) ) {
                    $activated = false;
                }
                break;
            case 'wpvivid':
                if ( ! is_plugin_active( 'wpvivid-backuprestore/wpvivid-backuprestore.php' ) ) {
                    $activated = false;
                }
                break;
            default:
                $activated = false;
                break;
        }

        if ( ! $activated ) {
            return false;
        }

        $lasttime = get_option( 'mainwp_lasttime_backup_' . $by, 0 );
        if ( 'updraftplus' === $by && empty( $lasttime ) && class_exists( '\UpdraftPlus_Options' ) ) {
            $backup = \UpdraftPlus_Options::get_updraft_option( 'updraft_last_backup' );
            // Rescanned archive history alone does not establish a successful backup.
            if ( is_array( $backup ) && ! empty( $backup['success'] ) && isset( $backup['backup_time'] ) && is_numeric( $backup['backup_time'] ) ) {
                $backup_time = (int) $backup['backup_time'];
                if ( $backup_time > 0 && $backup_time <= time() ) {
                    static::update_lasttime_backup( $by, $backup_time );
                    $lasttime = get_option( 'mainwp_lasttime_backup_' . $by, 0 );
                }
            }
        }

        return $lasttime;
    }

    /**
     * Return the stable identity used by Reports to de-duplicate a backup.
     *
     * @param string $provider Backup provider slug.
     * @param mixed  ...$parts Provider-specific identity parts.
     * @return string
     */
    public static function backup_fingerprint( $provider, ...$parts ) {
        $parts = array_map( 'strval', $parts );
        return sanitize_key( $provider ) . ':' . implode( ':', array_map( 'sanitize_text_field', $parts ) );
    }

    /**
     * Check the Reports fingerprint registry without writing to mainwp_stream.
     *
     * @param string $fingerprint Backup fingerprint.
     * @return bool
     */
    public static function backup_fingerprint_logged( $fingerprint ) {
        if ( class_exists( '\WP_MainWP_Stream\Connector_MainWP_Backups' ) && method_exists( '\WP_MainWP_Stream\Connector_MainWP_Backups', 'was_fingerprint_logged' ) ) {
            return \WP_MainWP_Stream\Connector_MainWP_Backups::was_fingerprint_logged( $fingerprint );
        }

        // Fallback to the legacy option-based registry.
        return true;
    }

    /**
     * Method remove_filters_by_hook_name()
     *
     * Remove filters with method name.
     *
     * @param string $hook_name   Contains the hook name.
     * @param int    $priority    Contains the priority value.
     *
     * @return bool Return false if filtr is not set.
     */
    public static function remove_filters_by_hook_name( $hook_name = '', $priority = 0 ) {

        /**
         * WordPress filter array.
         *
         * @global array $wp_filter WordPress filter array.
         */
        global $wp_filter;

        // Take only filters on right hook name and priority.
        if ( ! isset( $wp_filter[ $hook_name ][ $priority ] ) || ! is_array( $wp_filter[ $hook_name ][ $priority ] ) ) {
            return false;
        }
        // Loop on filters registered.
        foreach ( (array) $wp_filter[ $hook_name ][ $priority ] as $unique_id => $filter_array ) {
            // Test if filter is an object (suppoted object only).
            if ( isset( $filter_array['function'] ) && is_object( $filter_array['function'] ) ) {
                // Test for WordPress >= 4.7 WP_Hook class.
                if ( is_a( $wp_filter[ $hook_name ], 'WP_Hook' ) ) {
                    unset( $wp_filter[ $hook_name ]->callbacks[ $priority ][ $unique_id ] );
                } else {
                    unset( $wp_filter[ $hook_name ][ $priority ][ $unique_id ] );
                }
            }
        }
        return false;
    }

    /**
     * Get an array of user roles
     *
     * @return array
     */
    public function get_roles() {
        $wp_roles = new \WP_Roles();
        $roles    = array();

        foreach ( $wp_roles->get_names() as $role => $label ) {
            if ( is_string( $label ) ) {
                $roles[ $role ] = translate_user_role( $label );
            }
        }

        return $roles;
    }

    /**
     * Method maybe_base64_decode()
     *
     * Maybe base64 decode string.
     *
     * @param string $str input string.
     *
     * @return string $decoded Maybe base64 decode string.
     */
    public function maybe_base64_decode( $str ) {
        $decoded = base64_decode( $str ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Required for backwards compatibility.
        $Str1    = preg_replace( '/[\x00-\x1F\x7F-\xFF]/', '', $decoded );
        if ( $Str1 !== $decoded || '' === $Str1 ) {
            return $str;
        }
        return $decoded;
    }


    /**
     * Method esc_content()
     *
     * Escape content,
     * allowed content (a,href,title,br,em,strong,p,hr,ul,ol,li,h1,h2 ... ).
     *
     * @param mixed  $content Content to escape.
     * @param string $type Type of content. Default = note.
     * @param mixed  $more_allowed input allowed tags - options.
     *
     * @return string Filtered content containing only the allowed HTML.
     */
    public static function esc_content( $content, $type = 'note', $more_allowed = array() ) {
        if ( ! is_string( $content ) ) {
            return $content;
        }

        if ( 'note' === $type ) {

            $allowed_html = array(
                'a'      => array(
                    'href'  => array(),
                    'title' => array(),
                ),
                'br'     => array(),
                'em'     => array(),
                'strong' => array(),
                'p'      => array(),
                'hr'     => array(),
                'ul'     => array(),
                'ol'     => array(),
                'li'     => array(),
                'h1'     => array(),
                'h2'     => array(),
            );

            if ( is_array( $more_allowed ) && ! empty( $more_allowed ) ) {
                $allowed_html = array_merge( $allowed_html, $more_allowed );
            }

            $content = wp_kses( $content, $allowed_html );

        } elseif ( 'mixed' === $type ) {

            $allowed_html = array(
                'a'      => array(
                    'href'    => array(),
                    'title'   => array(),
                    'class'   => array(),
                    'onclick' => array(),
                ),
                'img'    => array(
                    'src'     => array(),
                    'title'   => array(),
                    'class'   => array(),
                    'onclick' => array(),
                    'alt'     => array(),
                    'width'   => array(),
                    'height'  => array(),
                    'sizes'   => array(),
                    'srcset'  => array(),
                    'usemap'  => array(),
                ),
                'br'     => array(),
                'em'     => array(),
                'strong' => array(),
                'p'      => array(),
                'hr'     => array(),
                'ul'     => array(
                    'style' => array(),
                ),
                'ol'     => array(),
                'li'     => array(),
                'h1'     => array(),
                'h2'     => array(),
                'head'   => array(),
                'html'   => array(
                    'lang' => array(),
                ),
                'meta'   => array(
                    'name'       => array(),
                    'http-equiv' => array(),
                    'content'    => array(),
                    'charset'    => array(),
                ),
                'title'  => array(),
                'body'   => array(
                    'style' => array(),
                ),
                'span'   => array(
                    'id'    => array(),
                    'style' => array(),
                    'class' => array(),
                ),
                'form'   => array(
                    'id'       => array(),
                    'method'   => array(),
                    'action'   => array(),
                    'onsubmit' => array(),
                ),
                'table'  => array(
                    'class' => array(),
                ),
                'thead'  => array(
                    'class' => array(),
                ),
                'tbody'  => array(
                    'class' => array(),
                ),
                'tr'     => array(
                    'id' => array(),
                ),
                'td'     => array(
                    'class' => array(),
                ),
                'div'    => array(
                    'id'    => array(),
                    'style' => array(),
                    'class' => array(),
                ),
                'input'  => array(
                    'type'    => array(),
                    'name'    => array(),
                    'class'   => array(),
                    'value'   => array(),
                    'onclick' => array(),
                ),
                'button' => array(
                    'type'    => array(),
                    'name'    => array(),
                    'value'   => array(),
                    'class'   => array(),
                    'title'   => array(),
                    'onclick' => array(),
                ),
            );

            if ( is_array( $more_allowed ) && ! empty( $more_allowed ) ) {
                $allowed_html = array_merge( $allowed_html, $more_allowed );
            }

            $content = wp_kses( $content, $allowed_html );
        } else {
            $content = wp_kses_post( $content );
        }

        return $content;
    }

    /**
     * Encrypt or Decrypt.
     *
     * @param string $str  String input.
     * @param bool   $encrypt True to encrypt, FAlSE to decrypt.
     *
     * @return string Encrypted string.
     */
    public static function encrypt_decrypt( $str, $encrypt = true ) {
        $pass = wp_salt( 'auth' );
        if ( $encrypt ) {
            $pass = str_split( str_pad( '', strlen( $str ), $pass, STR_PAD_RIGHT ) );
            $stra = str_split( $str );
            foreach ( $stra as $k => $v ) {
                $tmp        = ord( $v ) + ord( $pass[ $k ] );
                $stra[ $k ] = chr( 255 < $tmp ? ( $tmp - 256 ) : $tmp );
            }
            return base64_encode( join( '', $stra ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- base64_encode used for http encoding compatible.
        } else {
            $str  = base64_decode( $str ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- base64_encode used for http encoding compatible.
            $pass = str_split( str_pad( '', strlen( $str ), $pass, STR_PAD_RIGHT ) );
            $stra = str_split( $str );
            foreach ( $stra as $k => $v ) {
                $tmp        = ord( $v ) - ord( $pass[ $k ] );
                $stra[ $k ] = chr( 0 > $tmp ? ( $tmp + 256 ) : $tmp );
            }
            return join( '', $stra );
        }
    }

    /**
     * Merge values from right array to left array.
     *
     * @param  array $left_array left array.
     * @param  array $right_array right array.
     *
     * @return array $result result array.
     */
    public static function right_array_merge( $left_array, $right_array ) {
        if ( ! is_array( $left_array ) || ! is_array( $right_array ) ) {
            return array();
        }
        $result = array_intersect_key( $right_array, $left_array );
        return array_merge( $left_array, $result );
    }
}
