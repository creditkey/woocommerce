<?php

use CreditKey\Api;
use CreditKey\Checkout;
use CreditKey\Exceptions\ApiUnauthorizedException;
use CreditKey\Exceptions\CheckoutIdentityConflictException;
use CreditKey\Exceptions\InvalidRequestException;
use CreditKey\Exceptions\NotFoundException;
use CreditKey\Exceptions\UnknownOutcomeException;
use CreditKey\Main;
use CreditKey\Models\Address;
use CreditKey\Models\CartItem;
use CreditKey\Models\Charges;
use CreditKey\Orders;


class WC_Credit_Key extends WC_Payment_Gateway
{
    /** @var string */
    public $id;
    /** @var string */
    public $method_title;
    /** @var string */
    public $method_description;
    /** @var array */
    public $supports = [];
    /** @var string */
    public $order_button_text;
    /** @var array */
    public $form_fields = [];
    /** @var string */
    public $title;
    /** @var string */
    public $description;
    /** @var string */
    public $enabled;
    /** @var bool */
    public $testmode = false;
    /** @var string */
    public $public_key = '';
    /** @var string */
    public $shared_secret = '';
    /** @var string */
    public $api_url = '';
    /** @var string */
    public $logging = 'no';
    /** @var float|int */
    public $min_checkout = 0;
    /** @var float|int */
    public $min_product = 0;
    /** @var float|int */
    public $min_cart = 0;
    /** @var bool Recursion guard for order update hook */
    private static $isOrderUpdateInProgress = false;
    /**
     * Class constructor
     */
    public function __construct()
    {
        $this->id                 = Main::$gateway_id;
        $this->method_title       = esc_html__('Credit Key', 'credit-key-payment-gateway');
        $this->method_description = esc_html__('Flexible B2B Financing for Your Customers', 'credit-key-payment-gateway');
        $this->supports           = ['products', 'refunds'];
        $this->order_button_text  = __('Continue with Credit Key', 'credit-key-payment-gateway');

        // Method with all the options fields
        $this->init_form_fields();

        // Load the settings.
        $this->init_settings();
        $this->title         = '';
        $this->description   = $this->get_option('description');
        $this->enabled       = $this->get_option('enabled');
        $this->testmode      = ('yes' === $this->get_option('is_test'));
        $this->public_key    = $this->testmode ? $this->get_option('test_public_key') : $this->get_option('public_key');
        $this->shared_secret = $this->testmode ? $this->get_option('test_shared_secret') : $this->get_option('shared_secret');
        $this->api_url       = $this->testmode ? 'https://staging.creditkey.com/app' : 'https://www.creditkey.com/app';
        $this->logging       = $this->get_option('logging');
        $this->min_checkout  = ($this->get_option('min_checkout')) ? $this->get_option('min_checkout') : 0;
        $this->min_product   = ($this->get_option('min_product')) ? $this->get_option('min_product') : 0;
        $this->min_cart      = ($this->get_option('min_cart')) ? $this->get_option('min_cart') : 0;

        // Save payment gateway settings
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [
            $this,
            'process_admin_options'
        ]);
        add_action('woocommerce_api_credit_key', [$this, 'webhook']);

        // Is displayed in checkout
        add_filter('woocommerce_available_payment_gateways', [$this, 'credit_key_gateway_enable_condition']);

        add_action('woocommerce_order_status_completed', [$this, 'call_credit_key_order_confirm'], 10, 1);
        add_action('woocommerce_order_status_cancelled', [$this, 'call_credit_key_order_cancel'], 10, 1);
        add_action('woocommerce_order_status_returned', [$this, 'call_credit_key_order_cancel'], 10, 1);
        add_action('woocommerce_order_status_refunded', [$this, 'call_credit_key_order_refund'], 10, 1);
        add_action('woocommerce_after_order_object_save', [$this, 'sync_saved_order'], 10, 1);

        add_filter('wc_order_statuses', [$this, 'control_order_statuses'], 10, 1);
        add_action('admin_enqueue_scripts', [$this, 'dashboard_payment_scripts']);

        add_filter('woocommerce_gateway_icon', [$this, 'change_gateway_icon'], 10, 2);

        add_action('wp_enqueue_scripts', [$this, 'payment_scripts']);

        add_action('woocommerce_before_order_object_save', [$this, 'prevent_unauthorized_status_change'], 10, 1);
        add_filter('woocommerce_valid_order_statuses_for_payment_complete', [$this, 'allow_awaiting_status_payment_complete'], 10, 2);
    }

    private function awaiting_status_options(): array
    {
        $options = [];
        $paid_statuses = array_map(static function ($status): string {
            return strpos((string) $status, 'wc-') === 0 ? substr((string) $status, 3) : (string) $status;
        }, wc_get_is_paid_statuses());
        foreach (wc_get_order_statuses() as $name => $label) {
            $status = strpos($name, 'wc-') === 0 ? substr($name, 3) : $name;
            if (!in_array($status, array_merge(['processing', 'completed'], $paid_statuses, ['refunded', 'cancelled', 'failed', 'checkout-draft', 'returned', 'return']), true)) {
                $options[$status] = $label;
            }
        }

        return $options;
    }

    private function awaiting_status(): string
    {
        $status = $this->get_option('awaiting_status', 'pending');
        return is_string($status) && isset($this->awaiting_status_options()[$status]) ? $status : 'pending';
    }

    public function allow_awaiting_status_payment_complete(array $statuses, $order = null): array
    {
        if ($order && $order->get_payment_method() === $this->id) {
            $status = $order->get_meta('ck_awaiting_status', true) ?: $this->awaiting_status();
            if (!in_array($status, $statuses, true)) {
                $statuses[] = $status;
            }
        }

        return $statuses;
    }

    /**
     * Plugin options
     */

    public function init_form_fields()
    {
        $this->form_fields = [
            'enabled'      => [
                'title'       => esc_html__('Enable Credit Key Payment Gateway', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Enable/Disable', 'credit-key-payment-gateway'),
                'type'        => 'checkbox',
                'description' => '',
                'default'     => 'no'
            ],
            'description'  => [
                'title'       => esc_html__('Payment Method Description', 'credit-key-payment-gateway'),
                'type'        => 'textarea',
                'description' => esc_html__('Description under payment method in checkout.', 'credit-key-payment-gateway'),
                'default'     => esc_html__('Pay the order via Secret Key payment gateway.', 'credit-key-payment-gateway'),
            ],
            'min_checkout' => [
                'title'       => esc_html__('Minimum Order Amount', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Show/Hide', 'credit-key-payment-gateway'),
                'type'        => 'number',
                'description' => 'The minimum order amount to offer Credit Key as a payment method in checkout.',
                'default'     => 0
            ],
            'is_test'      => [
                'title'       => esc_html__('API Mode', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Staging', 'credit-key-payment-gateway'),
                'type'        => 'checkbox',
                'description' => '',
                'default'     => 'no'
            ],
            'public_key'   => [
                'title' => esc_html__('Production Public Key', 'credit-key-payment-gateway'),
                'type'  => 'text',
            ],

            'test_public_key' => [
                'title' => esc_html__('Staging Public Key', 'credit-key-payment-gateway'),
                'type'  => 'text',
            ],

            'shared_secret' => [
                'title' => esc_html__('Production Shared Secret', 'credit-key-payment-gateway'),
                'type'  => 'text',
            ],

            'test_shared_secret'             => [
                'title' => esc_html__('Staging Shared Secret', 'credit-key-payment-gateway'),
                'type'  => 'text',
            ],
            'awaiting_status' => [
                'title'       => esc_html__('Order Status While Awaiting Credit Key', 'credit-key-payment-gateway'),
                'description' => esc_html__('Status of an order after the customer is sent to Credit Key and before the application is approved.', 'credit-key-payment-gateway'),
                'type'        => 'select',
                'default'     => 'pending',
                'options'     => $this->awaiting_status_options(),
            ],
            'product_page'                   => [
                'title'       => esc_html__('Show Credit Key on product pages', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Show the Credit Key under price label in product pages', 'credit-key-payment-gateway'),
                'type'        => 'checkbox',
                'description' => '',
                'default'     => 'no'
            ],
            'promo_message_product_selector' => [
                'title'       => esc_html__('Custom selector for promo message on product page', 'credit-key-payment-gateway'),
                'type'        => 'text',
                'description' => '',
            ],
            'min_product'                    => [
                'title'       => esc_html__('Minimum Product Price', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Show/Hide', 'credit-key-payment-gateway'),
                'type'        => 'number',
                'description' => 'The minimum price for a product where the promotion should be displayed (in dollars).',
                'default'     => 0
            ],
            'cart_page'                      => [
                'title'       => esc_html__('Show Credit Key on Cart Page', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Show the Credit Key under cart total on cart page', 'credit-key-payment-gateway'),
                'type'        => 'checkbox',
                'description' => '',
                'default'     => 'no'
            ],
            'promo_message_cart_selector'    => [
                'title'       => esc_html__('Custom selector for promo message on cart page', 'credit-key-payment-gateway'),
                'type'        => 'text',
                'description' => '',
            ],
            'min_cart'                       => [
                'title'       => esc_html__('Minimum Cart Total', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Show/Hide', 'credit-key-payment-gateway'),
                'type'        => 'number',
                'description' => 'The minimum cart total where the promotion should be displayed (in dollars).',
                'default'     => 0
            ],
            'cart_alignment_desktop'         => [
                'title'       => 'Cart Page Alignment for Desktop',
                'description' => 'Cart page text can be aligned left, centered, or right for desktop devices',
                'type'        => 'select',
                'options'     => [
                    'right'    => 'Right',
                    'centered' => 'Centered',
                    'left'     => 'Left'
                ]
            ],
            'cart_alignment_mobile'          => [
                'title'       => 'Cart Page Alignment for Mobile',
                'description' => 'Cart page text can be aligned left, centered, or right for mobile devices',
                'type'        => 'select',
                'options'     => [
                    'right'    => 'Right',
                    'centered' => 'Centered',
                    'left'     => 'Left'
                ]
            ],
            'logging'                        => [
                'title'       => esc_html__('Enable logging', 'credit-key-payment-gateway'),
                'label'       => esc_html__('Enable/Disable', 'credit-key-payment-gateway'),
                'type'        => 'checkbox',
                'description' => '',
                'default'     => 'no'
            ],
        ];
    }

    public function dashboard_payment_scripts($hook_suffix = '')
    {
        if ($hook_suffix !== 'woocommerce_page_wc-settings'
            || ($_GET['page'] ?? '') !== 'wc-settings'
            || ($_GET['section'] ?? '') !== $this->id) {
            return;
        }

        wp_register_script('creditkey-dashboard-scripts', Main::$plugin_url . 'assets/js/scripts-dashboard.js', ['jquery'], Main::VERSION);
        wp_enqueue_script('creditkey-dashboard-scripts');
    }

    private function get_customer_id()
    {
        if (is_user_logged_in()) {
            $customerId = get_current_user_id();
        } else {
            $customerId = 0;
        }

        return $customerId;
    }

    public function payment_scripts()
    {
        wp_enqueue_style('credit-key-styles', Main::$plugin_url . 'assets/css/styles.css', [], Main::VERSION);
    }

    public function lets_log($e)
    {
        if ($this->logging == 'yes') {
            $message = $e->getMessage();
            $code    = $e->getCode();
            $file    = $e->getFile();
            $line    = $e->getLine();

            $data = [];
            if ($message) {
                $data['message'] = $message;
            }
            if ($code) {
                $data['code'] = $code;
            }
            if ($file) {
                $data['file'] = $file;
            }
            if ($line) {
                $data['line'] = $line;
            }

            wc_get_logger()->debug(print_r($data, true), ['source' => $this->id]);
        }
    }

    private function log_debug($data)
    {
        if ($this->logging === 'yes') {
            wc_get_logger()->debug(print_r($data, true), ['source' => $this->id]);
        }
    }

    private function is_returned_order($order)
    {
        if (!$order) {
            return false;
        }

        return in_array($order->get_status(), ['returned', 'return', 'wc-returned'], true);
    }

    public function credit_key_gateway_enable_condition($available_gateways)
    {
        if (!is_admin() && is_checkout()) {
            try {
                $cart_items = [];
                $cart_total = 0.0;

                // Support order-pay endpoint where the cart is empty
                $is_order_pay = ( function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay') )
                    || ( function_exists('is_checkout_pay_page') && is_checkout_pay_page() );

                if ($is_order_pay) {
                    global $wp;
                    $order_id = isset($wp->query_vars['order-pay']) ? absint($wp->query_vars['order-pay']) : 0;
                    if ($order_id) {
                        $order = wc_get_order($order_id);
                        if ($order) {
                            $cart_total = (float) $order->get_total();
                            foreach ($order->get_items() as $item) {
                                $product_id = $item->get_product_id();
                                $name       = $item->get_name();
                                $quantity   = (int) $item->get_quantity();
                                $price      = $quantity > 0 ? (float) $item->get_subtotal() / $quantity : 0.0;
                                $sku        = '';
                                $product    = $item->get_product();
                                if ($product) {
                                    $sku = $product->get_sku();
                                }
                                $cart_items[] = new CartItem($product_id, $name, $price, $sku, $quantity, null, null);
                            }
                        }
                    }
                } else {
                    global $woocommerce;
                    $items = $woocommerce->cart ? $woocommerce->cart->get_cart() : [];
                    if (is_array($items) && !empty($items)) {
                        foreach ($items as $item => $values) {
                            $merchant_id  = $values['data']->get_id();
                            $name         = $values['data']->get_title();
                            $price        = $values['data']->get_price();
                            $quantity     = $values['quantity'];
                            $sku          = $values['data']->get_sku();
                            $cart_items[] = new CartItem($merchant_id, $name, $price, $sku, $quantity, null, null);
                        }
                    }
                    $cart_totals = $woocommerce->cart ? $woocommerce->cart->get_totals() : ['total' => 0];
                    $cart_total  = (float) $cart_totals['total'];
                }

                $min_total   = (float) $this->min_checkout;
                $customerId  = $this->get_customer_id();

                Api::configure($this->api_url, $this->public_key, $this->shared_secret);
                $is_displayed = Checkout::isDisplayedInCheckout($cart_items, $customerId);

                if (!$is_displayed || $cart_total <= $min_total) {
                    unset($available_gateways['credit_key']);
                }
            } catch (Exception $e) {
                $this->lets_log($e);
                unset($available_gateways['credit_key']);
            }
        }

        return $available_gateways;
    }

    //Show Credit Key description on checkout page;
    public function payment_fields()
    {
        echo '<p>' . $this->description . '</p>';
    }

    private function get_order_data($order_id)
    {

        $order = wc_get_order($order_id);

        // Create billing data
        $billing_first_name   = ($order->get_billing_first_name()) ? $order->get_billing_first_name() : null;
        $billing_last_name    = ($order->get_billing_last_name()) ? $order->get_billing_last_name() : null;
        $billing_company_name = ($order->get_billing_company()) ? $order->get_billing_company() : null;
        $billing_email        = ($order->get_billing_email()) ? $order->get_billing_email() : null;
        $billing_address1     = ($order->get_billing_address_1()) ? $order->get_billing_address_1() : null;
        $billing_address2     = ($order->get_billing_address_2()) ? $order->get_billing_address_2() : null;
        $billing_city         = ($order->get_billing_city()) ? $order->get_billing_city() : null;
        $billing_state        = ($order->get_billing_state()) ? $order->get_billing_state() : null;
        $billing_zip          = ($order->get_billing_postcode()) ? $order->get_billing_postcode() : null;
        $billing_phone_number = ($order->get_billing_phone()) ? $order->get_billing_phone() : null;

        $billing_address = new Address($billing_first_name, $billing_last_name, $billing_company_name, $billing_email,
            $billing_address1, $billing_address2, $billing_city, $billing_state, $billing_zip, $billing_phone_number);

        // Create shipping data
        $shipping_first_name   = ($order->get_shipping_first_name()) ? $order->get_shipping_first_name() : null;
        $shipping_last_name    = ($order->get_shipping_last_name()) ? $order->get_shipping_last_name() : null;
        $shipping_company_name = ($order->get_shipping_company()) ? $order->get_shipping_company() : null;
        $shipping_email        = $billing_email;
        $shipping_address1     = ($order->get_shipping_address_1()) ? $order->get_shipping_address_1() : null;
        $shipping_address2     = ($order->get_shipping_address_2()) ? $order->get_shipping_address_2() : null;
        $shipping_city         = ($order->get_shipping_city()) ? $order->get_shipping_city() : null;
        $shipping_state        = ($order->get_shipping_state()) ? $order->get_shipping_state() : null;
        $shipping_zip          = ($order->get_shipping_postcode()) ? $order->get_shipping_postcode() : null;
        $shipping_phone_number = $billing_phone_number;

        $shipping_address = new Address($shipping_first_name, $shipping_last_name, $shipping_company_name, $shipping_email,
            $shipping_address1, $shipping_address2, $shipping_city, $shipping_state, $shipping_zip, $shipping_phone_number);

        // Create Order items data
        $total           = 0;
        $discount_amount = 0;
        $order_items     = [];
        foreach ($order->get_items() as $key => $item) {
            $product       = $item->get_product();
            $product_qty   = intval($item->get_quantity());
            if ($product) {
                $product_id    = $product->get_id();
                $product_name  = $product->get_name();
                $product_price = $product->get_price();
                $product_sku   = $product->get_sku();
                $regular_price = $product->get_regular_price();
            } else {
                $product_id    = $item->get_variation_id() ?: $item->get_product_id();
                $product_name  = $item->get_name();
                $product_price = $product_qty > 0 ? (float) $item->get_subtotal() / $product_qty : 0;
                $product_sku   = '';
                $regular_price = $product_price;
            }
            $order_items[] = new CartItem($product_id, $product_name, $product_price, $product_sku, $product_qty, null, null);

            $total           += $regular_price * $product_qty;
            $discount_amount += ($regular_price - $product_price) * $product_qty;
        }
        $total           = number_format($total, 2, '.', '');
        $discount_amount = number_format($discount_amount + $order->get_total_discount(), 2, '.', '');
        $shipping        = number_format($order->get_shipping_total(), 2, '.', '');
        $tax             = number_format($order->get_total_tax(), 2, '.', '');
        $grand_total     = number_format($order->get_total(), 2, '.', '');

        // Create charges data
        $charges = new Charges($total, $shipping, $tax, $discount_amount, $grand_total);

        return [
            'order_items'      => $order_items,
            'billing_address'  => $billing_address,
            'shipping_address' => $shipping_address,
            'charges'          => $charges,
        ];
    }

    public function process_payment($order_id)
    {
        $release = $this->try_checkout_lock([(int) $order_id]);
        if (!$release) {
            throw new Exception(__('A Credit Key payment is already in progress for this order. Wait for it to finish before trying again.', 'credit-key-payment-gateway'));
        }
        try {
            return $this->begin_payment($order_id);
        } finally {
            $release();
        }
    }

    private function begin_payment($order_id)
    {
        $order = $this->read_checkout_order((int) $order_id);
        if ($order && $order->get_meta('ck_checkout_completion_hold', true)) {
            throw new Exception(__('This payment needs reconciliation. Please contact Credit Key support before trying again.', 'credit-key-payment-gateway'));
        }
        if ($order && (string) $order->get_meta('ck_remote_completion_id', true) !== '') {
            throw new Exception(__('Credit Key has already completed this payment. Please return from the original checkout or contact support to finish the order instead of trying again.', 'credit-key-payment-gateway'));
        }
        if ($order && (string) $order->get_meta('ck_order_id', true) !== ''
            && (string) $order->get_meta('ck_checkout_session_id', true) === '') {
            throw new Exception(__('This order has a previous Credit Key payment attempt. Contact Credit Key support to verify its outcome before trying again.', 'credit-key-payment-gateway'));
        }
        if (!$order || $order->get_payment_method() !== $this->id || $order->is_paid()
            || $order->has_status(['cancelled', 'refunded']) || $this->is_returned_order($order)) {
            throw new Exception(__('This order cannot be paid with Credit Key.', 'credit-key-payment-gateway'));
        }

        $order_data       = $this->get_order_data($order_id);
        $order_items      = $order_data['order_items'];
        $billing_address  = $order_data['billing_address'];
        $shipping_address = $order_data['shipping_address'];
        $charges          = $order_data['charges'];
        $customerId       = $this->get_customer_id();

        $remoteId = $this->get_credit_key_merchant_order_id($order_id);

        $returnUrl = home_url() . '/wc-api/credit_key?order_id=' . urlencode($order_id) . '&id=%CKKEY%';

        $cancelUrl = (function_exists('is_checkout_pay_page') && is_checkout_pay_page())
            ? $order->get_checkout_payment_url()
            : wc_get_checkout_url();

        $this->log_debug([
            'action'            => 'credit_key_begin_checkout_before',
            'order_id'          => $order_id,
            'merchant_order_id' => $remoteId,
            'return_url'        => $returnUrl,
            'cancel_url'        => $cancelUrl,
        ]);

        Api::configure($this->api_url, $this->public_key, $this->shared_secret);
        $session = Checkout::beginCheckoutSession(
            $order_items,
            $billing_address,
            $shipping_address,
            $charges,
            $remoteId,
            $customerId,
            $returnUrl,
            $cancelUrl,
            $returnUrl,
            'redirect'
        );

        $customerCheckoutUrl = $session->checkout_url ?? null;
        $session_id = $session->id ?? null;
        if (!is_string($customerCheckoutUrl) || trim($customerCheckoutUrl) === ''
            || !is_string($session_id) || $session_id === '' || sanitize_text_field($session_id) !== $session_id) {
            throw new Exception(__('Credit Key could not start checkout. Please try again.', 'credit-key-payment-gateway'));
        }

        $order->update_meta_data('ck_merchant_order_id', $remoteId);
        $order->update_meta_data('ck_checkout_session_id', $session_id);
        $order->save_meta_data();
        $order->read_meta_data(true);
        if ($order->get_meta('ck_checkout_session_id', true) !== $session_id
            || $order->get_meta('ck_merchant_order_id', true) !== $remoteId) {
            throw new Exception(__('Credit Key could not start checkout. Please try again.', 'credit-key-payment-gateway'));
        }

        $awaiting_status = $this->awaiting_status();
        $order->update_meta_data('ck_awaiting_status', $awaiting_status);
        if (!$order->is_paid() && !$order->has_status(['cancelled', 'refunded', $awaiting_status]) && !$this->is_returned_order($order)) {
            $order->update_status($awaiting_status, __('Customer sent to Credit Key.', 'credit-key-payment-gateway'));
        } else {
            $order->save();
        }

        $this->log_debug([
            'action'            => 'credit_key_begin_checkout_after',
            'order_id'          => $order_id,
            'merchant_order_id' => $remoteId,
            'checkout_url'      => $customerCheckoutUrl,
        ]);

        return ['result' => 'success', 'redirect' => $customerCheckoutUrl];
    }

    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = wc_get_order($order_id);
        $ck_order_id = $order ? $order->get_meta('ck_order_id', true) : '';
        if (!empty($ck_order_id) && $amount > 0) {

            $is_confirmed = $order ? $order->get_meta('ck_is_confirmed', true) : '';

            if ($is_confirmed) {
                return $this->send_credit_key_refund($order, $ck_order_id, $amount);
            } else {
                return false;
            }

        }
    }

    private function send_credit_key_refund($order, $ck_order_id, $amount)
    {
        $message = __('A previous Credit Key refund may have been processed. Contact Credit Key support to confirm the outcome before retrying.', 'credit-key-payment-gateway');
        if ($order->get_meta('_ck_refund_pending_review', true) !== '') {
            return new WP_Error('credit_key_refund_pending_review', $message);
        }

        Api::configure($this->api_url, $this->public_key, $this->shared_secret);
        try {
            Orders::refund($ck_order_id, $amount);
        } catch (UnknownOutcomeException $error) {
            $order->update_meta_data('_ck_refund_pending_review', $amount);
            $order->save_meta_data();
            $order->add_order_note(sprintf(
                __('Credit Key could not confirm the outcome of a refund for %1$s (Credit Key order %2$s).', 'credit-key-payment-gateway'),
                wc_format_decimal($amount, wc_get_price_decimals()),
                $ck_order_id
            ) . ' ' . $message);
            return new WP_Error('credit_key_refund_pending_review', $message);
        }

        $total_refunded = (float) $order->get_meta('ck_refunded_amount', true) + (float) $amount;
        $order->update_meta_data('ck_refunded_amount', $total_refunded);
        $order->update_meta_data('ck_is_refunded', $total_refunded >= (float) $order->get_total());
        $order->save_meta_data();

        return true;
    }

    public function webhook() {
        if (!isset($_GET['id'], $_GET['order_id'])) {
            wp_die();
            return;
        }
        $ck_order_id = sanitize_text_field(wp_unslash($_GET['id']));
        $order_number = sanitize_text_field(wp_unslash($_GET['order_id']));
        $order_id = ctype_digit($order_number) ? (int) $order_number : 0;
        $legacy_id = $this->legacy_callback_order_id($order_number);
        if (!$order_id && !$legacy_id) {
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }
        $release = $this->try_checkout_lock([$order_id, $legacy_id]);
        if (!$release) {
            header('Retry-After: 5');
            wp_die(esc_html__('A Credit Key payment is already in progress for this order. Try this return again shortly.', 'credit-key-payment-gateway'), '', ['response' => 503]);
            return;
        }
        try {
            $this->handle_webhook($ck_order_id, $order_number, $order_id, $legacy_id);
        } finally {
            $release();
        }
    }

    private function handle_webhook(string $ck_order_id, string $order_number, int $order_id, int $legacy_id)
    {
        if ($order_id || $legacy_id) {
            $order = $this->read_checkout_order($order_id);
            $legacy_order = $legacy_id === $order_id ? $order : $this->read_checkout_order($legacy_id);
            if ($legacy_order && $legacy_order->get_payment_method() !== $this->id) {
                $legacy_order = null;
            }

            $this->log_debug([
                'action'      => 'credit_key_webhook_received',
                'order_id'    => $order_id,
                'ck_order_id' => $ck_order_id,
            ]);

            if (!$order && !$legacy_order) {
                $this->log_debug([
                    'action'   => 'credit_key_webhook_redirect',
                    'reason'   => 'missing_order',
                    'order_id' => $order_id,
                    'redirect' => wc_get_checkout_url(),
                ]);
                wp_safe_redirect(wc_get_checkout_url());
                exit;
            }

            if (!$legacy_order && $order->get_payment_method() !== $this->id) {
                $this->log_debug([
                    'action'         => 'credit_key_webhook_redirect',
                    'reason'         => 'wrong_payment_method',
                    'order_id'       => $order->get_id(),
                    'payment_method' => $order->get_payment_method(),
                    'redirect'       => wc_get_checkout_url(),
                ]);
                wp_safe_redirect(wc_get_checkout_url());
                exit;
            }

            Api::configure($this->api_url, $this->public_key, $this->shared_secret);
            $remote_order = null;

            try {
                $remote_order = Orders::find($ck_order_id);
            } catch (Exception $e) {
                $this->lets_log($e);
                $this->log_debug([
                    'action'      => 'credit_key_find_order_skipped',
                    'reason'      => 'find_order_failed',
                    'order_id'    => ($order ?: $legacy_order)->get_id(),
                    'ck_order_id' => $ck_order_id,
                ]);
            }

            $remote_merchant_id = $remote_order ? (string) $remote_order->getMerchantOrderId() : '';
            $internal_order = $order
                && $order->get_payment_method() === $this->id
                && ctype_digit($order_number)
                && (string) $order->get_id() === $order_number ? $order : null;
            if ($internal_order && $legacy_id === $order_id) {
                $legacy_order = null;
            }
            $expected_merchant_id = $internal_order ? $this->callback_merchant_order_id($internal_order) : '';
            $internal_matches = $internal_order && $this->checkout_callback_matches($internal_order, $ck_order_id, $remote_order);
            $legacy_matches = $legacy_order && $this->checkout_callback_matches($legacy_order, $ck_order_id, $remote_order);

            if ($internal_matches && $legacy_matches) {
                $internal_matches = false;
                $legacy_matches = false;
            } elseif ($legacy_matches) {
                $order = $legacy_order;
                $expected_merchant_id = $this->callback_merchant_order_id($order);
                $internal_matches = true;
            }

            if (!$internal_matches) {
                $this->log_debug([
                    'action'              => 'credit_key_webhook_redirect',
                    'reason'              => 'merchant_order_id_mismatch',
                    'order_id'            => $order_id,
                    'ck_order_id'         => $ck_order_id,
                    'expected_merchant_id' => $expected_merchant_id,
                    'remote_merchant_id'  => $remote_merchant_id,
                    'redirect'            => wc_get_checkout_url(),
                ]);
                wp_safe_redirect(wc_get_checkout_url());
                exit;
            }

            if ($order->get_meta('ck_checkout_completed', true) || $order->is_paid()) {
                $this->log_debug([
                    'action'      => 'credit_key_webhook_redirect',
                    'reason'      => 'already_completed',
                    'order_id'    => $order->get_id(),
                    'ck_order_id' => $ck_order_id,
                    'redirect'    => $order->get_checkout_order_received_url(),
                ]);
                wp_safe_redirect($order->get_checkout_order_received_url());
                exit;
            }

            $is_cancelled = $order->get_meta('ck_is_cancelled', true)
                || $order->has_status('cancelled')
                || $this->is_returned_order($order);

            if ($is_cancelled) {
                try {
                    Checkout::cancelCheckout($ck_order_id);
                } catch (Exception $e) {
                    $this->lets_log($e);
                }
                $order->update_meta_data('ck_is_cancelled', true);
                $order->save();
                $this->log_debug([
                    'action'      => 'credit_key_webhook_redirect',
                    'reason'      => 'order_cancelled',
                    'order_id'    => $order->get_id(),
                    'ck_order_id' => $ck_order_id,
                    'redirect'    => wc_get_checkout_url(),
                ]);
                wp_safe_redirect(wc_get_checkout_url());
                exit;
            }

            $this->log_debug([
                'action'            => 'credit_key_complete_checkout_before',
                'order_id'          => $order->get_id(),
                'ck_order_id'       => $ck_order_id,
                'merchant_order_id' => $expected_merchant_id,
            ]);

            $completion_error = '';
            $remote_completion_replayed = $order->get_meta('ck_remote_completion_id', true) === $ck_order_id;
            if ($remote_completion_replayed) {
                $complete_checkout = true;
            } else {
                $hold = ['session_id' => $ck_order_id, 'reason' => 'unknown_outcome'];
                $order->update_meta_data('ck_checkout_completion_hold', $hold);
                $order->save_meta_data();
                $order->read_meta_data(true);
                if ($order->get_meta('ck_checkout_completion_hold', true) !== $hold) {
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                }

                try {
                    $complete_checkout = Checkout::completeCheckout($ck_order_id);
                } catch (CheckoutIdentityConflictException $e) {
                    $this->record_checkout_identity_conflict($order, $ck_order_id);
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                } catch (ApiUnauthorizedException | InvalidRequestException | NotFoundException $e) {
                    $this->lets_log($e);
                    $complete_checkout = false;
                    $completion_error = $this->checkout_failure_detail($e);
                } catch (Throwable $e) {
                    $this->note_checkout_completion_hold($order, 'unknown_outcome', $this->checkout_failure_detail($e));
                    $this->lets_log($e);
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                }
            }

            $this->log_debug([
                'action'            => 'credit_key_complete_checkout_after',
                'order_id'          => $order->get_id(),
                'ck_order_id'       => $ck_order_id,
                'merchant_order_id' => $expected_merchant_id,
                'success'           => $complete_checkout,
            ]);

            if ($complete_checkout) {

                if (!$remote_completion_replayed && $remote_merchant_id === '') {
                    try {
                        $remote_order = Orders::find($ck_order_id);
                        if (!$remote_order || (string) $remote_order->getOrderId() === '') {
                            throw new UnexpectedValueException('Unreadable Credit Key order after completion.');
                        }
                    } catch (NotFoundException $e) {
                        $this->lets_log($e);
                    } catch (Throwable $e) {
                        $this->note_checkout_completion_hold($order, 'unknown_outcome', $this->checkout_failure_detail($e));
                        $this->lets_log($e);
                        wp_safe_redirect(wc_get_checkout_url());
                        exit;
                    }
                }

                $verified_merchant_id = $remote_order ? (string) $remote_order->getMerchantOrderId() : '';
                if ($remote_order && !$this->checkout_remote_identity_matches($order, $ck_order_id, $remote_order)) {
                    $this->record_checkout_identity_conflict($order, $ck_order_id);
                    $this->log_debug([
                        'action'              => 'credit_key_webhook_redirect',
                        'reason'              => 'merchant_order_id_mismatch_after_complete',
                        'order_id'            => $order->get_id(),
                        'ck_order_id'         => $ck_order_id,
                        'expected_merchant_id' => $expected_merchant_id,
                        'remote_merchant_id'  => $verified_merchant_id,
                        'redirect'            => wc_get_checkout_url(),
                    ]);
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                }

                if (!$remote_completion_replayed) {
                    $order->update_meta_data('ck_remote_completion_id', $ck_order_id);
                }
                if ($verified_merchant_id !== '' && $order->get_meta('ck_merchant_order_id', true) === '') {
                    $order->update_meta_data('ck_merchant_order_id', $verified_merchant_id);
                }
                $order->update_meta_data('ck_order_id', $ck_order_id);
                $order->save_meta_data();
                $order->read_meta_data(true);
                if ($order->get_meta('ck_remote_completion_id', true) !== $ck_order_id
                    || $order->get_meta('ck_order_id', true) !== $ck_order_id
                    || ($verified_merchant_id !== '' && $order->get_meta('ck_merchant_order_id', true) !== $verified_merchant_id)) {
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                }
                if (!$remote_completion_replayed && !$this->release_checkout_completion_hold($order)) {
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                }
                $order->payment_complete($ck_order_id);
                $order = wc_get_order($order->get_id());
                if (!$order->is_paid()) {
                    $this->log_debug([
                        'action'      => 'credit_key_webhook_redirect',
                        'reason'      => 'payment_not_persisted',
                        'order_id'    => $order->get_id(),
                        'ck_order_id' => $ck_order_id,
                        'redirect'    => wc_get_checkout_url(),
                    ]);
                    wp_safe_redirect(wc_get_checkout_url());
                    exit;
                }
                $order->add_order_note(esc_html__('Order paid via Credit Key.', 'credit-key-payment-gateway'), 1);
                $order->update_meta_data('ck_checkout_completed', true);
                $order->save();
                $this->log_debug([
                    'action'      => 'credit_key_post_payment_complete',
                    'order_id'    => $order->get_id(),
                    'ck_order_id' => $ck_order_id,
                    'status'      => $order->get_status(),
                ]);
                if (function_exists('WC') && WC()->cart) {
                    WC()->cart->empty_cart();
                }
                if ($order->has_status('completed')) {
                    $this->call_credit_key_order_confirm($order->get_id());
                } elseif ($order->has_status(['processing', 'refunded', 'cancelled'])) {
                    $this->call_credit_key_order_update($order->get_id());
                }

                $thank_you_url = $order->get_checkout_order_received_url();
                $this->log_debug([
                    'action'      => 'credit_key_webhook_redirect',
                    'reason'      => 'checkout_completed',
                    'order_id'    => $order->get_id(),
                    'ck_order_id' => $ck_order_id,
                    'redirect'    => $thank_you_url,
                ]);
                wp_safe_redirect($thank_you_url);
                exit;

            } elseif ($order->get_meta('ck_checkout_completed', true) || $order->is_paid()) {
                $this->log_debug([
                    'action'      => 'credit_key_webhook_redirect',
                    'reason'      => 'already_paid_after_complete_failure',
                    'order_id'    => $order->get_id(),
                    'ck_order_id' => $ck_order_id,
                    'redirect'    => $order->get_checkout_order_received_url(),
                ]);
                wp_safe_redirect($order->get_checkout_order_received_url());
                exit;

            } else {
                $this->release_checkout_completion_hold($order);
                $note = __('Credit Key could not complete checkout.', 'credit-key-payment-gateway');
                $order->add_order_note($completion_error === '' ? $note : $note . ' ' . $completion_error);
                $this->log_debug([
                    'action'      => 'credit_key_webhook_redirect',
                    'reason'      => 'complete_checkout_failed',
                    'order_id'    => $order->get_id(),
                    'ck_order_id' => $ck_order_id,
                    'redirect'    => wc_get_checkout_url(),
                ]);
                wp_safe_redirect(wc_get_checkout_url());
                exit;
            }
        }

        wp_die();
    }

    public function call_credit_key_order_confirm($order_id)
    {
        try {
            $order          = wc_get_order($order_id);
            $payment_method = $order->get_payment_method();
            if ($payment_method == $this->id) {
                $is_confirmed = $order->get_meta('ck_is_confirmed', true);
                $ck_order_id  = $order->get_meta('ck_order_id', true);
                $is_cancelled = $order->get_meta('ck_is_cancelled', true)
                    || $order->has_status('cancelled')
                    || $this->is_returned_order($order);

                if (!$is_confirmed && !$is_cancelled) {

                    $order_status = $order->get_status();

                    Api::configure($this->api_url, $this->public_key, $this->shared_secret);

                    $order_data  = $this->get_order_data($order_id);
                    $order_items = $order_data['order_items'];
                    $charges     = $order_data['charges'];

                    $merchant_order_id = $order->get_meta('ck_merchant_order_id', true)
                        ?: $this->get_credit_key_merchant_order_id($order_id);

                    if ($this->logging === 'yes') {
                        wc_get_logger()->debug(print_r([
                            'action'      => 'credit_key_confirm_before',
                            'order_id'    => $order_id,
                            'ck_order_id' => $ck_order_id,
                            'status'      => $order_status,
                            'merchant_no' => $merchant_order_id,
                        ], true), ['source' => $this->id]);
                    }

                    $result = Orders::confirm($ck_order_id, $merchant_order_id, $order_status, $order_items, $charges);

                    if ($this->logging === 'yes') {
                        wc_get_logger()->debug(print_r([
                            'action'      => 'credit_key_confirm_after',
                            'order_id'    => $order_id,
                            'ck_order_id' => $result->getOrderId(),
                            'status'      => $result->getStatus(),
                        ], true), ['source' => $this->id]);
                    }
                    $order->update_meta_data('ck_is_confirmed', true);
                    $order->save();
                }
            }
        } catch (Exception $e) {
            $this->lets_log($e);
        }
    }

    public function call_credit_key_order_cancel($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order || $order->get_payment_method() != $this->id || $order->get_meta('ck_is_cancelled', true)) {
            return;
        }

        $is_cancelled = false;

        try {
            $ck_order_id  = $order->get_meta('ck_order_id', true);
            $this->log_debug([
                'action'      => 'credit_key_cancel_before',
                'order_id'    => $order_id,
                'ck_order_id' => $ck_order_id,
                'status'      => $order->get_status(),
            ]);

            if (!empty($ck_order_id)) {
                Api::configure($this->api_url, $this->public_key, $this->shared_secret);
                Orders::cancel($ck_order_id);
                $is_cancelled = true;
            } else {
                $is_cancelled = true;
            }
        } catch (Exception $e) {
            $this->lets_log($e);
            return;
        }

        if ($is_cancelled) {
            $order->update_meta_data('ck_is_cancelled', true);
            $order->save();
            $this->log_debug([
                'action'      => 'credit_key_cancel_after',
                'order_id'    => $order_id,
                'ck_order_id' => $order->get_meta('ck_order_id', true),
                'status'      => $order->get_status(),
            ]);
        }
    }

    public function call_credit_key_order_refund($order_id)
    {
        try {
            $order          = wc_get_order($order_id);
            $payment_method = $order->get_payment_method();
            if ($payment_method == $this->id) {
                $is_confirmed = $order->get_meta('ck_is_confirmed', true);
                $is_refunded  = $order->get_meta('ck_is_refunded', true);
                $ck_order_id  = $order->get_meta('ck_order_id', true);

                if ($is_confirmed && !empty($ck_order_id)) {
                    $target_refund_amount = (float) $order->get_total();

                    $refunded_amount = (float) $order->get_meta('ck_refunded_amount', true);
                    $remaining_refund_amount = max(0, $target_refund_amount - $refunded_amount);

                    if (!$is_refunded && $remaining_refund_amount > 0) {
                        $this->send_credit_key_refund($order, $ck_order_id, $remaining_refund_amount);
                        return;
                    }
                }
                $order_total = (float) $order->get_total();
                $total_refunded = (float) $order->get_meta('ck_refunded_amount', true);
                $order->update_meta_data('ck_is_refunded', $total_refunded >= $order_total);
                $order->save();
            }
        } catch (Exception $e) {
            $this->lets_log($e);
        }
    }

    public function sync_saved_order($order)
    {
        $this->call_credit_key_order_update($order->get_id());
    }

    public function call_credit_key_order_update($order_id)
    {
        // Prevent recursive loop triggered by $order->save() inside this hook
        if (self::$isOrderUpdateInProgress) {
            return;
        }

        self::$isOrderUpdateInProgress = true;
        try {
            $order = wc_get_order($order_id);
            $payment_method = $order->get_payment_method();

            if ($payment_method === $this->id) {
                $order_status = $order->get_status();

                // Skip non-terminal updates if already confirmed by Credit Key.
                $is_confirmed = $order->get_meta('ck_is_confirmed', true);
                if ($this->is_returned_order($order)) {
                    $this->call_credit_key_order_cancel($order_id);
                    return;
                }

                if ($is_confirmed && !in_array($order_status, ['cancelled', 'returned', 'refunded'], true)) {
                    return;
                }
                $ck_order_id = $order->get_meta('ck_order_id', true);
                if (empty($ck_order_id)) {
                    if ($this->logging === 'yes') {
                        wc_get_logger()->debug(print_r([
                            'action' => 'credit_key_update_skipped',
                            'reason' => 'missing_ck_order_id',
                            'order_id' => $order_id,
                        ], true), ['source' => $this->id]);
                    }
                    return;
                }

                $allowed_statuses = ['processing', 'completed', 'refunded', 'cancelled', 'returned'];
                if (!in_array($order_status, $allowed_statuses, true)) {
                    if ($this->logging === 'yes') {
                        wc_get_logger()->debug(print_r([
                            'action' => 'credit_key_update_skipped',
                            'reason' => 'status_not_allowed',
                            'order_id' => $order_id,
                            'status' => $order_status,
                        ], true), ['source' => $this->id]);
                    }
                    return;
                }
                $order_data = $this->get_order_data($order_id);
                $order_items = $order_data['order_items'];
                $shipping_address = $order_data['shipping_address'];
                $charges = $order_data['charges'];

                $merchant_order_no = $order->get_meta('ck_merchant_order_id', true)
                    ?: $this->get_credit_key_merchant_order_id($order_id);

                Api::configure($this->api_url, $this->public_key, $this->shared_secret);
                Orders::update($ck_order_id, $order_status, $merchant_order_no, $order_items, $charges, $shipping_address);
                $order->update_meta_data('ck_order_updated_timestamp', time());
                $order->save();
            }
        } catch (Exception $e) {
            $this->lets_log($e);
        } finally {
            self::$isOrderUpdateInProgress = false;
        }
    }

    public function control_order_statuses($wc_statuses_arr)
    {
        global $pagenow;

        $order_id = null;
        if (is_admin() && $pagenow === 'post.php' && get_post_type() === 'shop_order') {
            $order_id = get_the_ID();
        } elseif (is_admin() && $pagenow === 'admin.php' && isset($_GET['page']) && $_GET['page'] === 'wc-orders' && isset($_GET['id'])) {
            $order_id = absint($_GET['id']);
        }

        if ($order_id) {
            $order          = wc_get_order($order_id);
            $payment_method = $order->get_payment_method();

            if ($payment_method == $this->id) {

                $is_confirmed = $order->get_meta('ck_is_confirmed', true);
                $is_refunded  = $order->get_meta('ck_is_refunded', true);
                $is_cancelled = $order->get_meta('ck_is_cancelled', true);

                if ($order->get_status() === 'cancelled' || $this->is_returned_order($order)) {
                    $is_cancelled = true;
                }

                if ($is_confirmed && !$is_refunded && !$is_cancelled) {
                    foreach ($wc_statuses_arr as $status_key => $status) {
                        if ($status_key !== 'wc-completed' && $status_key !== 'wc-cancelled' && $status_key !== 'wc-returned' && $status_key !== 'wc-refunded') {
                            unset($wc_statuses_arr[$status_key]);
                        }
                    }
                }

                if ($is_refunded) {
                    foreach ($wc_statuses_arr as $status_key => $status) {
                        if ($status_key !== 'wc-refunded') {
                            unset($wc_statuses_arr[$status_key]);
                        }
                    }
                }

                if ($is_cancelled) {
                    foreach ($wc_statuses_arr as $status_key => $status) {
                        if ($status_key !== 'wc-cancelled' && $status_key !== 'wc-returned') {
                            unset($wc_statuses_arr[$status_key]);
                        }
                    }

                }
            }

        }

        return $wc_statuses_arr;
    }

    public function change_gateway_icon($icon, $gateway_id)
    {
        if ($gateway_id === Main::$gateway_id) {
            $icon = '<img src="' . Main::$plugin_url . 'assets/images/credit-key-payment-method-new-logo.svg' . '" alt="' . __('Pay with Credit Key', 'credit-key-payment-gateway') . '"> ';
        }
        return $icon;
    }

    private function read_checkout_order(int $order_id)
    {
        $order = $order_id > 0 ? wc_get_order($order_id) : false;
        if ($order) {
            $order->read_meta_data(true);
        }
        return $order;
    }

    private function try_checkout_lock(array $order_ids): ?Closure
    {
        global $wpdb;

        $table = $wpdb->options;
        $owner = wp_generate_uuid4();
        $held = [];
        $release = static function () use ($wpdb, $table, $owner, &$held) {
            foreach ($held as $name) {
                $wpdb->delete($table, ['option_name' => $name, 'option_value' => $owner]);
            }
            $held = [];
        };
        register_shutdown_function($release);

        foreach (array_unique($order_ids) as $order_id) {
            if ($order_id <= 0) {
                continue;
            }
            $name = 'ck_checkout_lock_' . $order_id;
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name,
                $owner
            ));
            if ($inserted !== 1) {
                $release();
                return null;
            }
            $held[] = $name;
        }
        return $release;
    }

    private function legacy_callback_order_id(string $order_number): int
    {
        $default_id = function_exists('wc_sequential_order_numbers')
            ? wc_sequential_order_numbers()->find_order_by_order_number($order_number)
            : 0;
        return (int) apply_filters('woocommerce_credit_key_order_id_from_number', $default_id, $order_number);
    }

    private function callback_merchant_order_id($order): string
    {
        return (string) ($order->get_meta('ck_merchant_order_id', true) ?: $this->get_published_merchant_order_id($order->get_id()));
    }

    private function checkout_failure_detail(Throwable $error): string
    {
        $credentials = array_filter([$this->public_key, $this->shared_secret]);
        return sanitize_text_field(str_replace($credentials, '[redacted]', $error->getMessage()));
    }

    private function release_checkout_completion_hold($order): bool
    {
        $order->delete_meta_data('ck_checkout_completion_hold');
        $order->save_meta_data();
        $order->read_meta_data(true);
        return !$order->meta_exists('ck_checkout_completion_hold');
    }

    private function record_checkout_identity_conflict($order, string $session_id): void
    {
        $order->update_meta_data('ck_checkout_completion_hold', ['session_id' => $session_id, 'reason' => 'identity_conflict']);
        $order->save_meta_data();
        $this->note_checkout_completion_hold($order, 'identity_conflict');
    }

    private function note_checkout_completion_hold($order, string $reason, string $detail = ''): void
    {
        $note = $reason === 'identity_conflict'
            ? __('Credit Key reported a conflicting order identity during checkout completion. Contact Credit Key support to reconcile this attempt before retrying.', 'credit-key-payment-gateway')
            : __('Credit Key checkout completion could not be verified. Contact Credit Key support to reconcile this attempt before retrying.', 'credit-key-payment-gateway');
        $order->add_order_note($detail === '' ? $note : $note . ' ' . $detail);
    }

    private function checkout_callback_matches($order, string $session_id, $remote_order): bool
    {
        if ($order->get_meta('ck_checkout_completion_hold', true)
            || $session_id === '' || ($remote_order && !$this->checkout_remote_identity_matches($order, $session_id, $remote_order))) {
            return false;
        }

        $remote_merchant_id = $remote_order ? (string) $remote_order->getMerchantOrderId() : '';

        $saved_match = false;
        foreach (['ck_checkout_session_id', 'ck_remote_completion_id', 'ck_order_id'] as $key) {
            $saved_id = (string) $order->get_meta($key, true);
            if ($saved_id !== '') {
                if ($saved_id !== $session_id) {
                    return false;
                }
                $saved_match = $saved_match || $key !== 'ck_order_id'
                    || $order->is_paid() || $order->get_meta('ck_checkout_completed', true);
            }
        }

        return $saved_match || $remote_merchant_id !== '';
    }

    private function checkout_remote_identity_matches($order, string $session_id, $remote_order): bool
    {
        $merchant_id = (string) $remote_order->getMerchantOrderId();
        return (string) $remote_order->getOrderId() === $session_id
            && ($merchant_id === '' || $merchant_id === $this->callback_merchant_order_id($order));
    }

    private function get_credit_key_merchant_order_id($order_id): string {
        $order = wc_get_order($order_id);
        $order_number = $order ? $order->get_order_number() : $order_id;
        return (string) apply_filters('woocommerce_credit_key_order_number', $order_number, $order_id);
    }

    private function get_published_merchant_order_id($order_id): string {
        $order = wc_get_order($order_id);
        $order_number = $order_id;
        if ($order && function_exists('wc_sequential_order_numbers')) {
            $order_number = $order->get_meta('_order_number', true, 'edit') ?: $order_id;
        }
        return (string) apply_filters('woocommerce_credit_key_order_number', $order_number, $order_id);
    }

    public function prevent_unauthorized_status_change($order) {
        if ($order->get_payment_method() !== $this->id || !$order->get_id()) {
            return;
        }

        $changes = $order->get_changes();
        if (empty($changes['status'])) {
            return;
        }

        $db_order = wc_get_order($order->get_id());
        if (!$db_order) {
            return;
        }

        if ($db_order->get_status() === 'cancelled' && $order->get_status() !== 'cancelled') {
            $order->set_status('cancelled');
        }

        if ($this->is_returned_order($db_order) && !$this->is_returned_order($order)) {
            $order->set_status('returned');
        }
    }
}
