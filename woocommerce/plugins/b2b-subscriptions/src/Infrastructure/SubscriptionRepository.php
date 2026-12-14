<?php

declare(strict_types=1);

namespace B2BSubs\Infrastructure;

use B2BSubs\Domain\Interval;
use B2BSubs\Domain\Subscription;
use B2BSubs\Domain\SubscriptionStatus;

final class SubscriptionRepository
{
    private string $subs;
    private string $renewals;

    public function __construct(private readonly \wpdb $db)
    {
        $this->subs = $db->prefix . 'b2bs_subscriptions';
        $this->renewals = $db->prefix . 'b2bs_renewals';
    }

    /** Insert unless this order item already has a subscription. Returns the stored subscription. */
    public function insertOnce(Subscription $s): Subscription
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->query($this->db->prepare(
            "INSERT IGNORE INTO {$this->subs} (user_id, product_id, quantity, billing_interval, anchor_day, next_renewal, status, parent_order_id, order_item_id, created_at, updated_at)
             VALUES (%d, %d, %d, %s, %d, %s, %s, %d, %d, %s, %s)",
            $s->userId, $s->productId, $s->quantity, $s->interval->value, $s->anchorDay,
            $s->nextRenewal->format('Y-m-d H:i:s'), $s->status->value, $s->parentOrderId, $s->orderItemId, $now, $now,
        ));
        $row = $this->db->get_row($this->db->prepare("SELECT * FROM {$this->subs} WHERE order_item_id = %d", $s->orderItemId), ARRAY_A);
        return $this->hydrate($row);
    }

    public function find(int $id): ?Subscription
    {
        $row = $this->db->get_row($this->db->prepare("SELECT * FROM {$this->subs} WHERE id = %d", $id), ARRAY_A);
        return $row ? $this->hydrate($row) : null;
    }

    /** @return list<Subscription> */
    public function forUser(int $userId): array
    {
        $rows = $this->db->get_results($this->db->prepare("SELECT * FROM {$this->subs} WHERE user_id = %d ORDER BY id", $userId), ARRAY_A);
        return array_map($this->hydrate(...), $rows ?: []);
    }

    /** @return list<Subscription> active subscriptions due at `now`, oldest first, capped per run */
    public function due(\DateTimeImmutable $now, int $limit = 200): array
    {
        $rows = $this->db->get_results($this->db->prepare(
            "SELECT * FROM {$this->subs} WHERE status = %s AND next_renewal <= %s ORDER BY next_renewal LIMIT %d",
            SubscriptionStatus::Active->value, $now->format('Y-m-d H:i:s'), $limit,
        ), ARRAY_A);
        return array_map($this->hydrate(...), $rows ?: []);
    }

    public function save(Subscription $s): void
    {
        $this->db->update($this->subs, [
            'status' => $s->status->value,
            'next_renewal' => $s->nextRenewal->format('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => $s->id], ['%s', '%s', '%s'], ['%d']);
    }

    /** Claims a renewal period. False when another run already claimed it (unique key). */
    public function claimRenewal(Subscription $s, int $orderId): bool
    {
        $ok = $this->db->query($this->db->prepare(
            "INSERT IGNORE INTO {$this->renewals} (subscription_id, renewal_key, order_id, created_at) VALUES (%d, %s, %d, %s)",
            $s->id, $s->renewalKey(), $orderId, gmdate('Y-m-d H:i:s'),
        ));
        return $ok === 1;
    }

    public function renewalClaimed(Subscription $s): bool
    {
        return (bool) $this->db->get_var($this->db->prepare("SELECT 1 FROM {$this->renewals} WHERE renewal_key = %s", $s->renewalKey()));
    }

    /** @return list<array{order_id: int, created_at: string}> */
    public function renewals(int $subscriptionId): array
    {
        $rows = $this->db->get_results($this->db->prepare(
            "SELECT order_id, created_at FROM {$this->renewals} WHERE subscription_id = %d ORDER BY id", $subscriptionId), ARRAY_A);
        return array_map(static fn (array $r): array => ['order_id' => (int) $r['order_id'], 'created_at' => (string) $r['created_at']], $rows ?: []);
    }

    /** @param array<string, string> $r */
    private function hydrate(array $r): Subscription
    {
        $utc = new \DateTimeZone('UTC');
        return new Subscription((int) $r['id'], (int) $r['user_id'], (int) $r['product_id'], (int) $r['quantity'],
            Interval::from($r['billing_interval']), (int) $r['anchor_day'], new \DateTimeImmutable($r['next_renewal'], $utc),
            SubscriptionStatus::from($r['status']), (int) $r['parent_order_id'], (int) $r['order_item_id']);
    }
}
