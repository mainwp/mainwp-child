<?php
/**
 * Post image import move failures.
 *
 * @package Mainwp_Child
 */

use MainWP\Child\MainWP_Post_Image_Importer;
use MainWP\Child\MainWP_Child_Posts;
use MainWP\Child\MainWP_Child_Keys_Manager;
use MainWP\Child\MainWP_Custom_Post_Type;

class PostImageUploadFailureTest extends WP_UnitTestCase {
    private $filesystem;
    private $upload;
    private $source;
    private $downloads = array();
    private $temporary = array();
    private $warnings = array();
    private $created_attachments = array();

    public function set_up() {
        parent::set_up();
        wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $this->filesystem = $GLOBALS['wp_filesystem'] ?? null;
        WP_Filesystem();
        $direct = $GLOBALS['wp_filesystem'];
        $mock = $this->getMockBuilder( WP_Filesystem_Direct::class )->setConstructorArgs( array( null ) )->onlyMethods( array( 'move' ) )->getMock();
        $mock->method( 'move' )->willReturnCallback(
            static function ( $from, $to, $overwrite = false ) use ( $direct ) {
                return 'failed.png' === basename( $to ) ? false : $direct->move( $from, $to, $overwrite );
            }
        );
        $GLOBALS['wp_filesystem'] = $mock;
        $base = wp_upload_dir();
        $name = '/mwp-1990-' . wp_generate_uuid4();
        $this->upload = array_merge( $base, array( 'path' => $base['basedir'] . $name, 'url' => $base['baseurl'] . $name, 'subdir' => $name ) );
        wp_mkdir_p( $this->upload['path'] );
        add_filter( 'upload_dir', array( $this, 'uploads' ) );
        add_filter( 'pre_http_request', array( $this, 'download' ), PHP_INT_MAX, 3 );
        add_filter( 'pre_wp_mail', '__return_true' );
        add_action( 'add_attachment', array( $this, 'record_attachment' ) );
        MainWP_Child_Keys_Manager::update_encrypted_option( 'mainwp_child_server', 'https://dashboard.example.org' );
    }

    public function tear_down() {
        remove_filter( 'pre_http_request', array( $this, 'download' ), PHP_INT_MAX );
        remove_filter( 'pre_wp_mail', '__return_true' );
        remove_action( 'add_attachment', array( $this, 'record_attachment' ) );
        foreach ( $this->created_attachments as $id ) {
            wp_delete_attachment( $id, true );
        }
        foreach ( array_merge( $this->temporary, glob( $this->upload['path'] . '/*' ) ) as $file ) {
            if ( is_file( $file ) ) {
                unlink( $file );
            }
        }
        rmdir( $this->upload['path'] );
        remove_filter( 'upload_dir', array( $this, 'uploads' ) );
        $GLOBALS['wp_filesystem'] = $this->filesystem;
        parent::tear_down();
    }

    public function uploads() {
        return $this->upload;
    }

    public function record_attachment( $id ) {
        $this->created_attachments[] = $id;
    }

    public function download( $pre, $args, $url ) {
        if ( 0 !== strpos( $url, $this->source ) ) {
            return new WP_Error( 'unexpected_http', 'Unexpected image request.' );
        }
        $this->downloads[ $url ] = ( $this->downloads[ $url ] ?? 0 ) + 1;
        $this->temporary[] = $args['filename'];
        copy( DIR_TESTDATA . '/images/codeispoetry.png', $args['filename'] );
        return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
    }

    public static function paths() {
        $cases = array();
        foreach ( array( 'create', 'create-dashboard', 'advanced', 'escaped' ) as $path ) {
            foreach ( array( '2026/10', '2026.10' ) as $folder ) {
                $cases[ $path . '-' . $folder ] = array( $path, $folder );
            }
        }
        return $cases;
    }

    private function content( $path, $folder, $sibling = true ) {
        $this->source = ( 'create-dashboard' === $path ? 'https://dashboard.example.org' : get_site_url() ) . '/uploads/' . $folder . '/';
        $content = '<a href="' . $this->source . 'failed.png"><img src="' . $this->source . 'failed-300x200.png" srcset="' . $this->source . 'failed-1024x768.png 1024w" /></a><img src="' . $this->source . 'failed.png" />';
        if ( $sibling ) {
            $content .= '<img src="' . $this->source . 'success.png" />';
        }
        // Both advanced passes must share a failure discovered in ordinary image content.
        if ( 0 === strpos( $path, 'create' ) ) {
            $content .= '<!-- wp:image {"url":"' . str_replace( '/', '\/', $this->source . 'failed.png' ) . '"} -->';
        } elseif ( 'escaped' === $path ) {
            $content = str_replace( '/', '\/', $content );
        }
        if ( 'create-dashboard' === $path ) {
            $content .= '<!-- ' . get_site_url() . '/outside.png -->';
        }
        return $content;
    }

    private function import( $path, $content ) {
        set_error_handler(
            function ( $severity, $message ) {
                $this->warnings[] = $message;
                return true;
            },
            E_WARNING | E_NOTICE | E_DEPRECATED
        );
        try {
            if ( 0 === strpos( $path, 'create' ) ) {
                $method = new ReflectionMethod( MainWP_Child_Posts::class, 'create_post' );
                if ( PHP_VERSION_ID < 80100 ) {
                    $method->setAccessible( true );
                }
                $result = $method->invoke( MainWP_Child_Posts::get_instance(), array( 'post_title' => 'Image failure', 'post_type' => 'post', 'post_status' => 'draft', 'post_content' => $content ), array( '_mainwp_replace_advance_img' => array( 1 ) ), '', '', array( 'baseurl' => $this->source ), '' );
                $this->assertTrue( $result['success'] );
                return get_post( $result['added_id'] )->post_content;
            }
            return MainWP_Child_Posts::replace_advanced_image( $content, array( 'baseurl' => $this->source ), 'escaped' === $path );
        } finally {
            restore_error_handler();
        }
    }

    /** @dataProvider paths */
    public function test_failed_image_and_resized_references_stay_while_sibling_imports( $path, $folder ) {
        $content = $this->content( $path, $folder );
        $result = $this->import( $path, $content );
        $expected = 0 === strpos( $path, 'create' ) ? wp_unslash( $content ) : $content;
        $source = $this->source . 'success.png';
        if ( 'escaped' === $path ) {
            $source = str_replace( '/', '\/', $source );
        }
        $expected = str_replace( $source, $this->upload['url'] . '/success.png', $expected );
        $this->assertSame( $expected, $result );
        $this->assertFileExists( $this->upload['path'] . '/success.png' );
        $this->assertSame( file_get_contents( DIR_TESTDATA . '/images/codeispoetry.png' ), file_get_contents( $this->upload['path'] . '/success.png' ) );
        $this->assertSame( array( $this->source . 'failed.png' => 1, $this->source . 'success.png' => 1 ), $this->downloads );
        $this->assertSame( array(), $this->warnings );
    }

    /** @dataProvider paths */
    public function test_failed_download_is_remembered_until_next_import( $path, $folder ) {
        $content = $this->content( $path, $folder, false );
        $this->import( $path, $content );
        $this->assertSame( array( $this->source . 'failed.png' => 1 ), $this->downloads );
        $this->import( $path, $content );
        $this->assertSame( array( $this->source . 'failed.png' => 2 ), $this->downloads );
    }

    /** @dataProvider paths */
    public function test_failed_move_does_not_emit_php_warning( $path, $folder ) {
        $this->import( $path, $this->content( $path, $folder, false ) );
        $this->assertSame( array(), $this->warnings );
        $this->assertSame( array( $this->source . 'failed.png' => 1 ), $this->downloads );
    }

    public function test_legacy_custom_post_failed_move_keeps_original_url() {
        $this->source = 'https://dashboard.example.org/uploads/2026/10/';
        $content = '<img src="' . $this->source . 'failed.png" />';
        $method = new ReflectionMethod( MainWP_Custom_Post_Type::class, 'search_images' );
        if ( PHP_VERSION_ID < 80100 ) {
            $method->setAccessible( true );
        }
        set_error_handler(
            function ( $severity, $message ) {
                $this->warnings[] = $message;
                return true;
            },
            E_WARNING | E_NOTICE | E_DEPRECATED
        );
        try {
            $result = $method->invoke( MainWP_Custom_Post_Type::instance(), $content, array( 'baseurl' => $this->source ) );
        } finally {
            restore_error_handler();
        }
        $this->assertSame( $content, $result );
        $this->assertSame( array(), $this->warnings );
        $this->assertSame( array( $this->source . 'failed.png' => 1 ), $this->downloads );
    }

    public function test_public_advanced_signature_still_has_three_parameters() {
        $method = new ReflectionMethod( MainWP_Child_Posts::class, 'replace_advanced_image' );
        $this->assertSame( 3, $method->getNumberOfParameters() );
        $this->assertSame( 'content', MainWP_Child_Posts::replace_advanced_image( 'content', array(), true ) );
    }

    /**
     * A legitimate image may be imported, but adjacent prose, unrelated links and
     * incomplete image references must survive the editor round trip verbatim.
     */
    public function test_import_preserves_text_and_attribute_boundaries() {
        $this->source = get_site_url() . '/uploads/2026/10/';
        $source       = $this->source;
        $photo = $source . 'success.png';
        $text  = '<p>' . $photo . ' and ' . $source . 'notes/guide.html</p>'
            . '<p title="' . $photo . '">The example says "' . $photo . '".</p>'
            . '<a href="' . $source . 'notes/guide.html">Notes</a>'
            . '<img src="' . $source . 'unfinished">Caption with "quoted.png" in the text.'
            . '<img src="https://outside.example/photo.png?reference=' . $photo . '">'
            . '<span data-caption="' . $source . 'notes/">Photo</span>';
        $media = '<a href="' . $photo . '"><img src="' . $photo . '" srcset="' . $photo . ' 600w"></a>';
        $local = $this->upload['url'] . '/success.png';
        $this->assertSame( $text . str_replace( $photo, $local, $media ), $this->import( 'create', $text . $media ) );
        $this->assertSame( array( $photo => 1 ), $this->downloads );
    }

    /**
     * Advanced imports recognize complete values and preserve surrounding markup.
     */
    public function test_advanced_import_keeps_url_delimiters_and_ignores_incomplete_values() {
        $this->source = get_site_url() . '/uploads/2026/10/';
        $source       = $this->source;
        $photo  = $source . 'success.png';
        $prefix = '<p title="' . $source . 'unfinished">A caption ending in .png</p>'
            . '<p>' . $source . 'notes/readme.html</p>';
        $style  = '<div style="background-image:url( ' . $photo . ' )"></div>'
            . '<style>.photo {background-image:url("' . $photo . '")}</style>'
            . '<!-- wp:image {"url":"' . $photo . '"} /-->';
        $this->assertSame( $prefix . str_replace( $photo, $this->upload['url'] . '/success.png', $style ), $this->import( 'advanced', $prefix . $style ) );
        $this->assertSame( array( $photo => 1 ), $this->downloads );
    }

    /** Both custom-post protocols must respect the same image attribute boundaries. */
    public function test_custom_post_imports_preserve_non_media_content() {
        $this->source = 'https://dashboard.example.org/uploads/';
        $photo        = $this->source . 'success.png';
        $caption      = '<img src="' . $this->source . 'unfinished">Caption ends with "quoted.png".';
        $content      = $caption . '<a href="' . $photo . '"><img src="' . $photo . '" srcset="' . $photo . ' 1x"></a>';
        $expected     = str_replace( $photo, $this->upload['url'] . '/success.png', $content );
        foreach ( array( 'search_images', 'search_images_v2' ) as $name ) {
            $method = new ReflectionMethod( MainWP_Custom_Post_Type::class, $name );
            if ( PHP_VERSION_ID < 80100 ) {
                $method->setAccessible( true );
            }
            $result = $method->invoke( MainWP_Custom_Post_Type::instance(), $content, array( 'baseurl' => $this->source ), true );
            if ( 'search_images_v2' === $name ) {
                $this->assertSame( 0, $result['failed'] );
                $result = $result['content'];
            }
            $this->assertSame( $expected, $result );
        }
    }

    /** A responsive candidate must refer to a file that exists at the destination. */
    public function test_responsive_sources_use_generated_local_sizes() {
        $this->source = get_site_url() . '/uploads/2026/10/';
        $source       = $this->source;
        $candidates = $source . 'success-75x5.png 75w, ' . $source . 'success-800x600.png 800w';
        $content    = '<a href="' . $source . 'success-75x5.png">Small</a><picture><source srcset="' . $candidates . '"><img src="' . $source . 'success.png"></picture>';
        add_image_size( 'mainwp-test-candidate', 75, 5, true );
        try {
            $result = $this->import( 'create', $content );
        } finally {
            remove_image_size( 'mainwp-test-candidate' );
        }
        $local = $this->upload['url'];
        $this->assertFileExists( $this->upload['path'] . '/success-75x5.png' );
        $this->assertStringContainsString( 'srcset="' . $local . '/success-75x5.png 75w, ' . $local . '/success-800x600.png 800w"', $result );
        $this->assertStringContainsString( 'href="' . $local . '/success-75x5.png"', $result );
        $this->assertFileExists( $this->upload['path'] . '/success-800x600.png' );
        $this->assertSame( array( $source . 'success.png' => 1, $source . 'success-800x600.png' => 1 ), $this->downloads );
    }

    /** A size suffix alone does not identify a thumbnail. A missing linked original can fall back. */
    public function test_dimensioned_image_names_use_the_file_in_the_post() {
        $source    = 'https://source.example/uploads/';
        $local     = 'https://local.example/uploads/';
        $requests  = array();
        $downloads = array();
        $importer  = new MainWP_Post_Image_Importer(
            array( 'baseurl' => $source ),
            static function ( $url ) use ( &$requests, $source, $local ) {
                $requests[] = $url;
                if ( $source . 'poster.png' === $url || $source . 'missing-800x600.png' === $url ) {
                    throw new \RuntimeException( 'Remote file unavailable.' );
                }
                return array( 'url' => $local . basename( $url ) );
            },
            $downloads
        );
        $html = '<a href="' . $source . 'original.png">Other link</a><img src="' . $source . 'icon-32x32.png"><img src="' . $source . 'original-800x600.png">'
            . '<a href="' . $source . 'poster.png"><img src="' . $source . 'poster-1200x900.png"></a>';
        $this->assertSame( str_replace( 'src="' . $source, 'src="' . $local, $html ), $importer->rewrite_html( $html ) );
        $missing = '<img src="' . $source . 'missing-800x600.png">';
        $this->assertSame( $missing, $importer->rewrite_html( $missing ) );
        $this->assertSame( array( $source . 'icon-32x32.png', $source . 'original-800x600.png', $source . 'poster.png', $source . 'poster-1200x900.png', $source . 'missing-800x600.png' ), $requests );
    }

    /** Import independent responsive files once, including when the post has no primary image source. */
    public function test_responsive_only_images_keep_links_and_descriptors() {
        $source    = 'https://source.example/uploads/';
        $local     = 'https://local.example/uploads/';
        $requests  = array();
        $downloads = array();
        $importer  = new MainWP_Post_Image_Importer(
            array( 'baseurl' => $source ),
            static function ( $url ) use ( &$requests, $local ) {
                $requests[] = $url;
                return array( 'url' => $local . basename( $url ) );
            },
            $downloads
        );
        $html = '<a href="' . $source . 'wide,photo.png"><picture><source srcset="' . $source . 'wide,photo.png 800w">'
            . '<img srcset="' . $source . 'small.png, ' . $source . 'wide,photo.png 2x, https://external.example/photo.png 3x"></picture></a>';
        $this->assertSame( str_replace( $source, $local, $html ), $importer->rewrite_html( $html ) );
        $this->assertSame( array( $source . 'wide,photo.png', $source . 'small.png' ), $requests );
    }

    /** Only recognized JSON fields and CSS URL tokens identify media. Keep adjacent literals verbatim. */
    public function test_builder_and_stylesheet_literals_remain_verbatim() {
        $source    = 'https://source.example/uploads/';
        $photo     = $source . 'photo.png';
        $local     = 'https://local.example/photo.png';
        $downloads = array();
        $importer  = new MainWP_Post_Image_Importer(
            array( 'baseurl' => $source ),
            static function () use ( $local ) {
                return array( 'url' => $local );
            },
            $downloads
        );
        $json = '{ "caption" : "' . $photo . '", "cta" : { "url" : "' . $photo . '" }, "settings" : { "imageUrl" : "' . $photo . '" } }';
        foreach ( array( $json, '<!-- wp:image ' . $json . ' /-->' ) as $value ) {
            $this->assertSame( str_replace( '"imageUrl" : "' . $photo, '"imageUrl" : "' . $local, $value ), $importer->rewrite_advanced( $value, false ) );
        }
        $escaped = str_replace( '/', '\\/', $json );
        $this->assertSame( str_replace( '"imageUrl" : "' . str_replace( '/', '\\/', $photo ), '"imageUrl" : "' . $local, $escaped ), $importer->rewrite_advanced( $escaped, true ) );
        $settings = '<div data-settings="' . esc_attr( $json ) . '" data-caption="' . esc_attr( $json ) . '"></div>';
        $tags     = new \WP_HTML_Tag_Processor( $importer->rewrite_advanced( $settings, false ) );
        $tags->next_tag();
        $this->assertSame( str_replace( '"imageUrl" : "' . $photo, '"imageUrl" : "' . $local, $json ), $tags->get_attribute( 'data-settings' ) );
        $this->assertSame( $json, $tags->get_attribute( 'data-caption' ) );
        $background = '<div data-background="url(' . $photo . ')"></div>';
        $this->assertSame( str_replace( $photo, $local, $background ), $importer->rewrite_advanced( $background, false ) );
        $css = '<style>/* url(' . $photo . ') */ .credit::after{content:"url(' . $photo . ')"} .hero{background:url("' . $photo . '")}</style>';
        $this->assertSame( str_replace( 'background:url("' . $photo, 'background:url("' . $local, $css ), $importer->rewrite_advanced( $css, false ) );
    }
}
