<?php

declare(strict_types=1);

namespace CreditKeyTests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

final class AdminOrderEditTest extends CkTestCase
{
    public function set_up()
    {
        parent::set_up();
        wp_set_current_user($this->createCustomer(['role' => 'administrator']));
        ThirdPartyItemMeta::register();
        add_filter('wc_order_is_editable', '__return_true');
    }

    public function tear_down()
    {
        remove_filter('wc_order_is_editable', '__return_true');
        ThirdPartyItemMeta::unregister();
        parent::tear_down();
    }

    public function test_order_edit_screen_renders_with_non_text_item_meta(): void
    {
        $order = $this->createFixture();
        $html = $this->renderItems($order);
        self::assertStringContainsString('Harness product', $html);
        self::assertStringContainsString('Gift wrap, Engraving', $html);
        self::assertStringContainsString('100% cotton', $html);
        self::assertSame([], CreditKeyFake::calls('/ecomm/begin_checkout'));
    }

    public function test_saving_items_keeps_non_text_meta_and_syncs_saved_quantity_and_total(): void
    {
        $order = $this->createFixture();
        $saved = $this->editItems($order, $this->postedFields($this->renderItems($order)));
        self::assertSame('300.00', wc_format_decimal($saved->get_total(), 2));
        $this->assertSyncMatchesSavedOrder($saved);
    }

    public function test_confirmed_order_item_save_keeps_meta_and_sends_no_update(): void
    {
        $order = $this->createFixture();
        $this->markConfirmed($order);
        $this->editItems($order, $this->postedFields($this->renderItems($order)));
        self::assertSame([], CreditKeyFake::calls('/ecomm/update_order'));
    }

    public function test_item_meta_without_an_edit_row_is_left_alone(): void
    {
        $order = $this->createFixture();
        $fields = $this->postedFields($this->renderItems($order));
        $item = array_values($order->get_items())[0];
        self::assertNotContains('tp_blob', $fields['meta_key'][$item->get_id()] ?? []);
        $saved = $this->editItems($order, $fields);
        $this->assertSyncMatchesSavedOrder($saved);
    }

    private function createFixture(): WC_Order
    {
        $order = $this->createCreditKeyOrder();
        $itemId = $order->add_product($this->createProduct());
        $item = $order->get_item($itemId);
        ThirdPartyItemMeta::attach($item);
        $order->calculate_totals();
        $this->markPaid($order);
        self::assertSame('processing', $order->get_status());
        CreditKeyFake::reset();
        return $order;
    }

    private function renderItems(WC_Order $order): string
    {
        require_once WC_ABSPATH . 'includes/admin/meta-boxes/class-wc-meta-box-order-items.php';
        $context = OrderUtil::custom_orders_table_usage_is_enabled() ? $order : get_post($order->get_id());
        $globals = [];
        foreach (['post', 'theorder', 'thepostid'] as $key) {
            $globals[$key] = $GLOBALS[$key] ?? null;
        }
        $GLOBALS['post'] = $context;
        $GLOBALS['theorder'] = $order;
        $GLOBALS['thepostid'] = $order->get_id();
        ob_start();
        try {
            \WC_Meta_Box_Order_Items::output($context);
            return ob_get_contents();
        } finally {
            ob_end_clean();
            foreach ($globals as $key => $value) {
                $GLOBALS[$key] = $value;
            }
        }
    }

    private function postedFields(string $html): array
    {
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET));
        $xpath = new \DOMXPath($dom);
        $parts = [];
        foreach ($xpath->query('//*[self::input or self::textarea or self::select][@name and not(@disabled)]') as $field) {
            $type = $field->getAttribute('type');
            if ((in_array($type, ['checkbox', 'radio'], true) && !$field->hasAttribute('checked'))
                || in_array($type, ['submit', 'button', 'reset'], true)) {
                continue;
            }
            $value = $field->getAttribute('value');
            if ($field->tagName === 'textarea') {
                $value = $field->textContent;
            } elseif ($field->tagName === 'select') {
                $option = $xpath->query('.//option[@selected]', $field)->item(0) ?? $field->getElementsByTagName('option')->item(0);
                if (!$option) {
                    continue;
                }
                $value = $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent;
            }
            $parts[] = urlencode($field->getAttribute('name')) . '=' . urlencode($value);
        }
        parse_str(implode('&', $parts), $fields);
        return $fields;
    }

    private function editItems(WC_Order $order, array $fields): WC_Order
    {
        $itemId = array_key_first($order->get_items());
        self::assertContains((string) $itemId, $fields['order_item_id']);
        $fields['order_item_qty'][$itemId] = '3';
        $fields['line_subtotal'][$itemId] = $fields['line_total'][$itemId] = '300.00';

        require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
        CreditKeyFake::reset();
        wc_save_order_items($order->get_id(), wp_slash($fields));
        $saved = wc_get_order($order->get_id());
        $saved->calculate_totals();
        $saved->save();

        $saved = wc_get_order($order->get_id());
        $item = $saved->get_item($itemId);
        self::assertSame(3, $item->get_quantity());
        ThirdPartyItemMeta::assertIntact($item);
        return $saved;
    }

    private function assertSyncMatchesSavedOrder(WC_Order $order): void
    {
        $calls = CreditKeyFake::calls('/ecomm/update_order');
        self::assertNotEmpty($calls);
        $body = end($calls)['body'];
        self::assertSame(3, $body['cart_items'][0]['quantity']);
        self::assertSame('100.00', $body['cart_items'][0]['price']);
        self::assertSame('300.00', $body['charges']['total']);
        self::assertSame('300.00', $body['charges']['grand_total']);
        foreach (['shipping' => $order->get_shipping_total(), 'tax' => $order->get_total_tax()] as $key => $total) {
            self::assertSame(wc_format_decimal($total, 2), $body['charges'][$key]);
        }
        foreach ($calls as $call) {
            self::assertContains($call['body']['charges']['grand_total'], ['100.00', '300.00']);
        }
    }
}
