<?php
/**
 * Plugin Name: wp_headers
 * Plugin URI: https://example.com/wp_headers
 * Description: Inject custom HTTP headers globally and per-post using the wp_headers hook.
 * Version: 1.0.0
 * Author: Scott Means
 * Author URI: https://example.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp_headers
 * Requires at least: 5.6
 * Requires PHP: 7.2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WP_Headers_Plugin {
    const OPTION_KEY = 'wp_headers_global';
    const META_KEY   = '_wp_headers_per_post';
    const NONCE_KEY  = 'wp_headers_nonce';

    public static function init() {
        // Frontend header injection
        add_filter( 'wp_headers', [ __CLASS__, 'filter_wp_headers' ], 999, 1 );

        // Admin: settings and meta boxes
        if ( is_admin() ) {
            add_action( 'admin_menu', [ __CLASS__, 'register_settings_page' ] );
            add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
            add_action( 'add_meta_boxes', [ __CLASS__, 'register_meta_box' ] );
            add_action( 'save_post', [ __CLASS__, 'save_post_meta' ] );
            add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ __CLASS__, 'plugin_action_links' ] );
        }
    }

    /**
     * Merge global and per-post headers into wp_headers output.
     *
     * @param array $headers
     * @return array
     */
    public static function filter_wp_headers( $headers ) {
        // Only affect the public-facing requests (front-end, feeds, REST pages by default excluded)
        if ( is_admin() ) {
            return $headers;
        }

        // Global headers from options
        $global_text = get_option( self::OPTION_KEY, '' );
        $global = self::parse_headers_block( $global_text );

        // Per-post headers (singular only)
        $per_post = [];
        if ( is_singular() ) {
            $post_id = get_queried_object_id();
            if ( $post_id ) {
                $meta_text = get_post_meta( $post_id, self::META_KEY, true );
                $per_post  = self::parse_headers_block( $meta_text );
            }
        }

        // Basic safety: prevent sending unsafe header names
        $merged = self::sanitize_header_array( array_merge( $global, $per_post ) );

        return array_merge( $headers, $merged );
    }

    /**
     * Register settings page under Settings.
     */
    public static function register_settings_page() {
        add_options_page(
            __( 'WP Headers', 'wp_headers' ),
            __( 'WP Headers', 'wp_headers' ),
            'manage_options',
            'wp_headers',
            [ __CLASS__, 'render_settings_page' ]
        );
    }

    /**
     * Register settings.
     */
    public static function register_settings() {
        register_setting(
            'wp_headers_group',
            self::OPTION_KEY,
            [
                'type' => 'string',
                'sanitize_callback' => [ __CLASS__, 'sanitize_headers_text' ],
                'default' => '',
            ]
        );

        add_settings_section(
            'wp_headers_main',
            __( 'Global Headers', 'wp_headers' ),
            function() {
                echo '<p>' . esc_html__( 'Enter one header per line in the format “Header-Name: value”. These apply to all public pages unless overridden per-post.', 'wp_headers' ) . '</p>';
            },
            'wp_headers'
        );

        add_settings_field(
            'wp_headers_textarea',
            __( 'Headers', 'wp_headers' ),
            [ __CLASS__, 'render_textarea_field' ],
            'wp_headers',
            'wp_headers_main',
            [ 'option_key' => self::OPTION_KEY ]
        );
    }

    public static function render_textarea_field( $args ) {
        $option_key = $args['option_key'];
        $value = get_option( $option_key, '' );
        echo '<textarea name="' . esc_attr( $option_key ) . '" rows="12" cols="70" class="large-text code" placeholder="X-Frame-Options: SAMEORIGIN
X-Content-Type-Options: nosniff
Referrer-Policy: no-referrer-when-downgrade">' . esc_textarea( $value ) . '</textarea>';
    }

    public static function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        echo '<div class="wrap">';
        echo '<h1>' . esc_html__( 'WP Headers', 'wp_headers' ) . '</h1>';
        echo '<form method="post" action="options.php">';
        settings_fields( 'wp_headers_group' );
        do_settings_sections( 'wp_headers' );
        submit_button();
        echo '</form>';
        echo '</div>';
    }

    public static function plugin_action_links( $links ) {
        $settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=wp_headers' ) ) . '">' . esc_html__( 'Settings', 'wp_headers' ) . '</a>';
        array_unshift( $links, $settings_link );
        return $links;
    }

    /**
     * Register meta box for per-post headers.
     */
    public static function register_meta_box() {
        $post_types = get_post_types( [ 'public' => true ], 'names' );
        foreach ( $post_types as $post_type ) {
            add_meta_box(
                'wp_headers_meta',
                __( 'WP Headers (Per-Post)', 'wp_headers' ),
                [ __CLASS__, 'render_meta_box' ],
                $post_type,
                'side',
                'default'
            );
        }
    }

    public static function render_meta_box( $post ) {
        wp_nonce_field( self::NONCE_KEY, self::NONCE_KEY );
        $value = get_post_meta( $post->ID, self::META_KEY, true );
        echo '<p>' . esc_html__( 'Headers here only apply to this singular post/page. Use one header per line: “Header-Name: value”. These override global headers for this post.', 'wp_headers' ) . '</p>';
        echo '<textarea name="wp_headers_text" rows="10" style="width:100%;" class="code" placeholder="Cache-Control: max-age=60
X-Robots-Tag: noindex">' . esc_textarea( $value ) . '</textarea>';
    }

    public static function save_post_meta( $post_id ) {
        // Autosave/nonce/capability checks
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( ! isset( $_POST[ self::NONCE_KEY ] ) || ! wp_verify_nonce( $_POST[ self::NONCE_KEY ], self::NONCE_KEY ) ) {
            return;
        }
        $post_type = get_post_type( $post_id );
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }
        if ( isset( $_POST['wp_headers_text'] ) ) {
            $sanitized = self::sanitize_headers_text( wp_unslash( $_POST['wp_headers_text'] ) );
            if ( '' === trim( $sanitized ) ) {
                delete_post_meta( $post_id, self::META_KEY );
            } else {
                update_post_meta( $post_id, self::META_KEY, $sanitized );
            }
        }
    }

    /**
     * Parse block of headers "Name: value" lines into associative array.
     */
    public static function parse_headers_block( $text ) {
        $headers = [];
        if ( ! is_string( $text ) || '' === trim( $text ) ) {
            return $headers;
        }
        $lines = preg_split( '/\r?\n/', $text );
        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( '' === $line || strpos( $line, ':' ) === false ) {
                continue;
            }
            list( $name, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
            if ( $name === '' ) {
                continue;
            }
            // Normalize capitalization for consistency
            $name  = self::normalize_header_name( $name );
            $value = self::sanitize_header_value( $value );
            if ( $value === '' ) {
                continue;
            }
            $headers[ $name ] = $value;
        }
        return $headers;
    }

    public static function normalize_header_name( $name ) {
        // Lowercase then ucwords with hyphens kept
        $name = strtolower( $name );
        $parts = explode( '-', $name );
        $parts = array_map( 'ucfirst', $parts );
        return implode( '-', $parts );
    }

    public static function sanitize_header_value( $value ) {
        // Trim control characters, strip CR/LF to prevent header injection
        $value = trim( $value );
        $value = str_replace( ["\r", "\n"], ' ', $value );
        return $value;
    }

    public static function sanitize_headers_text( $text ) {
        if ( ! is_string( $text ) ) {
            return '';
        }
        $lines = preg_split( '/\r?\n/', $text );
        $clean = [];
        foreach ( $lines as $line ) {
            $line = trim( $line );
            if ( $line === '' ) {
                continue;
            }
            if ( strpos( $line, ':' ) === false ) {
                continue;
            }
            list( $name, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
            if ( $name === '' || $value === '' ) {
                continue;
            }
            $name  = self::normalize_header_name( $name );
            $value = self::sanitize_header_value( $value );
            $clean[] = $name . ': ' . $value;
        }
        return implode( "\n", $clean );
    }

    /**
     * Remove disallowed headers and sanitize names/values.
     */
    public static function sanitize_header_array( $headers ) {
        $safe = [];
        foreach ( (array) $headers as $name => $value ) {
            $name = self::normalize_header_name( $name );
            if ( self::is_header_disallowed( $name ) ) {
                continue;
            }
            if ( is_array( $value ) ) {
                $value = implode( ', ', array_map( [ __CLASS__, 'sanitize_header_value' ], $value ) );
            } else {
                $value = self::sanitize_header_value( (string) $value );
            }
            if ( $value === '' ) {
                continue;
            }
            $safe[ $name ] = $value;
        }
        return $safe;
    }

    /**
     * List of headers we do not allow overriding for safety or WP core integrity.
     */
    public static function is_header_disallowed( $name ) {
        $disallowed = [
            'Set-Cookie',
            'Content-Length',
            'Transfer-Encoding',
            'Status',
        ];
        return in_array( $name, $disallowed, true );
    }
}

WP_Headers_Plugin::init();
