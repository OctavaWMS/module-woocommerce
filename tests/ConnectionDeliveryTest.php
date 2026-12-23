<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ConnectionDeliveryTest extends TestCase
{
    public function testConnectionDeliveryWithoutCron(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/connection-delivery-harness.php') . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }
}
