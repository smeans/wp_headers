<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}
// Remove global option
delete_option( 'wp_headers_global' );

// Remove per-post meta safely (may be heavy; only remove meta key, not post loop)
global $wpdb;
$meta_key = '_wp_headers_per_post';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $meta_key ) );
