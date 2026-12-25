<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce\Api;

use Brain\Monkey\Functions;
use OctavaWMS\WooCommerce\Api\BackendApiClient;
use OctavaWMS\WooCommerce\Api\CodCheck;
use OctavaWMS\WooCommerce\Api\LabelService;
use OctavaWMS\WooCommerce\OrderSyncService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\OctavaWMS\WooCommerce\TestCase;

final class NonCodBackendGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('__')->returnArg(1);
        Functions\when('wc_get_logger')->justReturn(new class {
            public function log(string $level, string $message, array $context): void {}
        });
        Functions\when('wp_json_encode')->alias('json_encode');
        unset(
            $GLOBALS['octavawms_test_wc_get_order_callback'],
            $GLOBALS['octavawms_test_async_actions'],
            $GLOBALS['octavawms_test_unscheduled_actions'],
            $GLOBALS['octavawms_test_as_enqueue_async_action_callback'],
            $GLOBALS['octavawms_test_as_get_scheduled_actions_callback'],
            $GLOBALS['octavawms_test_as_has_scheduled_action_callback'],
            $GLOBALS['octavawms_test_as_unschedule_all_actions_callback']
        );
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['octavawms_test_wc_get_order_callback'],
            $GLOBALS['octavawms_test_async_actions'],
            $GLOBALS['octavawms_test_unscheduled_actions'],
            $GLOBALS['octavawms_test_as_enqueue_async_action_callback'],
            $GLOBALS['octavawms_test_as_get_scheduled_actions_callback'],
            $GLOBALS['octavawms_test_as_has_scheduled_action_callback'],
            $GLOBALS['octavawms_test_as_unschedule_all_actions_callback']
        );
        parent::tearDown();
    }

    public function testNonCodWithNullOverrideAndWaitingBackendCodIsBlocked(): void
    {
        $order = new \WC_Order(42, 'TEST', '', '', 'card', '44.90', 'EUR');
        $check = CodCheck::inspect($order, [[
            'state' => 'pending',
            'paymentState' => 'payment_waiting',
            'payment' => '37.416667',
            'tax' => '7.48',
        ]]);

        self::assertTrue($check['available']);
        self::assertFalse($check['matches']);
        self::assertSame('0.00', $check['expected_amount']);
        self::assertSame('44.90', $check['backend_amount']);
        self::assertSame('44.90', $check['calculated_amount']);
        self::assertSame('EUR', $check['currency']);
        self::assertTrue($check['blocked']);
        self::assertStringContainsString('0.00', $check['warning']);
        self::assertStringContainsString('44.90', $check['warning']);
    }

    public function testNonCodWithZeroOverrideAndWaitingBackendCodWarnsAndBlocks(): void
    {
        $order = new \WC_Order(42, 'TEST', '', '', 'card', '44.90', 'EUR');
        $check = CodCheck::inspect($order, [[
            'state' => 'pending',
            'paymentState' => 'payment_waiting',
            'payment' => '44.90',
            'codOverrideAmount' => '0.00',
        ]]);

        self::assertTrue($check['available']);
        self::assertTrue($check['matches']);
        self::assertSame('0.00', $check['expected_amount']);
        self::assertSame('0.00', $check['backend_amount']);
        self::assertSame('44.90', $check['calculated_amount']);
        self::assertTrue($check['blocked']);
        self::assertStringContainsString('44.90', $check['warning']);
        self::assertStringContainsString('0.00', $check['warning']);
    }

    public function testNonCodWithNullOverrideAndMissingPaymentStateIsUnavailable(): void
    {
        $order = new \WC_Order(42, 'TEST', '', '', 'card', '44.90', 'EUR');
        $check = CodCheck::inspect($order, [[
            'state' => 'pending',
            'payment' => '37.416667',
            'tax' => '7.48',
        ]]);

        self::assertSame(['available' => false], $check);
    }

    public function testNonCodWithNonZeroOverrideAndMissingPaymentStateIsBlocked(): void
    {
        $order = new \WC_Order(42, 'TEST', '', '', 'card', '44.90', 'EUR');
        $check = CodCheck::inspect($order, [[
            'state' => 'pending',
            'payment' => '44.90',
            'codOverrideAmount' => '44.90',
        ]]);

        self::assertTrue($check['available']);
        self::assertFalse($check['matches']);
        self::assertSame('0.00', $check['expected_amount']);
        self::assertSame('44.90', $check['backend_amount']);
        self::assertTrue($check['blocked']);
        self::assertStringContainsString('44.90', $check['warning']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function waitingBackendCodShipments(): iterable
    {
        yield 'null override with camelCase paymentState' => [
            ['id' => 7, 'state' => 'pending', 'paymentState' => 'payment_waiting'],
            ['id' => 7, 'state' => 'pending', 'paymentState' => 'payment_waiting', 'payment' => '37.416667', 'tax' => '7.48'],
        ];
        yield 'zero override with snake_case payment_state' => [
            ['id' => 7, 'state' => 'pending', 'payment_state' => 'payment_waiting'],
            ['id' => 7, 'state' => 'pending', 'payment_state' => 'payment_waiting', 'payment' => '44.90', 'codOverrideAmount' => '0.00'],
        ];
    }

    /**
     * @param array<string, mixed> $listShipment
     * @param array<string, mixed> $detailShipment
     */
    #[DataProvider('waitingBackendCodShipments')]
    public function testLabelServiceBlocksNonCodWithWaitingBackendCodBeforeTaskOrQueueCalls(
        array $listShipment,
        array $detailShipment
    ): void {
        $order = new \WC_Order(42, 'TEST', '', '', 'card', '44.90', 'EUR');
        $GLOBALS['octavawms_test_wc_get_order_callback'] = static fn () => $order;

        $api = $this->createMock(BackendApiClient::class);
        $api->method('findShipmentsForConnector')->willReturn([$listShipment]);
        $api->expects(self::once())->method('getShipmentById')->with(7)->willReturn($detailShipment);
        $api->expects(self::never())->method('findPreprocessingTasksForShipment');
        $api->expects(self::never())->method('createProcessingQueueForSender');
        $api->expects(self::never())->method('createOrUpdatePreprocessingTask');

        $result = (new LabelService($api))->requestLabel('TEST', wcOrderId: 42);

        self::assertSame('error', $result['status']);
        self::assertTrue($result['cod_blocked']);
        self::assertStringContainsString('44.90', $result['message']);
        self::assertStringContainsString('0.00', $result['message']);
    }

    public function testOrderSyncSchedulesFollowUpWhenSwitchingCodToNonCodDuringRunningImport(): void
    {
        $transients = [];
        Functions\when('get_option')->justReturn([
            'api_key' => 'TEST',
            'source_id' => '7',
            'sync_order_updates' => 'yes',
            'import_async' => 'yes',
        ]);
        Functions\when('apply_filters')->returnArg(2);
        Functions\when('get_transient')->alias(static function (string $key) use (&$transients) {
            return $transients[$key] ?? false;
        });
        Functions\when('set_transient')->alias(static function (string $key, mixed $value) use (&$transients): void {
            $transients[$key] = $value;
        });
        Functions\expect('wp_schedule_single_event')->once()->andReturnUsing(
            static function (int $timestamp, string $hook, array $args): bool {
                unset($timestamp);
                self::assertSame('octavawms_import_order', $hook);
                self::assertSame([42, true], $args);
                return true;
            }
        );

        $api = $this->createMock(BackendApiClient::class);
        $api->expects(self::never())->method('importOrder');

        $GLOBALS['octavawms_test_wc_get_order_callback'] = static fn () => new \WC_Order(42, 'TEST', '', '', 'cod', '44.90', 'EUR');
        (new OrderSyncService($api))->onOrderUpdate(42);

        self::assertCount(1, $GLOBALS['octavawms_test_async_actions'] ?? []);
        $GLOBALS['octavawms_test_async_actions'][0]['status'] = \ActionScheduler_Store::STATUS_RUNNING;

        $GLOBALS['octavawms_test_wc_get_order_callback'] = static fn () => new \WC_Order(42, 'TEST', '', '', 'card', '44.90', 'EUR');
        (new OrderSyncService($api))->onOrderUpdate(42);
    }
}
