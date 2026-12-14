<?php

declare(strict_types=1);

namespace B2BSubs\Domain;

enum SubscriptionStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Active => [self::Paused, self::PastDue, self::Cancelled],
            self::Paused => [self::Active, self::Cancelled],
            self::PastDue => [self::Active, self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function canBecome(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }
}
