<?php
    namespace CreditKey;
    use CreditKey\CartContents;
    use CreditKey\Exceptions\UnknownOutcomeException;
    use CreditKey\Models\Order;

    final class Orders
    {
        public static function confirm($ckOrderId, $merchantOrderId, $merchantOrderStatus, $cartContents, $charges)
        {
            $result = \CreditKey\Api::post('/ecomm/confirm_order',
                array(
                    'id' => $ckOrderId,
                    'merchant_order_id' => $merchantOrderId,
                    'merchant_status' => $merchantOrderStatus,
                    'cart_contents' => CartContents::buildFormCartItems($cartContents),
                    'charges' => $charges->toFormData()
                ));
            return Order::fromServiceData($result);
        }

        public static function update($ckOrderId, $merchantOrderStatus, $merchantOrderId, $cartContents, $charges, $shippingAddress)
        {
            $formData = array(
                'id' => $ckOrderId,
                'merchant_status' => $merchantOrderStatus,
                'merchant_order_id' => $merchantOrderId
            );

            if (!is_null($cartContents))
                $formData['cart_items'] = CartContents::buildFormCartItems($cartContents);

            if (!is_null($charges))
                $formData['charges'] = $charges->toFormData();

            if (!is_null($shippingAddress))
                $formData['shipping_address'] = $shippingAddress->toFormData();

            $result = \CreditKey\Api::post('/ecomm/update_order', $formData);
            return Order::fromServiceData($result);
        }

        public static function find($ckOrderId)
        {
            $result = \CreditKey\Api::get('/ecomm/find_order', array('id' => $ckOrderId));
            return Order::fromServiceData($result);
        }

        public static function findByMerchantOrderId($merchantOrderId)
        {
            $result = \CreditKey\Api::get('/ecomm/find_order_by_merchant_order_id',
                array('merchant_order_id' => $merchantOrderId));
            return Order::fromServiceData($result);
        }

        public static function cancel($ckOrderId)
        {
            $result = \CreditKey\Api::post('/ecomm/cancel_order', array('id' => $ckOrderId));
            return Order::fromServiceData($result);
        }

        public static function refund($ckOrderId, $refundAmount)
        {
            $result = \CreditKey\Api::post('/ecomm/refund', array(
                'id' => $ckOrderId,
                'amount' => $refundAmount
            ));
            if (!self::isRefundAcknowledgement($result, $ckOrderId)) {
                throw new UnknownOutcomeException('Credit Key returned an invalid refund acknowledgement.');
            }

            return Order::fromServiceData((object) ((array) $result + array(
                'capture_status' => null,
                'merchant_order_id' => null,
                'merchant_status' => null,
                'shipping_address' => null
            )));
        }

        private static function isRefundAcknowledgement($result, $ckOrderId): bool
        {
            if (!is_object($result) || ($result->id ?? null) !== $ckOrderId
                || !is_string($result->status ?? null) || $result->status === ''
                || !is_numeric($result->amount ?? null) || !is_numeric($result->refunded_amount ?? null)
                || !is_array($result->items ?? null)) {
                return false;
            }
            foreach ($result->items as $item) {
                if (!self::hasOrderFields($item, ['merchant_product_id', 'name', 'price', 'sku', 'quantity', 'size', 'color'])) {
                    return false;
                }
            }
            return !isset($result->shipping_address) || self::hasOrderFields($result->shipping_address, [
                'first_name', 'last_name', 'company_name', 'email', 'address1', 'address2', 'city', 'state', 'zip', 'phone_number',
            ]);
        }

        private static function hasOrderFields($data, array $fields): bool
        {
            return is_object($data) && !array_diff($fields, array_keys(get_object_vars($data)));
        }
    }
?>
