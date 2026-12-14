<?php

declare(strict_types=1);

namespace Cmk\Migrator\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** JSON over HTTP with retries, timeouts and a request counter for the run report. */
final class HttpClient
{
    private Client $guzzle;
    /** @var array<string, int> */
    public array $stats = ['requests' => 0, 'retries' => 0, 'throttled' => 0];

    /** @param array<string, string> $headers */
    public function __construct(
        private readonly string $baseUrl,
        private readonly array $headers,
        private readonly RetryPolicy $retry = new RetryPolicy(),
        private readonly LoggerInterface $log = new NullLogger(),
        ?Client $guzzle = null,
        private readonly ?\Closure $sleep = null,
    ) {
        $this->guzzle = $guzzle ?? new Client(['timeout' => 60, 'connect_timeout' => 10, 'http_errors' => false]);
    }

    /**
     * @param array<string, mixed>|list<mixed>|null $body
     * @return array{status: int, body: mixed, headers: array<string, list<string>>}
     */
    public function send(string $method, string $path, ?array $body = null): array
    {
        $request = new Request($method, rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/'),
            $this->headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        for ($attempt = 1; ; $attempt++) {
            $response = null;
            $error = null;
            $this->stats['requests']++;
            try {
                $response = $this->guzzle->send($request);
            } catch (ConnectException|TransferException $e) {
                $error = $e;
            }
            if ($response !== null && $response->getStatusCode() === 429) {
                $this->stats['throttled']++;
            }
            $retryable = $this->retry->shouldRetry($attempt, $response, $error) && $this->retry->safeToRepeat($request, $response);
            if (!$retryable) {
                if ($error !== null) {
                    throw new HttpError("{$method} {$path}: {$error->getMessage()}", 0, $error);
                }
                return $this->decode($response);
            }
            $wait = $this->retry->delayMs($attempt, $response);
            $this->stats['retries']++;
            $this->log->warning('retry {method} {path} after {status}, wait {ms} ms', [
                'method' => $method, 'path' => $path, 'status' => $response?->getStatusCode() ?? 'network error', 'ms' => $wait]);
            ($this->sleep ?? static fn (int $ms) => usleep($ms * 1000))($wait);
        }
    }

    /** @return array{status: int, body: mixed, headers: array<string, list<string>>} */
    private function decode(ResponseInterface $r): array
    {
        $raw = (string) $r->getBody();
        return ['status' => $r->getStatusCode(), 'body' => $raw === '' ? null : json_decode($raw, true), 'headers' => $r->getHeaders()];
    }
}
