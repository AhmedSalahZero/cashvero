<?php

namespace Tests\Feature\BankStatements;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Current account interest keeps its piastres.
 *
 * The statement trigger started @interestAmount as the integer 0. MySQL fixes the type of a user
 * variable read inside a trigger the first time that trigger runs on a connection, so when that
 * first row had no row before it (no interest to work out), every later row on the same
 * connection was stored rounded to the pound.
 *
 * The rate itself was rounded too: divided by 100 into a decimal(5,2), 36.5% became 0.37.
 *
 * A fresh connection is used so the trigger runs there for the first time, whatever ran before.
 * At 36.5% a year (365 days): 100,050 × 36.5% × 10 / 365 = 1,000.50 (it came out 1,014).
 */
class CurrentAccountInterestPrecisionTest extends TestCase
{
    use DatabaseTransactions;

    private const FRESH = 'mysql_fresh_session';

    protected function tearDown(): void
    {
        DB::connection(self::FRESH)->rollBack();
        DB::purge(self::FRESH);

        parent::tearDown();
    }

    public function test_the_interest_of_a_later_row_keeps_its_piastres(): void
    {
        // Ids no real row uses; foreign keys are off on this connection only, so it does not wait
        // on rows the test's own (still open) transaction holds. Everything is rolled back.
        $companyId = 999999001;
        $accountId = 999999001;

        config(['database.connections.'.self::FRESH => config('database.connections.'.config('database.default'))]);
        $db = DB::connection(self::FRESH);
        $db->statement('SET FOREIGN_KEY_CHECKS = 0');
        $db->beginTransaction();

        $db->table('account_interests')->insert([
            'financial_institution_account_id' => $accountId,
            'start_date' => '1999-01-01',
            'interest_rate' => 36.5,
            'min_balance' => 0,
        ]);
        $row = fn (string $date, float $debit) => $db->table('current_account_bank_statements')->insertGetId([
            'company_id' => $companyId,
            'financial_institution_account_id' => $accountId,
            'money_received_id' => 0,
            'money_payment_id' => 0,
            'type' => 'incoming-transfer',
            'date' => $date,
            'full_date' => $date.' 10:00:00',
            'debit' => $debit,
            'credit' => 0,
        ]);

        $row('1999-01-01', 100050);
        $second = $row('1999-01-11', 10);

        $row = $db->table('current_account_bank_statements')->where('id', $second)->first();
        $this->assertEqualsWithDelta(0.365, (float) $row->interest_rate_annually, 0.000001);
        $this->assertEqualsWithDelta(1000.50, (float) $row->interest_amount, 0.001);
    }
}
