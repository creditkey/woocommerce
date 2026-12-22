<?php

use CreditKeyTests\CreditKeyFake;
use CreditKeyTests\WebhookRunner;

require_once __DIR__ . '/../support/WebhookRunner.php';

$path = '/results/upgrade-seed.json';
$seed = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
$fixture = $seed['mid_upgrade'];
$before = get_option('woocommerce_db_version');
if (WC()->version !== getenv('WC_UPGRADE_VERSION') || $before !== $seed['db_version_before']) {
    WP_CLI::error('The callback must run with upgraded WooCommerce files and the previous database version.');
}
$result = WebhookRunner::followReturnUrl($fixture['return_url'], $fixture['session_id']);
$order = wc_get_order($fixture['id']);
$seed['mid_upgrade'] += [
    'paid' => $order->is_paid(),
    'complete_calls' => count(CreditKeyFake::calls('/ecomm/complete_checkout')),
    'db_version_at_return' => $before,
];
if (file_put_contents($path, json_encode($seed, JSON_THROW_ON_ERROR)) === false) {
    WP_CLI::error('Could not save the mid-upgrade callback evidence.');
}
if ($result['location'] !== $order->get_checkout_order_received_url() || !$order->is_paid()
    || $seed['mid_upgrade']['complete_calls'] !== 1 || get_option('woocommerce_db_version') !== $before) {
    WP_CLI::error('The mid-upgrade Credit Key callback did not complete once before the database update.');
}
