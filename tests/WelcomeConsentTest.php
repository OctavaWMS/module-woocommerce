<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class WelcomeConsentTest extends TestCase
{
    public function testSeparateConsentAndRevocation(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/welcome-harness.php'), $output, $code);
        self::assertSame(0, $code);
    }
}
