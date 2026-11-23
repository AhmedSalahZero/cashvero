<?php

namespace Tests\Feature\LetterOfGuarantee;

/**
 * * عمولة سنوية زي الربع سنوية : صف لكل سنة ، الأول بتاريخ الإصدار
 * * والباقي inactive لحد ما ميعاده ييجي. قبل كده خطاب مدته سنتين كان
 * * بياخد صف واحد بس
 */
class LgAnnualCommissionTest extends LgCommissionTestCase
{
    private function datesAndActivity(array $attributes, ?int $durationMonths = null): array
    {
        $lg = $this->makeLg(array_merge(['lg_commission_interval' => 'annually', 'lg_commission_amount' => 12000], $attributes));
        $this->storeCommissionRows($lg, null, null, $durationMonths);

        return $this->commissionRows($lg)->map(fn ($row) => [$row->date, (int) $row->is_active, (float) $row->credit])->all();
    }

    public function test_twelve_months_is_one_row(): void
    {
        $this->assertSame([['2025-03-01', 1, 12000.0]], $this->datesAndActivity(['issuance_date' => '2025-03-01', 'lg_duration_months' => 12]));
    }

    public function test_thirteen_months_is_two_rows(): void
    {
        $issuance = now()->subMonths(2)->format('Y-m-d');
        $rows = $this->datesAndActivity(['issuance_date' => $issuance, 'lg_duration_months' => 13]);

        $this->assertSame([
            [$issuance, 1, 12000.0],
            [\Carbon\Carbon::make($issuance)->addMonths(12)->format('Y-m-d'), 0, 12000.0],
        ], $rows);
    }

    public function test_twenty_four_months_is_two_rows(): void
    {
        $this->assertCount(2, $this->datesAndActivity(['issuance_date' => '2025-03-01', 'lg_duration_months' => 24]));
    }

    public function test_twenty_five_months_is_three_rows_a_year_apart(): void
    {
        $rows = $this->datesAndActivity(['issuance_date' => '2024-03-01', 'lg_duration_months' => 25]);

        $this->assertSame(['2024-03-01', '2025-03-01', '2026-03-01'], array_column($rows, 0));
        $this->assertSame([1, 1, 1], array_column($rows, 1), 'all three dates are in the past');
    }

    public function test_a_future_dated_annual_row_is_inactive_like_a_quarter(): void
    {
        $issuance = now()->addMonth()->format('Y-m-d');

        $this->assertSame([[$issuance, 0, 12000.0]], $this->datesAndActivity(['issuance_date' => $issuance, 'lg_duration_months' => 12]));
    }

    /** تجديد أقصر من شهر : diffInMonths = 0 ، ويفضل صف واحد زي النهارده */
    public function test_a_renewal_shorter_than_a_month_still_gets_one_row(): void
    {
        $this->assertCount(1, $this->datesAndActivity(['issuance_date' => '2025-03-01', 'lg_duration_months' => 1], 0));
    }

    public function test_the_minimum_applies_to_every_annual_row(): void
    {
        $rows = $this->datesAndActivity(['issuance_date' => '2024-03-01', 'lg_duration_months' => 24, 'lg_commission_amount' => 100, 'min_lg_commission_fees' => 900]);

        $this->assertSame([900.0, 900.0], array_column($rows, 2));
    }

    /* ───────────── اللي مش لازم يتغير ───────────── */

    public function test_quarterly_is_unchanged(): void
    {
        $lg = $this->makeLg(['issuance_date' => '2025-01-15', 'lg_duration_months' => 12]);
        $this->storeCommissionRows($lg);

        $this->assertSame(['2025-01-15', '2025-04-15', '2025-07-15', '2025-10-15'], $this->commissionRows($lg)->pluck('date')->all());
    }

    /** الاعتماد بيبعت 'once' لنفس الدالة : صف واحد زي ما هو */
    public function test_a_once_interval_is_unchanged(): void
    {
        $lg = $this->makeLg(['issuance_date' => '2025-01-15', 'lg_duration_months' => 36, 'lg_commission_interval' => 'once']);
        $this->storeCommissionRows($lg);

        $this->assertSame(['2025-01-15'], $this->commissionRows($lg)->pluck('date')->all());
    }
}
