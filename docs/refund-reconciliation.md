# Reconcile a Credit Key refund hold

An incomplete or unreadable response, a response for a different Credit Key
order, or a server error may mean the refund already took effect. Both the
WooCommerce gateway refund and the automatic refund on transition to
`refunded` stop sending refunds for that order while its hold is present.
The order note identifies the Credit Key order and
attempted amount; the note timestamp identifies the attempt.

1. Give the note details to Credit Key support. Get confirmation that the
   specific attempt settled or definitively did not execute, and the verified
   cumulative Credit Key refund amount. An unchanged aggregate, by itself,
   is not evidence that the attempt did not execute. Leave the hold in place
   if the outcome is still uncertain.
2. A site administrator should pause refund activity on that order and update
   the tracking fields before lifting the hold. Use WooCommerce order CRUD
   (not direct post-meta or SQL writes, because the store may use HPOS). On the
   correct site, save the following as a local recovery file and run
   `wp eval-file /path/to/reconcile-refund.php ORDER_ID CONFIRMED_TOTAL`, with
   the WooCommerce numeric order ID and the cumulative total confirmed by
   support (not just the latest attempt amount).

   ```php
   <?php
   [$orderId, $verifiedTotal] = $args;
   $order = wc_get_order((int) $orderId);
   if (!$order || $order->get_payment_method() !== 'credit_key'
       || $order->get_meta('_ck_refund_pending_review', true) === ''
       || !preg_match('/^\d+(?:\.\d+)?$/D', $verifiedTotal)
       || (float) $verifiedTotal > (float) $order->get_total()) {
       WP_CLI::error('Expected a Credit Key order on hold and a confirmed cumulative refund total within the order total.');
   }
   $order->update_meta_data('ck_refunded_amount', $verifiedTotal);
   $order->update_meta_data('ck_is_refunded', (float) $verifiedTotal >= (float) $order->get_total());
   $order->delete_meta_data('_ck_refund_pending_review');
   $order->save_meta_data();
   $order->add_order_note('Credit Key refund hold cleared after support reconciliation. Confirmed refunded total: ' . $verifiedTotal);
   ```

3. If the attempt settled, do not retry that payment refund. Use WooCommerce's
   manual refund option only to record an already-settled amount missing from
   the WooCommerce record. Do not record it again if the status-driven flow
   already recorded it. If the attempt did not execute, retry only the
   outstanding amount through the applicable WooCommerce refund flow. For an
   order already marked refunded where WooCommerce no longer offers an API
   refund, coordinate the outstanding Credit Key refund with support rather
   than reopening or duplicating the WooCommerce refund.
