<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WooCommerce blocks naming convention
final class WC_Gateway_CeyPay_Blocks_Support extends AbstractPaymentMethodType {
    protected $name = 'ceypay';
    protected $settings = array();

    public function initialize() {
        $settings = get_option( 'woocommerce_ceypay_settings', array() );
        $this->settings = is_array( $settings ) ? $settings : array();
    }

    public function is_active() {
        return 'yes' === $this->get_setting( 'enabled' );
    }

    public function get_payment_method_script_handles() {
        $checkout_deps = array( 'jquery' );

        // ceypay:analytics-start
        // Register Analytics Script first. Absent from the WordPress.org build.
        if ( ceypay_has_analytics() ) {
            wp_register_script( 'ceypay-analytics', CEYPAY_PLUGIN_URL . 'assets/js/ceypay-analytics.js', array(), CEYPAY_VERSION, true );

            $analytics = CeyPay_Analytics::get_instance();
            wp_localize_script( 'ceypay-analytics', 'ceypay_analytics_params', $analytics->get_frontend_tracking_data() );

            $checkout_deps[] = 'ceypay-analytics';
        }
        // ceypay:analytics-end

        // Register Legacy Checkout Script (for Modal functionality)
        wp_register_script( 'ceypay-checkout', CEYPAY_PLUGIN_URL . 'assets/js/ceypay-checkout.js', $checkout_deps, CEYPAY_VERSION, true );
        wp_localize_script( 'ceypay-checkout', 'ceypay_params', array(
            'ajax_url'      => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'ceypay_status_check' ),
            'assets_url'    => CEYPAY_PLUGIN_URL . 'assets/',
            'version'       => CEYPAY_VERSION,
            'show_branding' => 'yes' === $this->get_setting( 'show_branding' ) ? '1' : '0',
            'i18n'          => WC_Gateway_CeyPay::get_i18n_strings(),
            // Same key as the classic checkout's localize: whichever runs last defines ceypay_params
            'disabled_providers' => $this->disabled_providers(),
        ) );

        // Enqueue Styles
        wp_enqueue_style( 'ceypay-css', CEYPAY_PLUGIN_URL . 'assets/css/ceypay.css', array(), CEYPAY_VERSION );

        // Register Block Integration Script
        wp_register_script(
            'ceypay-blocks-integration',
            CEYPAY_PLUGIN_URL . 'assets/js/ceypay-blocks.js',
            [
                'wc-blocks-registry',
                'wc-settings',
                'wp-element',
                'wp-html-entities',
                'wp-i18n',
                'ceypay-checkout' // Depend on legacy script, which carries the modal
            ],
            CEYPAY_VERSION,
            true
        );

        return [ 'ceypay-blocks-integration' ];
    }

    /**
     * Disabled providers, looked up only on the checkout page itself: never in the editor, on the
     * Cart block, or with CeyPay off, matching the classic checkout.
     *
     * @return string[]
     */
    private function disabled_providers() {
        if ( ! $this->is_active() || is_admin() || ! is_checkout() ) {
            return array();
        }
        return WC_Gateway_CeyPay::get_disabled_providers( WC_Gateway_CeyPay::get_api_url( 'yes' === $this->get_setting( 'testmode' ) ) );
    }

    public function get_payment_method_data() {
        return [
            'title'       => $this->get_setting( 'title', 'CeyPay' ),
            'testmode'    => 'yes' === $this->get_setting( 'testmode' ),
            'description' => __( 'Pay securely with CeyPay using digital currency balance on your favorite CEX.', 'ceypay-payment-gateway' ),
            'supports'    => $this->get_supported_features(),
            // Exchanges CeyPay has switched off: their chips are left out of the label
            'disabled_providers' => $this->disabled_providers(),
            // Selectable providers, then the announced ones the block renders as
            // "Coming soon". Keep in sync with the modal in ceypay-checkout.js.
            'icons'       => [
                'src'     => CEYPAY_PLUGIN_URL . 'assets/images/ceypay-symbol.png',
                'binance' => CEYPAY_PLUGIN_URL . 'assets/images/providers/binance.svg',
                'bybit'   => CEYPAY_PLUGIN_URL . 'assets/images/providers/bybit.svg',
                'kucoin'  => CEYPAY_PLUGIN_URL . 'assets/images/providers/kucoin-logo.svg',
                'bitazza' => CEYPAY_PLUGIN_URL . 'assets/images/providers/bitazza.svg',
                'ton'     => CEYPAY_PLUGIN_URL . 'assets/images/providers/ton_symbol.svg',
                'solana'  => CEYPAY_PLUGIN_URL . 'assets/images/providers/solana.svg',
            ],
        ];
    }

    /**
     * Overrides AbstractPaymentMethodType::get_setting(), which is protected.
     * Declaring this private is a PHP fatal error, so the visibility must stay
     * at protected or wider.
     */
    protected function get_setting( $key, $default = '' ) {
        if ( ! is_array( $this->settings ) ) {
            return $default;
        }

        return array_key_exists( $key, $this->settings ) ? $this->settings[ $key ] : $default;
    }
}
