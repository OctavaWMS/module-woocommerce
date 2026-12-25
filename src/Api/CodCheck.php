<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerce\Api;

use OctavaWMS\WooCommerce\Admin\LabelAjax;
use WC_Order;

/** Shared by the order panel and every label submission, including bulk actions. */
final class CodCheck
{
    /**
     * @param list<array<string,mixed>> $shipments
     * @return array<string,mixed>
     */
    public static function inspect(WC_Order $order, array $shipments): array
    {
        $shipment = $shipments[0] ?? null;
        if ($shipment === null) {
            return ['available' => false];
        }

        $cod = $order->get_payment_method() === 'cod';
        $override = $shipment['codOverrideAmount'] ?? $shipment['cod_override_amount'] ?? null;
        $calculated = self::calculatedAmount($shipment);
        $paymentState = $shipment['paymentState'] ?? $shipment['payment_state'] ?? null;
        $backendWaitingCod = !$cod && $paymentState === 'payment_waiting' && $calculated !== null && self::money($calculated) !== '0.00';
        if (!$cod && $override === null && !$backendWaitingCod) {
            return ['available' => false];
        }

        $expected = $cod ? $order->get_total() : '0';
        $currency = $order->get_currency();
        $amount = $override ?? $calculated;
        $check = ['available' => false];
        if (self::validAmount($expected) && self::validAmount($amount)) {
            // Preserve the published comparison against the stored override. A match alone
            // cannot authorize a label because carrier profiles can ignore that override.
            $check = [
                'available' => true,
                'matches' => self::money($expected) === self::money($amount),
                'expected_amount' => self::money($expected),
                'backend_amount' => self::money($amount),
                'currency' => $currency,
            ];
        }

        if ($calculated !== null) {
            $check['calculated_amount'] = self::money($calculated);
        }
        $state = (string) ($shipment['state'] ?? '');
        $shipmentCurrency = $shipment['currencyCode'] ?? $shipment['currency'] ?? null;
        if (is_array($shipmentCurrency)) {
            $shipmentCurrency = $shipmentCurrency['code'] ?? null;
        }
        $locked = LabelAjax::extractTrackingNumberFromShipment($shipment) !== ''
            || !in_array($state, ['pending', 'pending_queued', 'pending_error', 'pre_processing', 'error'], true);
        $reason = '';
        if (count($shipments) !== 1) {
            $reason = __('Multiple shipments. Check the COD for each shipment in OctavaWMS before creating labels.', 'izprati-bulgaria-shipping');
        } elseif (!$check['available'] || $state === '' || ($cod && $calculated === null)
            || (is_string($shipmentCurrency) && preg_match('/^[a-z]{3}$/i', $shipmentCurrency) && strtoupper($shipmentCurrency) !== strtoupper($currency))
            || ($cod && !$locked && self::hasPaymentConflict($order, $paymentState))
        ) {
            $reason = __('COD cannot be verified. Check the shipment amount, payment status and currency before creating a label.', 'izprati-bulgaria-shipping');
        } elseif (!$check['matches']) {
            $reason = sprintf(
                /* translators: 1: WooCommerce amount, 2: shipment amount. */
                __('COD mismatch: WooCommerce %1$s; OctavaWMS %2$s.', 'izprati-bulgaria-shipping'),
                $check['expected_amount'] . ' ' . $currency,
                $check['backend_amount'] . ' ' . $currency
            );
        } elseif (($cod || $backendWaitingCod) && self::money($calculated) !== $check['expected_amount']) {
            $reason = sprintf(
                /* translators: 1: calculated amount, 2: overridden amount. */
                __('The carrier may collect %1$s instead of the override %2$s. Verify the shipment before creating a label.', 'izprati-bulgaria-shipping'),
                self::money($calculated) . ' ' . $currency,
                $check['backend_amount'] . ' ' . $currency
            );
        }

        $check['blocked'] = $reason !== '' || $locked;
        if ($locked && $reason === '' && !LabelAjax::shipmentStateCanHaveBackendLabel($state)) {
            $check['warning'] = __('Check the existing label with the carrier. Re-importing cannot change it.', 'izprati-bulgaria-shipping');
        }
        if ($reason !== '') {
            $check['warning'] = $reason . ' ' . ($locked
                ? __('Check the existing label with the carrier. Re-importing cannot change it.', 'izprati-bulgaria-shipping')
                : __('Re-import the order to update OctavaWMS. Existing carrier labels are not changed.', 'izprati-bulgaria-shipping'));
        }

        return $check;
    }

    private static function hasPaymentConflict(WC_Order $order, mixed $state): bool
    {
        if (method_exists($order, 'has_status') && $order->has_status(['cancelled', 'failed', 'refunded', 'completed'])) {
            return true;
        }
        if (method_exists($order, 'get_total_refunded') && (float) $order->get_total_refunded() > 0) {
            return true;
        }

        if ((float) $order->get_total() <= 0) {
            return false;
        }
        if (($state !== null && $state !== 'payment_waiting')
            || (method_exists($order, 'get_transaction_id') && $order->get_transaction_id() !== '')
        ) {
            return true;
        }

        $paid = method_exists($order, 'get_date_paid') ? $order->get_date_paid() : null;
        if ($paid === null) {
            return false;
        }

        // Some checkouts stamp COD as paid on creation. A later payment stays protected.
        if ($state !== 'payment_waiting' || !$order->has_status('on-hold')
            || !method_exists($order, 'get_transaction_id') || $order->is_paid()
        ) {
            return true;
        }
        $created = $order->get_date_created();
        if (!$created instanceof \DateTimeInterface || !$paid instanceof \DateTimeInterface) {
            return true;
        }

        $delay = $paid->getTimestamp() - $created->getTimestamp();
        return $delay < 0 || $delay >= 60;
    }

    /** @param array<string,mixed> $shipment */
    private static function calculatedAmount(array $shipment): ?float
    {
        $payment = $shipment['payment'] ?? null;
        $shipping = $shipment['retailPrice'] ?? $shipment['retail_price'] ?? 0;
        $tax = $shipment['tax'] ?? 0;
        if (!self::validAmount($payment) || !self::validAmount($shipping) || !is_numeric($tax)) {
            return null;
        }

        $sum = (float) $payment + (float) $shipping + (float) $tax;
        return self::validAmount($sum) ? $sum : null;
    }

    private static function validAmount(mixed $value): bool
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0;
    }

    private static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
