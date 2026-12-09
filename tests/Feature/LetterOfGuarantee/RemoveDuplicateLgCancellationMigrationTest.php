<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\CurrentAccountBankStatement;
use App\Models\LetterOfGuaranteeCashCoverStatement;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LetterOfGuaranteeStatement;
use Illuminate\Support\Facades\DB;

/**
 * Company 148, 2026-11-27: LG 837 was cancelled twice in one second, so the cash cover refund,
 * the cash cover statement row and the facility row were each written twice. The migration
 * deletes the second copy of each and the balances after them are worked out again.
 *
 * The double cancellation is made here by the app's own cancel route: the LG is put back to
 * 'running' between the two requests, which is what the second request saw on 2026-11-27. The
 * migration's company, LG and row ids are pointed at this test's rows; the real ones are checked
 * by running the migration on a copy of the production data.
 */
class RemoveDuplicateLgCancellationMigrationTest extends LgCommissionTestCase
{
    private const SOURCE = LetterOfGuaranteeIssuance::LG_FACILITY;

    private LetterOfGuaranteeIssuance $lg;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $this->company->refresh();

        $this->lg = $this->makeLg([
            'source' => self::SOURCE,
            'issuance_date' => '2025-11-13',
            'renewal_date' => '2027-11-13',
            'lg_amount' => 151247.80,
            'cash_cover_rate' => 20,
            'cash_cover_amount' => 30249.56,
            'lg_commission_rate' => 0,
            'lg_commission_amount' => 0,
            'cash_cover_deducted_from_account_id' => $this->account->id,
        ]);
    }

    private function cancelTwice(): void
    {
        $this->cancel();
        DB::table('letter_of_guarantee_issuances')->where('id', $this->lg->id)->update(['status' => LetterOfGuaranteeIssuance::RUNNING]);
        $this->cancel();
    }

    private function cancel(): void
    {
        $this->post(route('cancel.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $this->lg->id,
            'source' => self::SOURCE,
        ]), ['cancellation_date' => '2026-11-24'])->assertSessionHas('success');
    }

    /** @return array<class-string, array<int, int>> model => ids of the LG's cancellation rows, oldest first */
    private function rows(): array
    {
        return [
            CurrentAccountBankStatement::class => DB::table('current_account_bank_statements')->where('letter_of_guarantee_issuance_id', $this->lg->id)
                ->where('is_debit', 1)->where('lg_advanced_payment_history_id', 0)->orderBy('id')->pluck('id')->all(),
            LetterOfGuaranteeCashCoverStatement::class => DB::table('letter_of_guarantee_cash_cover_statements')->where('letter_of_guarantee_issuance_id', $this->lg->id)
                ->where('type', LetterOfGuaranteeIssuance::FOR_CANCELLATION)->orderBy('id')->pluck('id')->all(),
            LetterOfGuaranteeStatement::class => DB::table('letter_of_guarantee_statements')->where('letter_of_guarantee_issuance_id', $this->lg->id)
                ->where('type', LetterOfGuaranteeIssuance::FOR_CANCELLATION)->orderBy('id')->pluck('id')->all(),
        ];
    }

    private function migration(array $rows): object
    {
        $migration = require base_path('database/migrations/2026_12_09_140000_remove_duplicate_lg_837_cancellation.php');
        $migration->companyId = $this->company->id;
        $migration->lgId = $this->lg->id;
        $migration->pairs = array_map(fn (array $ids) => [$ids[0], $ids[1]], $rows);

        return $migration;
    }

    private function lastBalance(string $table, string $column, int $value): float
    {
        return (float) DB::table($table)->where($column, $value)->orderByDesc('full_date')->orderByDesc('id')->value('end_balance');
    }

    private function bankBalance(): float
    {
        return $this->lastBalance('current_account_bank_statements', 'financial_institution_account_id', $this->account->id);
    }

    private function facilityBalance(): float
    {
        return $this->lastBalance('letter_of_guarantee_statements', 'financial_institution_id', $this->bankId);
    }

    private function cashCoverBalance(): float
    {
        return $this->lastBalance('letter_of_guarantee_cash_cover_statements', 'financial_institution_id', $this->bankId);
    }

    public function test_the_copies_go_and_the_balances_after_them_drop_once(): void
    {
        $this->cancel();
        $once = [$this->bankBalance(), $this->facilityBalance(), $this->cashCoverBalance()];
        DB::table('letter_of_guarantee_issuances')->where('id', $this->lg->id)->update(['status' => LetterOfGuaranteeIssuance::RUNNING]);
        $this->cancel();
        $rows = $this->rows();
        foreach ($rows as $ids) {
            $this->assertCount(2, $ids, 'setup: cancelled twice');
        }
        $this->assertEqualsWithDelta($once[0] + 30249.56, $this->bankBalance(), 0.001, 'setup: refunded twice');

        // A later movement on the account, so the cascade has a row to fix.
        $later = CurrentAccountBankStatement::create([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $this->account->id,
            'date' => '2026-11-25',
            'debit' => 0,
            'credit' => 4275,
        ]);

        $this->migration($rows)->up();

        $this->assertSame(array_map(fn (array $ids) => [$ids[0]], $rows), $this->rows());
        $this->assertEqualsWithDelta($once[0] - 4275, (float) $later->fresh()->end_balance, 0.001);
        $this->assertEqualsWithDelta($once[1], $this->facilityBalance(), 0.001);
        $this->assertEqualsWithDelta($once[2], $this->cashCoverBalance(), 0.001);
        $this->assertSame(LetterOfGuaranteeIssuance::CANCELLED, $this->lg->fresh()->status);
    }

    public function test_nothing_changes_when_a_copy_differs_from_its_original(): void
    {
        $this->cancelTwice();
        $rows = $this->rows();
        DB::table('letter_of_guarantee_statements')->where('id', $rows[LetterOfGuaranteeStatement::class][1])->update(['comment_en' => 'edited']);

        $this->migration($rows)->up();

        $this->assertSame($rows, $this->rows());
    }

    public function test_nothing_changes_when_one_copy_is_already_gone(): void
    {
        $this->cancelTwice();
        $rows = $this->rows();
        DB::table('current_account_bank_statements')->where('id', $rows[CurrentAccountBankStatement::class][1])->delete();

        $this->migration($rows)->up();

        $after = $this->rows();
        $this->assertCount(2, $after[LetterOfGuaranteeCashCoverStatement::class], 'all three go together or none does');
        $this->assertCount(2, $after[LetterOfGuaranteeStatement::class]);
    }

    public function test_nothing_changes_when_the_lg_is_running_again(): void
    {
        $this->cancelTwice();
        $rows = $this->rows();
        DB::table('letter_of_guarantee_issuances')->where('id', $this->lg->id)->update(['status' => LetterOfGuaranteeIssuance::RUNNING]);

        $this->migration($rows)->up();

        $this->assertSame($rows, $this->rows());
    }

    public function test_nothing_changes_when_the_rows_are_not_there(): void
    {
        $this->cancel();
        $rows = $this->rows();

        $this->migration(array_map(fn (array $ids) => [$ids[0], $ids[0] + 100000], $rows))->up();

        $this->assertSame($rows, $this->rows());
    }

    public function test_nothing_changes_when_a_third_identical_row_appeared(): void
    {
        $this->cancelTwice();
        DB::table('letter_of_guarantee_issuances')->where('id', $this->lg->id)->update(['status' => LetterOfGuaranteeIssuance::RUNNING]);
        $this->cancel();
        $rows = $this->rows();
        $this->assertCount(3, $rows[CurrentAccountBankStatement::class], 'setup: cancelled three times');

        $this->migration(array_map(fn (array $ids) => [$ids[0], $ids[1]], $rows))->up();

        $this->assertSame($rows, $this->rows());
    }

    /** The row count per LG stops this too; the test keeps both in place. */
    public function test_nothing_changes_when_a_copy_belongs_to_another_lg(): void
    {
        $this->cancelTwice();
        $rows = $this->rows();
        $other = $this->makeLg(['lg_code' => 'OTHER']);
        DB::table('letter_of_guarantee_cash_cover_statements')->where('id', $rows[LetterOfGuaranteeCashCoverStatement::class][1])
            ->update(['letter_of_guarantee_issuance_id' => $other->id]);

        $this->migration($rows)->up();

        $this->assertCount(2, DB::table('current_account_bank_statements')->whereIn('id', $rows[CurrentAccountBankStatement::class])->get());
        $this->assertCount(2, DB::table('letter_of_guarantee_statements')->whereIn('id', $rows[LetterOfGuaranteeStatement::class])->get());
        $this->assertCount(2, DB::table('letter_of_guarantee_cash_cover_statements')->whereIn('id', $rows[LetterOfGuaranteeCashCoverStatement::class])->get());
    }

    public function test_nothing_changes_when_the_lg_belongs_to_another_company(): void
    {
        $this->cancelTwice();
        $rows = $this->rows();
        $otherCompany = $this->makeCompany();
        DB::table('letter_of_guarantee_issuances')->where('id', $this->lg->id)->update(['company_id' => $otherCompany->id]);

        $this->migration($rows)->up();

        $this->assertSame($rows, $this->rows());
    }
}
