<?php

namespace Tests\Feature\BankStatements;

use App\Models\CleanOverdraft;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOverdraftFacilities;
use Tests\TestCase;

/**
 * Company 148, clean overdraft 61, 2026-11-01: row 599 was saved a month after row 600 but took a
 * deleted row's id, so the trigger worked it out before 600 while the statement page shows it
 * after 600 (one second later). The page then showed three rows in a row that do not start where
 * the row above them ended. The migration moves 599 one second before 600; no balance changes.
 *
 * Figures from the 2026-12-06 copy of the production data.
 */
class FixOrderOfCleanOverdraftRows599And600Test extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;
    use MakesOverdraftFacilities;

    private const TABLE = 'clean_overdraft_bank_statements';

    protected function setUp(): void
    {
        parent::setUp();

        // The rows must carry the real ids, company and facility; foreign keys are off on this
        // connection for the test only and everything is rolled back.
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table(self::TABLE)->whereIn('id', [599, 600])->delete();
        DB::table(self::TABLE)->where('clean_overdraft_id', 61)->delete();
        DB::table('clean_overdrafts')->where('id', 61)->delete();
        DB::table('clean_overdraft_rates')->where('clean_overdraft_id', 61)->delete();

        $company = $this->makeCompany();
        $facilityId = $this->makeOverdraft(CleanOverdraft::class, $company, $this->bank($company)->id, '2026-10-01', '2026-12-31');
        DB::table('clean_overdrafts')->where('id', $facilityId)->update(['id' => 61, 'company_id' => 148]);
        DB::table('clean_overdraft_rates')->where('clean_overdraft_id', $facilityId)->update(['clean_overdraft_id' => 61, 'company_id' => 148]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');

        parent::tearDown();
    }

    public function test_row_599_moves_before_row_600_and_the_page_balances_follow_on(): void
    {
        $this->row(null, '2026-10-31', '2026-10-31 12:53:36', 0, 11555354.05);
        $this->row(599, '2026-11-01', '2026-11-01 20:12:46', 0, 15000.70);
        $this->row(600, '2026-11-01', '2026-11-01 20:12:45', 278600, 0);
        $this->row(null, '2026-11-03', '2026-11-03 12:24:29', 6447000, 0);
        $before = $this->balances();
        $this->assertFalse($this->pageBalancesFollowOn(), 'the page order is broken before the fix');

        $this->migration()->up();

        $this->assertSame('2026-11-01 20:12:44', $this->fullDate(599));
        $this->assertSame('2026-11-01 20:12:45', $this->fullDate(600));
        $this->assertEquals($before, $this->balances(), 'no stored balance changes');
        $this->assertTrue($this->pageBalancesFollowOn());
        $this->assertEqualsWithDelta(-11570354.75, (float) DB::table(self::TABLE)->where('id', 599)->value('end_balance'), 0.001);
        $this->assertEqualsWithDelta(-11291754.75, (float) DB::table(self::TABLE)->where('id', 600)->value('end_balance'), 0.001);

        $this->migration()->up();
        $this->assertSame('2026-11-01 20:12:44', $this->fullDate(599), 'running it twice changes nothing');
    }

    /** If 599 was edited before the deploy (another time or amount), it is left as it is. */
    public function test_a_row_599_that_changed_since_the_copy_is_left_alone(): void
    {
        $this->row(null, '2026-10-31', '2026-10-31 12:53:36', 0, 11555354.05);
        $this->row(599, '2026-11-01', '2026-11-01 20:12:46', 0, 16000);
        $this->row(600, '2026-11-01', '2026-11-01 20:12:45', 278600, 0);

        $this->migration()->up();

        $this->assertSame('2026-11-01 20:12:46', $this->fullDate(599));
    }

    /** If 600 was edited before the deploy, 599 no longer needs to sit before it, so it is left alone. */
    public function test_nothing_moves_when_row_600_changed_since_the_copy(): void
    {
        $this->row(null, '2026-10-31', '2026-10-31 12:53:36', 0, 11555354.05);
        $this->row(599, '2026-11-01', '2026-11-01 20:12:46', 0, 15000.70);
        $this->row(600, '2026-11-01', '2026-11-01 20:12:45', 278000, 0);

        $this->migration()->up();

        $this->assertSame('2026-11-01 20:12:46', $this->fullDate(599));
    }

    private function row(?int $id, string $date, string $fullDate, float $debit, float $credit): void
    {
        DB::table(self::TABLE)->insert(array_filter([
            'id' => $id,
            'company_id' => 148,
            'clean_overdraft_id' => 61,
            'money_received_id' => 0,
            'type' => 'money-transfer',
            'date' => $date,
            'full_date' => $fullDate,
            'limit' => 20000000,
            'debit' => $debit,
            'credit' => $credit,
        ], fn ($value) => $value !== null));
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_06_150000_fix_order_of_clean_overdraft_rows_599_and_600.php');
    }

    private function fullDate(int $id): string
    {
        return (string) DB::table(self::TABLE)->where('id', $id)->value('full_date');
    }

    private function balances(): array
    {
        return DB::table(self::TABLE)->where('clean_overdraft_id', 61)->orderBy('id')
            ->get(['id', 'beginning_balance', 'end_balance'])->map(fn ($row) => (array) $row)->all();
    }

    /** Read the way the statement page reads it (by full_date): every row starts where the one above ended. */
    private function pageBalancesFollowOn(): bool
    {
        $previousEnd = null;
        foreach (DB::table(self::TABLE)->where('clean_overdraft_id', 61)->orderBy('full_date')->orderBy('id')->get() as $row) {
            if ($previousEnd !== null && abs($previousEnd - (float) $row->beginning_balance) > 0.001) {
                return false;
            }
            $previousEnd = (float) $row->end_balance;
        }

        return true;
    }
}
