<?php

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use CreditKey\Main;

if ( class_exists( 'Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType' ) ) {

    class WC_Credit_Key_Blocks_Support extends AbstractPaymentMethodType {

        /** @var array */
        protected $settings = [];

        public function get_name() {
            return Main::$gateway_id;
        }

        public function initialize() {
            $this->settings = get_option( 'woocommerce_' . Main::$gateway_id . '_settings', [] );
        }

        public function is_active() {
            return isset( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
        }

        public function get_payment_method_script_handles() {
            wp_register_script(
                'wc-credit-key-blocks',
                Main::$plugin_url . 'assets/js/credit-key-blocks.js',
                [ 'wc-settings', 'wc-blocks-registry', 'wc-blocks-data-store', 'wp-data', 'wp-element', 'wp-i18n' ],
                defined('WP_DEBUG') && WP_DEBUG ? time() : Main::VERSION,
                true
            );

            return [ 'wc-credit-key-blocks' ];
        }

        public function get_payment_method_data() {
            $title       = isset( $this->settings['title'] ) ? $this->settings['title'] : __( 'Credit Key', 'credit_key' );
            $description = isset( $this->settings['description'] ) ? $this->settings['description'] : '';

            $is_eligible = $this->is_checkout_eligible();

            return [
                'title'       => $title,
                'description' => $description,
                'isEligible'  => $is_eligible,
                'minCheckout' => (float) ( $this->settings['min_checkout'] ?? 0 ),
                'eligibilityUrl' => \WC_AJAX::get_endpoint( 'credit_key_eligibility' ),
                'icon'        => Main::$plugin_url . 'assets/images/credit-key-payment-method-new-logo.svg',
            ];
        }

        private function is_checkout_eligible() {
            $gateway = WC()->payment_gateways()->payment_gateways()[ Main::$gateway_id ] ?? null;
            return $gateway ? $gateway->cart_eligibility() : false;
        }
    }
}
