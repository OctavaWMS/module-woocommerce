<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce\Api;

use Brain\Monkey\Functions;
use OctavaWMS\WooCommerce\Api\BackendApiClient;
use OctavaWMS\WooCommerce\Api\CodCheck;
use OctavaWMS\WooCommerce\Api\LabelService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\OctavaWMS\WooCommerce\TestCase;

final class CodCheckoutDateTest extends TestCase
{
    private \WC_Order $order;
    private array $shipment = [
        'id' => 7, 'state' => 'pending', 'paymentState' => 'payment_waiting',
        'payment' => '66.925', 'tax' => '13.38', 'retailPrice' => '0.00',
        'codOverrideAmount' => '80.31', 'currencyCode' => 'EUR',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('__')->returnArg(1);
        $this->order = new \WC_Order(42, 'TEST', '', '', 'cod', '80.31');
        $this->order->status = 'on-hold';
        $this->order->dateCreated = new \DateTimeImmutable('2026-01-01T10:00:00Z');
        $this->order->datePaid = $this->order->dateCreated;
    }

    public function testMatchingOverrideReachesTaskSubmission(): void
    {
        Functions\when('wc_get_logger')->justReturn(new class {
            public function log(string $level, string $message, array $context): void {}
        });
        Functions\when('wp_json_encode')->alias('json_encode');
        $GLOBALS['octavawms_test_wc_get_order_callback'] = fn () => $this->order;
        try {
            $api = $this->createMock(BackendApiClient::class);
            $api->method('findShipmentsForConnector')->willReturn([['id' => 7]]);
            $api->expects(self::once())->method('getShipmentById')->with(7)->willReturn($this->shipment);
            $api->expects(self::once())->method('findPreprocessingTasksForShipment')
                ->willReturn(['task_id' => null, 'queue_id' => 20, 'ok' => true]);
            $api->expects(self::once())->method('createOrUpdatePreprocessingTask')
                ->willReturn(['ok' => false, 'message' => 'TEST']);
            $result = (new LabelService($api))->requestLabel('TEST', wcOrderId: 42);
            self::assertSame('TEST', $result['message']);
            self::assertArrayNotHasKey('cod_blocked', $result);
        } finally {
            unset($GLOBALS['octavawms_test_wc_get_order_callback']);
        }
    }

    public static function conditions(): iterable
    {
        yield 'within checkout' => [59, [], ['codOverrideAmount' => null], false];
        yield 'later payment' => [60, [], [], true];
        yield 'earlier payment' => [-1, [], [], true];
        yield 'missing creation' => [0, ['dateCreated' => null], [], true];
        yield 'transaction' => [0, ['transactionId' => 'TEST'], [], true];
        yield 'undated transaction' => [0, ['transactionId' => 'TEST', 'datePaid' => null], [], true];
        yield 'explicitly paid' => [0, ['paid' => true], [], true];
        yield 'completed' => [0, ['status' => 'completed'], [], true];
        yield 'processing' => [0, ['status' => 'processing'], [], true];
        yield 'refunded' => [0, ['refunded' => 1.0], [], true];
        yield 'missing payment state' => [0, [], ['paymentState' => null], true];
        yield 'paid shipment' => [0, [], ['paymentState' => 'payed'], true];
        yield 'rounding difference' => [0, [], ['payment' => '66.92'], true];
        yield 'discount missing' => [0, [], ['payment' => '77.50'], true];
        yield 'stale override' => [0, [], ['codOverrideAmount' => '80.30'], true];
        yield 'wrong currency' => [0, [], ['currencyCode' => 'USD'], true];
        yield 'tracked' => [0, [], ['trackingNumber' => 'TEST'], true];
    }

    #[DataProvider('conditions')]
    public function testCheckoutDate(int $seconds, array $changes, array $shipment, bool $blocked): void
    {
        $this->order->datePaid = $this->order->dateCreated->modify("$seconds seconds");
        foreach ($changes as $field => $value) {
            $this->order->$field = $value;
        }
        $result = CodCheck::inspect($this->order, [$shipment + $this->shipment]);
        self::assertSame($blocked, $result['blocked']);
    }
}
