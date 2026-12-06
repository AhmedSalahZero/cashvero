<?php

namespace Tests\Feature\BankStatements;

use App\Models\Company;
use App\Models\LcOverdraftBankStatement;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOverdraftFacilities;
use Tests\TestCase;

/**
 * The balance on a month-end interest row includes that row's own interest.
 *
 * The update trigger worked the row's end balance out first and only then set its credit to the
 * month's interest, so the end balance (and every balance after it) still held the credit from
 * the save before. One save of the statement after a change left it wrong; a second one fixed it.
 * Found on the 2026-12-06 copy of the production data, company 148, clean overdraft 62:
 *   30 Nov  beginning -12,229,748.97, credit 234,403.20, end -12,461,580.64 (should be -12,464,152.17)
 *   31 Dec  the gap carried on and grew to 5,314.49
 *
 * At 36% a year a 100,000 debt costs 100 a day (worked out by hand, 360 days):
 *   before the new drawing: 31 Jan 3,000 (debt 103,000), 28 Feb 28 × 103 = 2,884 (debt 105,884)
 *   a 25,000 drawing on 21 Jan: 31 Jan 20 × 100 + 10 × 125 = 3,250 (debt 128,250),
 *                                28 Feb 28 × 128.25 = 3,591 (debt 131,841)
 * The figures are whole pounds on purpose; the rounding has its own test below.
 */
class MonthEndInterestBalanceTest extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;
    use MakesOverdraftFacilities;

    private Company $company;

    private int $bankId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->makeCompany();
        $this->bankId = $this->bank($this->company)->id;
    }

    #[DataProvider('overdraftProvider')]
    public function test_a_drawing_added_before_the_month_end_moves_every_balance_after_it(string $model): void
    {
        [, $statementsTable, $foreignKey, , $statementModel] = self::OVERDRAFTS[$model];
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $january = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-02-28');
        $this->recalculate($model, $facilityId);
        $this->recalculate($model, $facilityId);
        $this->assertEqualsWithDelta(-105884, (float) $this->statementRow($model, $february)->end_balance, 0.01);

        // The way the app saves a new movement: the model's created event saves every row after it once.
        ('App\\Models\\'.$statementModel)::create([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => '1999-01-21',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 25000,
        ]);

        $this->assertEqualsWithDelta(3250, (float) $this->statementRow($model, $january)->credit, 0.01);
        $this->assertEqualsWithDelta(-128250, (float) $this->statementRow($model, $january)->end_balance, 0.01);
        $this->assertEqualsWithDelta(3591, (float) $this->statementRow($model, $february)->credit, 0.01);
        $this->assertEqualsWithDelta(-131841, (float) $this->statementRow($model, $february)->end_balance, 0.01);
        $this->assertBalancesAddUp($statementsTable, $foreignKey, $facilityId);
    }

    /**
     * The interest keeps its piastres. MySQL fixes the type of the trigger's @interestAmount the
     * first time the trigger runs on a connection; it started as the integer 0, so when that first
     * row had no row before it (the first row of a statement, which is where the generator and the
     * resync start), every later row on the connection was rounded to the pound. Seen on the
     * 2026-12-06 copy of the production data: the SQUAD Demo month-end rows are whole pounds.
     * A 10,000 drawing on 21 Jan: 31 Jan 3,100 (debt 113,100), 28 Feb 28 × 113.1 = 3,166.80.
     */
    #[DataProvider('overdraftProvider')]
    public function test_the_interest_keeps_its_piastres(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $this->movement($model, $this->company->id, $facilityId, '1999-01-21', 0, 10000);
        $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-02-28');
        $this->recalculate($model, $facilityId);

        $this->assertEqualsWithDelta(3166.80, (float) $this->statementRow($model, $february)->credit, 0.001);
        $this->assertEqualsWithDelta(-116266.80, (float) $this->statementRow($model, $february)->end_balance, 0.001);
    }

    /**
     * A rate with a fraction is charged as written. The trigger divided the rate by 100 into a
     * decimal(5,2), so 22.50% became 0.23. Found on the 2026-12-06 copy of the production data:
     * company 148, clean overdraft 61, rate 22.50% from 2026-10-01, every row charged at 23%.
     * 100,000 for 30 days: 100,000 × 22.5% × 30 / 360 = 1,875 (at 23% it was 1,916.67).
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_rate_with_a_fraction_is_charged_as_written(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        DB::table(self::OVERDRAFTS[$model][3])->where(self::OVERDRAFTS[$model][2], $facilityId)->update(['interest_rate' => 22.5]);
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $january = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $this->recalculate($model, $facilityId);

        $row = $this->statementRow($model, $january);
        $this->assertEqualsWithDelta(0.225, (float) $row->interest_rate_annually, 0.000001);
        $this->assertEqualsWithDelta(1875, (float) $row->credit, 0.001);
    }

    /**
     * The interest is worked out to the piastre. The daily rate was cut to 9 decimals before it
     * was multiplied by the balance, which left cents off on big balances (seen on company 148,
     * clean overdraft 62).
     * 12,464,152.17 for 30 days at 23%: 12,464,152.17 × 23% × 30 / 360 = 238,896.2499 → 238,896.25.
     */
    #[DataProvider('overdraftProvider')]
    public function test_the_interest_is_worked_out_to_the_piastre(string $model): void
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        DB::table(self::OVERDRAFTS[$model][3])->where(self::OVERDRAFTS[$model][2], $facilityId)->update(['interest_rate' => 23]);
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 12464152.17);
        $january = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $this->recalculate($model, $facilityId);

        $this->assertEqualsWithDelta(238896.25, (float) $this->statementRow($model, $january)->credit, 0.001);
    }

    /**
     * A month-end row saved after a movement of the same day still gets that movement's balance.
     * The triggers chain a day's rows by id, while the app saved them again by priority first
     * (the month-end row has priority 1, a movement 3), so the month-end row read the movement's
     * balance from before the save and kept it until the next save.
     * 100,000 on 01-01, 25,000 on 01-10, 10,000 on 01-31 saved before the month-end row:
     * Jan 9 × 100 + 21 × 125 = 3,525 (debt 138,525), Feb 28 × 138.525 = 3,878.70 (debt 142,403.70).
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_month_end_row_saved_after_a_same_day_movement_follows_it(string $model): void
    {
        [, $statementsTable, $foreignKey, , $statementModel] = self::OVERDRAFTS[$model];
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $sameDay = $this->movement($model, $this->company->id, $facilityId, '1999-01-31', 0, 10000);
        DB::table($statementsTable)->where('id', $sameDay)->update(['priority' => 3]);
        $january = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $february = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-02-28');
        $this->recalculateInChainOrder($statementsTable, $foreignKey, $facilityId);
        $this->recalculateInChainOrder($statementsTable, $foreignKey, $facilityId);

        ('App\\Models\\'.$statementModel)::create([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => '1999-01-10',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 25000,
        ]);

        $this->assertEqualsWithDelta(3525, (float) $this->statementRow($model, $january)->credit, 0.01);
        $this->assertEqualsWithDelta(-138525, (float) $this->statementRow($model, $january)->end_balance, 0.01);
        $this->assertEqualsWithDelta(-142403.70, (float) $this->statementRow($model, $february)->end_balance, 0.01);
        $this->assertBalancesAddUp($statementsTable, $foreignKey, $facilityId);
    }

    /**
     * A month-end row moved inside its month still takes the interest of a movement saved after
     * its new date. The save worked the rows out again from the movement's date only, so the
     * month-end row on 01-28 kept the month's interest from before.
     * 100,000 on 01-01, row moved to 01-28: 27 × 100 = 2,700. A 10,000 drawing on 01-30 carries
     * two days of January's interest on the debt after the 01-28 row, which already holds January's
     * interest (user decision 2026-12-06: the row is the whole month's interest):
     * x = 2,700 + 2 × (100,000 + x) / 1,000, so x = 2,900 / 0.998 = 2,905.81.
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_month_end_row_moved_inside_its_month_takes_a_later_movement(string $model): void
    {
        [, $statementsTable, $foreignKey, , $statementModel] = self::OVERDRAFTS[$model];
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $january = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-28');
        $this->recalculate($model, $facilityId);
        $this->recalculate($model, $facilityId);
        $this->assertEqualsWithDelta(2700, (float) $this->statementRow($model, $january)->credit, 0.01);

        ('App\\Models\\'.$statementModel)::create([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => '1999-01-30',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 10000,
        ]);

        $this->assertEqualsWithDelta(2905.81, (float) $this->statementRow($model, $january)->credit, 0.01);
        $this->assertBalancesAddUp($statementsTable, $foreignKey, $facilityId);
    }

    /**
     * A movement moved out of the month of a moved month-end row takes its interest with it.
     * Reviewer round 2: the save started from the movement's new month only, so the 01-28 row kept
     * the two days of the 01-30 drawing (2,905.81) after the drawing moved to 02-03.
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_movement_moved_to_the_next_month_leaves_the_moved_month_end_row(string $model): void
    {
        [$facilityId, $january, $drawing, $statementsTable, $foreignKey, $class] = $this->januaryMovedTo28th($model);

        $class::find($drawing)->handleFullDateAfterDateEdit('1999-02-03', 0, 10000);

        $this->assertEqualsWithDelta(2700, (float) $this->statementRow($model, $january)->credit, 0.01);
        $this->assertBalancesAddUp($statementsTable, $foreignKey, $facilityId);
    }

    /** Reviewer round 2: a deleted movement's interest stayed on the month-end row (2,905.81). */
    #[DataProvider('overdraftProvider')]
    public function test_a_deleted_movement_leaves_the_month_end_row(string $model): void
    {
        [$facilityId, $january, $drawing, $statementsTable, $foreignKey, $class] = $this->januaryMovedTo28th($model);

        $class::find($drawing)->delete();

        $this->assertEqualsWithDelta(2700, (float) $this->statementRow($model, $january)->credit, 0.01);
        $this->assertBalancesAddUp($statementsTable, $foreignKey, $facilityId);
    }

    /**
     * A large change before a moved month-end row is worked out until the row holds its month.
     * Reviewer round 2: two saves left the 01-28 row 20.54 short after the 01-01 drawing went from
     * 100,000 to 5,100,000. x = 27 × 5,100 + 2 × (5,100,000 + x) / 1,000, so x = 147,900 / 0.998.
     */
    #[DataProvider('overdraftProvider')]
    public function test_a_large_change_before_a_moved_month_end_row_is_worked_out_in_full(string $model): void
    {
        [$facilityId, $january, , $statementsTable, $foreignKey, $class] = $this->januaryMovedTo28th($model);

        $class::query()->where($foreignKey, $facilityId)->where('date', '1999-01-01')->first()
            ->handleFullDateAfterDateEdit('1999-01-01', 0, 5100000);

        $credit = (float) $this->statementRow($model, $january)->credit;
        $this->assertEqualsWithDelta(148196.39, $credit, 0.01);
        $this->assertEqualsWithDelta((float) DB::table($statementsTable)->where($foreignKey, $facilityId)
            ->whereBetween('date', ['1999-01-01', '1999-01-31'])->sum('interest_amount'), $credit, 0.01);
        $this->assertBalancesAddUp($statementsTable, $foreignKey, $facilityId);
    }

    /** 100,000 on 01-01, the month-end row moved to 01-28 (2,700), a 10,000 drawing on 01-30 (2,905.81). */
    private function januaryMovedTo28th(string $model): array
    {
        [, $statementsTable, $foreignKey, , $statementModel] = self::OVERDRAFTS[$model];
        $class = 'App\\Models\\'.$statementModel;
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $january = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-28');
        $this->recalculate($model, $facilityId);
        $this->recalculate($model, $facilityId);
        $drawing = $class::create([
            'company_id' => $this->company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => '1999-01-30',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 10000,
        ])->id;
        $this->assertEqualsWithDelta(2905.81, (float) $this->statementRow($model, $january)->credit, 0.01);

        return [$facilityId, $january, $drawing, $statementsTable, $foreignKey, $class];
    }

    /** Saves every row again in the order the triggers chain them (date, then id). */
    private function recalculateInChainOrder(string $table, string $foreignKey, int $facilityId): void
    {
        DB::table($table)->where($foreignKey, $facilityId)->orderBy('date')->orderBy('id')->pluck('id')
            ->each(fn ($id) => DB::table($table)->where('id', $id)->update(['updated_at' => now()]));
    }

    public function test_the_lc_overdraft_month_end_balance_includes_its_interest(): void
    {
        $facilityId = DB::table('letter_of_credit_facilities')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'name' => 'LC-MEB-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => '1999-01-01',
            'contract_end_date' => '1999-12-31',
            'borrowing_rate' => 30,
            'bank_margin_rate' => 6,
            'interest_rate' => 36,
            'min_interest_rate' => 0,
        ]);
        $lcRow = fn (string $type, string $date, float $credit, string $interestType = 'normal') => DB::table('lc_overdraft_bank_statements')->insertGetId([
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
            'debit' => 0,
            'credit' => $credit,
        ]);
        $lcRow('credit', '1999-01-01', 100000);
        $january = $lcRow('interest', '1999-01-31', 0, 'end_of_month');
        $february = $lcRow('interest', '1999-02-28', 0, 'end_of_month');
        foreach ([1, 2] as $pass) {
            DB::table('lc_overdraft_bank_statements')->where('lc_facility_id', $facilityId)
                ->orderBy('date')->orderBy('priority')->orderBy('id')->pluck('id')
                ->each(fn ($id) => DB::table('lc_overdraft_bank_statements')->where('id', $id)->update(['updated_at' => now()]));
        }

        LcOverdraftBankStatement::create([
            'company_id' => $this->company->id,
            'lc_facility_id' => $facilityId,
            'lc_issuance_id' => 0,
            'source' => 'lc-facility',
            'type' => 'credit',
            'date' => '1999-01-21',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 25000,
        ]);

        $row = fn (int $id) => DB::table('lc_overdraft_bank_statements')->where('id', $id)->first();
        $this->assertEqualsWithDelta(-128250, (float) $row($january)->end_balance, 0.01);
        $this->assertEqualsWithDelta(-131841, (float) $row($february)->end_balance, 0.01);
        $this->assertBalancesAddUp('lc_overdraft_bank_statements', 'lc_facility_id', $facilityId);
    }

    /**
     * A deleted LC movement after a month-end row of its month leaves that row. The contract ends on
     * 01-20, so January's row sits there and a drawing on 01-25 falls after it.
     * 100,000 from 01-01: 19 days × 100 = 1,900 once the 01-25 drawing is gone.
     */
    public function test_a_deleted_lc_movement_leaves_the_month_end_row(): void
    {
        $facilityId = DB::table('letter_of_credit_facilities')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bankId,
            'name' => 'LC-MEB-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => '1999-01-01',
            'contract_end_date' => '1999-01-20',
            'borrowing_rate' => 30,
            'bank_margin_rate' => 6,
            'interest_rate' => 36,
            'min_interest_rate' => 0,
        ]);
        $lcRow = fn (string $type, string $date, float $credit, string $interestType = 'normal') => DB::table('lc_overdraft_bank_statements')->insertGetId([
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
            'debit' => 0,
            'credit' => $credit,
        ]);
        $lcRow('credit', '1999-01-01', 100000);
        $january = $lcRow('interest', '1999-01-20', 0, 'end_of_month');
        $drawing = $lcRow('credit', '1999-01-25', 10000);
        $this->recalculateInChainOrder('lc_overdraft_bank_statements', 'lc_facility_id', $facilityId);
        $this->recalculateInChainOrder('lc_overdraft_bank_statements', 'lc_facility_id', $facilityId);
        $this->assertGreaterThan(1900.01, (float) DB::table('lc_overdraft_bank_statements')->where('id', $january)->value('credit'), 'the 01-25 drawing adds its days to January');

        LcOverdraftBankStatement::find($drawing)->delete();

        $this->assertEqualsWithDelta(1900, (float) DB::table('lc_overdraft_bank_statements')->where('id', $january)->value('credit'), 0.01);
        $this->assertBalancesAddUp('lc_overdraft_bank_statements', 'lc_facility_id', $facilityId);
    }

    /** Every row ends on its beginning + debit - credit, and starts where the one before it in the triggers' chain (date, id) ended. */
    private function assertBalancesAddUp(string $table, string $foreignKey, int $facilityId): void
    {
        $previousEnd = null;
        foreach (DB::table($table)->where($foreignKey, $facilityId)->orderBy('date')->orderBy('id')->get() as $row) {
            $this->assertEqualsWithDelta((float) $row->beginning_balance + (float) $row->debit - (float) $row->credit, (float) $row->end_balance, 0.01, "row {$row->id} on {$row->date}");
            if ($previousEnd !== null) {
                $this->assertEqualsWithDelta($previousEnd, (float) $row->beginning_balance, 0.01, "row {$row->id} on {$row->date} starts where the row before ended");
            }
            $previousEnd = (float) $row->end_balance;
        }
    }
}
