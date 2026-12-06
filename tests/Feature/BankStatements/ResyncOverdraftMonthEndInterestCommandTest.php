<?php

namespace Tests\Feature\BankStatements;

use App\Models\Company;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOverdraftFacilities;
use Tests\TestCase;

/**
 * overdrafts:resync-month-end-interest on rows left by the old triggers and generator.
 *
 * A fully secured overdraft from 1 Jan to 31 Mar 1999 at 36% (100 a day per 100,000): 100,000
 * drawn on 1 Jan, only a February month-end row on record, its credit still 0 as the old trigger
 * left a month with no other movement. Worked out by hand on 360 days:
 *   31 Jan  30 days × 100        = 3,000    debt 103,000
 *   28 Feb  28 days × 103        = 2,884    debt 105,884
 *   31 Mar  31 days × 105.884    = 3,282.40 debt 109,166.40
 */
class ResyncOverdraftMonthEndInterestCommandTest extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;
    use MakesOverdraftFacilities;

    private const MODEL = \App\Models\FullySecuredOverdraft::class;

    private Company $company;

    private int $facilityId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->makeCompany();
        $this->facilityId = $this->makeOverdraft(self::MODEL, $this->company, $this->bank($this->company)->id, '1999-01-01', '1999-03-31');
        $this->movement(self::MODEL, $this->company->id, $this->facilityId, '1999-01-01', 0, 100000);
        $this->monthEndRow(self::MODEL, $this->company->id, $this->facilityId, '1999-02-28');
    }

    public function test_without_fix_nothing_changes(): void
    {
        $before = $this->monthEndRows(self::MODEL, $this->facilityId)->map(fn ($r) => [$r->date, $r->credit])->all();

        $this->artisan('overdrafts:resync-month-end-interest', ['--company' => $this->company->id])
            ->expectsOutputToContain('would change')
            ->assertSuccessful();

        $this->assertSame($before, $this->monthEndRows(self::MODEL, $this->facilityId)->map(fn ($r) => [$r->date, $r->credit])->all());
    }

    public function test_fix_adds_the_missing_months_and_works_the_interest_out_again(): void
    {
        $this->artisan('overdrafts:resync-month-end-interest', ['--company' => $this->company->id, '--fix' => true])
            ->assertSuccessful();

        $rows = $this->monthEndRows(self::MODEL, $this->facilityId);
        $this->assertSame(['1999-01-31', '1999-02-28', '1999-03-31'], $rows->pluck('date')->all());
        $this->assertEqualsWithDelta(3000, (float) $rows[0]->credit, 0.01);
        $this->assertEqualsWithDelta(2884, (float) $rows[1]->credit, 0.01);
        $this->assertEqualsWithDelta(3282.40, (float) $rows[2]->credit, 0.01);
        $this->assertEqualsWithDelta(-109166.40, (float) $rows[2]->end_balance, 0.01);
    }

    public function test_a_typed_figure_is_kept(): void
    {
        $february = $this->monthEndRows(self::MODEL, $this->facilityId)->first();
        DB::table(self::OVERDRAFTS[self::MODEL][1])->where('id', $february->id)
            ->update(['interest_type' => 'end_of_month_final', 'credit' => 2500]);

        $this->artisan('overdrafts:resync-month-end-interest', ['--company' => $this->company->id, '--fix' => true])
            ->assertSuccessful();

        $this->assertEqualsWithDelta(2500, (float) $this->statementRow(self::MODEL, $february->id)->credit, 0.01);
    }
}
