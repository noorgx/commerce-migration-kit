<?php

declare(strict_types=1);

namespace Cmk\Migrator;

use Cmk\Migrator\Source\MagentoSource;
use Cmk\Migrator\State\StateStore;
use Cmk\Migrator\Target\Target;

/**
 * After a run: compares counts (source, id map, target), checks titles and every variant price
 * on a sample of products, and every migrated order total to the cent. Writes JSON + Markdown.
 */
final class Reconciler
{
    public function __construct(private readonly MagentoSource $source, private readonly Target $target, private readonly StateStore $state)
    {
    }

    /** @return array<string, mixed> */
    public function run(int $productSample = 50, ?int $limit = null): array
    {
        $name = $this->target->name();
        $mapped = $this->state->counts($name);
        $source = ['products' => 0, 'customers' => 0, 'orders' => 0];
        $productMismatches = [];
        $checkedProducts = 0;
        foreach ($this->source->products($limit) as $p) {
            $source['products']++;
            if ($checkedProducts >= $productSample) {
                continue;
            }
            $id = $this->state->targetId($name, 'products', $p->sourceId);
            if ($id === null) {
                continue;
            }
            $checkedProducts++;
            $remote = $this->target->fetchProduct($id);
            if ($remote === null) {
                $productMismatches[] = ['sku' => $p->sku, 'issue' => 'missing on target'];
                continue;
            }
            if ($remote['title'] !== $p->title) {
                $productMismatches[] = ['sku' => $p->sku, 'issue' => "title: '{$remote['title']}' vs '{$p->title}'"];
            }
            foreach ($p->variants as $v) {
                $got = $remote['variants'][$v->sku] ?? null;
                if ($got !== null && $got !== $v->price) {
                    $productMismatches[] = ['sku' => $v->sku, 'issue' => "price {$got} vs {$v->price}"];
                } elseif ($got === null && !$p->isSimple()) {
                    $productMismatches[] = ['sku' => $v->sku, 'issue' => 'variant missing'];
                }
            }
        }
        foreach ($this->source->customers($limit) as $_) {
            $source['customers']++;
        }
        $orderMismatches = [];
        $checkedOrders = 0;
        foreach ($this->source->orders($limit) as $o) {
            $source['orders']++;
            $id = $this->state->targetId($name, 'orders', $o->sourceId);
            if ($id === null) {
                continue;
            }
            $checkedOrders++;
            $total = $this->target->fetchOrderTotal($id);
            if ($total !== null && bccomp($total, $o->grandTotal, 2) !== 0) {
                $orderMismatches[] = ['number' => $o->number, 'issue' => "total {$total} vs magento {$o->grandTotal}"];
            }
        }
        $failures = $this->state->failures($name);
        return [
            'target' => $name,
            'generated_at' => gmdate(DATE_ATOM),
            'counts' => ['source' => $source, 'migrated' => $mapped, 'target' => $this->target->counts()],
            'products_checked' => $checkedProducts,
            'product_mismatches' => $productMismatches,
            'orders_checked' => $checkedOrders,
            'order_mismatches' => $orderMismatches,
            'failures' => count($failures),
            'failure_samples' => array_slice($failures, 0, 20),
            'ok' => $productMismatches === [] && $orderMismatches === [] && $failures === [],
        ];
    }

    /** @param array<string, mixed> $r */
    public static function markdown(array $r): string
    {
        $c = $r['counts'];
        $rows = '';
        foreach (['products', 'customers', 'orders'] as $e) {
            $rows .= sprintf("| %s | %d | %d | %s |\n", $e, $c['source'][$e] ?? 0, $c['migrated'][$e] ?? 0, ($c['target'][$e] ?? -1) < 0 ? 'n/a' : (string) $c['target'][$e]);
        }
        $rows .= sprintf("| redirects | - | %d | %s |\n", $c['migrated']['redirects'] ?? 0, ($c['target']['redirects'] ?? -1) < 0 ? 'n/a' : (string) $c['target']['redirects']);
        $list = static fn (array $items, string $key): string => $items === [] ? "none\n" : implode('', array_map(static fn (array $m): string => "- {$m[$key]}: {$m['issue']}\n", array_slice($items, 0, 30)));
        return "# Reconciliation: {$r['target']}\n\nGenerated {$r['generated_at']}. Result: " . ($r['ok'] ? '**OK**' : '**ISSUES**') . "\n\n"
            . "| Entity | Source | Migrated (id map) | Target |\n|---|---|---|---|\n{$rows}\n"
            . "Products checked (title + every variant price): {$r['products_checked']}\n\n" . $list($r['product_mismatches'], 'sku')
            . "\nOrders checked (grand total to the cent): {$r['orders_checked']}\n\n" . $list($r['order_mismatches'], 'number')
            . "\nFailures (dead letters): {$r['failures']}\n";
    }
}
