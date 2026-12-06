<?php

namespace Tests\Feature\BankStatements;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOverdraftFacilities;
use Tests\TestCase;

/**
 * One month-end interest row per month, whatever happens to the contract dates.
 *
 * The update trigger puts the whole month's interest on a month-end row, so a second row in
 * the same month charges the month twice, and a month with no row charges nothing.
 * Found 2026-12-06 on the local copy of the client data:
 *   - a month-end row moved to another day, then the facility saved: a second row for the month;
 *   - a renewal: no month-end rows at all for the renewed months;
 *   - the contract end moved back to the 15th: that month's row deleted and none put back;
 *   - a contract ending mid-month: the month before the last one never got a row (the last
 *     pass of the old loop put the end-date row in its place).
 *
 * Runs on the real statement triggers. The first month of a contract gets its row too (since
 * 2026-12-06, as in the old system; see OverdraftMonthEndInterestCalculationTest).
 */
class MonthEndRowsContractChangeTest extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;
    use MakesOverdraftFacilities;

    private Company $company;

    private int $bankId;

    private User $actor;

    public function createApplication()
    {
        putenv('ROUTING_LOCALE=en');
        $_ENV['ROUTING_LOCALE'] = 'en';
        $_SERVER['ROUTING_LOCALE'] = 'en';

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        putenv('ROUTING_LOCALE');
        unset($_ENV['ROUTING_LOCALE'], $_SERVER['ROUTING_LOCALE']);

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        $this->company = $this->makeCompany();
        $this->bankId = $this->bank($this->company)->id;
        $this->actor = $this->makeUser(['report_bank_statement.update'], $this->company, 'company-admin');
    }

    /** The facility as its own controller saves it: dates on the facility, then the generator. */
    private function saveContract(string $model, int $facilityId, string $start, string $end): void
    {
        DB::table(self::OVERDRAFTS[$model][0])->where('id', $facilityId)->update([
            'contract_start_date' => $start,
            'contract_end_date' => $end,
        ]);
        $model::findOrFail($facilityId)->handleEndOfMonthInterestForContractStatements($start, $end, $this->company->id);
    }

    /** @return list<string> */
    private function monthEndDates(string $model, int $facilityId): array
    {
        return $this->monthEndRows($model, $facilityId)->pluck('date')->all();
    }

    private function renew(string $model, int $facilityId, string $effectiveDate, string $contractEndDate)
    {
        $facility = $model::findOrFail($facilityId);
        $terms = [
            'limit' => 1000000,
            'contract_end_date' => $contractEndDate,
            'notes' => null,
        ];
        if ($model === \App\Models\OverdraftAgainstCommercialPaper::class) {
            return $facility->renew($effectiveDate, $terms, [['for_commercial_papers_due_within_days' => 30, 'lending_rate' => 80]], $this->actor->id);
        }

        return $facility->renew($effectiveDate, $terms, $this->actor->id);
    }

    #[DataProvider('overdraftProvider')]
    public function test_a_month_end_row_moved_inside_its_month_is_not_doubled_when_the_facility_is_saved(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-06-30');
        $this->saveContract($model, $facilityId, '1999-01-01', '1999-06-30');
        $march = $this->monthEndRows($model, $facilityId)->firstWhere('date', '1999-03-31');

        $this->editInterestRow($this->company->id, $model, $march->id, '1999-03-28', 500, $this->actor)
            ->assertSessionHasNoErrors();
        $this->saveContract($model, $facilityId, '1999-01-01', '1999-06-30');

        $this->assertSame(
            ['1999-01-31', '1999-02-28', '1999-03-28', '1999-04-30', '1999-05-31', '1999-06-30'],
            $this->monthEndDates($model, $facilityId)
        );
    }

    #[DataProvider('overdraftProvider')]
    public function test_a_renewal_adds_the_months_it_opens_and_deleting_it_takes_them_back(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-05-15');
        $this->saveContract($model, $facilityId, '1999-01-01', '1999-05-15');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-05', 0, 100000);
        $this->recalculate($model, $facilityId);
        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-31', '1999-04-30', '1999-05-15'], $this->monthEndDates($model, $facilityId));

        $this->renew($model, $facilityId, '1999-05-16', '1999-09-15');
        $this->recalculate($model, $facilityId);

        $this->assertSame(
            ['1999-01-31', '1999-02-28', '1999-03-31', '1999-04-30', '1999-05-31', '1999-06-30', '1999-07-31', '1999-08-31', '1999-09-15'],
            $this->monthEndDates($model, $facilityId),
            'May moves to its month end, June to the new end date get a row'
        );

        // The generated rows after the renewal carry interest (the drawing is still out), and
        // they must not count as transactions that block deleting the renewal.
        $model::findOrFail($facilityId)->deleteLatestRenewal();

        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-31', '1999-04-30', '1999-05-15'], $this->monthEndDates($model, $facilityId));
    }

    /**
     * Only these two refuse to delete a renewal when statement rows carry amounts after it.
     * The other two check their own limits tables instead, and that is left as it is.
     */
    public static function renewalGuardedByStatementProvider(): array
    {
        return [
            'CleanOverdraft' => [\App\Models\CleanOverdraft::class],
            'FullySecuredOverdraft' => [\App\Models\FullySecuredOverdraft::class],
        ];
    }

    #[DataProvider('renewalGuardedByStatementProvider')]
    public function test_a_typed_row_after_the_renewal_date_still_blocks_deleting_it(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-05-15');
        $this->saveContract($model, $facilityId, '1999-01-01', '1999-05-15');
        $this->renew($model, $facilityId, '1999-05-16', '1999-09-15');
        $june = $this->monthEndRows($model, $facilityId)->firstWhere('date', '1999-06-30');
        $this->editInterestRow($this->company->id, $model, $june->id, '1999-06-30', 900, $this->actor)
            ->assertSessionHasNoErrors();

        $this->expectException(\InvalidArgumentException::class);
        $model::findOrFail($facilityId)->deleteLatestRenewal();
    }

    #[DataProvider('overdraftProvider')]
    public function test_moving_the_end_back_to_mid_month_keeps_one_row_for_that_month_and_fixes_the_balances_after_it(string $model): void
    {
        // The reported case: a contract from 1 October, cut back from 31 December to 15 November.
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-10-01', '1999-12-31');
        $this->saveContract($model, $facilityId, '1999-10-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-10-05', 0, 100000);
        $november = $this->movement($model, $this->company->id, $facilityId, '1999-11-10', 0, 1000);
        $december = $this->movement($model, $this->company->id, $facilityId, '1999-12-10', 0, 1000);
        $this->recalculate($model, $facilityId);
        $this->assertSame(['1999-10-31', '1999-11-30', '1999-12-31'], $this->monthEndDates($model, $facilityId), 'setup');

        $this->saveContract($model, $facilityId, '1999-10-01', '1999-11-15');

        $rows = $this->monthEndRows($model, $facilityId);
        $this->assertSame(['1999-10-31', '1999-11-15'], $rows->pluck('date')->all());

        // Nothing is left between the November row and the December movement, so the December
        // movement must start from exactly where the November row ends.
        $novemberRow = $rows->last();
        $this->assertEqualsWithDelta(
            (float) $novemberRow->end_balance,
            (float) $this->statementRow($model, $december)->beginning_balance,
            0.01
        );
        $this->assertNotNull($this->statementRow($model, $november), 'the November movement is still there');
    }

    #[DataProvider('overdraftProvider')]
    public function test_a_typed_row_is_neither_moved_nor_deleted_nor_doubled(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-06-30');
        $this->saveContract($model, $facilityId, '1999-01-01', '1999-06-30');
        $june = $this->monthEndRows($model, $facilityId)->firstWhere('date', '1999-06-30');
        $this->editInterestRow($this->company->id, $model, $june->id, '1999-06-30', 700, $this->actor)
            ->assertSessionHasNoErrors();

        $this->saveContract($model, $facilityId, '1999-01-01', '1999-06-15');

        $juneRows = $this->monthEndRows($model, $facilityId)->filter(fn ($r) => str_starts_with($r->date, '1999-06'))->values();
        $this->assertCount(1, $juneRows);
        $this->assertSame('1999-06-30', $juneRows[0]->date);
        $this->assertSame('end_of_month_final', $juneRows[0]->interest_type);
        $this->assertEqualsWithDelta(700, (float) $juneRows[0]->credit, 0.01);
    }
}
