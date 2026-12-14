<?php

declare(strict_types=1);

namespace B2BSubs\Domain;

/** A customer's recurring order of one product. Immutable: changes return a new instance. */
final readonly class Subscription
{
    public const GRACE_DAYS = 7;

    public function __construct(
        public ?int $id,
        public int $userId,
        public int $productId,
        public int $quantity,
        public Interval $interval,
        public int $anchorDay,
        public \DateTimeImmutable $nextRenewal,
        public SubscriptionStatus $status,
        public int $parentOrderId,
        public int $orderItemId,
    ) {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('quantity must be at least 1');
        }
        if ($anchorDay < 1 || $anchorDay > 31) {
            throw new \InvalidArgumentException('anchorDay must be 1-31');
        }
    }

    public static function start(int $userId, int $productId, int $qty, Interval $interval, \DateTimeImmutable $paidAt, int $orderId, int $itemId): self
    {
        $anchor = (int) $paidAt->format('j');
        return new self(null, $userId, $productId, $qty, $interval, $anchor, $interval->next($paidAt, $anchor), SubscriptionStatus::Active, $orderId, $itemId);
    }

    public function transition(SubscriptionStatus $to): self
    {
        if (!$this->status->canBecome($to)) {
            throw new InvalidTransition("cannot go from {$this->status->value} to {$to->value}");
        }
        return $this->with(status: $to);
    }

    public function isDue(\DateTimeImmutable $now): bool
    {
        return $this->status === SubscriptionStatus::Active && $this->nextRenewal <= $now;
    }

    /** After a renewal order is created the schedule moves one interval forward. */
    public function advance(): self
    {
        return $this->with(nextRenewal: $this->interval->next($this->nextRenewal, $this->anchorDay));
    }

    /** Unpaid renewal older than the grace period: stop renewing until the customer pays. */
    public function overdue(\DateTimeImmutable $renewalCreatedAt, \DateTimeImmutable $now): bool
    {
        return $renewalCreatedAt->modify('+' . self::GRACE_DAYS . ' days') <= $now;
    }

    /** Renewal key: one renewal order per subscription and period, however often the job runs. */
    public function renewalKey(): string
    {
        return sprintf('%d:%s', $this->id ?? 0, $this->nextRenewal->format('Y-m-d'));
    }

    private function with(?SubscriptionStatus $status = null, ?\DateTimeImmutable $nextRenewal = null): self
    {
        return new self($this->id, $this->userId, $this->productId, $this->quantity, $this->interval, $this->anchorDay,
            $nextRenewal ?? $this->nextRenewal, $status ?? $this->status, $this->parentOrderId, $this->orderItemId);
    }
}
