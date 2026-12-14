<?php

declare(strict_types=1);

namespace Cmk\Migrator\Target;

/**
 * Shopify GraphQL cost limits: a bucket of points that refills at a fixed rate. Each response
 * reports `extensions.cost.throttleStatus`; we wait before the next call when the bucket is
 * lower than the cost we expect, instead of hitting THROTTLED errors.
 */
final class ShopifyThrottle
{
    private float $available = 2000.0;
    private float $restoreRate = 100.0;
    public int $waitedMs = 0;

    public function __construct(private readonly ?\Closure $sleep = null)
    {
    }

    /** @param array<string, mixed>|null $extensions */
    public function observe(?array $extensions): void
    {
        $s = $extensions['cost']['throttleStatus'] ?? null;
        if (is_array($s)) {
            $this->available = (float) $s['currentlyAvailable'];
            $this->restoreRate = max(1.0, (float) $s['restoreRate']);
        }
    }

    public function beforeRequest(int $expectedCost): void
    {
        if ($this->available >= $expectedCost) {
            $this->available -= $expectedCost;
            return;
        }
        $ms = (int) ceil(($expectedCost - $this->available) / $this->restoreRate * 1000);
        $this->waitedMs += $ms;
        ($this->sleep ?? static fn (int $t) => usleep($t * 1000))($ms);
        $this->available = 0;
    }
}
