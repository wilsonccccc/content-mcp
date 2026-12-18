<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

function wpcmcp_uninstall_site() {
    global $wpdb;
    wp_clear_scheduled_hook( 'wpcmcp_cleanup' );
    foreach ( array( 'grants', 'clients', 'audit' ) as $suffix ) {
        $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpcmcp_$suffix" );
    }
    delete_option( 'wpcmcp_settings' );
    delete_option( 'wpcmcp_schema' );
    $wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like( '_transient_wpcmcp_dcr_' ) . '%', $wpdb->esc_like( '_transient_timeout_wpcmcp_dcr_' ) . '%' ) );
}

if ( is_multisite() ) {
    $offset = 0;
    do {
        $sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset ) );
        foreach ( $sites as $site ) {
            switch_to_blog( $site );
            wpcmcp_uninstall_site();
            restore_current_blog();
        }
        $offset += count( $sites );
    } while ( count( $sites ) === 100 );
} else {
    wpcmcp_uninstall_site();
}
