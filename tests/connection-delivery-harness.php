<?php

declare(strict_types=1);

// Reuse the isolated WordPress doubles. No cron hooks are fired in this test.
$argv[1] = 'delivery';
ob_start();
require __DIR__ . '/installation-setup-harness.php';
ob_end_clean();

function wp_doing_ajax(): bool
{
    return !empty($GLOBALS['ajax']);
}

function fastcgi_finish_request(): bool
{
    $GLOBALS['requestsAtFlush'][] = count($GLOBALS['calls']);
    return true;
}

function finishRequest(): void
{
    global $hooks;
    do_action('shutdown');
    unset($hooks['shutdown']);
}

$reporter->configure(true);
$reporter->tick();
verify(count($calls) === 1 && !$calls[0]['body']['connected'], 'register disconnected store');
$options['octavawms_api_key'] = 'synthetic-service-key';
$ajax = true;
do_action('octavawms_service_connected');
$queued = $options[$key]['queue'][0];
verify(count($calls) === 1 && $queued['eventName'] === 'connected', 'durable before returning success');
finishRequest();
$ajax = false;
verify(count($calls) === 2 && $calls[1]['body'] === $queued, 'deliver connection without a cron tick');
verify($requestsAtFlush === [1], 'finish AJAX response before reporting');
verify($calls[1]['request']['timeout'] === 2, 'bounded shutdown request');
verify(!$options[$key]['queue'] && $calls[1]['request']['redirection'] === 0, 'acknowledged without redirect');
do_action('octavawms_service_connected');
finishRequest();
verify(count($calls) === 2, 'reconnect does not repeat delivery');

// Initial service registration after skipping optional setup.
$options = ['octavawms_api_key' => 'synthetic-service-key'];
$calls = [];
$mode = 'fail';
do_action('octavawms_service_connected');
verify(!$calls, 'no reporting network call inside Connect');
finishRequest();
verify(count($calls) === 1 && $calls[0]['body']['connected'], 'send first connected registration');
$original = $calls[0]['body'];
verify($original['contactEmail'] === null && !isset($original['welcomeConsentAt']), 'no implied contact');
verify($options[$key]['nextAttempt'] > time() && !empty($scheduled[$class::HOOK]), 'backoff and cron retained');
$mode = 'ok';
do_action('admin_init');
finishRequest();
verify(count($calls) === 1, 'admin traffic honors backoff');
$options[$key]['nextAttempt'] = 0;
$allowed = false;
do_action('admin_init');
finishRequest();
verify(count($calls) === 1, 'unauthorized admin request cannot flush queue');
$allowed = true;
do_action('admin_init');
finishRequest();
verify(count($calls) === 2 && $calls[1]['body'] === $original, 'retry identical snapshot without cron');

// A due registration predating Connect must be acknowledged first.
$options = $calls = [];
$reporter->configure(true);
$options['octavawms_api_key'] = 'synthetic-service-key';
do_action('octavawms_service_connected');
finishRequest();
verify(array_column(array_column($calls, 'body'), 'eventName') === ['registered', 'connected'], 'preserve registration order');

// A busy queue must not let yesterday's heartbeat deadline defer a new connection.
$options = $calls = [];
$reporter->configure(true);
$reporter->tick();
$options[$key . '_lock'] = time() + 120;
$options['octavawms_api_key'] = 'synthetic-service-key';
do_action('octavawms_service_connected');
unset($options[$key . '_lock']);
finishRequest();
verify(count($calls) === 2 && $calls[1]['body']['eventName'] === 'connected', 'retry lock contention at shutdown');

// An already queued connection from an older release can be recovered by admin traffic.
$options = $calls = [];
$reporter->configure(true);
$reporter->tick();
$options['octavawms_api_key'] = 'synthetic-service-key';
$reporter->tick(false);
$legacy = $options[$key]['queue'][0];
$mode = 'badack';
do_action('admin_init');
finishRequest();
verify(count($calls) === 2 && $options[$key]['queue'][0] === $legacy, 'wrong acknowledgement retains connection');
$options[$key]['nextAttempt'] = 0;
$mode = 'ok';
do_action('admin_init');
finishRequest();
verify(count($calls) === 3 && $calls[2]['body'] === $legacy && !$options[$key]['queue'], 'recover original event');

$options = $calls = [];
$options['octavawms_api_key'] = 'synthetic-service-key';
do_action('octavawms_service_connected');
$reporter->configure(false);
finishRequest();
verify(!$calls && $options[$key]['queue'][0]['eventName'] === 'withdrawn', 'no stale registration after withdrawal');

$options = ['octavawms_api_key' => 'synthetic-service-key'];
do_action('octavawms_service_connected');
$site = 'https://clone.example.com';
finishRequest();
verify(!$calls, 'do not transmit after site change');
verify($requestsAtFlush === [1], 'never explicitly finish non-AJAX requests');
