<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerce\Checkout;

use OctavaWMS\WooCommerce\Api\BackendApiClient;

use function array_unique;
use function array_values;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function preg_replace;
use function round;
use function strtolower;
use function strtoupper;
use function trim;

/**
 * Thin WooCommerce adapter for QUOTES 2.0 POST /v2/quotes.
 * All pricing rules, postal zones, customer-tag discounts, thresholds, and COD fees
 * live inside the Business-owned published PricingPolicy v2 in quotes-api.
 */
final class QuotesV2Client
{
    public function __construct(private readonly BackendApiClient $apiClient)
    {
    }

    /**
     * Builds the 3-state verified CustomerTagContext from a server-authenticated WP_User-like object.
     * Guests (null or ID <= 0) always map to "unavailable" so client_tags_none never misfires.
     *
     * @param list<string> $extraTags
     * @return array{state: string, tags: list<string>}
     */
    public function buildCustomerTagContext(?object $wpUser, array $extraTags = []): array
    {
        $userId = isset($wpUser->ID) && is_numeric($wpUser->ID) ? (int) $wpUser->ID : 0;
        if ($wpUser === null || $userId <= 0) {
            return ['state' => 'unavailable', 'tags' => []];
        }

        $raw = [];
        if (isset($wpUser->roles) && is_array($wpUser->roles)) {
            foreach ($wpUser->roles as $role) {
                if (is_string($role)) {
                    $raw[] = $role;
                }
            }
        }
        foreach ($extraTags as $tag) {
            $raw[] = $tag;
        }

        $normalized = [];
        foreach ($raw as $token) {
            $clean = strtolower(trim((string) preg_replace('/\s+/', '-', $token)));
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }
        $unique = array_values(array_unique($normalized));

        if ($unique === []) {
            return ['state' => 'verified_empty', 'tags' => []];
        }

        return ['state' => 'verified_tags', 'tags' => $unique];
    }

    /**
     * @param array<string, mixed>       $package
     * @param list<array<string, mixed>> $candidates
     * @param list<string>               $extraTags
     * @return array<string, mixed>
     */
    public function buildQuoteRequest(
        string $businessUuid,
        string $sourceId,
        array $package,
        array $candidates,
        string $currency,
        int $currencyExponent,
        string $paymentMethod,
        ?object $wpUser = null,
        bool $suppressFreeDelivery = false,
        array $extraTags = [],
    ): array {
        $destination = is_array($package['destination'] ?? null) ? $package['destination'] : [];
        $country     = strtoupper(trim((string) ($destination['country'] ?? '')));
        $postcode    = trim((string) ($destination['postcode'] ?? ''));

        $spendMinor  = $this->toMinor($package['merchandise_spend'] ?? ($package['contents_cost'] ?? 0), $currencyExponent);
        $grossMinor  = $this->toMinor($package['item_gross_total'] ?? ($package['contents_cost'] ?? 0), $currencyExponent);
        $weightGrams = is_numeric($package['weight_grams'] ?? null)
            ? max(0, (int) round((float) $package['weight_grams']))
            : 0;

        $normalizedPayment = match (strtolower(trim($paymentMethod))) {
            'cod'     => 'cod',
            'prepaid' => 'prepaid',
            default   => 'unknown',
        };

        return [
            'businessUuid'          => $businessUuid,
            'channelType'           => 'woocommerce',
            'sourceId'              => $sourceId,
            'destinationCountry'    => $country,
            'postalCode'            => $postcode === '' ? null : $postcode,
            'currency'              => strtoupper(trim($currency)),
            'currencyExponent'      => $currencyExponent,
            'merchandiseSpendMinor' => $spendMinor,
            'itemGrossMinor'        => $grossMinor,
            'totalWeightGrams'      => $weightGrams,
            'paymentMethod'         => $normalizedPayment,
            'suppressFreeDelivery'  => $suppressFreeDelivery,
            'customerTagContext'    => $this->buildCustomerTagContext($wpUser, $extraTags),
            'includeTrace'          => false,
            'candidates'            => array_values($candidates),
        ];
    }

    /**
     * Calls POST /v2/quotes and normalizes eligible rates into WooCommerce ShippingMethod format.
     * Fails closed to [] on transport errors, non-2xx responses, or invalid payloads.
     *
     * @param array<string, mixed>       $package
     * @param list<array<string, mixed>> $candidates
     * @param array<string, string>      $serviceTitles
     * @param list<string>               $extraTags
     * @return list<array<string, mixed>>
     */
    public function quoteRates(
        string $businessUuid,
        string $sourceId,
        array $package,
        array $candidates,
        string $currency,
        int $currencyExponent,
        string $paymentMethod,
        ?object $wpUser = null,
        array $serviceTitles = [],
        bool $suppressFreeDelivery = false,
        array $extraTags = [],
    ): array {
        $payload = $this->buildQuoteRequest(
            $businessUuid,
            $sourceId,
            $package,
            $candidates,
            $currency,
            $currencyExponent,
            $paymentMethod,
            $wpUser,
            $suppressFreeDelivery,
            $extraTags,
        );

        $response = $this->apiClient->request('POST', '/v2/quotes', $payload);
        if (! ($response['ok'] ?? false) || ! is_array($response['data'] ?? null)) {
            return [];
        }

        $data     = $response['data'];
        $rawRates = $data['rates'] ?? null;
        if (! is_array($rawRates)) {
            return [];
        }

        $factor        = 10 ** $currencyExponent;
        $policyId      = (string) ($data['policyId'] ?? '');
        $policyVersion = is_int($data['policyVersion'] ?? null) ? $data['policyVersion'] : 0;
        $normalized    = [];

        foreach ($rawRates as $rate) {
            if (! is_array($rate)) {
                continue;
            }
            $serviceId = (string) ($rate['serviceId'] ?? '');
            $mode      = (string) ($rate['deliveryMode'] ?? 'home');
            if ($serviceId === '' || ! is_int($rate['finalMinor'] ?? null) || ! is_int($rate['preCodMinor'] ?? null)) {
                continue;
            }

            $title = $serviceTitles[$serviceId] ?? $serviceId;
            $kind  = match ($mode) {
                'pickup_point' => 'office',
                'locker'       => 'locker',
                default        => 'address',
            };

            $normalized[] = [
                'optionId'      => 'v2:' . $serviceId . ':' . $mode,
                'title'         => $title,
                'cost'          => $rate['finalMinor'] / $factor,
                'preCodCost'    => $rate['preCodMinor'] / $factor,
                'methodKind'    => $kind,
                'serviceId'     => $serviceId,
                'policyId'      => $policyId,
                'policyVersion' => $policyVersion,
            ];
        }

        return $normalized;
    }

    private function toMinor(mixed $amount, int $exponent): int
    {
        if (! is_numeric($amount)) {
            return 0;
        }
        $minor = (int) round(((float) $amount) * (10 ** $exponent));

        return $minor < 0 ? 0 : $minor;
    }
}
