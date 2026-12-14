<?php

declare(strict_types=1);

namespace B2BSubs\Tests\Unit;

use B2BSubs\Domain\Interval;
use PHPUnit\Framework\TestCase;

final class IntervalTest extends TestCase
{
    private static function d(string $s): \DateTimeImmutable
    {
        return new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
    }

    public function testMonthEndClampsAndRecovers(): void
    {
        $jan31 = self::d('2027-01-31');
        $feb = Interval::Month->next($jan31, 31);
        self::assertSame('2027-02-28', $feb->format('Y-m-d'));
        self::assertSame('2027-03-31', Interval::Month->next($feb, 31)->format('Y-m-d'), 'anchor day restores after a short month');
    }

    public function testLeapYear(): void
    {
        self::assertSame('2028-02-29', Interval::Month->next(self::d('2028-01-31'), 31)->format('Y-m-d'));
    }

    public function testQuarterYearWeek(): void
    {
        self::assertSame('2027-04-15', Interval::Quarter->next(self::d('2027-01-15'), 15)->format('Y-m-d'));
        self::assertSame('2028-02-29', Interval::Year->next(self::d('2027-02-28'), 29)->format('Y-m-d'));
        self::assertSame('2027-01-08', Interval::Week->next(self::d('2027-01-01'), 1)->format('Y-m-d'));
    }

    public function testTwelveMonthlyStepsLandOnSameDay(): void
    {
        $d = self::d('2027-01-30');
        for ($i = 0; $i < 12; $i++) {
            $d = Interval::Month->next($d, 30);
        }
        self::assertSame('2028-01-30', $d->format('Y-m-d'));
    }
}
