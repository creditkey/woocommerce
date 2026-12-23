<?php

declare(strict_types=1);

namespace CreditKeyTests;

final class TestCardGateway extends \WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = 'ck_test_card';
        $this->title = 'Test card';
        $this->method_title = 'Test card';
        $this->enabled = 'yes';
        $this->supports = ['products', 'tokenization'];
    }

    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        $order->payment_complete('harness-card');
        return ['result' => 'success', 'redirect' => $order->get_checkout_order_received_url()];
    }
}
