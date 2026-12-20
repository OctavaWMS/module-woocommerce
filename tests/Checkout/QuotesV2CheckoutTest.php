<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce\Checkout;

use Brain\Monkey\Functions;
use OctavaWMS\WooCommerce\Api\BackendApiClient;
use OctavaWMS\WooCommerce\Checkout\QuotesV2Checkout;
use OctavaWMS\WooCommerce\Checkout\QuotesV2Client;
use Tests\OctavaWMS\WooCommerce\TestCase;

final class QuotesV2CheckoutTest extends TestCase
{
    public function testServerSideRepricingPreservesOptionAndOnlyUsesCompleteCanonicalResponse(): void
    {
        $service = new QuotesV2Checkout(new QuotesV2Client($this->createMock(BackendApiClient::class)), [
            'businessUuid' => 'biz', 'sourceId' => '42', 'services' => ['19:10:office' => 'S'],
            'url' => 'https://example.invalid/v2/quotes', 'token' => str_repeat('t', 32),
        ]);
        $answer = [
            'authorityMode' => 'octava_canonical', 'currency' => 'EUR', 'currencyExponent' => 2,
            'taxIncluded' => true, 'policyVersion' => 1, 'policyId' => 'TEST', 'ineligible' => [],
            'rates' => [['serviceId' => 'S', 'deliveryMode' => 'pickup_point', 'finalMinor' => 425]],
        ];
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('wc_tax_enabled')->justReturn(false);
        Functions\when('wp_remote_retrieve_response_code')->justReturn(200);
        Functions\when('wp_remote_retrieve_body')->alias(static function () use (&$answer) {
            return json_encode($answer);
        });
        Functions\when('wp_safe_remote_post')->alias(static function ($url, $args) {
            self::assertSame(0, $args['redirection']);
            self::assertSame('unavailable', json_decode($args['body'], true)['customerTagContext']['state']);
            return [];
        });
        $rates = [['deliveryService' => 19, 'rate' => 10, 'methodKind' => 'office', 'optionId' => 'original',
            'cost' => 5, 'servicePoints' => [123]]];
        $run = static fn () => $service->reprice([], $rates, 'EUR', 2, 'cod', null);
        $repriced = $run();
        self::assertSame(4.25, $repriced[0]['cost']);
        self::assertSame('original', $repriced[0]['optionId']);
        self::assertSame([123], $repriced[0]['servicePoints']);
        $answer['currency'] = 'RON';
        self::assertSame($rates, $run());
        $answer['currency'] = 'EUR';
        $answer['authorityMode'] = 'shopify_legacy';
        self::assertSame($rates, $run());
        $answer['authorityMode'] = 'octava_canonical';
        $answer['rates'] = [];
        self::assertSame($rates, $run());
        $answer['ineligible'][] = ['serviceId' => 'S', 'deliveryMode' => 'pickup_point', 'reason' => 'disabled_by_rule'];
        self::assertSame([], $run());
    }
}
