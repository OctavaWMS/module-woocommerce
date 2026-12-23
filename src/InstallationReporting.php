<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerce;

/** Optional installation observations; never participates in stock or shipping decisions. */
final class InstallationReporting
{
    public const OPTION = 'octavawms_installation_reporting';
    public const HOOK = 'octavawms_installation_reporting_tick';
    private const ACTION = 'octavawms_installation_reporting_save';
    private const PAGE = 'octavawms_installation-reporting';
    private const ENDPOINT = 'https://account.tagontrack.app/api/v1/wordpress-installations';
    private const SETUP_ACTION = 'octavawms_installation_reporting_setup';
    private const CONSENT = '2026-11-12';

    public function register(): void
    {
        add_action('admin_notices', [$this, 'setupNotice']);
        add_action('admin_post_' . self::SETUP_ACTION, [$this, 'saveSetup']);
        add_action('octavawms_service_connected', [$this, 'serviceConnected']);
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_' . self::ACTION, [$this, 'save']);
        add_action('admin_init', [$this, 'observe']);
        add_action(self::HOOK, [$this, 'tick']);
    }

    /** First-use choice is per site, so a copied database never inherits consent. */
    public function needsSetup(): bool
    {
        $state = (array) get_option(self::OPTION, []);
        $choice = (array) get_option(self::OPTION . '_setup', []);
        if (($choice['siteUrl'] ?? '') === $this->siteUrl()) {
            return false;
        }
        return !(($state['siteUrl'] ?? '') === $this->siteUrl() && array_key_exists('enabled', $state));
    }

    private function rememberSetup(string $choice): void
    {
        update_option(self::OPTION . '_setup', ['siteUrl' => $this->siteUrl(), 'choice' => $choice], false);
    }

    public function setupNotice(): void
    {
        if (! current_user_can('manage_options') || is_network_admin() || ! $this->needsSetup()) {
            return;
        }
        $screen = get_current_screen();
        $page = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : '';
        if (($screen->base ?? '') !== 'plugins' && ! ($page === 'wc-settings' && ($_GET['tab'] ?? '') === 'integration' && ($_GET['section'] ?? '') === Options::INTEGRATION_ID)) { return; }
        echo '<div class="notice notice-info"><h2>' . esc_html__('Register your Izprati store', 'izprati-bulgaria-shipping') . '</h2>';
        echo '<p>' . esc_html__('Register this store with our team to help us support your installation. This shares its URL, store name, software versions, language, country/currency, connection status and last seen with AccountPortal and notifies our team. Contact email is optional. No login or subscription is created.', 'izprati-bulgaria-shipping') . '</p>';
        echo '<p>' . esc_html__('You can continue without optional reporting. Local plugin features remain available. Change your choice later in Settings → Izprati reporting.', 'izprati-bulgaria-shipping') . ' <a href="https://izprati.bg/privacy-policy/">' . esc_html__('Privacy policy', 'izprati-bulgaria-shipping') . '</a></p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::SETUP_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SETUP_ACTION) . '">';
        echo '<p><label>' . esc_html__('Contact email to share (optional)', 'izprati-bulgaria-shipping') . ' <input type="email" name="setup_email" maxlength="254" value=""></label></p>';
        echo '<p><label><input type="checkbox" name="welcome_email" value="1"> ' . esc_html__('Send me one welcome email in Bulgarian with setup tips at the address above. This is optional.', 'izprati-bulgaria-shipping') . '</label></p>';
        echo '<p><button type="submit" class="button button-primary" name="setup_choice" value="register">' . esc_html__('Register and share store details', 'izprati-bulgaria-shipping') . '</button> ';
        echo '<button type="submit" class="button" name="setup_choice" value="skip">' . esc_html__('Continue without reporting', 'izprati-bulgaria-shipping') . '</button></p></form></div>';
    }

    public function saveSetup(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die(esc_html__('POST required.', 'izprati-bulgaria-shipping'), '', ['response' => 405]);
        }
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('Administrator access required.', 'izprati-bulgaria-shipping'), '', ['response' => 403]);
        }
        check_admin_referer(self::SETUP_ACTION);
        $choice = isset($_POST['setup_choice']) && is_string($_POST['setup_choice']) ? wp_unslash($_POST['setup_choice']) : '';
        if (! in_array($choice, ['register', 'skip'], true)) {
            wp_die(esc_html__('Choose whether to register this store.', 'izprati-bulgaria-shipping'), '', ['response' => 400]);
        }
        if ($this->needsSetup()) {
            $email = $choice === 'register' && isset($_POST['setup_email']) && is_string($_POST['setup_email']) ? sanitize_email(wp_unslash($_POST['setup_email'])) : '';
            $welcome = $choice === 'register' && $this->welcomeRequested('setup_email', $email);
            if (! $this->configure($choice === 'register', $email, welcome: $welcome)) {
                wp_die(esc_html__('Registration is busy. Retry in a few seconds.', 'izprati-bulgaria-shipping'));
            }
            $this->rememberSetup($choice);
            $this->tick();
        }
        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=integration&section=octavawms'));
        exit;
    }

    /** Only the authenticated, successful Connect action grants this service registration. */
    public function serviceConnected(): void
    {
        if (! current_user_can('manage_woocommerce') || ! $this->connected()) {
            return;
        }
        update_option(self::OPTION . '_service_pending', ['siteUrl' => $this->siteUrl(), 'consentAt' => gmdate('Y-m-d\TH:i:s\Z')], false);
        $scheduled = wp_next_scheduled(self::HOOK);
        if (! $scheduled || $scheduled > time() + 60) {
            if ($scheduled) { wp_clear_scheduled_hook(self::HOOK); }
            wp_schedule_single_event(time() + 60, self::HOOK);
        }
        try {
            $this->tick(false);
            $this->deferConnectionDelivery();
        } catch (\Throwable $error) {
            // The durable pending intent/cron retries; reporting must not fail a service connection.
        }
    }

    private function completeServiceRegistration(): void
    {
        $pending = (array) get_option(self::OPTION . '_service_pending', []);
        if ($pending === []) {
            return;
        }
        if (($pending['siteUrl'] ?? '') !== $this->siteUrl() || ! $this->connected()) {
            delete_option(self::OPTION . '_service_pending');
            return;
        }
        $state = (array) get_option(self::OPTION, []);
        if (($state['siteUrl'] ?? '') !== $this->siteUrl() || empty($state['enabled'])) {
            $email = ($state['siteUrl'] ?? '') === $this->siteUrl() ? (string) ($state['email'] ?? '') : '';
            if (! $this->configure(true, $email, (string) $pending['consentAt'])) {
                return; // Keep the intent when another request owns the queue lock.
            }
        }
        $this->rememberSetup('service');
        delete_option(self::OPTION . '_service_pending');
    }

    public function menu(): void
    {
        add_options_page(__('Izprati installation reporting', 'izprati-bulgaria-shipping'), __('Izprati reporting', 'izprati-bulgaria-shipping'), 'manage_options', self::PAGE, [$this, 'page']);
    }

    public function page(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        $state = (array) get_option(self::OPTION, []);
        if (($state['siteUrl'] ?? '') !== $this->siteUrl()) {
            $state = [];
        }
        echo '<div class="wrap"><h1>' . esc_html__('Izprati installation reporting', 'izprati-bulgaria-shipping') . '</h1>';
        echo '<p>' . esc_html__('Optionally share this site URL, store name, software versions, language, store country/currency, connection status and last seen with AccountPortal. Contact email is optional and unverified. No password, user account or subscription is created. Local plugin features work without reporting.', 'izprati-bulgaria-shipping') . '</p>';
        echo '<p><a href="https://izprati.bg/privacy-policy/">' . esc_html__('Privacy policy', 'izprati-bulgaria-shipping') . '</a> · <a href="https://account.tagontrack.app/register">' . esc_html__('Create or sign in to your account', 'izprati-bulgaria-shipping') . '</a></p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        echo '<p><label><input type="checkbox" name="reporting_enabled" value="1" ' . checked(! empty($state['enabled']), true, false) . '> ' . esc_html__('Allow optional installation reporting', 'izprati-bulgaria-shipping') . '</label></p>';
        echo '<p><label>' . esc_html__('Contact email to share (optional)', 'izprati-bulgaria-shipping') . ' <input type="email" name="reporting_email" maxlength="254" value="' . esc_attr((string) ($state['email'] ?? '')) . '"></label></p>';
        echo '<p><label><input type="checkbox" name="welcome_email" value="1" ' . checked(! empty($state['welcomeConsentAt']), true, false) . '> ' . esc_html__('Send me one welcome email in Bulgarian with setup tips at the address above. This is optional.', 'izprati-bulgaria-shipping') . '</label></p>';
        submit_button(__('Save and retry delivery', 'izprati-bulgaria-shipping'));
        echo '</form><p>' . esc_html__('Reporting status:', 'izprati-bulgaria-shipping') . ' ' . esc_html(! empty($state['enabled']) ? __('Enabled', 'izprati-bulgaria-shipping') : __('Disabled', 'izprati-bulgaria-shipping'));
        echo ' · ' . esc_html__('Last acknowledgement:', 'izprati-bulgaria-shipping') . ' ' . esc_html((string) ($state['ackAt'] ?? '—'));
        echo ' · ' . esc_html__('Pending events:', 'izprati-bulgaria-shipping') . ' ' . esc_html((string) count($state['queue'] ?? []));
        echo ' · ' . esc_html((string) ($state['error'] ?? '')) . '</p>';
        echo '<p>' . esc_html__('The plugin tries to deliver connection notices as Connect finishes. WordPress cron retries pending reports. Store managers visiting the dashboard also trigger due connection retries. Disabling stops observations and queues a minimal withdrawal notice. It does not delete inventory or disconnect shipping.', 'izprati-bulgaria-shipping') . '</p></div>';
    }

    private function welcomeRequested(string $field, string $email): bool
    {
        if (($_POST['welcome_email'] ?? null) !== '1') {
            return false;
        }
        // Never send to a different address produced by sanitizing invalid input.
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $email !== trim(wp_unslash($_POST[$field]))) {
            wp_die(esc_html__('Enter a valid contact email or clear the welcome email option.', 'izprati-bulgaria-shipping'), '', ['response' => 400]);
        }
        return true;
    }

    public function save(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('Administrator access required.', 'izprati-bulgaria-shipping'));
        }
        check_admin_referer(self::ACTION);
        $enabled = isset($_POST['reporting_enabled']) && is_string($_POST['reporting_enabled']) && wp_unslash($_POST['reporting_enabled']) === '1';
        $email = isset($_POST['reporting_email']) && is_string($_POST['reporting_email']) ? sanitize_email(wp_unslash($_POST['reporting_email'])) : '';
        $welcome = $enabled && $this->welcomeRequested('reporting_email', $email);
        if (! $this->configure($enabled, $email, welcome: $welcome)) {
            wp_die(esc_html__('Reporting is busy delivering an event. Retry saving in a few seconds.', 'izprati-bulgaria-shipping'));
        }
        $this->rememberSetup($enabled ? 'register' : 'skip');
        $this->tick();
        wp_safe_redirect(admin_url('options-general.php?page=' . self::PAGE));
        exit;
    }

    /** Serialize all queue changes and network delivery; never put a credential in URLs or logs. */
    private function locked(callable $work): bool
    {
        $lock = self::OPTION . '_lock';
        $expires = time() + 120;
        if (! add_option($lock, $expires, '', false)) {
            global $wpdb;
            $old = get_option($lock);
            if ((int) $old >= time()) {
                return false;
            }
            // Compare-and-delete avoids removing a lock acquired by another request.
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock, (string) $old));
            wp_cache_delete($lock, 'options');
            if (! add_option($lock, $expires, '', false)) {
                return false;
            }
        }
        try {
            $work();
        } finally {
            delete_option($lock);
        }
        return true;
    }

    private function siteUrl(): string
    {
        return rtrim((string) home_url('/'), '/');
    }

    private function identity(array $state): array
    {
        if (($state['siteUrl'] ?? '') !== $this->siteUrl()) {
            // A restored staging copy must not impersonate or overwrite the original site.
            $state = ['enabled' => ! empty($state['enabled']), 'email' => $state['email'] ?? ''];
        }
        if (empty($state['siteId'])) {
            $state += ['siteId' => wp_generate_uuid4(), 'credential' => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), 'sequence' => 0, 'queue' => [], 'siteUrl' => $this->siteUrl(), 'consentAt' => gmdate('Y-m-d\TH:i:s\Z')];
        }
        return $state;
    }

    public function configure(bool $enabled, string $email = '', ?string $consentAt = null, bool $welcome = false): bool
    {
        $saved = $this->locked(function () use ($enabled, $email, $consentAt, $welcome): void {
            $state = (array) get_option(self::OPTION, []);
            if (isset($state['siteUrl']) && $state['siteUrl'] !== $this->siteUrl()) {
                $state = []; // A clone cannot withdraw the original site's consent.
            }
            $wasEnabled = ! empty($state['enabled']);
            if ($enabled) {
                $state = $this->identity($state);
                $state['enabled'] = true;
                $connectionPending = $this->connected() && (empty($state['observedConnected'])
                    || in_array('connected', array_column($state['queue'], 'eventName'), true));
                $contactChanged = ($state['email'] ?? '') !== $email;
                $choiceChanged = $welcome !== (bool) ($state['welcomeConsentAt'] ?? false);
                if ($contactChanged || $choiceChanged) {
                    // Supersede stale snapshots with a higher sequence, never retry an old opt-in.
                    $state['queue'] = array_values(array_filter($state['queue'],
                        static fn(array $item): bool => $item['eventName'] === 'withdrawn'));
                    $state['welcomeConsentAt'] = $welcome && $email !== '' ? gmdate('Y-m-d\TH:i:s\Z') : null;
                }
                $state['email'] = $email;
                $state['consentAt'] = $consentAt ?? gmdate('Y-m-d\TH:i:s\Z');
                $afterWithdrawal = ! empty($state['queue']) && end($state['queue'])['eventName'] === 'withdrawn';
                if ($afterWithdrawal || (empty($state['queue']) && (! $wasEnabled || empty($state['registered'])))) {
                    $state = $this->enqueue($state, 'registered');
                } elseif (empty($state['queue'])) {
                    $state = $this->enqueue($state, $connectionPending ? 'connected' : 'heartbeat');
                }
            } elseif ($wasEnabled) {
                $state['enabled'] = false;
                $state['email'] = '';
                unset($state['welcomeConsentAt']);
                $state['queue'] = [];
                // A first request may have committed despite an ambiguous HTTP response.
                $state = $this->enqueue($state, 'withdrawn');
            }
            $state['nextAttempt'] = 0;
            update_option(self::OPTION, $state, false);
        });
        if ($saved && ! $enabled) {
            delete_option(self::OPTION . '_service_pending');
        }
        $this->schedule();
        return $saved;
    }

    private function version(): string
    {
        return (string) (get_file_data(dirname(__DIR__) . '/octavawms-woocommerce.php', ['version' => 'Version'])['version'] ?? 'unknown');
    }

    private function snapshot(): array
    {
        global $wp_version;
        return ['plugin' => $this->version(), 'wordpress' => (string) $wp_version, 'woocommerce' => defined('WC_VERSION') ? WC_VERSION : '', 'php' => PHP_VERSION,
            'locale' => (string) get_locale(), 'country' => substr((string) get_option('woocommerce_default_country', ''), 0, 2), 'currency' => (string) get_option('woocommerce_currency', '')];
    }

    private function connected(): bool
    {
        return Options::getApiKey() !== "";
    }

    private function enqueue(array $state, string $event): array
    {
        $state['sequence'] = (int) ($state['sequence'] ?? 0) + 1;
        $withdrawn = $event === 'withdrawn';
        $payload = ['schemaVersion' => 1, 'product' => 'izprati-shipping', 'siteId' => $state['siteId'], 'eventId' => wp_generate_uuid4(), 'sequence' => $state['sequence'], 'eventName' => $event,
            'siteUrl' => $state['siteUrl'], 'storeName' => $withdrawn ? 'Reporting withdrawn' : mb_substr((string) get_bloginfo('name'), 0, 200),
            'contactEmail' => $withdrawn || empty($state['email']) ? null : $state['email'], 'consentVersion' => self::CONSENT, 'consentAt' => $state['consentAt'],
            'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'), 'connected' => ! $withdrawn && $this->connected(), 'environment' => $withdrawn ? ['plugin' => '', 'wordpress' => '', 'woocommerce' => '', 'php' => '', 'locale' => '', 'country' => '', 'currency' => ''] : $this->snapshot()];
        if (! $withdrawn && ! empty($state['welcomeConsentAt'])) {
            $payload['welcomeConsentAt'] = $state['welcomeConsentAt'];
        }
        $state['queue'][] = $payload;
        $state['lastQueued'] = time();
        $state['observedVersion'] = $this->version();
        $state['observedConnected'] = $payload['connected'];
        return $state;
    }

    public function schedule(): void
    {
        $state = (array) get_option(self::OPTION, []);
        if (! empty($state['enabled']) || ! empty($state['queue']) || get_option(self::OPTION . '_service_pending', [])) {
            $at = get_option(self::OPTION . '_service_pending', []) ? time() + 60 : max(time() + 60, (int) ($state['nextAttempt'] ?? 0));
            $scheduled = wp_next_scheduled(self::HOOK);
            if (! $scheduled || $scheduled > $at) {
                if ($scheduled) {
                    wp_clear_scheduled_hook(self::HOOK);
                }
                wp_schedule_single_event($at, self::HOOK);
            }
        }
    }

    public function observe(): void
    {
        $this->tick(false);
        if (current_user_can('manage_woocommerce')) {
            $this->deferConnectionDelivery();
        }
    }

    private function connectionDue(): bool
    {
        $state = (array) get_option(self::OPTION, []);
        if (empty($state['enabled']) || ($state['siteUrl'] ?? '') !== $this->siteUrl()) {
            return false;
        }
        $head = $state['queue'][0] ?? [];
        // An empty queue's deadline is for the daily heartbeat, not a new
        // connection observed while another request held the queue lock.
        if ($head && (int) ($state['nextAttempt'] ?? 0) > time()) {
            return false;
        }
        return ($head['eventName'] ?? '') === 'connected'
            || (($head['eventName'] ?? '') === 'registered' && ! empty($head['connected']))
            || (empty($state['observedConnected']) && $this->connected());
    }

    private function deferConnectionDelivery(): void
    {
        if ($this->connectionDue() || get_option(self::OPTION . '_service_pending', [])) {
            add_action('shutdown', [$this, 'deliverConnection'], PHP_INT_MAX);
        }
    }

    /** Give Connect a first attempt even on sites that never run WP-Cron. */
    public function deliverConnection(): void
    {
        try {
            $this->completeServiceRegistration();
            if (! $this->connectionDue()) {
                return;
            }
            // Finish the AJAX response first where supported. Bound the fallback
            // on other hosts, and never wait for the full cron retry timeout.
            if (function_exists('fastcgi_finish_request') && wp_doing_ajax()) {
                fastcgi_finish_request();
            }
            $this->processQueue(true, 2);
            // An older registration or heartbeat may have been ahead of the
            // connection. Only follow a successful acknowledgement, in order.
            $state = (array) get_option(self::OPTION, []);
            if (! empty($state['enabled']) && empty($state['queue'])
                && empty($state['observedConnected']) && $this->connected()) {
                $this->processQueue(true, 2);
            }
        } catch (\Throwable $error) {
            // Reporting is independent of Connect. The persisted queue and
            // scheduled retry survive a failed best-effort shutdown attempt.
        }
    }

    public function tick(bool $deliver = true): void
    {
        $this->processQueue($deliver, 10);
    }

    private function processQueue(bool $deliver, int $timeout): void
    {
        $this->completeServiceRegistration();
        $this->locked(function () use ($deliver, $timeout): void {
            $state = (array) get_option(self::OPTION, []);
            if (empty($state['enabled']) && empty($state['queue'])) {
                return;
            }
            if (isset($state['siteUrl']) && $state['siteUrl'] !== $this->siteUrl()) {
                update_option(self::OPTION, ['enabled' => false, 'queue' => []], false);
                return; // Require fresh consent for a moved or cloned site.
            }
            $beforeSequence = (int) ($state['sequence'] ?? 0);
            if (! empty($state['enabled'])) {
                $state = $this->identity($state);
                if (empty($state['queue']) && empty($state['registered'])) {
                    $state = $this->enqueue($state, 'registered');
                } elseif (empty($state['queue']) && (($state['observedConnected'] ?? false) !== $this->connected())) {
                    $state = $this->enqueue($state, $this->connected() ? 'connected' : 'heartbeat');
                } elseif (empty($state['queue']) && (time() - (int) ($state['lastQueued'] ?? 0) >= DAY_IN_SECONDS || ($state['observedVersion'] ?? '') !== $this->version())) {
                    $state = $this->enqueue($state, 'heartbeat');
                }
            }
            if ((int) ($state['sequence'] ?? 0) > $beforeSequence) {
                $state['nextAttempt'] = 0;
            }
            update_option(self::OPTION, $state, false); // Durable BEFORE HTTP.
            if (! $deliver || empty($state['queue']) || (int) ($state['nextAttempt'] ?? 0) > time()) {
                return;
            }
            $event = $state['queue'][0];
            try {
                $response = wp_remote_post(self::ENDPOINT, ['timeout' => $timeout, 'redirection' => 0, 'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $state['credential']], 'body' => wp_json_encode($event)]);
                $code = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
                $body = is_wp_error($response) ? [] : json_decode(wp_remote_retrieve_body($response), true);
            } catch (\Throwable $error) {
                // A throwing HTTP filter must also respect the retry deadline.
                $code = 0;
                $body = [];
            }
            if ($code >= 200 && $code < 300 && is_array($body) && ($body['ok'] ?? false) === true && ($body['eventId'] ?? '') === $event['eventId']) {
                array_shift($state['queue']);
                $state['registered'] = $event['eventName'] !== 'withdrawn';
                $state['ackAt'] = gmdate('Y-m-d\TH:i:s\Z');
                $state['error'] = '';
                $state['attempts'] = 0;
                $state['nextAttempt'] = time() + (empty($state['queue']) && (! $state['enabled'] || $state['registered']) ? DAY_IN_SECONDS : 60);
            } else {
                // A withdrawal for a never-received registration has nothing to revoke centrally.
                if ($event['eventName'] === 'withdrawn' && $code === 409) {
                    $state['queue'] = [];
                    $state['registered'] = false;
                    $state['error'] = '';
                    update_option(self::OPTION, $state, false);
                    return;
                }
                $state['attempts'] = min(12, (int) ($state['attempts'] ?? 0) + 1);
                $state['nextAttempt'] = time() + min(DAY_IN_SECONDS, 60 * (2 ** $state['attempts']));
                $state['error'] = __('Delivery pending. Check outbound HTTPS and retry.', 'izprati-bulgaria-shipping');
            }
            update_option(self::OPTION, $state, false);
        });
        $this->schedule();
    }
}
