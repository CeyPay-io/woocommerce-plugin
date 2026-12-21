<?php
if (! defined('ABSPATH')) exit;

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WooCommerce payment gateway naming convention
class WC_Gateway_CeyPay extends WC_Payment_Gateway
{
    /** Exchanges a shopper can pay with today (Bitazza is still "Coming soon") */
    const LIVE_PROVIDERS = array('BINANCE', 'BYBIT', 'KUCOIN');


    /**
     * Test mode setting.
     * @var bool
     */
    public $testmode;

    /**
     * Merchant ID setting.
     * @var string
     */
    public $merchant_id;

    /**
     * API URL.
     * @var string
     */
    public $api_url;

    /**
     * Logger instance.
     * @var WC_Logger|null
     */
    private $logger = null;

    /**
     * Store currencies the API accepts, mapped to the API currency code.
     * USD is settled as USDT (1:1).
     * @var array
     */
    const CURRENCY_MAP = array(
        'LKR' => 'LKR',
        'USD' => 'USDT',
    );

    /**
     * Map a WooCommerce currency code to the API currency code.
     *
     * @param string $currency WooCommerce currency code.
     * @return string|null API currency code, or null when unsupported.
     */
    public static function get_api_currency($currency)
    {
        $currency = strtoupper((string) $currency);
        return isset(self::CURRENCY_MAP[$currency]) ? self::CURRENCY_MAP[$currency] : null;
    }

    /**
     * Get the merchantTradeNo for this order's next payment request.
     *
     * The API returns its cached payment (and QR) for a merchantTradeNo it has
     * already seen. The plain order number is not unique enough for that: a
     * store whose database was reset reissues order numbers, and an expired
     * QR would be returned again on refresh. So the order number gets a suffix
     * of the current time plus random characters, kept on the order and reused
     * until its QR expires.
     *
     * Sets the number on the order without saving it; the caller saves it
     * once the API accepts the payment.
     *
     * @param WC_Order $order           Order being paid.
     * @param string   $previous_status Last CeyPay status recorded on the order.
     * @return string Letters and digits only, at most 31 characters.
     */
    private function get_merchant_trade_no($order, $previous_status)
    {
        $trade_no = (string) $order->get_meta('_ceypay_merchant_trade_no');
        if ('' !== $trade_no && 'EXPIRED' !== $previous_status) {
            return $trade_no;
        }

        $prefix = substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $order->get_order_number()), 0, 20);
        $time   = strtoupper(base_convert((string) time(), 10, 36));
        $random = strtoupper(wp_generate_password(4, false));

        $trade_no = $prefix . 'T' . $time . $random;
        $order->update_meta_data('_ceypay_merchant_trade_no', $trade_no);

        return $trade_no;
    }

    public function __construct()
    {
        $this->id                 = 'ceypay';
        $this->icon               = CEYPAY_PLUGIN_URL . 'assets/images/ceypay-symbol.png';
        $this->has_fields         = true; // Enable fields for provider selection
        $this->method_title       = __('CeyPay', 'ceypay-payment-gateway');
        $this->method_description = __('Enable customers to pay using digital currency balances from supported centralized exchanges with CeyPay.', 'ceypay-payment-gateway');

        // Load the settings
        $this->init_form_fields();
        $this->init_settings();

        // Define user set variables
        $this->title          = 'CeyPay'; // Hardcoded as title field is removed
        $this->description    = __('Pay securely with CeyPay using digital currency balance on your favorite CEX.', 'ceypay-payment-gateway');
        $this->enabled        = $this->get_option('enabled');
        $this->testmode       = 'yes' === $this->get_option('testmode');

        // Add test mode badge to title if in test mode
        if ($this->testmode) {
            $this->method_title .= ' (Test Mode)';
        }
        $this->merchant_id    = $this->testmode ? '289caebb-ed95-465c-a967-68963bdd20de' : $this->get_option('merchant_id');

        $this->api_url        = self::get_api_url($this->testmode);

        // Actions
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));
        add_action('woocommerce_api_wc_gateway_ceypay', array($this, 'webhook_handler'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_checkout_styles'));

        // Filters
        add_filter('woocommerce_gateway_icon', array($this, 'custom_gateway_icon'), 10, 2);
        add_filter('woocommerce_gateway_title', array($this, 'custom_gateway_title'), 10, 2);

        // Register AJAX hooks
        $this->register_ajax_hooks();
    }

    /**
     * Translatable strings used by the checkout modal.
     *
     * The modal is built in JavaScript, so its copy cannot go through __() at
     * render time. Passing the translated strings through wp_localize_script()
     * keeps every customer-facing string in the .pot file.
     *
     * Shared by the classic and Blocks checkout paths so there is one
     * definition. Provider names (Binance Pay, Bybit Pay, KuCoin Pay) are
     * deliberately absent -- they are brand names and are not translated.
     *
     * @return array
     */
    public static function get_i18n_strings()
    {
        return array(
            // Provider selection view.
            'select_provider'   => __('Select provider', 'ceypay-payment-gateway'),
            'choose_method'     => __('Choose your preferred payment method.', 'ceypay-payment-gateway'),
            'test_mode_active'  => __('Test mode active: No real funds will be deducted.', 'ceypay-payment-gateway'),
            'coming_soon'       => __('Coming soon', 'ceypay-payment-gateway'),
            'unavailable'       => __('Unavailable', 'ceypay-payment-gateway'),
            'all_unavailable'   => __('CeyPay is unavailable right now. Please choose another payment method.', 'ceypay-payment-gateway'),
            /* translators: %s: exchange name, e.g. Binance */
            'pay_via'           => __('Pay with crypto via %s', 'ceypay-payment-gateway'),

            // QR view.
            /* translators: %s: payment provider name, e.g. Binance */
            'pay_with'          => __('Pay with %s', 'ceypay-payment-gateway'),
            'scan_instruction'  => __('Scan the QR or open your app to finish checkout.', 'ceypay-payment-gateway'),
            'pay_label'         => __('Pay', 'ceypay-payment-gateway'),
            'waiting_payment'   => __('Waiting for payment...', 'ceypay-payment-gateway'),
            'under_review'      => __('Payment under review', 'ceypay-payment-gateway'),
            'refreshing_qr'     => __('Refreshing QR...', 'ceypay-payment-gateway'),
            'qr_expired'        => __('QR code expired', 'ceypay-payment-gateway'),
            'qr_code_alt'       => __('CeyPay QR code', 'ceypay-payment-gateway'),
            /* translators: %s: payment provider name, e.g. Binance */
            'open_app'          => __('Open %s app', 'ceypay-payment-gateway'),
            'open_app_generic'  => __('Open app', 'ceypay-payment-gateway'),

            // Actions and controls.
            'back_to_providers' => __('Back to providers', 'ceypay-payment-gateway'),
            'close_modal'       => __('Close CeyPay modal', 'ceypay-payment-gateway'),
            'refresh_qr'        => __('Refresh QR code', 'ceypay-payment-gateway'),
            'refreshing'        => __('Refreshing...', 'ceypay-payment-gateway'),
            'simulate_success'  => __('Simulate success (test mode)', 'ceypay-payment-gateway'),
            'simulating'        => __('Simulating...', 'ceypay-payment-gateway'),
            'processing'        => __('Processing...', 'ceypay-payment-gateway'),
            'paid_redirecting'  => __('Paid! Redirecting...', 'ceypay-payment-gateway'),

            // Errors.
            'error'             => __('Error', 'ceypay-payment-gateway'),
            'unknown_error'     => __('Unknown error', 'ceypay-payment-gateway'),
            'connection_error'  => __('Connection error. Please try again.', 'ceypay-payment-gateway'),
            'qr_generate_error' => __('Error generating QR code', 'ceypay-payment-gateway'),
            'qr_refresh_error'  => __('Failed to refresh QR code', 'ceypay-payment-gateway'),
            'simulation_failed' => __('Simulation failed: ', 'ceypay-payment-gateway'),
            'simulation_error'  => __('Simulation error.', 'ceypay-payment-gateway'),

            // Footer.
            'powered_by'        => __('Powered by', 'ceypay-payment-gateway'),
            'terms_of_service'  => __('Terms of Service', 'ceypay-payment-gateway'),
            'privacy_policy'    => __('Privacy Policy', 'ceypay-payment-gateway'),
            'by_continuing'     => __('By continuing, you agree to our', 'ceypay-payment-gateway'),
            /* translators: %s: support email address */
            'need_help'         => __('Need some help?<br>Reach %s', 'ceypay-payment-gateway'),
        );
    }

    /**
     * Enqueue styles and scripts for checkout page
     */
    public function enqueue_checkout_styles()
    {
        if (is_checkout() || is_cart()) {
            wp_enqueue_style('ceypay-css', CEYPAY_PLUGIN_URL . 'assets/css/ceypay.css', array(), CEYPAY_VERSION);

            $checkout_deps = array('jquery');

            // ceypay:analytics-start
            // Enqueue analytics script first (dependency for checkout script).
            // Not bundled in the WordPress.org build; ceypay-checkout.js guards
            // every window.CeyPayAnalytics call, so it degrades cleanly.
            if (ceypay_has_analytics()) {
                wp_enqueue_script('ceypay-analytics', CEYPAY_PLUGIN_URL . 'assets/js/ceypay-analytics.js', array(), CEYPAY_VERSION, true);

                $analytics = CeyPay_Analytics::get_instance();
                wp_localize_script('ceypay-analytics', 'ceypay_analytics_params', $analytics->get_frontend_tracking_data());

                $checkout_deps[] = 'ceypay-analytics';
            }
            // ceypay:analytics-end

            wp_enqueue_script('ceypay-checkout', CEYPAY_PLUGIN_URL . 'assets/js/ceypay-checkout.js', $checkout_deps, CEYPAY_VERSION, true);
            wp_localize_script('ceypay-checkout', 'ceypay_params', array(
                'ajax_url'      => admin_url('admin-ajax.php'),
                'nonce'         => wp_create_nonce('ceypay_status_check'),
                'assets_url'    => CEYPAY_PLUGIN_URL . 'assets/',
                'version'       => CEYPAY_VERSION,
                'show_branding' => 'yes' === $this->get_option('show_branding') ? '1' : '0',
                'i18n'          => self::get_i18n_strings(),
                // Only where the modal can open: never costs the cart page, or a store with CeyPay off, a lookup
                'disabled_providers' => ('yes' === $this->enabled && is_checkout()) ? self::get_disabled_providers($this->api_url) : array(),
            ));
        }
    }

    /**
     * Custom gateway icon for checkout page
     *
     * @param string $icon HTML for the gateway icon
     * @param string $gateway_id The gateway ID
     * @return string Modified icon HTML
     */
    public function custom_gateway_icon($icon, $gateway_id)
    {
        // Only modify icon for this gateway on checkout page
        // The "Powered by Bybit" pill is left out while CeyPay has Bybit switched off
        if ($gateway_id === $this->id && is_checkout()
            && ! in_array('BYBIT', self::get_disabled_providers($this->api_url), true)) {
            $blue_pill_url = CEYPAY_PLUGIN_URL . 'assets/images/ceypay-pill-bybit.png';
            $icon = '<img src="' . esc_url($blue_pill_url) . '" alt="' . esc_attr($this->get_title()) . '" style="width: 100px; height: auto;" />';
        }
        return $icon;
    }

    /**
     * Custom gateway title for checkout page
     *
     * @param string $title gateway title
     * @param string $gateway_id The gateway ID
     * @return string Modified title HTML
     */
    public function custom_gateway_title($title, $gateway_id)
    {
        if ($gateway_id === $this->id && is_checkout() && $this->testmode) {
            $title .= ' <span class="ceypay-testmode-badge ceypay-testmode-badge--checkout"><svg class="ceypay-sandbox-icon" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><line x1="3" y1="9" x2="21" y2="9"></line><line x1="9" y1="21" x2="9" y2="9"></line></svg>Sandbox</span>';
        }
        return $title;
    }

    /**
     * Check if the gateway is available for use.
     *
     * @return bool
     */
    public function is_available()
    {
        $is_available = parent::is_available();

        if ($this->testmode && ! current_user_can('manage_options')) {
            return false;
        }

        // Hide the gateway when the store currency can't be charged.
        if (null === self::get_api_currency(get_woocommerce_currency())) {
            return false;
        }

        // Hide the gateway when CeyPay has switched off every exchange it can pay with
        if ($is_available && ! array_diff(self::LIVE_PROVIDERS, self::get_disabled_providers($this->api_url))) {
            return false;
        }

        return $is_available;
    }

    /**
     * Check if the gateway needs setup.
     *
     * @return bool
     */
    public function needs_setup()
    {
        if (! $this->merchant_id) {
            return true;
        }
        return false;
    }

    /**
     * Register AJAX hooks
     */
    public function register_ajax_hooks()
    {
        add_action('wp_ajax_ceypay_check_status', array($this, 'ajax_check_status'));
        add_action('wp_ajax_nopriv_ceypay_check_status', array($this, 'ajax_check_status'));
        add_action('wp_ajax_ceypay_simulate_payment', array($this, 'ajax_simulate_payment'));
        add_action('wp_ajax_ceypay_generate_qr', array($this, 'ajax_generate_qr'));
        add_action('wp_ajax_nopriv_ceypay_generate_qr', array($this, 'ajax_generate_qr'));
        add_action('wp_ajax_ceypay_check_order_status', array($this, 'ajax_check_order_status'));
        add_action('wp_ajax_nopriv_ceypay_check_order_status', array($this, 'ajax_check_order_status'));
    }

    /**
     * Resolve the order for an AJAX request and verify the caller owns it.
     *
     * The AJAX nonce is issued to logged-out visitors on a public page, so it
     * is shared by every guest and cannot establish ownership on its own.
     * Callers must additionally present the order key, which is unguessable and
     * only ever exposed to the customer who placed the order. Without this,
     * any visitor could enumerate order IDs to read billing details or confirm
     * payment on somebody else's order.
     *
     * Sends a JSON error and halts when verification fails.
     *
     * @return WC_Order
     */
    private function get_verified_order()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers run check_ajax_referer() first
        $order_id = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers run check_ajax_referer() first
        $order_key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';

        if (! $order_id || ! $order_key) {
            wp_send_json_error(array('message' => 'Invalid parameters'));
        }

        $order = wc_get_order($order_id);

        // Must be an actual order. wc_get_order() also returns WC_Order_Refund
        // objects, which extend WC_Abstract_Order and have no get_order_key() --
        // passing a refund ID would otherwise be an uncaught fatal. Refunds share
        // the same ID space as orders, so this is reachable by anyone guessing.
        //
        // Return an identical error whether the ID is not an order or the key is
        // wrong, so the response cannot be used to enumerate valid order IDs.
        if (! $order instanceof WC_Order || ! hash_equals((string) $order->get_order_key(), $order_key)) {
            wp_send_json_error(array('message' => 'Order not found'));
        }

        return $order;
    }

    /**
     * AJAX: Generate QR Code
     */
    public function ajax_generate_qr()
    {
        check_ajax_referer('ceypay_status_check', 'security');

        $order = $this->get_verified_order();
        $order_id = $order->get_id();

        $provider = isset($_POST['provider']) ? sanitize_text_field(wp_unslash($_POST['provider'])) : '';
        // ceypay:analytics-start
        $ga_client_id = isset($_POST['ga_client_id']) ? sanitize_text_field(wp_unslash($_POST['ga_client_id'])) : '';
        // ceypay:analytics-end

        if (! $provider) {
            wp_send_json_error(array('message' => 'Invalid parameters'));
        }

        // Validate the provider before touching the order
        if (! in_array($provider, self::LIVE_PROVIDERS, true)) {
            wp_send_json_error(array('message' => 'Invalid provider'));
        }

        // Providers CeyPay has switched off take no new payments. Checked against a list at most a
        // minute old, so a provider switched back on works soon after; if CeyPay can't be reached,
        // its own refusal at payment creation decides instead.
        $disabled_now = self::recent_disabled_providers($this->api_url);
        if (is_array($disabled_now) && in_array($provider, $disabled_now, true)) {
            wp_send_json_error(array(
                'code'    => 'provider_unavailable',
                'message' => __('This payment method is temporarily unavailable. Please choose another one.', 'ceypay-payment-gateway'),
            ));
        }

        // ceypay:analytics-start
        // Store GA client ID for server-side event correlation
        if (! empty($ga_client_id)) {
            $order->update_meta_data('_ceypay_ga_client_id', $ga_client_id);
        }
        // ceypay:analytics-end

        // Read before clearing: an expired QR needs a new merchantTradeNo.
        $previous_status = (string) $order->get_meta('_ceypay_payment_status');

        // Clear any previous payment status (e.g., EXPIRED) when generating new QR
        $order->delete_meta_data('_ceypay_payment_status');
        $order->save();

        $api_currency = self::get_api_currency($order->get_currency());
        if (null === $api_currency) {
            /* translators: %s: store currency code */
            wp_send_json_error(array('message' => sprintf(__('CeyPay does not support payments in %s.', 'ceypay-payment-gateway'), $order->get_currency())));
        }

        // Construct payload
        $payload = array(
            'merchantId'      => $this->merchant_id,
            'amount'          => (float) $order->get_total(),
            'goods'           => array(),
            'webhookUrl'      => WC()->api_request_url('WC_Gateway_CeyPay'),
            'currency'        => $api_currency,
            'provider'        => $provider,
            'merchantTradeNo' => $this->get_merchant_trade_no($order, $previous_status),
            'customerBilling' => array(
                'firstName'  => $order->get_billing_first_name(),
                'lastName'   => $order->get_billing_last_name(),
                'email'      => $order->get_billing_email(),
                'phone'      => $order->get_billing_phone(),
                'address'    => trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2()),
                'city'       => $order->get_billing_city(),
                'postalCode' => $order->get_billing_postcode(),
                'country'    => WC()->countries->countries[$order->get_billing_country()] ?? null
            )
        );

        // Populate goods
        foreach ($order->get_items() as $item) {
            $payload['goods'][] = array(
                'name'        => $item->get_name(),
                'description' => $item->get_name(),
                'mccCode'     => '5818'
            );
        }


        // Send to API
        $response = wp_remote_post(trailingslashit($this->api_url) . 'payment/create', array(
            'body'    => wp_json_encode($payload),
            'headers' => array('Content-Type' => 'application/json'),
            'timeout' => 45
        ));

        if (is_wp_error($response)) {
            wp_send_json_error(array('message' => 'Connection error: ' . $response->get_error_message()));
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $raw_body = wp_remote_retrieve_body($response);
        $body = json_decode($raw_body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            wp_send_json_error(array('message' => 'Invalid JSON response from payment provider.'));
        }

        if ($response_code !== 200 && $response_code !== 201) {
            $error_message = 'Payment error. Please try again.';
            if (isset($body['message'])) {
                if (is_array($body['message'])) {
                    $error_message = implode("\n", $body['message']);
                } else {
                    $error_message = $body['message'];
                }
            } elseif (isset($body['error'])) {
                $error_message = $body['error'];
            }
            wp_send_json_error(array('message' => $error_message));
        }

        if (isset($body['qrContent'])) {
            // Store in order meta
            $order->update_meta_data('_ceypay_qr_code_url', $body['qrContent']);
            if (isset($body['checkoutLink'])) {
                $order->update_meta_data('_ceypay_deep_link', $body['checkoutLink']);
            }
            if (isset($body['id'])) {
                $order->update_meta_data('_ceypay_transaction_id', $body['id']);
                $order->set_transaction_id($body['id']); // Store in WooCommerce native field for efficient querying
            }
            $order->update_meta_data('_ceypay_provider', $provider);
            $order->save();

            wp_send_json_success(array(
                'qr_code_url'    => $body['qrContent'],
                'deep_link'      => isset($body['checkoutLink']) ? $body['checkoutLink'] : '',
                'transaction_id' => isset($body['id']) ? $body['id'] : '',
                'provider'       => $provider,
                'amount'    => isset($body['amount']) ? $body['amount'] : 0,
                'currency'  => isset($body['currency']) ? $body['currency'] : '',
                'currency_amount' => $order->get_total(),
                'currency_code'  => $order->get_currency(),
                'fee_breakdown'  => isset($body['feeBreakdown']) ? $body['feeBreakdown'] : null
            ));
        } else {
            wp_send_json_error(array('message' => 'Invalid response from payment provider.'));
        }
    }

    /**
     * Plugin Options
     */
    public function init_form_fields()
    {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => __('Enable/Disable', 'ceypay-payment-gateway'),
                'type'    => 'checkbox',
                'label'   => __('Enable CeyPay payment', 'ceypay-payment-gateway'),
                'default' => 'yes'
            ),
            'testmode' => array(
                'title'   => __('Test mode', 'ceypay-payment-gateway'),
                'type'    => 'checkbox',
                'label'   => __('Enable test mode', 'ceypay-payment-gateway'),
                'default' => 'no',
                'description' => __('Place the gateway in test mode using test API keys.', 'ceypay-payment-gateway'),
                'desc_tip'    => true,
            ),
            'merchant_id' => array(
                'title'       => __('Merchant ID', 'ceypay-payment-gateway'),
                'type'        => 'text',
                'description' => __('Your CeyPay Merchant ID.', 'ceypay-payment-gateway'),
                'default'     => '',
                'desc_tip'    => true,
            ),
            'show_branding' => array(
                'title'       => __('Show branding', 'ceypay-payment-gateway'),
                'type'        => 'checkbox',
                'label'       => __('Show "Powered by CeyPay" in the checkout modal', 'ceypay-payment-gateway'),
                'description' => __("Show you're a part of the crypto payments movement with a small CeyPay badge in the checkout modal.", 'ceypay-payment-gateway'),
                'default'     => 'no',  // branding
                'desc_tip'    => false,
            ),
        );

        // ceypay:analytics-start
        // Only offer the analytics opt-in when the module is actually bundled.
        if (ceypay_has_analytics()) {
            $this->form_fields['enable_analytics'] = array(
                'title'       => __('Analytics', 'ceypay-payment-gateway'),
                'type'        => 'checkbox',
                'label'       => __('Enable usage analytics', 'ceypay-payment-gateway'),
                'description' => __('Help improve CeyPay by sharing anonymous payment flow data (e.g., provider selection, QR interactions, completion rates). No personal information, transaction amounts, or customer data is collected. Data is sent to Google Analytics.', 'ceypay-payment-gateway'),
                'default'     => 'no',  // analytics
                'desc_tip'    => false,
            );
        }
        // ceypay:analytics-end
    }

    /**
     * Payment Fields
     */
    public function payment_fields()
    {
        if ($this->description) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Content is escaped with wp_kses_post
            echo wp_kses_post(wpautop($this->description));
        }

        // Scripts and styles are enqueued via wp_enqueue_scripts hook (enqueue_checkout_styles method)
        // to avoid issues during WooCommerce AJAX checkout updates (update_order_review).

        echo '<fieldset id="wc-' . esc_attr($this->id) . '-ceypay-form" class="wc-payment-form" style="background:transparent;">';
        // Provider selection moved to modal
        echo '<div class="clear"></div></fieldset>';
    }

    /**
     * Validate Fields
     */
    public function validate_fields()
    {
        // Allow empty provider for Blocks (defaults to BINANCE in process_payment)
        // if ( empty( $_POST['ceypay_provider'] ) ) {
        //    wc_add_notice( __( 'Please select a payment provider.', 'ceypay-payment-gateway' ), 'error' );
        //    return false;
        // }
        return true;
    }

    /**
     * Process the payment and return the result
     */
    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);

        // Update status to PENDING
        $order->update_status('pending', __('Awaiting CeyPay payment provider selection.', 'ceypay-payment-gateway'));

        // Prepare data for Modal (Initial State: No QR yet)
        $modal_data = array(
            'order_id'       => $order_id,
            // Proves ownership on the AJAX endpoints; only ever handed to the
            // customer who placed this order.
            'order_key'      => $order->get_order_key(),
            'amount'         => $order->get_total(),
            'currency'       => $order->get_currency(),
            'success_url'    => $this->get_return_url($order),
            'test_mode'      => $this->testmode,
            'step'           => 'select_provider' // New flag to indicate selection step
        );

        // Encode data for hash
        // Encoded for transport in the URL fragment, which the checkout script
        // decodes with atob(). Not obfuscation -- the contents are the order
        // details the customer already has.
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-fragment transport, not obfuscation
        $hash_payload = base64_encode(wp_json_encode($modal_data));

        // Return hash redirect to trigger modal
        return array(
            'result'   => 'success',
            'redirect' => wc_get_checkout_url() . '#ceypay_modal=' . $hash_payload,
        );
    }

    /**
     * Output for the receipt page.
     */
    public function receipt_page($order_id)
    {
        // Fallback for direct access or if modal fails
        $order = wc_get_order($order_id);

        $qr_code_url = $order->get_meta('_ceypay_qr_code_url');
        $deep_link = $order->get_meta('_ceypay_deep_link');
        $provider = $order->get_meta('_ceypay_provider');
        $transaction_id = $order->get_meta('_ceypay_transaction_id');

        if ($qr_code_url) {
            // Enqueue polling script (reusing the checkout script logic if needed, but here we use the old one for fallback)
            // Actually, let's just output the same structure as before for fallback.

            wp_enqueue_script('ceypay-poll', CEYPAY_PLUGIN_URL . 'assets/js/ceypay-poll.js', array('jquery'), CEYPAY_VERSION, true);
            wp_localize_script('ceypay-poll', 'ceypay_params', array(
                'ajax_url'       => admin_url('admin-ajax.php'),
                'nonce'          => wp_create_nonce('ceypay_status_check'),
                'transaction_id' => $transaction_id,
                'order_id'       => $order_id,
                'order_key'      => $order->get_order_key(),
                'success_url'    => $this->get_return_url($order),
                'status_url'     => trailingslashit($this->api_url) . 'payment/' . rawurlencode($transaction_id) . '/status',
                'i18n'           => self::get_i18n_strings(),
            ));

            echo '<div class="ceypay-payment-instructions" style="text-align:center; margin: 20px 0; padding: 20px; border: 1px solid #eee; border-radius: 5px; background-color: #f9f9f9;">';
            /* translators: %s: Payment provider name (e.g., Binance, Bybit) */
            echo '<h2>' . sprintf(esc_html__('Pay with %s', 'ceypay-payment-gateway'), esc_html($provider)) . '</h2>';
            echo '<p>' . esc_html__('Please scan the QR code below to complete your payment.', 'ceypay-payment-gateway') . '</p>';
            echo '<div style="background: white; padding: 10px; display: inline-block; border: 1px solid #ddd; border-radius: 4px;">';
            echo '<img src="' . esc_url($qr_code_url) . '" alt="Payment QR Code" style="max-width: 250px; display: block;"/>';
            echo '</div>';

            echo '<div style="margin-top: 20px;">';
            echo '<p class="ceypay-status-text" style="font-weight: bold; color: #666;">' . esc_html__('Waiting for payment...', 'ceypay-payment-gateway') . ' <span class="spinner is-active" style="float:none; margin: 0 0 -3px 5px;"></span></p>';
            echo '</div>';

            if ($deep_link) {
                /* translators: %s: Payment provider name (e.g., Binance, Bybit) */
                echo '<p><a href="' . esc_url($deep_link) . '" class="button alt" target="_blank" style="margin-top: 10px;">' . sprintf(esc_html__('Open %s App', 'ceypay-payment-gateway'), esc_html($provider)) . '</a></p>';
            }

            echo '</div>';
        }
    }

    /**
     * Output for the order received page.
     */
    public function thankyou_page($order_id)
    {
        // Do nothing on thank you page, as payment is already done.
    }

    /**
     * AJAX: Check Payment Status
     */
    public function ajax_check_status()
    {
        check_ajax_referer('ceypay_status_check', 'security');

        $order = $this->get_verified_order();

        // Read the transaction ID from the order rather than the request. A
        // client-supplied ID could otherwise be pointed at a different (cheaper,
        // already-settled) transaction to have this order marked paid.
        $transaction_id = (string) $order->get_meta('_ceypay_transaction_id');

        if (empty($transaction_id)) {
            wp_send_json_error(array('message' => 'Missing transaction ID'));
        }

        // Call API to check status. GET payment/{id} requires merchant
        // authentication; payment/{id}/status is the public polling endpoint.
        $response = wp_remote_get(trailingslashit($this->api_url) . 'payment/' . rawurlencode($transaction_id) . '/status', array(
            'timeout' => 15
        ));

        if (is_wp_error($response)) {
            wp_send_json_error(array('message' => $response->get_error_message()));
        }

        $response_code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        // Only trust 'status' from a successful response. An error body carries
        // its own keys, which must not be mistaken for a payment status.
        if (200 === $response_code && isset($body['status'])) {
            $status = $body['status'];

            // Record expiry even if the webhook has not arrived, so the next
            // QR request uses a new merchantTradeNo.
            if ('EXPIRED' === $status && 'EXPIRED' !== $order->get_meta('_ceypay_payment_status')) {
                $order->update_meta_data('_ceypay_payment_status', 'EXPIRED');
                $order->save();
            }
        } else {
            $this->log("Status check failed for transaction $transaction_id: HTTP $response_code");
            $status = 'PENDING';
        }

        // Also check local order status as fallback (in case webhook updated it first)
        if ($order->has_status(array('processing', 'completed'))) {
            $status = 'PAID';
        }

        // Check if USER_REVIEW or EXPIRED status was set by webhook
        $ceypay_status = $order->get_meta('_ceypay_payment_status');
        if ('PAID' !== $status && 'SUCCESS' !== $status) {
            if ('USER_REVIEW' === $ceypay_status) {
                $status = 'USER_REVIEW';
            } elseif ('EXPIRED' === $ceypay_status) {
                $status = 'EXPIRED';
            }
        }

        if ('SUCCESS' === $status || 'PAID' === $status) {
            if (! $order->has_status(array('processing', 'completed'))) {
                $order->payment_complete($transaction_id);
                $order->add_order_note(__('Payment confirmed via CeyPay.', 'ceypay-payment-gateway'));
            }
        }

        wp_send_json_success(array('status' => $status));
    }

    /**
     * AJAX: Check if Order is Already Paid
     * Used to prevent modal from opening for completed orders (e.g., on browser back)
     */
    public function ajax_check_order_status()
    {
        check_ajax_referer('ceypay_status_check', 'security');

        $order = $this->get_verified_order();

        $is_paid = $order->has_status(array('processing', 'completed', 'on-hold'));

        wp_send_json_success(array('is_paid' => $is_paid));
    }

    /**
     * Simulate Payment (Test Mode Only)
     */
    public function ajax_simulate_payment()
    {
        check_ajax_referer('ceypay_status_check', 'security');

        // Verify Test Mode is enabled. Checked before anything else so this
        // endpoint is inert on live stores regardless of what is submitted.
        if (! $this->testmode) {
            wp_send_json_error(array('message' => 'Test mode is not enabled.'));
        }

        // Test mode only exposes the gateway to admins (see is_available()),
        // so require that capability here too rather than relying on the
        // shared public nonce.
        if (! current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Insufficient permissions.'));
        }

        $order = $this->get_verified_order();

        $transaction_id = (string) $order->get_meta('_ceypay_transaction_id');

        if (! $transaction_id) {
            wp_send_json_error(array('message' => 'Invalid parameters'));
        }

        // Complete the order directly for immediate feedback in the modal,
        // rather than round-tripping through the sandbox webhook.
        $order->payment_complete($transaction_id);
        $order->add_order_note(__('Payment simulated via Test Mode.', 'ceypay-payment-gateway'));
        wp_send_json_success(array('status' => 'SUCCESS'));
    }

    /**
     * The CeyPay API base URL for live or test mode.
     *
     * @param bool $testmode Whether the gateway is in test mode.
     * @return string Base URL with a trailing slash
     */
    public static function get_api_url($testmode)
    {
        // Local development override, e.g. to point at mock_server/. Defined in
        // wp-config.php rather than exposed as a setting or filter, so payment
        // traffic can only be redirected by someone with filesystem access.
        // Ignored outside test mode so a live store cannot be misdirected.
        if ($testmode && defined('CEYPAY_API_URL') && CEYPAY_API_URL) {
            return CEYPAY_API_URL;
        }
        return $testmode ? 'https://sandbox-api.ceypay.io/' : 'https://api.ceypay.io/';
    }

    /**
     * The exchange providers CeyPay has switched off (GET /payment/providers), e.g. array('KUCOIN').
     *
     * Reads are served from cache: a list fetched in the last 5 minutes is returned as is, and an
     * older one is returned while a background WP-Cron event refreshes it. The API is called inline
     * (2 s timeout) only on a store's very first lookup, or when the list is over 15 minutes old
     * because WP-Cron isn't running. On a failure the last good list (empty at first) is kept, and
     * once that list is over an hour old it is dropped so every provider stays on (fail open):
     * CeyPay still refuses a switched-off provider at payment creation.
     *
     * @param string $api_url CeyPay API base URL.
     * @return string[] Disabled provider IDs
     */
    public static function get_disabled_providers($api_url)
    {
        $stored = get_option(self::disabled_providers_key($api_url), null);
        if (! is_array($stored) || ! isset($stored['list'], $stored['at']) || ! is_array($stored['list'])) {
            return self::refresh_inline($api_url, array());
        }

        $age = time() - (int) $stored['at'];
        if ($age > 15 * MINUTE_IN_SECONDS) {
            // WP-Cron isn't refreshing it (DISABLE_WP_CRON, blocked loopback): fetch inline
            return self::refresh_inline($api_url, self::usable_list($stored));
        }
        if ($age > 5 * MINUTE_IN_SECONDS && ! wp_next_scheduled('ceypay_refresh_disabled_providers', array($api_url))) {
            wp_schedule_single_event(time(), 'ceypay_refresh_disabled_providers', array($api_url));
        }
        return self::usable_list($stored);
    }

    /**
     * The disabled providers for a shopper's pick, at most a minute old. Reuses a list fetched in
     * the last 60 s, otherwise asks CeyPay (2 s timeout). Returns null when the last attempt
     * failed, so the caller lets CeyPay's own refusal at payment creation decide.
     *
     * @param string $api_url CeyPay API base URL.
     * @return string[]|null Disabled provider IDs, or null if unknown
     */
    public static function recent_disabled_providers($api_url)
    {
        $stored = get_option(self::disabled_providers_key($api_url), null);
        if (is_array($stored) && isset($stored['list'], $stored['at']) && is_array($stored['list'])
            && time() - (int) $stored['at'] < MINUTE_IN_SECONDS) {
            // Also skips retrying a failed attempt for a minute
            $ok = isset($stored['ok_at']) && (int) $stored['ok_at'] === (int) $stored['at'];
            return $ok ? $stored['list'] : null;
        }
        return self::refresh_disabled_providers($api_url, true);
    }

    /**
     * Fetch inline, one request at a time: while another request holds the lock (at most 30 s),
     * return $fallback instead of also waiting on the API.
     *
     * @param string   $api_url  CeyPay API base URL.
     * @param string[] $fallback List to use while another request is fetching.
     * @return string[]
     */
    private static function refresh_inline($api_url, $fallback)
    {
        $lock = self::disabled_providers_key($api_url) . '_lock';
        if (! add_option($lock, time(), '', false)) {
            if (time() - (int) get_option($lock, 0) < 30) {
                return $fallback;
            }
            update_option($lock, time(), false); // left behind by a request that died mid-fetch
        }
        $list = self::refresh_disabled_providers($api_url);
        delete_option($lock);
        return $list;
    }

    /**
     * The stored list, or an empty one once the last good fetch is over an hour old, so a stale
     * "all off" list can't hide CeyPay for the length of an API outage.
     *
     * @param array $stored Option value: list, at (last attempt), ok_at (last good fetch).
     * @return string[]
     */
    private static function usable_list($stored)
    {
        $ok_at = isset($stored['ok_at']) ? (int) $stored['ok_at'] : 0;
        return (time() - $ok_at > HOUR_IN_SECONDS) ? array() : $stored['list'];
    }

    /**
     * Fetch the disabled providers from CeyPay and store them with the time of the attempt. Runs
     * from WP-Cron (ceypay_refresh_disabled_providers), and inline as described above.
     *
     * @param string $api_url CeyPay API base URL.
     * @param bool   $strict  When true, return null instead of the last known list if the fetch fails.
     * @return string[]|null Disabled provider IDs
     */
    public static function refresh_disabled_providers($api_url, $strict = false)
    {
        $key = self::disabled_providers_key($api_url);

        $response = wp_remote_get(trailingslashit($api_url) . 'payment/providers', array(
            'timeout' => 2,
            'headers' => array('Accept' => 'application/json')
        ));
        $body = is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)
            ? null
            : json_decode(wp_remote_retrieve_body($response), true);

        if (! isset($body['providers']) || ! is_array($body['providers'])) {
            if (is_wp_error($response)) {
                $reason = $response->get_error_message();
            } elseif (200 !== wp_remote_retrieve_response_code($response)) {
                $reason = 'HTTP ' . wp_remote_retrieve_response_code($response);
            } else {
                $reason = 'response has no providers list';
            }
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning('Failed to fetch CeyPay payment provider status: ' . $reason, array('source' => 'ceypay'));
            }
            // Keep the last good list and its time (none at first) and stamp the attempt, so the
            // next one goes through WP-Cron in 5 minutes instead of blocking a page load
            $stored = get_option($key, null);
            $last = (is_array($stored) && isset($stored['list']) && is_array($stored['list'])) ? $stored['list'] : array();
            $ok_at = (is_array($stored) && isset($stored['ok_at'])) ? (int) $stored['ok_at'] : 0;
            $stored = array('list' => $last, 'at' => time(), 'ok_at' => $ok_at);
            update_option($key, $stored, false);
            return $strict ? null : self::usable_list($stored);
        }

        $disabled = array();
        foreach ($body['providers'] as $item) {
            // The API sends a JSON boolean; 0 and "false" are read as off too
            if (isset($item['id'], $item['enabled']) && is_string($item['id'])
                && in_array($item['enabled'], array(false, 0, '0', 'false'), true)) {
                $id = strtoupper($item['id']);
                // Provider IDs only ever look like BINANCE or KUCOIN; drop anything else
                if (preg_match('/^[A-Z0-9_]{1,32}$/', $id)) {
                    $disabled[] = $id;
                }
            }
        }

        $now = time();
        update_option($key, array('list' => $disabled, 'at' => $now, 'ok_at' => $now), false);
        return $disabled;
    }

    /**
     * Option name for the disabled providers of one CeyPay API (live and test mode differ).
     *
     * @param string $api_url CeyPay API base URL.
     * @return string
     */
    private static function disabled_providers_key($api_url)
    {
        return 'ceypay_disabled_providers_' . md5($api_url);
    }

    /**
     * Fetch and cache the webhook public key for ED25519 verification
     *
     * @return string|false The public key or false on failure
     */
    private function get_webhook_public_key()
    {
        // Check transient cache first
        $cached_key = get_transient('ceypay_webhook_public_key');
        if (false !== $cached_key) {
            return $cached_key;
        }

        // Determine API URL based on mode
        $public_key_url = trailingslashit($this->api_url) . 'merchant/webhook-public-key';

        $response = wp_remote_get($public_key_url, array(
            'timeout' => 15,
            'headers' => array('Accept' => 'application/json')
        ));

        if (is_wp_error($response)) {
            $this->log('Failed to fetch webhook public key: ' . $response->get_error_message());
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (! isset($body['publicKey'])) {
            $this->log('Invalid public key response from API.');
            return false;
        }

        $public_key = $body['publicKey'];

        // Cache for 1 hour
        set_transient('ceypay_webhook_public_key', $public_key, HOUR_IN_SECONDS);

        return $public_key;
    }

    /**
     * Verify ED25519 signature
     *
     * @param string $signature Base64 encoded signature
     * @param string $message   The message that was signed
     * @param string $public_key PEM formatted public key
     * @return bool
     */
    private function verify_ed25519_signature($signature, $message, $public_key)
    {
        // Check if sodium is available
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            $this->log('Sodium extension not available for ED25519 verification.');
            return false;
        }

        try {
            // Decode base64 signature
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Required for signature verification
            $signature_binary = base64_decode($signature, true);
            if (false === $signature_binary) {
                $this->log('Failed to decode base64 signature.');
                return false;
            }

            // Extract raw public key from PEM format
            $public_key_clean = str_replace(array('-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n", "\r"), '', $public_key);
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Required for key parsing
            $public_key_der = base64_decode($public_key_clean, true);

            if (false === $public_key_der) {
                $this->log('Failed to decode public key.');
                return false;
            }

            // ED25519 public keys in DER format have a 12-byte header, raw key is 32 bytes
            // The DER structure is: 30 2a 30 05 06 03 2b 65 70 03 21 00 [32 bytes of key]
            if (strlen($public_key_der) === 44) {
                // Standard DER encoded ED25519 public key
                $raw_public_key = substr($public_key_der, 12);
            } elseif (strlen($public_key_der) === 32) {
                // Already raw key
                $raw_public_key = $public_key_der;
            } else {
                $this->log('Unexpected public key length: ' . strlen($public_key_der));
                return false;
            }

            // Verify the signature
            return sodium_crypto_sign_verify_detached($signature_binary, $message, $raw_public_key);
        } catch (Exception $e) {
            $this->log('ED25519 verification error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Webhook Handler
     */
    public function webhook_handler()
    {
        $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if ('POST' !== $request_method) {
            status_header(405);
            exit;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw JSON needed for signature verification
        $payload_json = file_get_contents('php://input');
        $payload = json_decode($payload_json, true);

        // Logging
        // $this->log( 'Webhook received: ' . $payload_json ); // Disabled raw logging for security

        // Get signature and timestamp from headers
        $signature = '';
        $timestamp = '';

        if (isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])) {
            $signature = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']));
        }

        if (isset($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'])) {
            $timestamp = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP']));
        }

        // Validate timestamp to prevent replay attacks (must be within 5 minutes)
        if (empty($timestamp) || ! is_numeric($timestamp)) {
            $this->log('Webhook timestamp missing or invalid.');
            status_header(401);
            exit;
        }

        $current_time = time();
        // Convert timestamp from milliseconds to seconds if needed
        $timestamp_value = intval($timestamp);
        if ($timestamp_value > 9999999999) {
            $timestamp_value = floor($timestamp_value / 1000);
        }
        $time_diff = abs($current_time - $timestamp_value);
        if ($time_diff > 300) { // 5 minutes = 300 seconds
            $this->log('Webhook timestamp too old or invalid. Difference: ' . $time_diff . ' seconds.');
            status_header(401);
            exit;
        }

        // ED25519 Signature Verification
        $public_key = $this->get_webhook_public_key();

        if (false === $public_key) {
            $this->log('Failed to retrieve webhook public key for verification.');
            status_header(500);
            exit;
        }

        // Construct the signature payload: timestamp + json_payload
        $signature_payload = $timestamp . $payload_json;

        // Verify ED25519 signature
        $is_valid = $this->verify_ed25519_signature($signature, $signature_payload, $public_key);

        if (! $is_valid) {
            $this->log('Webhook ED25519 signature verification failed.');
            status_header(401);
            exit;
        }

        $this->log('Webhook ED25519 signature verified successfully.');

        // Check for duplicate webhook processing
        $transaction_id_raw = isset($payload['paymentId']) ? $payload['paymentId'] : (isset($payload['transactionId']) ? $payload['transactionId'] : null);
        if ($transaction_id_raw) {
            $webhook_id = 'ceypay_webhook_' . md5($transaction_id_raw . $timestamp);
            if (get_transient($webhook_id)) {
                $this->log('Duplicate webhook detected and ignored: ' . sanitize_text_field($transaction_id_raw));
                status_header(200);
                exit;
            }
            // Mark this webhook as processed for 1 hour
            set_transient($webhook_id, true, HOUR_IN_SECONDS);
        }

        if (! $payload || (! isset($payload['paymentId']) && ! isset($payload['transactionId'])) || ! isset($payload['status'])) {
            $this->log('Invalid webhook payload.');
            status_header(400);
            exit;
        }

        $transaction_id = isset($payload['paymentId']) ? sanitize_text_field($payload['paymentId']) : sanitize_text_field($payload['transactionId']);
        $status = sanitize_text_field($payload['status']);

        $this->log("Processing webhook for Transaction ID: $transaction_id, Status: $status");

        if ('SUCCESS' === $status || 'PAID' === $status) {
            // Find order by transaction ID using WooCommerce's native transaction_id field
            $orders = wc_get_orders(array(
                'limit'          => 1,
                'transaction_id' => $transaction_id,
                'return'         => 'ids',
            ));

            if (! empty($orders)) {
                $order_id = $orders[0];
                $order = wc_get_order($order_id);

                if ($order) {
                    if (! $order->has_status(array('processing', 'completed'))) {
                        $order->payment_complete($transaction_id);
                        $order->add_order_note(__('Payment confirmed via CeyPay Webhook.', 'ceypay-payment-gateway'));
                        $this->log("Order #$order_id marked as paid.");

                        // ceypay:analytics-start
                        // Track webhook success via GA4 Measurement Protocol
                        if (class_exists('CeyPay_Analytics')) {
                            $analytics = CeyPay_Analytics::get_instance();
                            $provider = $order->get_meta('_ceypay_provider');
                            $client_id = $order->get_meta('_ceypay_ga_client_id');
                            $analytics->track_webhook_success(
                                $order_id,
                                $provider,
                                $order->get_total(),
                                $order->get_currency(),
                                $client_id
                            );
                        }
                        // ceypay:analytics-end
                    } else {
                        $this->log("Order #$order_id is already processed.");
                    }

                    status_header(200);
                    exit;
                }
            } else {
                $this->log("No order found for Transaction ID: $transaction_id");
            }
        } elseif ('USER_REVIEW' === $status) {
            // Payment is under user review (e.g., manual verification required)
            $orders = wc_get_orders(array(
                'limit'          => 1,
                'transaction_id' => $transaction_id,
                'return'         => 'ids',
            ));

            if (! empty($orders)) {
                $order_id = $orders[0];
                $order = wc_get_order($order_id);

                if ($order) {
                    // Store the USER_REVIEW status in order meta for polling to pick up
                    $order->update_meta_data('_ceypay_payment_status', 'USER_REVIEW');
                    $order->save();
                    $order->add_order_note(__('Payment is under user review via CeyPay.', 'ceypay-payment-gateway'));
                    $this->log("Order #$order_id marked as USER_REVIEW.");

                    status_header(200);
                    exit;
                }
            }
        } elseif ('EXPIRED' === $status) {
            // QR code expired - allow user to refresh and try again
            $orders = wc_get_orders(array(
                'limit'          => 1,
                'transaction_id' => $transaction_id,
                'return'         => 'ids',
            ));

            if (! empty($orders)) {
                $order_id = $orders[0];
                $order = wc_get_order($order_id);

                if ($order) {
                    // Store the EXPIRED status in order meta for polling to pick up
                    $order->update_meta_data('_ceypay_payment_status', 'EXPIRED');
                    $order->save();
                    $order->add_order_note(__('Payment QR code expired via CeyPay. User can refresh to try again.', 'ceypay-payment-gateway'));
                    $this->log("Order #$order_id QR code expired.");

                    status_header(200);
                    exit;
                }
            }
        } elseif ('FAILED' === $status) {
            // Payment failed - mark order as failed
            $orders = wc_get_orders(array(
                'limit'          => 1,
                'transaction_id' => $transaction_id,
                'return'         => 'ids',
            ));

            if (! empty($orders)) {
                $order_id = $orders[0];
                $order = wc_get_order($order_id);

                if ($order) {
                    if (! $order->has_status(array('cancelled', 'failed', 'refunded'))) {
                        $order->update_status('failed', __('Payment failed via CeyPay Webhook.', 'ceypay-payment-gateway'));
                        $this->log("Order #$order_id marked as failed.");

                        // ceypay:analytics-start
                        // Track webhook failure via GA4 Measurement Protocol
                        if (class_exists('CeyPay_Analytics')) {
                            $analytics = CeyPay_Analytics::get_instance();
                            $provider = $order->get_meta('_ceypay_provider');
                            $client_id = $order->get_meta('_ceypay_ga_client_id');
                            $analytics->track_webhook_failed(
                                $order_id,
                                $provider,
                                $order->get_total(),
                                $order->get_currency(),
                                $client_id
                            );
                        }
                        // ceypay:analytics-end
                    }

                    status_header(200);
                    exit;
                }
            }
        }

        status_header(200);
        exit;
    }

    /**
     * Logger helper
     */
    public function log($message)
    {
        if ('yes' === $this->get_option('testmode')) {
            if (empty($this->logger)) {
                $this->logger = wc_get_logger();
            }
            $this->logger->info($message, array('source' => 'ceypay'));
        }
    }
}
