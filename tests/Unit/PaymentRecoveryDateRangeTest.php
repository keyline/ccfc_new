<?php

namespace Tests\Unit;

use App\Services\PaymentRecoveryDateRange;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentRecoveryDateRangeTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_today_includes_the_full_ist_day(): void
    {
        [$from, $to] = PaymentRecoveryDateRange::bounds(PaymentRecoveryDateRange::resolve([
            'date_from' => '2026-01-10', 'date_to' => '2026-01-10',
        ]));
        $this->assertSame('2026-01-09 18:30:00', $from->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-10 18:29:59', $to->utc()->format('Y-m-d H:i:s'));
    }

    public function test_default_period_is_thirty_calendar_days_including_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'Asia/Kolkata'));
        $this->assertSame(['date_from' => '2026-11-17', 'date_to' => '2026-12-16'], PaymentRecoveryDateRange::resolve([]));
    }

    /** @dataProvider invalidRanges */
    public function test_invalid_ranges_are_rejected(array $input): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'Asia/Kolkata'));
        $this->expectException(ValidationException::class);
        PaymentRecoveryDateRange::resolve($input);
    }

    public function invalidRanges(): array
    {
        return [
            [['date_from' => '2026-12-16', 'date_to' => '2026-12-15']],
            [['date_from' => '2026-12-17', 'date_to' => '2026-12-17']],
            [['date_from' => '2026-02-30', 'date_to' => '2026-03-01']],
            [['date_from' => '2026-12-16']],
        ];
    }
}
