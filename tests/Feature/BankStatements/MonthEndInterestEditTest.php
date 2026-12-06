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
 * Editing an end-of-month interest row from the pencil on the bank statement page.
 *
 * Client report (2026-12-06): the treasurer types the interest the bank really charged
 * (170,000 instead of the computed 200,355.70) and the figure goes back to the computed one.
 * An edited row must keep the typed figure for good, stay editable, and move the balances
 * after it. Rows nobody edited keep being worked out by the trigger.
 *
 * Every case runs on the real statement triggers of the four overdraft facilities.
 * The figures, worked out by hand at 36% a year (100 a day per 100,000):
 *   1 Jan  draw 100,000
 *   21 Jan draw  10,000   its interest: 20 days × 100 = 2,000
 *   31 Jan month end      own days: 10 × 110 = 1,100
 * Every overdraft charges 2,000 + 1,100 = 3,100 on the month-end row (360 days, owner
 * decision 2026-12-06; see OverdraftMonthEndInterestCalculationTest).
 */
class MonthEndInterestEditTest extends TestCase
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

    /**
     * January as in the class comment, and a February movement of 1,000 after it.
     *
     * @return array{0:int,1:int,2:int} facility id, January interest row id, February row id
     */
    private function january(string $model): array
    {
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $this->movement($model, $this->company->id, $facilityId, '1999-01-21', 0, 10000);
        $interestRow = $this->monthEndRow($model, $this->company->id, $facilityId, '1999-01-31');
        $februaryRow = $this->movement($model, $this->company->id, $facilityId, '1999-02-10', 0, 1000);
        $this->recalculate($model, $facilityId);

        $this->assertEqualsWithDelta($this->triggerInterest($model, $interestRow), (float) $this->statementRow($model, $interestRow)->credit, 0.01, 'setup: what the trigger charges for January');
        $this->assertNotEqualsWithDelta(0, (float) $this->statementRow($model, $interestRow)->credit, 0.01, 'setup: January carries interest');

        return [$facilityId, $interestRow, $februaryRow];
    }

    /** What the update trigger charges on the month-end row right now (see the class comment). */
    private function triggerInterest(string $model, int $interestRow): float
    {
        if ($this->chargesOwnDays($model)) {
            return $this->otherRowsInterest($model, $interestRow) + (float) $this->statementRow($model, $interestRow)->interest_amount;
        }

        return $this->otherRowsInterest($model, $interestRow);
    }

    private function otherRowsInterest(string $model, int $interestRow): float
    {
        [, $statementsTable, $foreignKey] = self::OVERDRAFTS[$model];
        $row = $this->statementRow($model, $interestRow);

        return (float) DB::table($statementsTable)
            ->where($foreignKey, $row->{$foreignKey})
            ->where('id', '!=', $interestRow)
            ->where('type', '!=', 'interest')
            ->whereBetween('date', [substr($row->date, 0, 7).'-01', $row->date])
            ->sum('interest_amount');
    }

    #[DataProvider('overdraftProvider')]
    public function test_an_edited_amount_stays_and_moves_the_balances_after_it(string $model): void
    {
        [, $interestRow, $februaryRow] = $this->january($model);

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 2500, $this->actor)
            ->assertSessionHasNoErrors();

        $row = $this->statementRow($model, $interestRow);
        $this->assertEqualsWithDelta(2500, (float) $row->credit, 0.01);
        $this->assertSame('end_of_month_final', $row->interest_type);
        // 1 Jan −100,000, 21 Jan −10,000, then the 2,500 typed.
        $this->assertEqualsWithDelta(-112500, (float) $row->end_balance, 0.01);
        $this->assertEqualsWithDelta(-112500, (float) $this->statementRow($model, $februaryRow)->beginning_balance, 0.01);
    }

    #[DataProvider('overdraftProvider')]
    public function test_a_movement_added_later_in_the_month_does_not_recompute_an_edited_amount(string $model): void
    {
        [$facilityId, $interestRow] = $this->january($model);
        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 2500, $this->actor);

        $this->movement($model, $this->company->id, $facilityId, '1999-01-15', 0, 5000);
        $this->recalculate($model, $facilityId);

        $this->assertEqualsWithDelta(2500, (float) $this->statementRow($model, $interestRow)->credit, 0.01);
    }

    #[DataProvider('overdraftProvider')]
    public function test_an_edited_row_can_be_edited_again(string $model): void
    {
        [, $interestRow] = $this->january($model);
        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 2500, $this->actor);

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 2600, $this->actor)
            ->assertSessionHasNoErrors();

        $row = $this->statementRow($model, $interestRow);
        $this->assertEqualsWithDelta(2600, (float) $row->credit, 0.01);
        $this->assertSame('end_of_month_final', $row->interest_type);
    }

    #[DataProvider('overdraftProvider')]
    public function test_an_amount_edited_to_zero_stays_zero(string $model): void
    {
        [, $interestRow] = $this->january($model);

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 0, $this->actor)
            ->assertSessionHasNoErrors();
        $this->recalculate($model, $this->statementRow($model, $interestRow)->{self::OVERDRAFTS[$model][2]});

        $row = $this->statementRow($model, $interestRow);
        $this->assertEqualsWithDelta(0, (float) $row->credit, 0.01);
        $this->assertSame('end_of_month_final', $row->interest_type);
    }

    #[DataProvider('overdraftProvider')]
    public function test_the_date_can_move_inside_its_month(string $model): void
    {
        [, $interestRow] = $this->january($model);

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-28', 2500, $this->actor)
            ->assertSessionHasNoErrors();

        $row = $this->statementRow($model, $interestRow);
        $this->assertSame('1999-01-28', $row->date);
        $this->assertEqualsWithDelta(2500, (float) $row->credit, 0.01);
    }

    #[DataProvider('overdraftProvider')]
    public function test_the_date_cannot_move_to_another_month(string $model): void
    {
        [, $interestRow] = $this->january($model);
        $before = $this->statementRow($model, $interestRow);

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-02-01', 2500, $this->actor)
            ->assertSessionHasErrors('date');

        $row = $this->statementRow($model, $interestRow);
        $this->assertSame('1999-01-31', $row->date);
        $this->assertEqualsWithDelta((float) $before->credit, (float) $row->credit, 0.01);
        $this->assertSame('end_of_month', $row->interest_type);
    }

    /**
     * User decision 2026-12-06: the pencil keeps a figure only when the amount changed. Moving
     * the date with the amount the page showed leaves the row to the trigger.
     */
    #[DataProvider('overdraftProvider')]
    public function test_moving_only_the_date_keeps_the_row_worked_out_by_the_trigger(string $model): void
    {
        [$facilityId, $interestRow] = $this->january($model);
        $shown = (float) $this->statementRow($model, $interestRow)->credit;

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-28', $shown, $this->actor)
            ->assertSessionHasNoErrors();

        $this->assertSame('end_of_month', $this->statementRow($model, $interestRow)->interest_type);

        $this->movement($model, $this->company->id, $facilityId, '1999-01-15', 0, 5000);
        $this->recalculate($model, $facilityId);
        $row = $this->statementRow($model, $interestRow);
        $this->assertNotEqualsWithDelta($shown, (float) $row->credit, 0.01, 'a later movement changes the interest');
        $this->assertEqualsWithDelta($this->triggerInterest($model, $interestRow), (float) $row->credit, 0.01);
    }

    #[DataProvider('overdraftProvider')]
    public function test_moving_only_the_date_of_a_typed_row_keeps_the_typed_figure(string $model): void
    {
        [, $interestRow] = $this->january($model);
        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 2500, $this->actor);

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-28', 2500, $this->actor)
            ->assertSessionHasNoErrors();

        $row = $this->statementRow($model, $interestRow);
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(2500, (float) $row->credit, 0.01);
    }

    /** The old page's "final" box unticked: the row goes back to the trigger, whatever was typed. */
    #[DataProvider('overdraftProvider')]
    public function test_an_edit_without_the_final_flag_leaves_the_row_to_the_trigger(string $model): void
    {
        [, $interestRow] = $this->january($model);
        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 2500, $this->actor);

        $this->editInterestRow($this->company->id, $model, $interestRow, '1999-01-31', 2600, $this->actor, final: false)
            ->assertSessionHasNoErrors();

        $row = $this->statementRow($model, $interestRow);
        $this->assertSame('end_of_month', $row->interest_type);
        $this->assertEqualsWithDelta($this->triggerInterest($model, $interestRow), (float) $row->credit, 0.01);
    }

    /** Positive control: a row nobody edited is still worked out by the trigger. */
    #[DataProvider('overdraftProvider')]
    public function test_an_untouched_month_end_row_is_still_recomputed(string $model): void
    {
        [$facilityId, $interestRow] = $this->january($model);

        $this->movement($model, $this->company->id, $facilityId, '1999-01-15', 0, 5000);
        $this->recalculate($model, $facilityId);

        $credit = (float) $this->statementRow($model, $interestRow)->credit;
        $this->assertEqualsWithDelta($this->triggerInterest($model, $interestRow), $credit, 0.01);
        if ($this->chargesOwnDays($model)) {
            // 15 Jan: 14 days × 100 = 1,400. 21 Jan: 6 days × 105 = 630. Own days: 10 × 115 = 1,150.
            $this->assertEqualsWithDelta(1400 + 630 + 1150, $credit, 0.01);
        }
    }

    /**
     * The current account has always kept an end_of_month_final row as typed. Guard that
     * the same request keeps working for it.
     */
    public function test_a_current_account_month_end_row_keeps_the_typed_amount(): void
    {
        $account = $this->currentAccount($this->bank($this->company), 'EGP', [
            'account_number' => 'MEI-CA-'.uniqid(),
            'balance_date' => '1998-12-31',
        ]);
        $rowId = DB::table('current_account_bank_statements')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $account->id,
            'type' => 'interest',
            'interest_type' => 'end_of_month',
            'date' => '1999-01-31',
            'full_date' => '1999-01-31 23:59:59',
            'debit' => 0,
            'credit' => 0,
        ]);

        $this->actingAs($this->actor)->post(
            route('update.bank.statement.debit.or.credit', ['company' => $this->company->id]),
            [
                'statement_model_name' => 'CurrentAccountBankStatement',
                'statement_id' => $rowId,
                'credit' => '0',
                'debit' => '777',
                'date' => '1999-01-31',
                'is_end_of_month_final' => 1,
            ]
        )->assertSessionHasNoErrors();
        DB::table('current_account_bank_statements')->where('id', $rowId)->update(['updated_at' => now()]);

        $row = DB::table('current_account_bank_statements')->where('id', $rowId)->first();
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(777, (float) $row->debit, 0.01);
    }

    /**
     * User decision 2026-12-06: a current account's month-end row may move to another month. Company
     * 92 books October's interest on 1 November, the date the bank posts it, and posts it to Odoo
     * on that date. Only the five overdraft statements keep the row inside its month.
     */
    public function test_a_current_account_month_end_row_can_move_to_the_next_month(): void
    {
        $rowId = $this->currentAccountMonthEndRow(500);

        $this->editCurrentAccountRow($rowId, '1999-02-01', 777)->assertSessionHasNoErrors();

        $row = DB::table('current_account_bank_statements')->where('id', $rowId)->first();
        $this->assertSame('1999-02-01', $row->date);
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(777, (float) $row->debit, 0.01);
    }

    /**
     * User decision 2026-12-06: on a current account the pencil keeps the figure even when only the
     * date moved. The same request posts that figure to Odoo, so the statement must keep it too.
     */
    public function test_a_current_account_date_only_edit_keeps_the_figure(): void
    {
        $rowId = $this->currentAccountMonthEndRow(500);

        $this->editCurrentAccountRow($rowId, '1999-01-28', 500)->assertSessionHasNoErrors();

        $row = DB::table('current_account_bank_statements')->where('id', $rowId)->first();
        $this->assertSame('end_of_month_final', $row->interest_type);
        $this->assertEqualsWithDelta(500, (float) $row->debit, 0.01);
    }

    /**
     * Shortening the contract removes the month-end rows after the new end. The 10 Dec drawing
     * carried November's interest in its balance, so it must start from October's row again.
     */
    #[DataProvider('overdraftProvider')]
    public function test_shortening_the_contract_takes_the_removed_interest_out_of_later_balances(string $model): void
    {
        [, $statementsTable, $foreignKey] = self::OVERDRAFTS[$model];
        $facilityId = $this->makeOverdraft($model, $this->company, $this->bankId, '1999-01-01', '1999-12-31');
        $facility = $model::findOrFail($facilityId);
        $this->movement($model, $this->company->id, $facilityId, '1999-01-01', 0, 100000);
        $facility->handleEndOfMonthInterestForContractStatements('1999-01-01', '1999-12-31', $this->company->id);
        $drawing = $this->movement($model, $this->company->id, $facilityId, '1999-12-10', 0, 10000);
        $this->recalculate($model, $facilityId);
        $this->recalculate($model, $facilityId);
        $october = (int) DB::table($statementsTable)->where($foreignKey, $facilityId)->where('date', '1999-10-31')->value('id');
        $this->assertSame(2, DB::table($statementsTable)->where($foreignKey, $facilityId)->where('type', 'interest')->where('date', '>', '1999-10-31')->count(), 'setup: November and December rows');
        $this->assertNotEqualsWithDelta((float) $this->statementRow($model, $october)->end_balance, (float) $this->statementRow($model, $drawing)->beginning_balance, 0.01, 'setup: November interest sits in the drawing balance');

        $facility->handleEndOfMonthInterestForContractStatements('1999-01-01', '1999-10-31', $this->company->id);

        $this->assertSame(0, DB::table($statementsTable)->where($foreignKey, $facilityId)->where('type', 'interest')->where('date', '>', '1999-10-31')->count());
        $this->assertEqualsWithDelta(
            (float) $this->statementRow($model, $october)->end_balance,
            (float) $this->statementRow($model, $drawing)->beginning_balance,
            0.01
        );
    }

    private function currentAccountMonthEndRow(float $debit): int
    {
        $account = $this->currentAccount($this->bank($this->company), 'EGP', [
            'account_number' => 'MEI-CA-'.uniqid(),
            'balance_date' => '1998-12-31',
        ]);

        return DB::table('current_account_bank_statements')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $account->id,
            'type' => 'interest',
            'interest_type' => 'end_of_month',
            'date' => '1999-01-31',
            'full_date' => '1999-01-31 23:59:59',
            'debit' => $debit,
            'credit' => 0,
        ]);
    }

    private function editCurrentAccountRow(int $rowId, string $date, float $debit)
    {
        return $this->actingAs($this->actor)->post(
            route('update.bank.statement.debit.or.credit', ['company' => $this->company->id]),
            [
                'statement_model_name' => 'CurrentAccountBankStatement',
                'statement_id' => $rowId,
                'credit' => '0',
                'debit' => (string) $debit,
                'date' => $date,
                'is_end_of_month_final' => 1,
            ]
        );
    }
}
