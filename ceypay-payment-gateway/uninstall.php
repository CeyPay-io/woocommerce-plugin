<?php
/**
 * Uninstall cleanup: removes the cached disabled-provider lists and any
 * pending refresh events, on every site of a multisite network. Gateway
 * settings are left in place.
 *
 * @package CeyPay
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

/**
 * Remove this plugin's provider cache from the current site.
 */
function ceypay_uninstall_site() {
    global $wpdb;

    wp_unschedule_hook( 'ceypay_refresh_disabled_providers' );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup of options keyed by API URL hash.
    $ceypay_option_names = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( 'ceypay_disabled_providers_' ) . '%'
        )
    );
    foreach ( $ceypay_option_names as $ceypay_option_name ) {
        delete_option( $ceypay_option_name );
    }
}

if ( is_multisite() ) {
    foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $ceypay_site_id ) {
        switch_to_blog( $ceypay_site_id );
        ceypay_uninstall_site();
        restore_current_blog();
    }
} else {
    ceypay_uninstall_site();
}
