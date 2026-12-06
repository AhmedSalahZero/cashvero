<?php

namespace Tests\Feature\BankStatements;

use App\Models\Company;
use App\Models\LetterOfCreditFacility;
use App\Models\User;
use App\Support\BankStatements\ContractMonthEndInterestRows;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOverdraftFacilities;
use Tests\TestCase;

/**
 * The month-end interest every overdraft facility charges, on the real statement triggers.
 *
 * Owner decision (2026-12-06): every overdraft (clean, fully secured, against commercial paper,
 * against assignment of contract, LC overdraft) works on a 360-day year. At 36% a year a
 * 100,000 debt costs 100 a day (worked out by hand).
 *
 * Found on the 2026-12-06 copy of the production data (SQUAD Demo):
 *   - fully secured / commercial paper / assignment of contract charged the interest as a
 *     NEGATIVE credit, so the month-end row lowered the debt (CP 18: -2,864.99);
 *   - their month-end row dropped its own days, so a month with no other movement charged 0
 *     on a standing debt (FS 9: 55,290 owed, fifteen month-end rows at 0);
 *   - the LC overdraft worked on 365 days;
 *   - a renewed LC facility got no month-end rows for the renewed months (LC 17);
 *   - the first month of a contract never got a month-end row.
 */
class OverdraftMonthEndInterestCalculationTest extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;
    use MakesOverdraftFacilities;

    private Company $company;

    private int $bankId;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->makeCompany();
        $this->bankId = $this->bank($this->company)->id;
        $this->actor = $this->makeUser(['report_bank_statement.update'], $this->company, 'company-admin');
    }

    /**
     * 1 Jan draw 100,000, 21 Jan draw 10,000, 31 Jan month end:
     * 20 days × 100 + 10 days × 110 = 2,000 + 1,100 = 3,100, and the debt becomes 113,100.
     */
    #[DataProvider('overdraftProvider')]
    public function test_the_month_end_row_charges_the_whole_month_as_debt(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $this->movement($model, $this->company->id, $facilityId, '1999-01-21', 0, 10000);
        $interestRow = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $this->settle($model, $facilityId);

        $row = $this->statementRow($model, $interestRow);
        $this->assertEqualsWithDelta(3100, (float) $row->credit, 0.01);
        $this->assertEqualsWithDelta(-113100, (float) $row->end_balance, 0.01);
    }

    /**
     * 1 Jan draw 100,000 and nothing else. January: 30 days × 100 = 3,000 (debt 103,000).
     * February: 28 days × 103 = 2,884, carried by the month-end row alone.
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_month_with_no_other_movement_still_charges_its_days(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $january = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-02-28');
        $this->settle($model, $facilityId);

        $this->assertEqualsWithDelta(3000, (float) $this->statementRow($model, $january)->credit, 0.01);
        $this->assertEqualsWithDelta(2884, (float) $this->statementRow($model, $february)->credit, 0.01);
        $this->assertEqualsWithDelta(-105884, (float) $this->statementRow($model, $february)->end_balance, 0.01);
    }

    /** A figure the treasurer typed stays when the rows around it are worked out again. */
    #[DataProvider('overdraftProvider')]
    public function test_a_typed_month_end_figure_is_not_worked_out_again(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $interestRow = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $this->recalculate($model, $facilityId);
        DB::table(self::OVERDRAFTS[$model][1])->where('id', $interestRow)
            ->update(['interest_type' => 'end_of_month_final', 'credit' => 2500]);

        $this->movement($model, $this->company->id, $facilityId, '1999-01-15', 0, 1000);
        $this->settle($model, $facilityId);

        $row = $this->statementRow($model, $interestRow);
        $this->assertEqualsWithDelta(2500, (float) $row->credit, 0.01);
        $this->assertEqualsWithDelta(-103500, (float) $row->end_balance, 0.01);
    }

    public function test_the_lc_overdraft_charges_on_a_360_day_year(): void
    {
        $facility = $this->makeLcFacility('1999-01-01', '1999-12-31');
        $this->lcRow($facility->id, 'credit', '1999-01-01', 0, 100000);
        $this->lcRow($facility->id, 'credit', '1999-01-21', 0, 10000);
        $interestRow = $this->lcRow($facility->id, 'interest', '1999-01-31', 0, 0, 'end_of_month');
        $this->recalculateLc($facility->id);
        $this->recalculateLc($facility->id);

        $row = DB::table('lc_overdraft_bank_statements')->where('id', $interestRow)->first();
        $this->assertEqualsWithDelta(3100, (float) $row->credit, 0.01);
        $this->assertEqualsWithDelta(-113100, (float) $row->end_balance, 0.01);
    }

    public function test_an_lc_renewal_gets_month_end_rows_and_deleting_it_takes_them_back(): void
    {
        $facility = $this->makeLcFacility('1999-01-01', '1999-03-31');
        $facility->handleEndOfMonthInterestForOverdraft('1999-01-01', '1999-03-31', $this->company->id);
        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-31'], $this->lcMonthEndDates($facility->id));

        $facility->fresh()->renew('1999-04-01', ['limit' => 1000000, 'contract_end_date' => '1999-06-30'], $this->lcMatrix(), $this->actor->id);

        $this->assertSame(
            ['1999-01-31', '1999-02-28', '1999-03-31', '1999-04-30', '1999-05-31', '1999-06-30'],
            $this->lcMonthEndDates($facility->id)
        );

        $facility->fresh()->deleteLatestRenewal();

        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-31'], $this->lcMonthEndDates($facility->id));
    }

    /**
     * A contract ending mid-month keeps one row in that month after a renewal. The LC generator
     * looked for a row on the exact new date only, so March got a second row on 03-31 next to the
     * 03-15 one, and the trigger puts the whole month's interest on each of them. Seen on the
     * 2026-12-06 copy of the production data: SQUAD Demo LC facility 17, rows on 2026-02-09 and
     * 2026-02-28 after the resync.
     * 100,000 drawn on 01-01 at 36%: Jan 30 × 100 = 3,000, Feb 28 × 103 = 2,884,
     * March 31 × 105.884 = 3,282.40 (charged twice it would be about 4,870).
     */
    public function test_an_lc_renewal_from_a_mid_month_end_keeps_one_row_in_that_month(): void
    {
        $facility = $this->makeLcFacility('1999-01-01', '1999-03-15');
        $this->lcRow($facility->id, 'credit', '1999-01-01', 0, 100000);
        $facility->handleEndOfMonthInterestForOverdraft('1999-01-01', '1999-03-15', $this->company->id);
        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-15'], $this->lcMonthEndDates($facility->id));

        $facility->fresh()->renew('1999-03-16', ['limit' => 1000000, 'contract_end_date' => '1999-05-31', 'interest_rate' => 36, 'min_interest_rate' => 0], $this->lcMatrix(), $this->actor->id);

        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-31', '1999-04-30', '1999-05-31'], $this->lcMonthEndDates($facility->id));
        $this->recalculateLc($facility->id);
        $march = DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facility->id)
            ->where('interest_type', 'end_of_month')->whereBetween('date', ['1999-03-01', '1999-03-31'])->sum('credit');
        $this->assertEqualsWithDelta(3282.40, (float) $march, 0.01);

        $facility->fresh()->deleteLatestRenewal();

        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-15'], $this->lcMonthEndDates($facility->id));
    }

    /**
     * Deleting a renewal takes the renewed months' interest away from the balances after them too.
     * The rows were removed with a query delete, which skips the model's delete hook, so a
     * repayment dated after the old end kept a balance that still held the removed interest.
     */
    public function test_deleting_an_lc_renewal_works_the_balances_after_the_removed_rows_out_again(): void
    {
        $facility = $this->makeLcFacility('1999-01-01', '1999-01-31');
        $this->lcRow($facility->id, 'credit', '1999-01-01', 0, 100000);
        $facility->handleEndOfMonthInterestForOverdraft('1999-01-01', '1999-01-31', $this->company->id);
        $facility->fresh()->renew('1999-02-01', ['limit' => 1000000, 'contract_end_date' => '1999-03-31', 'interest_rate' => 36, 'min_interest_rate' => 0], $this->lcMatrix(), $this->actor->id);
        $repayment = $this->lcRow($facility->id, 'lc-overdraft-money-transfer', '1999-03-15', 50000, 0);
        $this->recalculateLc($facility->id);
        $this->recalculateLc($facility->id);

        $facility->fresh()->deleteLatestRenewal();

        // Jan 3,000 stays; Feb and Mar rows are gone, so the repayment starts from -103,000.
        $this->assertSame(['1999-01-31'], $this->lcMonthEndDates($facility->id));
        $row = DB::table('lc_overdraft_bank_statements')->where('id', $repayment)->first();
        $this->assertEqualsWithDelta(-103000, (float) $row->beginning_balance, 0.01);
        $this->assertEqualsWithDelta(-53000, (float) $row->end_balance, 0.01);
    }

    /** The first month of a contract gets its row, unless the contract starts on its last day. */
    public function test_the_first_month_of_a_contract_gets_a_month_end_row(): void
    {
        $this->assertSame(
            ['1999-01-31', '1999-02-28', '1999-03-15'],
            array_column(ContractMonthEndInterestRows::monthTargets('1999-01-10', '1999-03-15'), 2)
        );
        $this->assertSame(
            ['1999-02-28', '1999-03-15'],
            array_column(ContractMonthEndInterestRows::monthTargets('1999-01-31', '1999-03-15'), 2),
            'A contract starting on the last day of a month has no days to charge in that month'
        );
        $this->assertSame(
            ['1999-01-20'],
            array_column(ContractMonthEndInterestRows::monthTargets('1999-01-10', '1999-01-20'), 2),
            'A contract inside one month gets one row, on its end date'
        );
    }

    /**
     * Two passes, like LetterOfCreditFacility::settleOverdraftInterestRows(). One is enough since
     * the triggers work the month-end row's balance out after its credit (MonthEndInterestBalanceTest);
     * the second shows a repeat save changes nothing.
     */
    private function settle(string $model, int $facilityId): void
    {
        $this->recalculate($model, $facilityId);
        $this->recalculate($model, $facilityId);
    }

    /** The Term & Conditions a renewal needs for the 3 LC types. */
    private function lcMatrix(): array
    {
        return array_map(fn ($type) => ['lc_type' => $type, 'cash_cover_rate' => 0, 'commission_rate' => 0, 'commission_interval' => 'monthly'],
            ['sight-lc', 'deferred', 'cash-against-document']);
    }

    private function makeLcFacility(string $start, string $end): LetterOfCreditFacility
    {
        $id = DB::table('letter_of_credit_facilities')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'name' => 'LC-MEI-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => $start,
            'contract_end_date' => $end,
            'borrowing_rate' => 30,
            'bank_margin_rate' => 6,
            'interest_rate' => 36,
            'min_interest_rate' => 0,
        ]);

        return LetterOfCreditFacility::findOrFail($id);
    }

    private function lcRow(int $facilityId, string $type, string $date, float $debit, float $credit, string $interestType = 'normal'): int
    {
        return DB::table('lc_overdraft_bank_statements')->insertGetId([
            'company_id' => $this->company->id,
            'lc_facility_id' => $facilityId,
            'lc_issuance_id' => 0,
            'source' => 'lc-facility',
            'type' => $type,
            'priority' => $type === 'interest' ? 1 : 3,
            'interest_type' => $interestType,
            'date' => $date,
            'full_date' => $date.($type === 'interest' ? ' 23:59:59' : ' 10:00:00'),
            'limit' => 1000000,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }

    private function recalculateLc(int $facilityId): void
    {
        DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)
            ->orderBy('date')->orderBy('priority')->orderBy('id')->pluck('id')
            ->each(fn ($id) => DB::table('lc_overdraft_bank_statements')->where('id', $id)->update(['updated_at' => now()]));
    }

    /** @return list<string> */
    private function lcMonthEndDates(int $facilityId): array
    {
        return DB::table('lc_overdraft_bank_statements')
            ->where('lc_facility_id', $facilityId)->where('type', 'interest')->where('interest_type', 'end_of_month')
            ->orderBy('date')->pluck('date')->all();
    }
}
