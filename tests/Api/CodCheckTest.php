<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce\Api;

use Brain\Monkey\Functions;
use OctavaWMS\WooCommerce\Admin\LabelAjax;
use OctavaWMS\WooCommerce\Admin\LabelMetaBox;
use OctavaWMS\WooCommerce\AdminLabelActions;
use OctavaWMS\WooCommerce\Api\BackendApiClient;
use OctavaWMS\WooCommerce\Api\CodCheck;
use OctavaWMS\WooCommerce\Api\LabelService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\OctavaWMS\WooCommerce\TestCase;

final class CodCheckTest extends TestCase
{
    private \WC_Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('__')->returnArg(1);
        Functions\when('wc_get_logger')->justReturn(new class {
            public function log(string $level, string $message, array $context): void {}
        });
        Functions\when('wp_json_encode')->alias('json_encode');
        $this->order = new \WC_Order(42, 'TEST', '', '', 'cod', '66.91');
        $GLOBALS['octavawms_test_wc_get_order_callback'] = fn () => $this->order;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['octavawms_test_wc_get_order_callback']);
        parent::tearDown();
    }

    public function testOverrideCannotHideUnderlyingCarrierRisk(): void
    {
        $check = CodCheck::inspect($this->order, [[
            'state' => 'pending', 'payment' => '111.500001', 'tax' => '11.14', 'codOverrideAmount' => '66.91',
        ]]);
        self::assertTrue($check['blocked']);
        self::assertSame('122.64', $check['calculated_amount']);
        self::assertStringContainsString('122.64', $check['warning']);
        self::assertStringContainsString('66.91', $check['warning']);
    }

    public function testMatchingValuesAndPrepaidOrders(): void
    {
        $shipment = ['state' => 'pending', 'payment' => '52.769999', 'tax' => '11.14', 'retailPrice' => '3'];
        self::assertFalse(CodCheck::inspect($this->order, [$shipment])['blocked']);
        self::assertFalse(CodCheck::inspect($this->order, [$shipment + ['cod_override_amount' => '66.91']])['blocked']);
        self::assertTrue(CodCheck::inspect($this->order, [$shipment, $shipment])['blocked']);
        $paid = new \WC_Order(42, 'TEST', '', '', 'card', '66.91');
        self::assertSame(['available' => false], CodCheck::inspect($paid, [$shipment]));
        self::assertTrue(CodCheck::inspect($paid, [$shipment + ['codOverrideAmount' => '1']])['blocked']);
    }

    public static function unsafeShipments(): iterable
    {
        yield 'stale edit' => [['payment' => '60.84']];
        yield 'one cent' => [['payment' => '66.90']];
        yield 'ignored override' => [['payment' => '122.64', 'cod_override_amount' => '66.91']];
        yield 'stale override' => [['payment' => '66.91', 'codOverrideAmount' => '70']];
        yield 'tracking' => [['payment' => '66.91', 'trackingNumber' => 'TEST']];
        yield 'locked' => [['payment' => '66.91', 'state' => 'sent']];
        yield 'missing payment' => [['tax' => '66.91']];
        yield 'invalid payment' => [['payment' => 'not a number']];
        yield 'wrong currency' => [['payment' => '66.91', 'currency' => 'USD']];
        yield 'paid backend' => [['payment' => '66.91', 'paymentState' => 'payed']];
        yield 'wrong shipment' => [['payment' => '66.91', 'id' => 999]];
        yield 'no detail' => [null];
    }

    #[DataProvider('unsafeShipments')]
    public function testFreshReadBlocksBeforeTaskOrQueueMutation(?array $detail): void
    {
        $api = $this->createMock(BackendApiClient::class);
        $api->method('findShipmentsForConnector')->willReturn([['id' => 7, 'payment' => '66.91', 'state' => 'pending']]);
        $api->expects(self::once())->method('getShipmentById')->with(7)
            ->willReturn($detail === null ? null : $detail + ['id' => 7, 'state' => 'pending']);
        $api->expects(self::never())->method('findPreprocessingTasksForShipment');
        $api->expects(self::never())->method('createProcessingQueueForSender');
        $api->expects(self::never())->method('createOrUpdatePreprocessingTask');
        $result = (new LabelService($api))->requestLabel('TEST', wcOrderId: 42);
        self::assertTrue($result['cod_blocked']);
        self::assertSame('error', $result['status']);
    }

    public function testBulkAndIndividualActionsRejectStaleOrdersAndSkipPrinting(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('get_current_user_id')->justReturn(11);
        Functions\when('get_option')->justReturn('kg');
        $summary = [];
        Functions\when('set_transient')->alias(static function ($key, $data) use (&$summary) {
            $summary = $data;
        });
        $api = $this->createMock(BackendApiClient::class);
        $api->method('findOrderByExtId')->willReturn(['id' => 100]);
        $api->method('findShipmentsForConnector')->willReturn([['id' => 7]]);
        $api->method('getShipmentById')->willReturn(['id' => 7, 'state' => 'pending', 'payment' => '122.64']);
        $api->expects(self::never())->method('findPreprocessingTasksForShipment');
        $api->expects(self::never())->method('createOrUpdatePreprocessingTask');
        $api->expects(self::never())->method('importBulkLabels');
        $labels = new LabelService($api);
        $box = new LabelMetaBox();
        $actions = new AdminLabelActions($labels, $box, new LabelAjax($api, $labels, $box), $api);
        $actions->handleGenerateLabelFromOrderMetabox($this->order);
        self::assertStringContainsString('122.64', $this->order->orderNotes[0]);
        $actions->handleBulkLabelAction('/test', 'octavawms_bulk_create_print_labels', [42]);
        self::assertSame(1, $summary['counts']['failed']);
        self::assertStringContainsString('66.91', $summary['rows'][0]['message']);
    }

    public function testAjaxRejectsChangedAmountWithConflictResponse(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('absint')->alias('intval');
        Functions\when('wp_unslash')->returnArg(1);
        Functions\when('check_ajax_referer')->justReturn(true);
        Functions\when('get_option')->justReturn('kg');
        Functions\expect('wp_send_json_error')->once()->andReturnUsing(static function ($data, $status): void {
            self::assertSame(409, $status);
            self::assertStringContainsString('122.64', $data['message']);
            throw new \RuntimeException('conflict');
        });
        $api = $this->createMock(BackendApiClient::class);
        $api->method('findOrderByExtId')->willReturn(['id' => 100]);
        $api->method('findShipmentsForConnector')->willReturn([['id' => 7]]);
        $api->method('getShipmentById')->willReturn(['id' => 7, 'state' => 'pending', 'payment' => '122.64']);
        $api->expects(self::never())->method('createOrUpdatePreprocessingTask');
        $this->expectExceptionMessage('conflict');
        $post = $_POST;
        try {
            $_POST = ['order_id' => 42];
            (new LabelAjax($api, new LabelService($api), new LabelMetaBox()))->handleAjaxGenerateLabel();
        } finally {
            $_POST = $post;
        }
    }

    public function testConfirmedAmountProceedsToProcessing(): void
    {
        $api = $this->createMock(BackendApiClient::class);
        $api->method('findShipmentsForConnector')->willReturn([['id' => 7]]);
        $api->method('getShipmentById')->willReturn(['id' => 7, 'state' => 'pending', 'payment' => '55.77', 'tax' => '11.14']);
        $api->expects(self::once())->method('findPreprocessingTasksForShipment')
            ->willReturn(['task_id' => 10, 'queue_id' => 20, 'ok' => true]);
        $api->expects(self::once())->method('createOrUpdatePreprocessingTask')
            ->willReturn(['ok' => false, 'message' => 'TEST']);
        $result = (new LabelService($api))->requestLabel('TEST', wcOrderId: 42);
        self::assertArrayNotHasKey('cod_blocked', $result);
    }
}
