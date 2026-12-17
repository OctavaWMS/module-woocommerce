<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce;

use Brain\Monkey\Functions;
use OctavaWMS\WooCommerce\Api\BackendApiClient;
use OctavaWMS\WooCommerce\OrderSyncService;

final class CodOrderSyncTest extends TestCase
{
    public function testActiveBackendImportGetsOnlyOneFollowUp(): void
    {
        Functions\when('get_option')->justReturn(['api_key' => 'TEST', 'source_id' => 1]);
        Functions\when('wc_get_logger')->justReturn(new class {
            public function log(string $level, string $message, array $context): void {}
        });
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\expect('wp_schedule_single_event')->once()->andReturnUsing(
            static function ($time, $hook, $args) {
                self::assertSame('octavawms_import_order', $hook);
                self::assertSame([42, true], $args);
                return true;
            }
        );
        $api = $this->createMock(BackendApiClient::class);
        $api->expects(self::exactly(2))->method('importOrder')->willReturn(['ok' => true, 'duplicate' => true]);
        try {
            $GLOBALS['octavawms_test_wc_get_order_callback'] = static fn () => new \WC_Order(42, 'TEST', '', '', 'cod', '115.00');
            (new OrderSyncService($api))->runQueuedImport(42);
            (new OrderSyncService($api))->runQueuedImport(42, true);
        } finally {
            unset($GLOBALS['octavawms_test_wc_get_order_callback']);
        }
    }

    public function testModifiedCodBypassesThrottleButMetadataSaveDoesNot(): void
    {
        $values = [];
        Functions\when('get_option')->justReturn([
            'api_key' => 'TEST', 'source_id' => 1, 'sync_order_updates' => 'yes', 'import_async' => 'no',
        ]);
        Functions\when('apply_filters')->returnArg(2);
        Functions\when('get_transient')->alias(static function ($key) use (&$values) {
            return $values[$key] ?? false;
        });
        Functions\when('set_transient')->alias(static function ($key, $value) use (&$values) {
            $values[$key] = $value;
        });
        Functions\when('wc_get_logger')->justReturn(new class {
            public function log(string $level, string $message, array $context): void {}
        });
        Functions\when('wp_json_encode')->alias('json_encode');
        $api = $this->createMock(BackendApiClient::class);
        $api->expects(self::exactly(2))->method('importOrder')->willReturn(['ok' => true]);
        try {
            $service = new OrderSyncService($api);
            foreach (['60.84', '115.00', '115.00'] as $amount) {
                $GLOBALS['octavawms_test_wc_get_order_callback'] = static fn () => new \WC_Order(42, 'TEST', '', '', 'cod', $amount);
                $service->onOrderUpdate(42);
            }
            (new OrderSyncService($api))->onOrderUpdate(42);
        } finally {
            unset($GLOBALS['octavawms_test_wc_get_order_callback']);
        }
    }
}
