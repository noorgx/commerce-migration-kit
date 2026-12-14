<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Unit;

use Cmk\Migrator\Http\RetryPolicy;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    /** @return iterable<string, array{int, bool}> */
    public static function statuses(): iterable
    {
        yield '429 rate limited' => [429, true];
        yield '503 unavailable' => [503, true];
        yield '502 bad gateway' => [502, true];
        yield '500 error' => [500, true];
        yield '501 not implemented' => [501, false];
        yield '400 bad request' => [400, false];
        yield '404 not found' => [404, false];
        yield '422 validation' => [422, false];
    }

    #[DataProvider('statuses')]
    public function testWhatIsRetried(int $status, bool $retry): void
    {
        self::assertSame($retry, (new RetryPolicy())->shouldRetry(1, new Response($status), null));
    }

    public function testStopsAtMaxAttempts(): void
    {
        self::assertFalse((new RetryPolicy(maxAttempts: 3))->shouldRetry(3, new Response(503), null));
    }

    public function testNetworkErrorsAreRetried(): void
    {
        self::assertTrue((new RetryPolicy())->shouldRetry(1, null, new \RuntimeException('connection reset')));
    }

    public function testBigCommerceResetHeaderWins(): void
    {
        $r = new Response(429, ['X-Rate-Limit-Time-Reset-Ms' => '1200', 'Retry-After' => '30']);
        self::assertSame(1250, (new RetryPolicy())->delayMs(1, $r));
    }

    public function testRetryAfterSeconds(): void
    {
        self::assertSame(2000, (new RetryPolicy())->delayMs(1, new Response(429, ['Retry-After' => '2'])));
    }

    public function testBackoffIsCappedFullJitter(): void
    {
        $max = new RetryPolicy(baseMs: 500, capMs: 4000, random: static fn (int $ceiling): int => $ceiling);
        self::assertSame(500, $max->delayMs(1, new Response(503)));
        self::assertSame(2000, $max->delayMs(3, new Response(503)));
        self::assertSame(4000, $max->delayMs(10, new Response(503)), 'capped');
        $min = new RetryPolicy(random: static fn (int $ceiling): int => 0);
        self::assertSame(0, $min->delayMs(5, new Response(503)));
    }

    public function testPostIsNotRepeatedAfterATimeout(): void
    {
        $p = new RetryPolicy();
        $post = new Request('POST', 'https://x/orders');
        self::assertFalse($p->safeToRepeat($post, null), 'a timed-out POST may have created the order');
        self::assertTrue($p->safeToRepeat($post, new Response(429)), '429 means not processed');
        self::assertTrue($p->safeToRepeat(new Request('PUT', 'https://x/redirects'), null));
        self::assertTrue($p->safeToRepeat(new Request('POST', 'https://x', ['Idempotency-Key' => 'k']), null));
    }
}
