<?php

declare(strict_types=1);

namespace Tests\OctavaWMS\WooCommerce;

use Brain\Monkey\Functions;
use OctavaWMS\WooCommerce\AccountLink;
use OctavaWMS\WooCommerce\ConnectService;
use OctavaWMS\WooCommerce\PluginLog;
use OctavaWMS\WooCommerce\SettingsPage;
use OctavaWMS\WooCommerce\I18n\BrandedStrings;
use OctavaWMS\WooCommerce\UiBranding;
use PHPUnit\Framework\Attributes\DataProvider;

final class AccountLinkTest extends TestCase
{
    private const TICKET = 'opaque.signed-test_ticket';
    private const SITE = 'https://store.example.org/shop';
    private const SETTINGS = 'woocommerce_octavawms_settings';
    private string $site = self::SITE;
    private int $admin = 7;
    private bool $allowed = true;
    private string $challenge;
    private array $options = [self::SETTINGS => ['source_id' => '42', 'api_key' => 'test'], 'admin_email' => 'qa@example.invalid'];
    private ?array $pending = null;
    private array $previousQuery;
    private ?string $previousMethod;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->previousQuery = $_GET;
        $this->challenge = bin2hex(random_bytes(32));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['page' => 'wc-settings', 'tab' => 'integration', 'section' => 'octavawms', 'octavawms_link' => $this->challenge];
        Functions\when('current_user_can')->alias(fn ($cap) => $cap === 'manage_woocommerce' && $this->allowed);
        Functions\when('home_url')->alias(fn () => $this->site);
        Functions\when('get_current_user_id')->alias(fn () => $this->admin);
        Functions\when('is_ssl')->justReturn(true);
        Functions\when('get_option')->alias(fn ($key, $default = false) => $this->options[$key] ?? $default);
        Functions\when('update_option')->alias(function ($key, $value) {
            $this->options[$key] = $value;
            return true;
        });
        Functions\when('set_transient')->alias(function ($key, $value, $ttl) {
            self::assertSame(900, $ttl);
            $this->pending = $value;
            return true;
        });
        Functions\when('get_transient')->alias(fn () => $this->pending);
        Functions\when('delete_transient')->alias(function () { $this->pending = null; });
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('wp_remote_retrieve_response_code')->alias(fn ($r) => $r['code']);
        Functions\when('wp_remote_retrieve_body')->alias(fn ($r) => $r['body']);
        Functions\when('is_wp_error')->alias(fn ($r) => $r instanceof \WP_Error);
        Functions\when('esc_html_e')->alias(static function ($s) { echo $s; });
        Functions\when('esc_attr')->returnArg();
        Functions\when('esc_url')->returnArg();
        Functions\when('admin_url')->alias(fn ($path) => $this->site . '/wp-admin/' . $path);
        Functions\when('nocache_headers')->justReturn(null);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $_SERVER['REQUEST_METHOD']);
        if ($this->previousMethod !== null) {
            $_SERVER['REQUEST_METHOD'] = $this->previousMethod;
        }
        $_GET = $this->previousQuery;
        parent::tearDown();
    }

    private function render(): string
    {
        ob_start();
        try {
            AccountLink::renderStatus();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public static function connectModes(): iterable
    {
        yield 'new store' => [false, self::TICKET];
        yield 'signed reconnect' => [true, self::TICKET];
        yield 'legacy' => [false, null];
        yield 'malformed ticket' => [false, "bad\nvalue"];
    }

    #[DataProvider('connectModes')]
    public function testChallengeCoveredByConnectSignature(bool $signed, ?string $ticket): void
    {
        unset($this->options[self::SETTINGS]);
        if ($signed) {
            $GLOBALS['wpdb'] = new class {
                public string $prefix = 'wp_';
                public function prepare($sql, ...$args) { return $sql; }
                public function get_row(...$args) { return ['consumer_secret' => 'qa', 'truncated_key' => '1234567']; }
            };
        }
        Functions\when('check_ajax_referer')->justReturn(true);
        Functions\when('get_bloginfo')->justReturn('QA CHECK');
        Functions\when('apply_filters')->returnArg(2);
        Functions\when('__')->returnArg();
        Functions\when('do_action')->justReturn(null);
        $challenge = null;
        Functions\expect('wp_remote_post')->once()->andReturnUsing(static function ($url, $args) use ($ticket, $signed, &$challenge) {
            $challenge = json_decode($args['body'], true)['linkChallenge'];
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $challenge);
            self::assertSame(0, $args['redirection']);
            self::assertSame($signed, isset($args['headers']['Authorization']));
            if ($signed) {
                preg_match('/ts=(\d+), nonce=(\w+), algo=HMAC-SHA256, signature=(.+)/', $args['headers']['Authorization'], $m);
                self::assertSame(base64_encode(hash_hmac('sha256', "$m[1].$m[2]." . $args['body'], 'qa', true)), $m[3]);
            }
            return ['code' => 200, 'body' => json_encode(array_filter([
                'status' => 'ok', 'apiKey' => 'synthetic', 'sourceId' => 42, 'linkTicket' => $ticket,
            ]))];
        });
        Functions\expect('wp_send_json_success')->once()->andReturnUsing(function ($data) use ($ticket, &$challenge) {
            self::assertTrue($data['connected']);
            if ($ticket === self::TICKET) {
                self::assertSame($ticket, $data['linkTicket']);
                self::assertSame($challenge, $this->pending['challenge']);
                self::assertArrayNotHasKey('api_key', $data);
            } else {
                self::assertArrayNotHasKey('linkTicket', $data);
                self::assertNull($this->pending);
                self::assertSame('synthetic', $data['api_key']);
            }
            throw new \RuntimeException('sent');
        });
        $this->expectExceptionMessage('sent');
        (new ConnectService())->handleAjaxConnect();
    }

    public function testOnlyMatchingAdminCanCompleteOnceAndOnlyTicketIsPosted(): void
    {
        self::assertTrue(AccountLink::begin($this->challenge, self::TICKET, 42));
        self::assertStringContainsString('octavawms-link-resume', $this->render());
        Functions\expect('wp_remote_post')->once()->andReturnUsing(static function ($url, $args) {
            self::assertSame('https://account.izprati.bg/api/v1/woocommerce-link-status', $url);
            self::assertSame(0, $args['redirection']);
            self::assertSame(['ticket' => self::TICKET], json_decode($args['body'], true));
            return ['code' => 200, 'body' => '{"linked":true}'];
        });
        ++$this->admin;
        self::assertStringNotContainsString(self::TICKET, $this->render());
        AccountLink::confirm();
        --$this->admin;
        $this->allowed = false;
        AccountLink::confirm();
        $this->allowed = true;
        $this->site .= '/copy';
        AccountLink::confirm();
        $this->site = self::SITE;
        $this->options[self::SETTINGS]['source_id'] = '43';
        AccountLink::confirm();
        $this->options[self::SETTINGS]['source_id'] = '42';
        $_GET['octavawms_link'] = str_repeat('0', 64);
        AccountLink::confirm();
        self::assertNotNull($this->pending);
        $_GET['octavawms_link'] = $this->challenge;
        AccountLink::confirm();
        self::assertNull($this->pending);
        self::assertStringContainsString('data-status="linked"', $this->render());
        AccountLink::confirm();
    }

    public function testExpiredAndWrongSourceNeverSend(): void
    {
        Functions\expect('wp_remote_post')->never();
        self::assertFalse(AccountLink::begin($this->challenge, self::TICKET, 43));
        self::assertTrue(AccountLink::begin($this->challenge, self::TICKET, 42));
        $this->pending['expires'] = time();
        AccountLink::confirm();
        self::assertStringContainsString('data-status="expired"', $this->render());
        self::assertStringNotContainsString(self::TICKET, $this->render());
    }

    public function testUnconfirmedResponsesLeaveApprovalPending(): void
    {
        AccountLink::begin($this->challenge, self::TICKET, 42);
        Functions\expect('wp_remote_post')->times(5)->andReturn(
            new \WP_Error('timeout'),
            ['code' => 302, 'body' => '{"linked":true}'],
            ['code' => 200, 'body' => '{"linked":"true"}'],
            ['code' => 200, 'body' => '{"linked":false}'],
            ['code' => 200, 'body' => 'bad']
        );
        for ($i = 0; $i < 5; ++$i) {
            AccountLink::confirm();
            $html = $this->render();
            self::assertStringContainsString('data-status="pending"', $html);
            self::assertStringContainsString('octavawms_link=' . $this->challenge, $html);
            self::assertStringContainsString('octavawms-link-resume', $html);
        }
    }

    public function testPublicProofOnlyExposesCurrentTicketHash(): void
    {
        $_GET = ['octavawms_link_proof' => '1'];
        $sent = [];
        Functions\when('wp_send_json')->alias(static function ($body, $status) use (&$sent) {
            $sent[] = [$status, $body];
        });
        AccountLink::proof();
        AccountLink::begin($this->challenge, self::TICKET, 42);
        AccountLink::proof();
        $this->site .= '/copy';
        AccountLink::proof();
        $this->site = self::SITE;
        $this->pending['expires'] = time();
        AccountLink::proof();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        AccountLink::proof();
        self::assertSame([
            [404, []],
            [200, ['ticketHash' => hash('sha256', self::TICKET)]],
            [404, []],
            [404, []],
        ], $sent);
    }

    public function testConcurrentReconnectCannotBeConfirmedByOldResponse(): void
    {
        AccountLink::begin($this->challenge, self::TICKET, 42);
        Functions\expect('wp_remote_post')->once()->andReturnUsing(function () {
            AccountLink::begin(bin2hex(random_bytes(32)), 'new-ticket', 42);
            return ['code' => 200, 'body' => '{"linked":true}'];
        });
        AccountLink::confirm();
        self::assertSame('new-ticket', $this->pending['ticket']);
        self::assertStringContainsString('data-status="pending"', $this->render());
    }

    public function testLinkedSettingsOfferAccountAndShippingActionsInsteadOfSignup(): void
    {
        Functions\when('__')->returnArg();
        Functions\when('esc_html__')->returnArg();
        Functions\when('esc_html')->returnArg();
        Functions\when('add_action')->justReturn(null);
        $page = new SettingsPage();
        AccountLink::begin($this->challenge, self::TICKET, 42);
        $before = $page->getConnectDescriptionHtml();
        self::assertStringContainsString('sign in or create an Izprati account', $before);
        self::assertStringNotContainsString('https://account.izprati.bg/billing', $before);
        Functions\expect('wp_remote_post')->once()->andReturn(['code' => 200, 'body' => '{"linked":true}']);
        AccountLink::confirm();
        $after = $page->getConnectDescriptionHtml();
        self::assertStringContainsString('href="https://account.izprati.bg/billing"', $after);
        self::assertStringNotContainsString('sign in or create', $after);
        self::assertStringContainsString('id="octavawms-panel-login-btn"', $after);
        self::assertStringContainsString('This report does not link an account', $after);
        foreach (['Open Izprati account', 'Reconnect shipping', 'Open shipping panel'] as $label) {
            self::assertStringContainsString($label, $after);
            self::assertNotNull(BrandedStrings::overrideForBrand(UiBranding::PACK_IZPRATI, $label));
        }
    }

    public function testLinkSecretsRedactedInBothDirections(): void
    {
        Functions\when('wp_remote_retrieve_headers')->justReturn([]);
        $data = ['linkTicket' => self::TICKET, 'nested' => ['linkChallenge' => $this->challenge, 'ticket' => self::TICKET]];
        $context = PluginLog::httpExchange('POST', self::SITE, [], $data, ['code' => 400, 'body' => json_encode($data)]);
        self::assertStringNotContainsString(self::TICKET, json_encode($context));
        self::assertStringNotContainsString($this->challenge, json_encode($context));
        self::assertSame('[redacted]', $context['response']['json']['linkTicket']);
        self::assertSame('[redacted]', $context['request']['body']['nested']['linkChallenge']);
    }
}
