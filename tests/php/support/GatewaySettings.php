<?php

declare(strict_types=1);

namespace CreditKeyTests;

final class GatewaySettings
{
    public const OPTION = 'woocommerce_credit_key_settings';
    public const DEFAULTS = [
        'enabled' => 'yes',
        'logging' => 'no',
        'min_checkout' => 0,
        'min_product' => 0,
        'min_cart' => 0,
    ];
    public const SAFETY_SETTINGS = [
        'is_test' => 'yes',
        'test_public_key' => 'pk_test_harness',
        'test_shared_secret' => 'sk_test_harness',
        'public_key' => '',
        'shared_secret' => '',
    ];

    public static function apply(array $overrides = []): array
    {
        $settings = array_replace(self::DEFAULTS, $overrides, self::SAFETY_SETTINGS);
        update_option(self::OPTION, $settings);
        return $settings;
    }
}
