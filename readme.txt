=== Credit Key Payment Gateway ===
Contributors: egoodman, antondrob2
Tags: eCommerce, Payment gateway, Finance & payments, WooCommerce, Payments
Tested up to: 7.2
Stable tag: 2.4.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Credit Key Payment Gateway offers B2B financing with instant credit decisions and flexible payment terms in WooCommerce checkout.

== Description ==

Flexible Ways for Your Buyers to Pay. Real Growth for You. Built for How Business Buys.
Your B2B buyers are managing rising costs, tighter margins, and cash flow gaps, and that caps what they spend with you. Credit Key raises the ceiling: flexible payment options from Net 30 up to 12 months, with credit decisions in seconds, even for growing businesses banks often decline, right in your WordPress checkout. One integration covers inventory purchases on Net Terms and bigger investments on monthly installments.

**Why Integrate Credit Key?**
✅ **Credit Decisions in Seconds**: buyers get a real-time decision on a line of credit up to $50,000, without leaving the purchase flow.
✅ **Bigger Orders, More Sales**: more spending power for your buyers means bigger orders for you, with stalled carts becoming orders.
✅ **We Do the Heavy Lifting**: Credit Key assumes the credit risk and handles underwriting, approvals, and collections. You're paid in as little as 48 hours; the risk stays with us.
✅ **Hosted Checkout Experience**: buyers complete payment on Credit Key's checkout page and return to your store.
✅ **Simpler Receivables**: faster payments, less manual invoicing, and easier reconciliation, with no terms program for your team to chase.

Credit Key is not a bank. Business-purpose loans made by Lead Bank, subject to credit approval.

https://creditkey.wistia.com/medias/9uec61etzc

**Credit decisions in seconds, even for buyers traditional lenders skip**
Banks want years in business, deep credit files, and proven revenue. Credit Key underwrites the growing businesses they pass on, delivering real-time decisions right in the purchase flow, subject to credit approval.

**When buyers can pay over time, stalled carts become orders**
Rising costs and cash flow gaps stall B2B purchases at payment, not at demand. Flexible options from Net 30, 60, 90 up to extended monthly terms remove the blocker, so buyers buy more, more often, in every channel you sell through: your WordPress checkout, in-store, or via sales reps.

**You get paid in as little as 48 hours. The risk stays with us**
Terms for your buyers no longer mean float for you. Credit Key assumes the credit risk and handles underwriting, approvals, and collections, so your team offers the option instead of running a terms program.

**Credit lines up to $50K put serious purchasing power behind your carts**
More spending power for your buyers means bigger orders for you. Reusable credit lines augment their cards and loans, raising the ceiling on average order value without adding exposure to your books.

**Easy integration and fast implementation**
Setup is simple: get approved as a Credit Key merchant, then embed Credit Key in your WordPress checkout.

[Request a demo](https://www.creditkey.com/request-a-demo?utm_source=wordpress&utm_medium=app_store&utm_campaign=demo_request)


== Installation ==
AUTOMATIC INSTALLATION:
1) Go to «Plugins > Add New»
2) In the search box type Credit Key Payment Gateway
3) From the search result you will see Credit Key Payment Gateway click on th button \"Install Now\" to install the plugin
4) A popup window will ask you to confirm your wish to install the Plugin.
5) After installation, activate the plugin.
6) Open the settings page for WooCommerce and click the «Payments» tab.
7) Click on the Credit Key link from the available Payments Options
8) Configure your Credit Key Payment Gateway settings.

MANUAL INSTALLATION:
1) Download the plugin zip file
2) Click on «Plugins > Add New» from the left hand menu.
3) Click on the «Upload» option, then click «Choose File» to select the zip file from your computer. Once selected, press «OK» and press the «Install Now» button.
4) Activate the plugin.
5) Open the settings page for WooCommerce and click the «Payments» tab.
6) Click on the Credit Key link from the available Payments Options
7) Configure your Credit Key Payment Gateway settings.

== Frequently Asked Questions ==

= What if a checkout started before the upgrade does not complete on return? =

A recorded Credit Key completion cannot start a new checkout. Use the original return to finish the WooCommerce payment, or contact Credit Key support to reconcile the existing order without charging again.

If completion is reported as unknown or the order identity conflicts, do not retry checkout or reuse the hosted return. Give Credit Key support the WooCommerce order number, the original session ID in `ck_checkout_completion_hold`, amount and approximate time. An empty or failed lookup does not establish nonpayment or erase an identity conflict. If support confirms payment, reconcile that specific transaction and order with support without sending another completion or starting a new checkout. If evidence remains unresolved or contradictory, leave the hold and original identifiers untouched.

Only if support definitively confirms an unknown-outcome attempt was unpaid and its original session can no longer complete may an authorized administrator release that hold for a deliberate retry. First verify the order is still an eligible unpaid pending/failed Credit Key order, the hold has reason `unknown_outcome` and matches the saved `ck_checkout_session_id`, and there are no `ck_remote_completion_id`, `ck_order_id` or `ck_checkout_completed` markers. While checkout and returns for that order are inactive, remove only `ck_checkout_completion_hold` through WooCommerce's order API (`delete_meta_data()`, then `save_meta_data()`) and confirm its removal on reload. Leave the old session binding in place until the normal payment link issues a replacement; never retry with the old hosted link. Do not use this release procedure on an identity conflict.

For an unpaid order carried over from 2.3.2, give Credit Key support the WooCommerce order number, saved Credit Key ID, amount and approximate time. The old plugin saved `ck_order_id` before attempting completion, so neither that ID nor a lookup miss proves the payment outcome. If support confirms payment, reconcile the existing order without starting another checkout. If the outcome is unknown, leave the order unchanged.

Only if support confirms that the specific old attempt was not paid and can no longer complete, have an authorized site administrator record that confirmation in a private order note. Before clearing anything, check that the exact unpaid order is pending or failed and is eligible for payment through WooCommerce's normal payment link. An on-hold order requires separate review by an authorized administrator and Credit Key support to establish eligibility; never reopen a cancelled or refunded order.

On the eligible order, verify the saved `ck_order_id` is the reconciled attempt and that `ck_checkout_session_id`, `ck_checkout_completion_hold`, `ck_remote_completion_id` and `ck_checkout_completed` are absent. Then remove only the stale `ck_order_id` through WooCommerce's order API (`delete_meta_data('ck_order_id')`, `save_meta_data()`) and reload the order to confirm its removal. Use the normal payment link to retry; do not reuse the old hosted link or clear any completion marker. These steps apply to HPOS and legacy order storage.

Site administrators can find a guarded WP-CLI example for both cases in [the checkout reconciliation guide](https://github.com/creditkey/woocommerce/blob/master/docs/checkout-reconciliation.md).

= What should I do if a Credit Key refund is on hold? =

Do not retry the refund. Open the WooCommerce order and give Credit Key support the Credit Key order ID, amount, and time shown in the private order note. Ask support to confirm whether that specific refund was applied or definitively did not execute. If the outcome is still uncertain, leave the hold in place. Once confirmed, have your site administrator reconcile the order before retrying or recording a manual refund.

== Changelog ==

= 2.4.0 =

* Verified checkout, order-payment retries, refunds, and returns with WooCommerce 11.3.2 and 11.4.1 and WordPress 7.2 on PHP 8.3–8.5.
* Reconciled the published gateway settings, server-to-server completion, and legacy order-number handling with the repository safeguards for duplicate returns, cancelled orders, and refund tracking.
* Reject invalid checkout responses and ineligible amounts, handle deleted products, and synchronize edited orders after their changes are saved.

= 2.3.2 =
* Fix: the order confirm call now sends the same filtered order number (woocommerce_credit_key_order_number) as checkout and order update, so stores with custom or sequential order numbers no longer get a mismatch.
* Credit Key API error responses are now included in the WooCommerce log instead of just the HTTP status code.

= 2.3.1 =
* Hardening: the return/webhook endpoint now handles an unknown or invalid Credit Key id gracefully instead of a fatal error.
* API calls to Credit Key now time out (10s connect, 30s total) instead of waiting indefinitely.
* Fix: PHP warnings for missing cart alignment settings on stores that never re-saved the settings page.
* Tested with WordPress 7.1 and WooCommerce 11.2.

= 2.3 =
* New setting: order status while the customer is in the Credit Key flow (defaults to Pending payment).
* Fix: Payment method icon was missing in the WooCommerce Checkout block.
* Fix: Staging and production API key fields now show and hide correctly before the gateway is enabled, and are labelled by environment.

= 2.2 =
* SDK: Update bundled Credit Key PHP SDK to v1.0.7 (adds order_complete_url support to begin checkout).
* Cart messaging: Add WooCommerce Cart block compatibility for on-site promotional messaging.
* Fix: Register the payment gateway reliably regardless of plugin load order (previously the gateway could be dropped, leaving a blank settings page).
* Fix: Selector-based cart messaging now uses the cart display method instead of the product one.

= 2.1 =
* Ensure "Cancelled" orders cannot be reactivated or changed to "Completed".
* Allow manual status transition to "Cancelled" for confirmed orders.
* SDK: Add logging helpers and confirm method logging.

= 2.0 =
* HPOS support
* Woo Blocks support
* Hardcoded title fix
* CSS tweaks

= 1.0.8.5 =
* Sequential order numbers support

= 1.0.8.4 =
* Changes in payment method settings

= 1.0.8.2 =
* Remove wakeup and clone methods that throwed the warning

= 1.0.8.1 =
* Fix for WooCommerce Sequential Order Numbers

= 1.0.8 =
* Add support for WooCommerce Sequential Order Numbers by SkyVerge

= 1.0.7 =
* Fix credit key icons showing at each gateway

= 1.0.6 =
* Fix product title bug and minor styling issues

= 1.0.5 =
* Fixes modal position for promotional messaging modal. Upgrade immediately.

= 1.0.1 =
* This version fixes order totals bug.  Upgrade immediately.
