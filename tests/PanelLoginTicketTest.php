<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce;

use Brain\Monkey\Functions;
use OctavaWMS\WooCommerce\Api\BackendApiClient;
use OctavaWMS\WooCommerce\ConnectService;
use PHPUnit\Framework\Attributes\DataProvider;

final class PanelLoginTicketTest extends TestCase
{
    private string|false $pending = false;

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('get_option')->alias(static fn ($name, $default = false) =>
            $name === 'woocommerce_octavawms_settings'
                ? ['api_key' => 'test-only', 'source_id' => '42', 'oauth_domain' => 'izpratibg']
                : $default);
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('wp_remote_retrieve_response_code')->alias(static fn ($response) => $response['status']);
        Functions\when('wp_remote_retrieve_body')->alias(static fn ($response) => $response['body']);
        Functions\when('set_transient')->alias(function ($key, $value, $ttl) {
            self::assertSame(BackendApiClient::PANEL_PROOF, $key);
            self::assertSame(45, $ttl);
            $this->pending = $value;
            return true;
        });
        Functions\when('get_transient')->alias(fn () => $this->pending);
        Functions\when('delete_transient')->alias(function () {
            $exists = $this->pending !== false;
            $this->pending = false;
            return $exists;
        });
        Functions\expect('update_option')->never();
    }

    public function testBothButtonsReceiveTicketOnlyAndStoreProofCanBeReadOnce(): void
    {
        $url = 'https://app.izprati.bg/?sso_ticket=' . str_repeat('a', 43);
        Functions\expect('current_user_can')->once()->with('manage_woocommerce')->andReturn(true);
        Functions\expect('check_ajax_referer')->once()->with(ConnectService::PANEL_LOGIN_NONCE_ACTION, 'security');
        Functions\when('is_ssl')->justReturn(true);
        Functions\when('nocache_headers')->justReturn(null);
        $proofs = [];
        Functions\when('wp_send_json')->alias(static function ($data, $status) use (&$proofs) {
            $proofs[] = [$data, $status];
        });
        Functions\expect('wp_remote_request')->once()->andReturnUsing(function ($endpoint, $args) use ($url, &$proofs) {
            self::assertSame('https://api.izprati.bg/apps/woocommerce/panel-login-ticket', $endpoint);
            self::assertSame('POST', $args['method']);
            self::assertSame('Bearer test-only', $args['headers']['Authorization']);
            self::assertSame(0, $args['redirection']);
            $body = json_decode($args['body'], true);
            self::assertSame(['sourceId', 'proof'], array_keys($body));
            self::assertSame(42, $body['sourceId']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $body['proof']);
            $_GET = ['octavawms_panel_proof' => '1'];
            $_SERVER['REQUEST_METHOD'] = 'GET';
            try {
                (new ConnectService())->panelProof();
                (new ConnectService())->panelProof();
            } finally {
                unset($_GET['octavawms_panel_proof'], $_SERVER['REQUEST_METHOD']);
            }
            self::assertSame([
                [['ticketHash' => hash('sha256', $body['proof'])], 200],
                [[], 404],
            ], $proofs);
            return ['status' => 200, 'body' => json_encode(['launchUrl' => $url, 'expiresIn' => 60])];
        });
        Functions\expect('wp_send_json_success')->once()->with(['loginUrl' => $url]);
        (new ConnectService())->handleAjaxPanelLoginUrl();
        self::assertFalse($this->pending);
    }

    public function testOAuthRetryUsesFreshProofAndCannotTriggerFallback(): void
    {
        $client = $this->createPartialMock(BackendApiClient::class, ['exchangeRefreshTokenForAccess']);
        $client->expects(self::once())->method('exchangeRefreshTokenForAccess')->willReturnCallback(function () {
            self::assertFalse($this->pending);
            return true;
        });
        $proofs = [];
        Functions\expect('wp_remote_request')->twice()->andReturnUsing(function ($url, $args) use (&$proofs) {
            $proofs[] = json_decode($args['body'], true)['proof'];
            return ['status' => count($proofs) === 1 ? 401 : 404];
        });
        self::assertSame(['launchUrl' => null, 'legacy' => false], $client->requestPanelLoginTicket());
        self::assertNotSame($proofs[0], $proofs[1]);
        self::assertFalse($this->pending);
    }

    public static function responses(): iterable
    {
        foreach ([404, 405, 400, 401, 403, 429, 500, 503, 302] as $status) {
            yield (string) $status => [$status, '{}', in_array($status, [404, 405], true)];
        }
        $url = 'https://app.izprati.bg/?sso_ticket=' . str_repeat('b', 43);
        yield 'malformed' => [200, '{', false];
        yield 'timeout' => [0, '', false];
        yield 'wrong ttl' => [200, json_encode(['expiresIn' => 61, 'launchUrl' => $url]), false];
        foreach ([$url . '#fragment', $url . '&extra=1', str_replace('.bg/', '.bg.example/', $url), substr($url, 0, -1)] as $unsafe) {
            yield [200, json_encode(['expiresIn' => 60, 'launchUrl' => $unsafe]), false];
        }
    }

    #[DataProvider('responses')]
    public function testOnlyMissingRouteAllowsFallbackAndAlwaysClearsProof(int $status, string $body, bool $legacy): void
    {
        Functions\expect('wp_remote_request')->once()->andReturn(
            $status === 0 ? new \WP_Error('timeout') : compact('status', 'body')
        );
        self::assertSame(['launchUrl' => null, 'legacy' => $legacy], (new BackendApiClient())->requestPanelLoginTicket());
        self::assertFalse($this->pending);
    }
}
