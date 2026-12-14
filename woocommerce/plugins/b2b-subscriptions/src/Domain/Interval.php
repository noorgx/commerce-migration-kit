<?php

declare(strict_types=1);

namespace B2BSubs\Domain;

enum Interval: string
{
    case Week = 'week';
    case Month = 'month';
    case Quarter = 'quarter';
    case Year = 'year';

    /**
     * Next billing date. Month-based intervals keep the original day of month and clamp
     * to the month's last day (Jan 31 -> Feb 28/29 -> Mar 31), so dates never drift.
     */
    public function next(\DateTimeImmutable $from, int $anchorDay): \DateTimeImmutable
    {
        if ($this === self::Week) {
            return $from->modify('+7 days');
        }
        $months = match ($this) {
            self::Month => 1,
            self::Quarter => 3,
            self::Year => 12,
        };
        $firstOfTarget = $from->modify('first day of this month')->modify("+{$months} months");
        $day = min($anchorDay, (int) $firstOfTarget->format('t'));
        return $firstOfTarget->setDate((int) $firstOfTarget->format('Y'), (int) $firstOfTarget->format('n'), $day);
    }
}
