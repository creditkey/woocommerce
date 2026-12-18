<?php
    namespace CreditKey;
    use \CreditKey\Api;
    use CreditKey\Exceptions\CheckoutIdentityConflictException;
    use CreditKey\Exceptions\ConflictResponseException;
    use CreditKey\Exceptions\UnknownOutcomeException;

    final class Checkout
    {
        private static function log($message, $data = array())
        {
            if (function_exists('wc_get_logger') && (\get_option('woocommerce_credit_key_settings')['logging'] ?? '') === 'yes') {
                \wc_get_logger()->debug(print_r(array(
                    'sdk' => 'credit_key',
                    'message' => $message,
                    'data' => $data
                ), true), array('source' => 'credit_key'));
            }
        }

        public static function isDisplayedInCheckout($cartContents, $customerId)
        {
            $result = \CreditKey\Api::post('/ecomm/is_displayed_in_checkout',
                array(
                    'cart_items' => \CreditKey\CartContents::buildFormCartItems($cartContents),
                    'remote_customer_id' => $customerId
                ));
            return $result->is_displayed_in_checkout;
        }

        public static function beginCheckout($cartContents, $billingAddress, $shippingAddress,
            $charges, $remoteId, $customerId, $returnUrl, $cancelUrl, $orderCompleteUrl = null, $mode = null, $merchantData = null)
        {
            $result = self::beginCheckoutSession(...func_get_args());
            return $result->checkout_url ?? null;
        }

        public static function beginCheckoutSession($cartContents, $billingAddress, $shippingAddress,
            $charges, $remoteId, $customerId, $returnUrl, $cancelUrl, $orderCompleteUrl = null, $mode = null, $merchantData = null)
        {
            if (is_null($cartContents) || is_null($billingAddress) || is_null($shippingAddress)
                || is_null($charges) || is_null($remoteId) || is_null($returnUrl) || is_null($cancelUrl))
            {
                throw new \CreditKey\Exceptions\InvalidRequestException();
            }

            $formData = array(
                'cart_items' => \CreditKey\CartContents::buildFormCartItems($cartContents),
                'shipping_address' => $shippingAddress->toFormData(),
                'billing_address' => $billingAddress->toFormData(),
                'charges' => $charges->toFormData(),
                'remote_id' => $remoteId,
                'remote_customer_id' => $customerId,
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl
            );

            $argumentCount = func_num_args();
            if ($argumentCount === 9) {
                $formData['mode'] = $orderCompleteUrl;
            } elseif ($argumentCount >= 10) {
                $formData['order_complete_url'] = $orderCompleteUrl;
                $formData['mode'] = $mode;
            }
            if (!is_null($merchantData)) {
                $formData['merchant_data'] = $merchantData;
            }

            return \CreditKey\Api::post('/ecomm/begin_checkout', $formData);
        }

        public static function completeCheckout($ckOrderId)
        {
            $formData = array('id' => $ckOrderId);
            self::log('checkout.complete.request', array('payload' => $formData));

            try {
                $result = \CreditKey\Api::post('/ecomm/complete_checkout', $formData);
            } catch (ConflictResponseException $exception) {
                $result = $exception->getResponse();
                if (($result->success ?? null) === false && ($result->id ?? null) === $ckOrderId
                    && in_array($result->result ?? null, ['checkout_pending', 'checkout_not_completed', 'pay_now_pending', 'pay_now_not_completed'], true)) {
                    return false;
                }
                throw $exception;
            }
            $acknowledgement = $result->success ?? null;
            $success = is_scalar($acknowledgement) && $acknowledgement !== ''
                ? filter_var($acknowledgement, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                : null;
            if ($success === null || (is_string($acknowledgement) && trim($acknowledgement) === '')) {
                throw new UnknownOutcomeException('Credit Key returned an invalid checkout completion acknowledgement.');
            }

            if ($success && property_exists($result, 'id')) {
                if (!is_string($result->id) || trim($result->id) === '') {
                    throw new UnknownOutcomeException('Credit Key returned an invalid checkout completion identity.');
                }
                if ($result->id !== $ckOrderId) {
                    throw new CheckoutIdentityConflictException('Credit Key acknowledged a different checkout identity.');
                }
            }

            self::log('checkout.complete.response', array(
                'success' => $success,
                'response' => $result
            ));

            return $success;
        }

        public static function cancelCheckout($ckOrderId)
        {
            $result = \CreditKey\Api::post('/ecomm/cancel_checkout', array('id' => $ckOrderId));
            return $result->success;
        }
    }
?>
