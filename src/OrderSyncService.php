<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerce;

use OctavaWMS\WooCommerce\Api\BackendApiClient;
use WC_Order;

/**
 * Auto-imports WooCommerce orders to OctavaWMS on create/update (when enabled in integration settings).
 *
 * Imports are throttled per order and COD revision so bursts of unchanged WooCommerce hooks
 * (and parallel PHP workers) do not overrun API rate limits. Filter {@code octavawms_order_import_throttle_seconds}
 * (seconds, default 30; {@code 0} disables cross-request throttle). Filter {@code octavawms_register_order_sync_hooks}
 * with {@code false} to unregister all Woo auto-sync hooks.
 */
final class OrderSyncService
{
    private const IMPORT_ORDER_ACTION = 'octavawms_import_order';

    private const IMPORT_ORDER_ACTION_GROUP = 'octavawms';

    /** Transient key: last outbound import attempt for one order across PHP requests (rate-limit friendly). */
    private const IMPORT_THROTTLE_TRANSIENT_PREFIX = 'octavawms_ord_import_';

    /** @var array<int, string|true> Last order revision scheduled here, or true inside the import worker. */
    private array $importedThisRequest = [];

    public function __construct(
        private readonly BackendApiClient $apiClient
    ) {
    }

    public function register(): void
    {
        add_action(self::IMPORT_ORDER_ACTION, [$this, 'runQueuedImport'], 10, 2);

        if (! apply_filters('octavawms_register_order_sync_hooks', true)) {
            return;
        }

        add_action('woocommerce_checkout_order_processed', [$this, 'onCheckoutOrderProcessed'], 20, 3);
        add_action('woocommerce_new_order', [$this, 'onNewOrder'], 20, 2);
        add_action('woocommerce_update_order', [$this, 'onOrderUpdate'], 20, 1);
        add_action('woocommerce_order_status_changed', [$this, 'onOrderStatusChanged'], 20, 4);
    }

    /**
     * Worker action for async order imports scheduled from WooCommerce order hooks.
     *
     * @param int|string $orderId
     */
    public function runQueuedImport($orderId, bool $followUp = false): void
    {
        if (! is_numeric($orderId) || (int) $orderId <= 0) {
            return;
        }

        if ($followUp && !Options::isOrderUpdateSyncEnabled()) {
            return;
        }

        $id = (int) $orderId;
        $this->importedThisRequest[$id] = true;

        $this->doImport($id, $followUp);
    }

    /**
     * @param int|\WC_Order $order_id
     * @param array<string, mixed> $posted_data
     */
    public function onCheckoutOrderProcessed($order_id, array $posted_data, $order = null): void
    {
        unset($posted_data);
        if (! Options::isNewOrderSyncEnabled()) {
            return;
        }
        $id = $this->resolveOrderId($order_id, $order);
        if ($id > 0) {
            $this->scheduleOrImport($id);
        }
    }

    /**
     * @param int|\WC_Order $order_id
     */
    public function onNewOrder($order_id, $order = null): void
    {
        if (! Options::isNewOrderSyncEnabled()) {
            return;
        }
        $id = $this->resolveOrderId($order_id, $order);
        if ($id > 0) {
            $this->scheduleOrImport($id);
        }
    }

    /**
     * @param int|\WC_Order $order_id
     */
    public function onOrderUpdate($order_id): void
    {
        if (! Options::isOrderUpdateSyncEnabled()) {
            return;
        }
        $id = $this->resolveOrderId($order_id, null);
        if ($id > 0) {
            $this->scheduleOrImport($id);
        }
    }

    /**
     * @param int|\WC_Order $order_id
     */
    public function onOrderStatusChanged($order_id, string $from, string $to, $order = null): void
    {
        unset($from, $to);
        if (! Options::isOrderUpdateSyncEnabled()) {
            return;
        }
        $id = $this->resolveOrderId($order_id, $order);
        if ($id > 0) {
            $this->scheduleOrImport($id);
        }
    }

    /**
     * @param int|\WC_Order|null $first
     * @param \WC_Order|null $second
     */
    private function resolveOrderId($first, $second): int
    {
        if ($first instanceof WC_Order) {
            return (int) $first->get_id();
        }
        if (is_numeric($first) && (int) $first > 0) {
            return (int) $first;
        }
        if ($second instanceof WC_Order) {
            return (int) $second->get_id();
        }

        return 0;
    }

    /** Debounce metadata saves while letting a changed COD balance or basket through. */
    private function revision(int $orderId): string
    {
        $order = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (!$order instanceof WC_Order || $order->get_payment_method() !== 'cod') {
            return '1';
        }
        $parts = [$order->get_total(), $order->get_currency(), method_exists($order, 'get_status') ? $order->get_status() : ''];
        foreach ($order->get_items() as $id => $item) {
            if (!$item instanceof \WC_Order_Item_Product) {
                continue;
            }
            $parts[] = [$id, $item->get_product_id(), $item->get_variation_id(), $item->get_quantity(), $item->get_total()];
        }

        return hash('sha256', (string) json_encode($parts));
    }

    private function scheduleOrImport(int $orderId): void
    {
        if (($this->importedThisRequest[$orderId] ?? null) === true) {
            return;
        }
        if (Options::getSourceId() <= 0 || Options::getApiKey() === '') {
            return;
        }

        $revision = $this->revision($orderId);
        if (($this->importedThisRequest[$orderId] ?? null) === $revision) {
            return;
        }
        $this->importedThisRequest[$orderId] = $revision;
        $seconds = max(0, (int) apply_filters('octavawms_order_import_throttle_seconds', 30));
        $throttleKey = self::IMPORT_THROTTLE_TRANSIENT_PREFIX . $orderId;
        $previousRevision = $seconds > 0 ? get_transient($throttleKey) : false;
        if ($seconds > 0) {
            if ($previousRevision === $revision) {
                return;
            }
            set_transient($throttleKey, $revision, $seconds);
        }

        $scheduleFollowUpIfRunning = $revision !== '1'
            || (is_string($previousRevision) && $previousRevision !== '' && $previousRevision !== '1');
        if (Options::isImportAsyncEnabled() && $this->enqueueImport($orderId, $scheduleFollowUpIfRunning)) {
            return;
        }

        $this->doImport($orderId);
    }

    private function enqueueImport(int $orderId, bool $scheduleFollowUpIfRunning = false): bool
    {
        $args = [$orderId];

        if (function_exists('as_enqueue_async_action')) {
            if ($this->hasRunningActionSchedulerImport($args)) {
                // A running import may have already fetched the previous revision.
                if ($scheduleFollowUpIfRunning) {
                    $this->scheduleCodFollowUp($orderId);
                }
                return true;
            }

            $this->unschedulePendingActionSchedulerImports($args);

            $actionId = as_enqueue_async_action(
                self::IMPORT_ORDER_ACTION,
                $args,
                self::IMPORT_ORDER_ACTION_GROUP,
                true
            );

            if (is_numeric($actionId) && (int) $actionId > 0) {
                return true;
            }

            return $this->hasPendingOrRunningActionSchedulerImport($args);
        }

        if (! function_exists('wp_schedule_single_event')) {
            return false;
        }

        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::IMPORT_ORDER_ACTION, $args);
        }

        $scheduled = wp_schedule_single_event(time() + 1, self::IMPORT_ORDER_ACTION, $args);

        return $scheduled !== false && ! $scheduled instanceof \WP_Error;
    }

    /**
     * @param array<int, mixed> $args
     */
    private function hasRunningActionSchedulerImport(array $args): bool
    {
        if (! function_exists('as_get_scheduled_actions') || ! class_exists('ActionScheduler_Store')) {
            return false;
        }

        try {
            $actions = as_get_scheduled_actions([
                'hook' => self::IMPORT_ORDER_ACTION,
                'args' => $args,
                'group' => self::IMPORT_ORDER_ACTION_GROUP,
                'status' => \ActionScheduler_Store::STATUS_RUNNING,
                'per_page' => 1,
            ], 'ids');
        } catch (\Throwable) {
            return false;
        }

        return is_array($actions) && $actions !== [];
    }

    /**
     * @param array<int, mixed> $args
     */
    private function hasPendingOrRunningActionSchedulerImport(array $args): bool
    {
        if (! function_exists('as_has_scheduled_action')) {
            return false;
        }

        try {
            return (bool) as_has_scheduled_action(
                self::IMPORT_ORDER_ACTION,
                $args,
                self::IMPORT_ORDER_ACTION_GROUP
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<int, mixed> $args
     */
    private function unschedulePendingActionSchedulerImports(array $args): void
    {
        if (! function_exists('as_unschedule_all_actions')) {
            return;
        }

        try {
            as_unschedule_all_actions(self::IMPORT_ORDER_ACTION, $args, self::IMPORT_ORDER_ACTION_GROUP);
        } catch (\Throwable) {
        }
    }

    /** WordPress coalesces identical pending events. A follow-up cannot schedule another one. */
    private function scheduleCodFollowUp(int $orderId): void
    {
        if (function_exists('wp_schedule_single_event') && Options::isOrderUpdateSyncEnabled()) {
            wp_schedule_single_event(time() + 30, self::IMPORT_ORDER_ACTION, [$orderId, true]);
        }
    }

    private function doImport(int $orderId, bool $followUp = false): void
    {
        if (! function_exists('wc_get_order')) {
            return;
        }

        if (Options::getSourceId() <= 0 || Options::getApiKey() === '') {
            return;
        }

        $order = wc_get_order($orderId);
        if (! $order instanceof WC_Order) {
            return;
        }

        $extId = WooOrderExtId::importFilterExtId($order);
        $result = $this->apiClient->importOrder($extId, Options::getSourceId());

        if (! empty($result['duplicate'])) {
            if (!$followUp && $order->get_payment_method() === 'cod') {
                $this->scheduleCodFollowUp($orderId);
            }
            PluginLog::log('notice', 'order_auto_sync', [
                'order_id' => $orderId,
                'ext_id' => $extId,
                'message' => (string) ($result['message'] ?? 'import already queued or running'),
            ]);

            return;
        }

        if (! $result['ok']) {
            PluginLog::log('error', 'order_auto_sync', [
                'order_id' => $orderId,
                'ext_id' => $extId,
                'message' => (string) ($result['message'] ?? 'import failed'),
            ]);

            return;
        }

        $data = $result['data'] ?? null;
        if (is_array($data)) {
            $entity = $this->apiClient->extractFirstOrderFromCollectionJson($data);
            $this->maybePersistCanonicalExtIdFromEntity($order, $entity);
        }
    }

    /**
     * @param array<string, mixed>|null $entity
     */
    private function maybePersistCanonicalExtIdFromEntity(WC_Order $order, ?array $entity): void
    {
        if ($entity === null) {
            return;
        }
        $canonical = '';
        if (isset($entity['extId']) && is_string($entity['extId'])) {
            $canonical = trim($entity['extId']);
        } elseif (isset($entity['ext_id']) && is_string($entity['ext_id'])) {
            $canonical = trim($entity['ext_id']);
        }
        if ($canonical === '') {
            return;
        }
        $stored = trim((string) $order->get_meta('_octavawms_external_order_id', true));
        if ($stored === $canonical) {
            return;
        }
        $order->update_meta_data('_octavawms_external_order_id', $canonical);
        $order->save();
    }
}
