<?php

declare(strict_types=1);

namespace Cmk\Migrator\Http;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Which failures to retry and how long to wait. Honors the platform's own signals first:
 * Retry-After (Shopify REST, generic), X-Rate-Limit-Time-Reset-Ms (BigCommerce); otherwise
 * exponential backoff with full jitter.
 */
final class RetryPolicy
{
    public function __construct(
        public readonly int $maxAttempts = 6,
        private readonly int $baseMs = 500,
        private readonly int $capMs = 30_000,
        private readonly ?\Closure $random = null,
    ) {
    }

    public function shouldRetry(int $attempt, ?ResponseInterface $response, ?\Throwable $error): bool
    {
        if ($attempt >= $this->maxAttempts) {
            return false;
        }
        if ($error !== null) {
            return true; // connection reset, timeout, DNS
        }
        $code = $response?->getStatusCode() ?? 0;
        return $code === 429 || $code === 408 || ($code >= 500 && $code !== 501);
    }

    public function delayMs(int $attempt, ?ResponseInterface $response): int
    {
        if ($response !== null) {
            if ($response->hasHeader('X-Rate-Limit-Time-Reset-Ms')) {
                return min($this->capMs, (int) $response->getHeaderLine('X-Rate-Limit-Time-Reset-Ms') + 50);
            }
            if ($response->hasHeader('Retry-After')) {
                $v = $response->getHeaderLine('Retry-After');
                $secs = ctype_digit($v) ? (int) $v : max(0, (strtotime($v) ?: time()) - time());
                return min($this->capMs, $secs * 1000);
            }
        }
        $ceiling = min($this->capMs, $this->baseMs * (2 ** ($attempt - 1)));
        $rand = $this->random ?? static fn (int $max): int => random_int(0, $max);
        return $rand($ceiling);
    }

    /** Only idempotent requests are retried after a timeout; POST is retried only on 429/503 (not processed). */
    public function safeToRepeat(RequestInterface $request, ?ResponseInterface $response): bool
    {
        if (in_array($request->getMethod(), ['GET', 'PUT', 'DELETE', 'HEAD'], true) || $request->hasHeader('Idempotency-Key')) {
            return true;
        }
        $code = $response?->getStatusCode() ?? 0;
        return $code === 429 || $code === 503;
    }
}
