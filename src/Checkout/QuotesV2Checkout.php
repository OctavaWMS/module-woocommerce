<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerce\Checkout;

use OctavaWMS\WooCommerce\Options;

/** Reprice existing eligible carrier options without replacing their fulfilment identity or point lists. */
final class QuotesV2Checkout
{
    /** @param array<string,mixed> $config */
    public function __construct(private readonly QuotesV2Client $client, private readonly array $config)
    {
    }

    /** @return array<string,mixed>|null */
    public static function configuration(): ?array
    {
        $config = defined('OCTAVA_QUOTES_V2') ? constant('OCTAVA_QUOTES_V2') : null;
        if (!is_array($config) || ($config['sourceId'] ?? '') !== (string) Options::getSourceId()
            || !is_string($config['token'] ?? null) || strlen($config['token']) < 32
            || !is_string($config['businessUuid'] ?? null) || !is_array($config['services'] ?? null)
            || !is_string($config['url'] ?? null) || parse_url($config['url'], PHP_URL_SCHEME) !== 'https') {
            return null;
        }
        return $config;
    }

    public static function payment(): string
    {
        $chosen = WC()->session?->get('chosen_payment_method');
        return $chosen === 'cod' ? 'cod' : (is_string($chosen) && $chosen !== '' ? 'prepaid' : 'unknown');
    }

    /** @param array<int,array<string,mixed>> $packages
     * @return array<int,array<string,mixed>>
     */
    public static function varyPackages(array $packages): array
    {
        $config = self::configuration();
        if ($config === null) {
            return $packages;
        }
        $user = wp_get_current_user();
        $identity = [$config['sourceId'], $config['businessUuid'], $config['services'], $user->ID,
            $user->roles, self::payment(), get_woocommerce_currency(), intdiv(time(), 60)];
        foreach ($packages as $i => $package) {
            $packages[$i]['octava_pricing_context'] = hash('sha256', (string) wp_json_encode($identity));
        }
        return $packages;
    }

    /**
     * @param array<string,mixed> $package
     * @param list<array<string,mixed>> $rates
     * @return list<array<string,mixed>>
     */
    public function reprice(array $package, array $rates, string $currency, int $exponent, string $payment, ?object $user): array
    {
        $candidates = [];
        $indices = [];
        foreach ($rates as $index => $rate) {
            $key = $rate['deliveryService'] . ':' . ($rate['rate'] ?? 'default') . ':' . $rate['methodKind'];
            $service = $this->config['services'][$key] ?? null;
            if (!is_string($service) || $service === '') {
                continue;
            }
            $mode = match ($rate['methodKind']) {
                'office' => 'pickup_point', 'locker' => 'locker', default => 'home',
            };
            $identity = $service . '/' . $mode;
            if (isset($indices[$identity])) {
                return $rates;
            }
            $indices[$identity] = $index;
            $candidates[] = ['serviceId' => $service, 'deliveryMode' => $mode];
        }
        if ($candidates === [] || count($candidates) > 64 || $exponent < 0 || $exponent > 3) {
            return $rates;
        }
        $payload = $this->client->buildQuoteRequest(
            $this->config['businessUuid'], $this->config['sourceId'], $package,
            $candidates, $currency, $exponent, $payment, $user,
        );
        $response = wp_safe_remote_post($this->config['url'], [
            'headers' => ['Authorization' => 'Bearer ' . $this->config['token'], 'Content-Type' => 'application/json'],
            'redirection' => 0, 'timeout' => 3, 'limit_response_size' => 262144, 'body' => wp_json_encode($payload),
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return $rates;
        }
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if (($data['authorityMode'] ?? '') !== 'octava_canonical' || ($data['currency'] ?? '') !== $currency
            || ($data['currencyExponent'] ?? null) !== $exponent || !is_array($data['rates'] ?? null)
            || !is_array($data['ineligible'] ?? null) || !is_int($data['policyVersion'] ?? null)
            || !is_string($data['policyId'] ?? null) || !is_bool($data['taxIncluded'] ?? null)) {
            return $rates;
        }
        $out = $rates;
        foreach (['rates', 'ineligible'] as $group) {
            foreach ($data[$group] as $entry) {
                if (!is_string($entry['serviceId'] ?? null) || !is_string($entry['deliveryMode'] ?? null)) {
                    return $rates;
                }
                $identity = $entry['serviceId'] . '/' . $entry['deliveryMode'];
                if (!isset($indices[$identity])) {
                    return $rates;
                }
                $index = $indices[$identity];
                unset($indices[$identity]);
                if ($group === 'ineligible') {
                    if (!in_array($entry['reason'] ?? '', ['disabled_by_rule','disabled_by_adjustment','no_matching_rule'], true)) {
                        return $rates;
                    }
                    unset($out[$index]);
                    continue;
                }
                if (!is_int($entry['finalMinor'] ?? null) || $entry['finalMinor'] < 0) {
                    return $rates;
                }
                $cost = $entry['finalMinor'] / (10 ** $exponent);
                if ($data['taxIncluded'] && wc_tax_enabled()) {
                    $cost -= array_sum(\WC_Tax::calc_tax($cost, \WC_Tax::get_shipping_tax_rates(), true));
                }
                $out[$index]['cost'] = $cost;
                $out[$index]['policyId'] = $data['policyId'];
                $out[$index]['policyVersion'] = $data['policyVersion'];
            }
        }
        return $indices === [] ? array_values($out) : $rates;
    }
}
