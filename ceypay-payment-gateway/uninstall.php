<?php
/**
 * Uninstall cleanup: removes the cached disabled-provider lists and any
 * pending refresh events. Gateway settings are left in place.
 *
 * @package CeyPay
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

wp_unschedule_hook( 'ceypay_refresh_disabled_providers' );

global $wpdb;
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
