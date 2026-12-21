<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerce;

/** The shipping credentials work independently of the optional account approval. */
final class AccountLink
{
    private const PENDING = 'octavawms_account_link_pending';
    private const STATE = 'octavawms_account_link';
    private const STATUS_URL = 'https://account.izprati.bg/api/v1/woocommerce-link-status';
    private const LIFETIME = 900;

    public static function begin(string $challenge, string $ticket, int $source): bool
    {
        $admin = get_current_user_id();
        if ($source <= 0 || $source !== Options::getSourceId() || $admin <= 0
            || ! preg_match('/^[a-f0-9]{64}$/D', $challenge)
            || ! preg_match('/^[\x21-\x7e]{1,4096}$/D', $ticket)) {
            return false;
        }
        $scope = ['site' => home_url(), 'source' => $source];
        update_option(self::STATE, $scope + ['linked' => false], false);
        return set_transient(self::PENDING, $scope + [
            'challenge' => $challenge,
            'ticket' => $ticket,
            'admin' => $admin,
            'expires' => time() + self::LIFETIME,
        ], self::LIFETIME);
    }

    private static function matches(array $state): bool
    {
        return ($state['source'] ?? 0) > 0 && $state['source'] === Options::getSourceId()
            && ($state['site'] ?? '') === home_url() && Options::getApiKey() !== '';
    }

    private static function pending(): ?array
    {
        $state = get_transient(self::PENDING);
        return is_array($state) && ($state['expires'] ?? 0) > time()
            && self::matches($state) ? $state : null;
    }

    /** Public proof of possession. Never disclose the ticket or return challenge. */
    public static function proof(): void
    {
        if (($_GET['octavawms_link_proof'] ?? '') !== '1' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            return;
        }

        nocache_headers();
        if (! headers_sent()) {
            header('Cache-Control: no-store, private, max-age=0');
        }
        $pending = is_ssl() ? self::pending() : null;
        if ($pending === null) {
            wp_send_json([], 404);
            return;
        }
        wp_send_json(['ticketHash' => hash('sha256', $pending['ticket'])], 200);
    }

    public static function confirm(): void
    {
        $challenge = $_GET['octavawms_link'] ?? null;
        if (! is_string($challenge) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || ($_GET['page'] ?? '') !== 'wc-settings' || ($_GET['tab'] ?? '') !== 'integration'
            || ($_GET['section'] ?? '') !== Options::INTEGRATION_ID
            || ! current_user_can('manage_woocommerce') || ! is_ssl()) {
            return;
        }
        $pending = self::pending();
        if ($pending === null || $pending['admin'] !== get_current_user_id()
            || ! hash_equals($pending['challenge'], $challenge)) {
            return;
        }

        $response = wp_remote_post(self::STATUS_URL, [
            'timeout' => 10,
            'redirection' => 0,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body' => wp_json_encode(['ticket' => $pending['ticket']]),
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        // A concurrent reconnect may have replaced this pending approval.
        if (($body['linked'] ?? null) !== true || self::pending() !== $pending) {
            return;
        }

        if (update_option(self::STATE, [
            'site' => $pending['site'],
            'source' => $pending['source'],
            'linked' => true,
        ], false)) {
            delete_transient(self::PENDING);
        }
    }

    public static function isLinked(): bool
    {
        $state = (array) get_option(self::STATE, []);
        return ! empty($state['linked']) && self::matches($state) && current_user_can('manage_woocommerce');
    }

    public static function renderStatus(): void
    {
        if (! self::matches((array) get_option(self::STATE, [])) || ! current_user_can('manage_woocommerce')) {
            return;
        }

        $pending = self::pending();
        if (self::isLinked()) {
            echo '<p id="octavawms-link-status" data-status="linked" role="status">';
            esc_html_e('Your Izprati account is linked. You can continue setting up shipping below.', 'izprati-bulgaria-shipping');
        } elseif ($pending === null) {
            echo '<p id="octavawms-link-status" data-status="expired" role="status">';
            esc_html_e('Shipping is connected. Account approval expired. Select Reconnect shipping to start a new approval.', 'izprati-bulgaria-shipping');
        } else {
            echo '<p id="octavawms-link-status" data-status="pending" role="status">';
            esc_html_e('Shipping is connected. Account approval is pending.', 'izprati-bulgaria-shipping');
            if ($pending['admin'] === get_current_user_id()) {
                $check = admin_url('admin.php?page=wc-settings&tab=integration&section=octavawms&octavawms_link=' . $pending['challenge']);
                echo ' <a class="button" id="octavawms-link-check" rel="noreferrer" href="' . esc_url($check) . '">';
                esc_html_e('Check account approval', 'izprati-bulgaria-shipping');
                echo '</a>';
                echo ' <button type="button" class="button" id="octavawms-link-resume" data-ticket="' . esc_attr($pending['ticket']) . '">';
                esc_html_e('Continue account approval', 'izprati-bulgaria-shipping');
                echo '</button>';
            }
        }
        echo '</p>';
    }
}
