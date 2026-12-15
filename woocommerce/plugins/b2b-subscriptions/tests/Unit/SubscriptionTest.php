<?php

declare(strict_types=1);

namespace B2BSubs\Tests\Unit;

use B2BSubs\Domain\Interval;
use B2BSubs\Domain\InvalidTransition;
use B2BSubs\Domain\Subscription;
use B2BSubs\Domain\SubscriptionStatus as S;
use PHPUnit\Framework\TestCase;

final class SubscriptionTest extends TestCase
{
    private function sub(): Subscription
    {
        return Subscription::start(7, 42, 3, Interval::Month, new \DateTimeImmutable('2027-01-31 10:00 UTC'), 100, 555);
    }

    public function testStartSchedulesFirstRenewal(): void
    {
        $s = $this->sub();
        self::assertSame(S::Active, $s->status);
        self::assertSame(31, $s->anchorDay);
        self::assertSame('2027-02-28', $s->nextRenewal->format('Y-m-d'));
    }

    public function testDueOnlyWhenActive(): void
    {
        $s = $this->sub();
        $later = new \DateTimeImmutable('2027-03-01 UTC');
        self::assertTrue($s->isDue($later));
        self::assertFalse($s->transition(S::Paused)->isDue($later));
        self::assertFalse($s->isDue(new \DateTimeImmutable('2027-02-01 UTC')));
    }

    public function testAdvanceKeepsAnchor(): void
    {
        self::assertSame('2027-03-31', $this->sub()->advance()->nextRenewal->format('Y-m-d'));
    }

    public function testRenewalKeyIsStablePerPeriod(): void
    {
        $s = $this->sub();
        self::assertSame($s->renewalKey(), $s->renewalKey());
        self::assertNotSame($s->renewalKey(), $s->advance()->renewalKey());
    }

    public function testCancelledIsFinal(): void
    {
        $this->expectException(InvalidTransition::class);
        $this->sub()->transition(S::Cancelled)->transition(S::Active);
    }

    public function testPausedCannotGoPastDue(): void
    {
        $this->expectException(InvalidTransition::class);
        $this->sub()->transition(S::Paused)->transition(S::PastDue);
    }

    public function testOverdueAfterGracePeriod(): void
    {
        $created = new \DateTimeImmutable('2027-02-28 UTC');
        self::assertFalse($this->sub()->overdue($created, new \DateTimeImmutable('2027-03-06 UTC')));
        self::assertTrue($this->sub()->overdue($created, new \DateTimeImmutable('2027-03-07 UTC')));
    }
}
