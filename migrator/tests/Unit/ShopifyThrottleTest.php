<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Unit;

use Cmk\Migrator\Target\ShopifyThrottle;
use PHPUnit\Framework\TestCase;

final class ShopifyThrottleTest extends TestCase
{
    public function testWaitsOnlyWhenTheBucketIsShort(): void
    {
        $slept = [];
        $t = new ShopifyThrottle(static function (int $ms) use (&$slept): void { $slept[] = $ms; });
        $t->observe(['cost' => ['throttleStatus' => ['currentlyAvailable' => 25, 'restoreRate' => 50, 'maximumAvailable' => 1000]]]);
        $t->beforeRequest(10);   // 25 -> 15, no wait
        $t->beforeRequest(10);   // 15 -> 5, no wait
        $t->beforeRequest(10);   // short by 5 points at 50/s -> 100 ms
        self::assertSame([100], $slept);
        self::assertSame(100, $t->waitedMs);
    }

    public function testIgnoresResponsesWithoutCost(): void
    {
        $t = new ShopifyThrottle(static fn () => self::fail('should not wait'));
        $t->observe(null);
        $t->beforeRequest(10);
        self::assertSame(0, $t->waitedMs);
    }
}
