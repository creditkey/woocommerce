<?php

use CreditKeyTests\CreditKeyFake;
use CreditKeyTests\WebhookRunner;

require_once __DIR__ . '/../support/WebhookRunner.php';

$gateway = WC()->payment_gateways()->payment_gateways()['credit_key'];
$product = new WC_Product_Simple();
$product->set_name('Upgrade fixture product');
$product->set_regular_price('125.50');
$product->save();
$address = [
    'first_name' => 'Test', 'last_name' => 'Customer', 'address_1' => '100 Main St',
    'city' => 'San Francisco', 'state' => 'CA', 'postcode' => '94105', 'country' => 'US',
    'email' => 'customer@example.invalid', 'phone' => '4155550100',
];
$seed = ['wc_version_before' => WC()->version, 'db_version_before' => get_option('woocommerce_db_version')];
foreach (['awaiting', 'paid', 'mid_upgrade'] as $fixture) {
    $order = new WC_Order();
    $order->set_payment_method($gateway);
    $order->set_address($address, 'billing');
    $order->set_address($address, 'shipping');
    $order->add_product($product);
    $order->calculate_totals();
    $order->save();

    $result = $gateway->process_payment($order->get_id());
    $order = wc_get_order($order->get_id());
    $calls = CreditKeyFake::calls('/ecomm/begin_checkout');
    $returnUrl = end($calls)['body']['return_url'];
    $sessionId = $order->get_meta('ck_checkout_session_id');
    $merchantId = $order->get_meta('ck_merchant_order_id');
    $total = wc_format_decimal($order->get_total(), 2);
    if ($result['result'] !== 'success' || !$sessionId || !$merchantId || $order->is_paid() || $total !== '125.50') {
        WP_CLI::error("Could not seed an unpaid Credit Key checkout for $fixture.");
    }
    if ($fixture === 'paid') {
        WebhookRunner::followReturnUrl($returnUrl, $sessionId);
        $order = wc_get_order($order->get_id());
        if (!$order->has_status('processing') || !$order->is_paid() || !$order->get_meta('ck_order_id')) {
            WP_CLI::error('Could not seed a paid, processing Credit Key order.');
        }
        $seed[$fixture] = ['id' => $order->get_id(), 'ck_order_id' => $order->get_meta('ck_order_id'), 'total' => $total];
        continue;
    }
    $seed[$fixture] = ['id' => $order->get_id(), 'session_id' => $sessionId, 'return_url' => $returnUrl];
    if ($fixture === 'awaiting') {
        $seed[$fixture] += ['merchant_order_id' => $merchantId, 'total' => $total, 'status' => $order->get_status()];
    }
}
if (file_put_contents('/results/upgrade-seed.json', json_encode($seed, JSON_THROW_ON_ERROR)) === false) {
    WP_CLI::error('Could not write the Credit Key upgrade fixtures.');
}
