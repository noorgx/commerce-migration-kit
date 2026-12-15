<?php

declare(strict_types=1);

namespace Cmk\Migrator\Tests\Unit;

use Cmk\Migrator\Http\HttpClient;
use Cmk\Migrator\Http\HttpError;
use Cmk\Migrator\Http\RetryPolicy;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class HttpClientTest extends TestCase
{
    /** @var list<int> */
    private array $slept = [];

    /** @param list<mixed> $queue */
    private function client(array $queue, int $maxAttempts = 6): HttpClient
    {
        return new HttpClient('https://api.example', ['X-Auth-Token' => 't'], new RetryPolicy($maxAttempts),
            guzzle: new Client(['handler' => HandlerStack::create(new MockHandler($queue)), 'http_errors' => false]),
            sleep: function (int $ms): void { $this->slept[] = $ms; });
    }

    public function testRecoversFrom429UsingTheResetHeader(): void
    {
        $c = $this->client([new Response(429, ['X-Rate-Limit-Time-Reset-Ms' => '300']), new Response(200, [], '{"ok":true}')]);
        $r = $c->send('GET', 'v3/catalog/products');
        self::assertSame(200, $r['status']);
        self::assertSame(['ok' => true], $r['body']);
        self::assertSame([350], $this->slept);
        self::assertSame(['requests' => 2, 'retries' => 1, 'throttled' => 1], $c->stats);
    }

    public function testGivesUpAndReturnsTheLastResponse(): void
    {
        $r = $this->client([new Response(503), new Response(503), new Response(503)], maxAttempts: 3)->send('GET', 'x');
        self::assertSame(503, $r['status']);
        self::assertCount(2, $this->slept);
    }

    public function testValidationErrorsAreNotRetried(): void
    {
        $r = $this->client([new Response(422, [], '{"title":"bad"}')])->send('POST', 'v3/catalog/products', ['name' => '']);
        self::assertSame(422, $r['status']);
        self::assertSame([], $this->slept);
    }

    public function testTimedOutPostIsNotRepeated(): void
    {
        $this->expectException(HttpError::class);
        $this->client([new ConnectException('timeout', new Request('POST', 'x')), new Response(201)])->send('POST', 'v2/orders', ['x' => 1]);
    }

    public function testTimedOutGetIsRepeated(): void
    {
        $r = $this->client([new ConnectException('timeout', new Request('GET', 'x')), new Response(200, [], '[]')])->send('GET', 'v2/orders');
        self::assertSame(200, $r['status']);
    }
}
