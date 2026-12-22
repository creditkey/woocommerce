<?php

declare(strict_types=1);

namespace CreditKeyTests;

use PHPUnit\Framework\Assert;
use WC_Order_Item_Product;

final class ThirdPartyItemMeta
{
    private const OPTIONS = ['Gift wrap', 'Engraving'];
    private const CONFIG = ['color' => 'blue', 'size' => 2];
    private const BLOB = ['raw' => true];
    private const DISPLAY = ['tp_options' => 'Gift wrap, Engraving', 'tp_config' => 'blue, size 2', 'tp_blob' => 'Raw extension data'];

    public static function register(): void
    {
        add_filter('woocommerce_order_item_get_formatted_meta_data', [self::class, 'format'], 10, 2);
        add_action('woocommerce_before_save_order_item', [self::class, 'restoreTypes']);
    }

    public static function unregister(): void
    {
        remove_filter('woocommerce_order_item_get_formatted_meta_data', [self::class, 'format'], 10);
        remove_action('woocommerce_before_save_order_item', [self::class, 'restoreTypes']);
    }

    public static function attach(WC_Order_Item_Product $item): void
    {
        $item->update_meta_data('tp_options', self::OPTIONS);
        $item->update_meta_data('tp_config', (object) self::CONFIG);
        $item->update_meta_data('tp_note', '100% cotton');
        $item->update_meta_data('tp_blob', self::BLOB);
        $item->save();
    }

    public static function format(array $formatted, $item): array
    {
        if (!$item instanceof WC_Order_Item_Product) {
            return $formatted;
        }
        foreach ($item->get_meta_data() as $meta) {
            $key = $meta->key;
            if (!isset(self::DISPLAY[$key]) || !is_array($meta->value) && !is_object($meta->value)) {
                continue;
            }
            if ($key === 'tp_blob' && version_compare(WC()->version, '11.4.1', '<')) {
                continue;
            }
            $formatted[$meta->id] = (object) [
                'key' => $key,
                'value' => $key === 'tp_blob' ? $meta->value : self::DISPLAY[$key],
                'display_key' => $key,
                'display_value' => self::DISPLAY[$key],
            ];
        }
        return $formatted;
    }

    public static function restoreTypes($item): void
    {
        if (!$item instanceof WC_Order_Item_Product) {
            return;
        }
        foreach (['tp_options' => self::OPTIONS, 'tp_config' => (object) self::CONFIG] as $key => $value) {
            if ($item->get_meta($key) === self::DISPLAY[$key]) {
                $item->update_meta_data($key, $value);
            }
        }
    }

    public static function assertIntact(WC_Order_Item_Product $item): void
    {
        Assert::assertSame(self::OPTIONS, $item->get_meta('tp_options'));
        $config = $item->get_meta('tp_config');
        Assert::assertInstanceOf(\stdClass::class, $config);
        Assert::assertSame(self::CONFIG, (array) $config);
        Assert::assertSame('100% cotton', $item->get_meta('tp_note'));
        Assert::assertSame(self::BLOB, $item->get_meta('tp_blob'));
    }
}
