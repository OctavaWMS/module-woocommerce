<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce\Checkout;

use OctavaWMS\WooCommerce\Api\BackendApiClient;
use OctavaWMS\WooCommerce\Checkout\QuotesV2Client;
use PHPUnit\Framework\TestCase;
use stdClass;

final class QuotesV2ClientTest extends TestCase
{
    public function testBuildsThreeStateCustomerTagContextSafely(): void
    {
        $client = new QuotesV2Client($this->createMock(BackendApiClient::class));

        // Null user or ID=0 guest -> unavailable (never verified_empty).
        self::assertSame(['state' => 'unavailable', 'tags' => []], $client->buildCustomerTagContext(null));
        $guest     = new stdClass();
        $guest->ID = 0;
        self::assertSame(['state' => 'unavailable', 'tags' => []], $client->buildCustomerTagContext($guest));

        // Authenticated user with zero roles/tags -> verified_empty.
        $emptyUser        = new stdClass();
        $emptyUser->ID    = 42;
        $emptyUser->roles = [];
        self::assertSame(['state' => 'verified_empty', 'tags' => []], $client->buildCustomerTagContext($emptyUser));

        // Authenticated user with roles + extra tags -> normalized unique lowercase verified_tags.
        $vipUser        = new stdClass();
        $vipUser->ID    = 7;
        $vipUser->roles = ['Wholesale VIP', 'customer'];
        self::assertSame(
            ['state' => 'verified_tags', 'tags' => ['wholesale-vip', 'customer', 'b2b']],
            $client->buildCustomerTagContext($vipUser, ['B2B', 'customer']),
        );
    }

    public function testQuoteRatesSendsNormalizedRequestAndMapsResponse(): void
    {
        $api = $this->createMock(BackendApiClient::class);
        $api->expects(self::once())
            ->method('request')
            ->with(
                'POST',
                '/v2/quotes',
                self::callback(static function (array $payload): bool {
                    return $payload['channelType'] === 'woocommerce'
                        && $payload['businessUuid'] === '11111111-1111-4111-8111-111111111111'
                        && $payload['sourceId'] === 'woo-bg-1'
                        && $payload['destinationCountry'] === 'GR'
                        && $payload['postalCode'] === '84100'
                        && $payload['merchandiseSpendMinor'] === 8000
                        && $payload['itemGrossMinor'] === 10000
                        && $payload['totalWeightGrams'] === 1500
                        && $payload['paymentMethod'] === 'cod'
                        && $payload['includeTrace'] === false
                        && $payload['customerTagContext'] === ['state' => 'verified_tags', 'tags' => ['vip']];
                }),
            )
            ->willReturn([
                'ok'               => true,
                'status'           => 200,
                'raw'              => '',
                'response_headers' => [],
                'request'          => [],
                'data'             => [
                    'policyId'         => 'pol-shared',
                    'policyVersion'    => 2,
                    'authorityMode'    => 'octava_canonical',
                    'currency'         => 'EUR',
                    'currencyExponent' => 2,
                    'taxIncluded'      => true,
                    'rates'            => [
                        [
                            'serviceId'    => 'econt-gr',
                            'deliveryMode' => 'home',
                            'baseRuleId'   => 'base-woo',
                            'preCodMinor'  => 660,
                            'finalMinor'   => 860,
                        ],
                        [
                            'serviceId'    => 'econt-gr',
                            'deliveryMode' => 'locker',
                            'baseRuleId'   => 'base-locker',
                            'preCodMinor'  => 350,
                            'finalMinor'   => 550,
                        ],
                    ],
                    'ineligible'       => [],
                ],
            ]);

        $user        = new stdClass();
        $user->ID    = 99;
        $user->roles = ['vip'];

        $client = new QuotesV2Client($api);
        $rates  = $client->quoteRates(
            '11111111-1111-4111-8111-111111111111',
            'woo-bg-1',
            [
                'destination'       => ['country' => 'gr', 'postcode' => ' 84100 '],
                'merchandise_spend' => 80.00,
                'item_gross_total'  => 100.00,
                'weight_grams'      => 1500,
            ],
            [
                ['serviceId' => 'econt-gr', 'deliveryMode' => 'home'],
                ['serviceId' => 'econt-gr', 'deliveryMode' => 'locker'],
            ],
            'EUR',
            2,
            'cod',
            $user,
            ['econt-gr' => 'Econt Greece'],
        );

        self::assertCount(2, $rates);
        self::assertSame('v2:econt-gr:home', $rates[0]['optionId']);
        self::assertSame('Econt Greece', $rates[0]['title']);
        self::assertSame(8.6, $rates[0]['cost']);
        self::assertSame(6.6, $rates[0]['preCodCost']);
        self::assertSame('address', $rates[0]['methodKind']);
        self::assertSame('locker', $rates[1]['methodKind']);
        self::assertSame('pol-shared', $rates[0]['policyId']);
        self::assertSame(2, $rates[0]['policyVersion']);
    }

    public function testFailsClosedOnNon2xxResponse(): void
    {
        $api = $this->createMock(BackendApiClient::class);
        $api->method('request')->willReturn([
            'ok'               => false,
            'status'           => 503,
            'raw'              => 'unavailable',
            'response_headers' => [],
            'request'          => [],
            'data'             => null,
        ]);

        $client = new QuotesV2Client($api);
        $rates  = $client->quoteRates(
            '11111111-1111-4111-8111-111111111111',
            'woo-bg-1',
            ['destination' => ['country' => 'BG']],
            [['serviceId' => 'econt-bg', 'deliveryMode' => 'home']],
            'EUR',
            2,
            'prepaid',
        );

        self::assertSame([], $rates);
    }
}
