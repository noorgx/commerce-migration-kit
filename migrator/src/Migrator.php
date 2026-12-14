<?php

declare(strict_types=1);

namespace Cmk\Migrator;

use Cmk\Migrator\Http\HttpError;
use Cmk\Migrator\Model\Product;
use Cmk\Migrator\Source\MagentoSource;
use Cmk\Migrator\State\StateStore;
use Cmk\Migrator\Target\BigCommerceTarget;
use Cmk\Migrator\Target\Target;
use Cmk\Migrator\Target\TargetError;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Runs the migration in dependency order. Every record is hashed: unchanged records are
 * skipped, changed ones are upserted, refused ones go to the failures table and the run goes on.
 */
final class Migrator
{
    public const ENTITIES = ['products', 'customers', 'orders', 'redirects'];

    /** @var array<string, array<string, int>> */
    private array $stats = [];
    private bool $force = false;

    public function __construct(
        private readonly MagentoSource $source,
        private readonly Target $target,
        private readonly StateStore $state,
        private readonly LoggerInterface $log = new NullLogger(),
    ) {
    }

    /**
     * @param list<string> $entities
     * @param list<string>|null $onlySourceIds retry mode: process only these ids (per entity prefix "entity:id")
     * @return array<string, array<string, int>>
     */
    public function run(array $entities = self::ENTITIES, bool $dryRun = false, ?int $limit = null, ?array $onlySourceIds = null, bool $force = false): array
    {
        $this->force = $force;
        $runId = $this->state->startRun($this->target->name());
        $products = [];
        foreach (self::ENTITIES as $entity) {
            if (!in_array($entity, $entities, true)) {
                continue;
            }
            $this->stats[$entity] = ['seen' => 0, 'created_or_updated' => 0, 'unchanged' => 0, 'failed' => 0];
            $t = microtime(true);
            match ($entity) {
                'products' => $this->each($entity, $this->source->products($limit), $dryRun, $onlySourceIds, function (Product $p) use (&$products): string {
                    $products[] = $p;
                    $id = $this->target->upsertProduct($p);
                    foreach ($p->variants as $v) {
                        $this->state->recordSku($this->target->name(), $v->sku, $id); // orders reference variant SKUs
                    }
                    $this->state->recordSku($this->target->name(), $p->sku, $id);
                    return $id;
                }, $products),
                'customers' => $this->each($entity, $this->source->customers($limit), $dryRun, $onlySourceIds, fn ($c): string => $this->target->upsertCustomer($c)),
                'orders' => $this->each($entity, $this->source->orders($limit), $dryRun, $onlySourceIds, function ($o): string {
                    $customerId = $o->customerSourceId ? $this->state->targetId($this->target->name(), 'customers', $o->customerSourceId) : null;
                    return $this->target->createOrder($o, $customerId, $this->variantIdsFor($o));
                }),
                'redirects' => $this->each($entity, $this->redirects($products, $limit), $dryRun, $onlySourceIds, fn ($r): string => $this->target->upsertRedirect($r)),
            };
            $this->stats[$entity]['seconds'] = (int) round(microtime(true) - $t);
            $this->log->info('{entity}: {stats}', ['entity' => $entity, 'stats' => json_encode($this->stats[$entity])]);
        }
        $this->state->finishRun($runId, $this->stats);
        return $this->stats;
    }

    /**
     * @param iterable<object> $records
     * @param callable(object): string $write
     * @param list<string>|null $only source ids to retry (--only-failed)
     * @param list<Product> $collect products seen even when unchanged, needed later for redirects
     */
    private function each(string $entity, iterable $records, bool $dryRun, ?array $only, callable $write, array &$collect = []): void
    {
        $target = $this->target->name();
        foreach ($records as $record) {
            $id = (string) $record->sourceId;
            if ($only !== null && !in_array("{$entity}:{$id}", $only, true)) {
                if ($record instanceof Product) {
                    $collect[] = $record;
                }
                continue;
            }
            $this->stats[$entity]['seen']++;
            $hash = StateStore::hash($record);
            // --force: rewrite even unchanged records (after a mapping fix in a writer).
            if (!$this->force && $this->state->unchanged($target, $entity, $id, $hash)) {
                $this->stats[$entity]['unchanged']++;
                if ($record instanceof Product) {
                    $collect[] = $record;
                }
                continue;
            }
            if ($dryRun) {
                $this->stats[$entity]['created_or_updated']++;
                if ($record instanceof Product) {
                    $collect[] = $record;
                }
                continue;
            }
            try {
                $targetId = $write($record);
                $this->state->record($target, $entity, $id, $targetId, $hash);
                $this->stats[$entity]['created_or_updated']++;
            } catch (TargetError|HttpError|\InvalidArgumentException $e) {
                $this->state->fail($target, $entity, $id, $e->getMessage());
                $this->stats[$entity]['failed']++;
                $this->log->warning('{entity} {id} failed: {error}', ['entity' => $entity, 'id' => $id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** @return array<string, string> SKU => target variant id for every SKU on the order */
    private function variantIdsFor(object $order): array
    {
        static $bySku = null;
        if ($bySku === null) {
            $bySku = [];
        }
        $out = [];
        foreach ($order->lines as $line) {
            if (!array_key_exists($line->sku, $bySku)) {
                $bySku[$line->sku] = null;
                $productId = $this->state->targetIdBySku($this->target->name(), $line->sku);
                if ($productId !== null) {
                    foreach ($this->target->variantIds($productId) as $sku => $vid) {
                        $bySku[$sku] = $vid;
                    }
                }
            }
            if ($bySku[$line->sku] ?? null) {
                $out[$line->sku] = $bySku[$line->sku];
            }
        }
        return $out;
    }

    /**
     * @param list<Product> $products
     * @return \Generator<\Cmk\Migrator\Model\Redirect>
     */
    private function redirects(array $products, ?int $limit): \Generator
    {
        if ($products === []) {
            $products = iterator_to_array($this->source->products($limit), false);
        }
        $paths = [];
        foreach ($products as $p) {
            $paths[$p->sku] = $this->state->targetId($this->target->name(), 'products', $p->sourceId) !== null ? $this->target->productPath($p) : null;
        }
        $categories = $this->source->categoryPaths();
        $target = $this->target;
        yield from $this->source->redirects($products, static fn (string $sku): ?string => $paths[$sku] ?? null,
            static function (int $categoryId) use ($categories, $target): ?string {
                $path = $categories[$categoryId] ?? null;
                if ($path === null) {
                    return null;
                }
                return $target instanceof BigCommerceTarget
                    ? BigCommerceTarget::categoryUrl($path)
                    : '/collections/all/' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower('cat:' . $path)), '-');
            });
    }
}
