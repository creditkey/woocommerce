# Recover an unpaid Credit Key checkout

Use this procedure only after Credit Key support confirms that the **specific
attempt was not paid and the old session can no longer complete**. An empty
lookup does not prove this. If the payment is unknown, the identity conflicts,
or support confirms payment, do not clear anything or retry. Reconcile the
existing order with support instead.

An authorized site administrator must pause checkout and hosted returns for
this order and verify that no checkout or callback worker is still active.
Keep the order inactive until readback and the private note succeed. If a
worker left a lock behind, follow the [separate lock recovery procedure](decisions/sc-26330-checkout-order-lock.md);
this example does not clear locks. Use only an unpaid Credit Key order in
`pending` or `failed` that WooCommerce still considers payable. An `on-hold`
order requires separate eligibility review; never reopen a cancelled,
returned or refunded order.

Save this example outside the web root as `reconcile-checkout.php`. On the
correct site, run `wp --url=STORE_URL --user=ADMIN eval-file /path/to/reconcile-checkout.php ORDER_ID OLD_ATTEMPT MODE SUPPORT_CASE inactive-unpaid-retired`.
Use the internal numeric WooCommerce order ID (not its display number), the
exact ID confirmed by support, and the support case reference. Set `MODE` to
`held` for a bound `unknown_outcome` or `legacy` for an unbound 2.3.2 attempt.
The last argument records the administrator's confirmation of inactivity,
nonpayment and retirement; the script cannot establish those facts itself.

```php
<?php
if (count($args) !== 5 || !current_user_can('manage_woocommerce')) {
    WP_CLI::error('Use the documented arguments as an authorized WooCommerce administrator.');
}
[$orderId, $oldAttempt, $mode, $supportCase, $confirmation] = $args;
if (!preg_match('/^[1-9][0-9]*$/D', $orderId) || (string) (int) $orderId !== $orderId
    || $oldAttempt === '' || sanitize_text_field($oldAttempt) !== $oldAttempt
    || !in_array($mode, ['held', 'legacy'], true)
    || !preg_match('/^[A-Za-z0-9._-]+$/D', $supportCase) || $confirmation !== 'inactive-unpaid-retired') {
    WP_CLI::error('Expected the exact order ID, old attempt, mode, support case and confirmation.');
}
$order = wc_get_order((int) $orderId);
if (!$order instanceof WC_Order || $order->get_payment_method() !== 'credit_key'
    || !$order->has_status(['pending', 'failed']) || !$order->needs_payment()
    || $order->is_paid() || $order->get_date_paid() || $order->get_transaction_id() !== ''
    || $order->get_total_refunded() > 0) {
    WP_CLI::error('Expected an eligible, unpaid Credit Key order with no payment or refund recorded.');
}
$order->read_meta_data(true);
foreach (['ck_remote_completion_id', 'ck_checkout_completed', 'ck_is_confirmed', 'ck_is_cancelled'] as $key) {
    if ($order->meta_exists($key)) {
        WP_CLI::error('Found payment or terminal-state metadata; ask support to reconcile this order.');
    }
}
if ($mode === 'held') {
    $key = 'ck_checkout_completion_hold';
    if ($order->get_meta($key) !== ['session_id' => $oldAttempt, 'reason' => 'unknown_outcome']
        || $order->get_meta('ck_checkout_session_id') !== $oldAttempt || $order->meta_exists('ck_order_id')) {
        WP_CLI::error('The expected bound, non-conflicting hold was not found.');
    }
} else {
    $key = 'ck_order_id';
    if ($order->get_meta($key) !== $oldAttempt || $order->meta_exists('ck_checkout_session_id')
        || $order->meta_exists('ck_checkout_completion_hold')) {
        WP_CLI::error('The expected unbound legacy attempt was not found.');
    }
}
if (count($order->get_meta($key, false, 'edit')) !== 1) {
    WP_CLI::error('Expected exactly one matching metadata entry. Leave the order unchanged.');
}
$order->delete_meta_data($key);
$order->save_meta_data();
$order->read_meta_data(true);
if ($order->meta_exists($key) || ($mode === 'held' && $order->get_meta('ck_checkout_session_id') !== $oldAttempt)) {
    WP_CLI::error('Readback failed. Keep the order inactive and contact support.');
}
if (!$order->add_order_note(sprintf(
    'Credit Key recovery (%s): support confirmed attempt %s was unpaid and retired. Cleared %s.',
    $supportCase, $oldAttempt, $key
))) {
    WP_CLI::error('Metadata was cleared but the private note failed. Keep the order inactive and record the reconciliation before retrying.');
}
WP_CLI::success('Verified the change and added a private note. Retry only from the normal WooCommerce payment link.');
```

Use the normal WooCommerce payment link for a deliberate retry, not the old
hosted link. For a released hold, leave the original session binding in place
until the new checkout replaces it. Never use broad post-meta or SQL deletion;
the example uses WooCommerce order CRUD for HPOS and legacy order storage.
