<?php

namespace Tests\Feature\MoneyReceived;

use App\Http\Controllers\MoneyReceivedController;
use App\Http\Requests\StoreMoneyReceivedRequest;
use App\Models\AccountType;
use App\Models\Company;
use App\Models\FinancialInstitution;
use App\Models\FinancialInstitutionAccount;
use App\Models\MoneyReceived;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesBanks;
use Tests\TestCase;

/**
 * Company 148, 2026-12-09: Save was pressed 12 times on one Cash In Bank receipt, so
 * MR/CIB/2026/11/00007 got 11 copies (00008..00018). The migration deletes the copies the way the
 * screen does and moves the later receipts down to the freed numbers (00019 becomes 00008).
 *
 * The receipts here are saved through MoneyReceivedController::store, as the screen saves them,
 * so the bank rows, the employee statement and the serials are the app's own. The migration's
 * company, ids and serials are pointed at this test's rows; the real ones are checked by running
 * the migration on a copy of the production data.
 */
class RemoveDuplicateMoneyReceivedMigrationTest extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;

    private Company $company;

    private User $user;

    private FinancialInstitution $bank;

    private FinancialInstitutionAccount $account;

    private int $employee;

    private int $otherEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = $this->makeCompany();
        $this->bank = $this->bank($this->company);
        $this->account = $this->currentAccount($this->bank, 'EGP');
        $this->user = $this->makeUser([], $this->company);
        $this->employee = $this->employee('Employee A');
        $this->otherEmployee = $this->employee('Employee B');
        $this->actingAs($this->user);

        // The six receipts of the year saved before this one.
        DB::table('serial_sequences')->insert([
            'company_id' => $this->company->id, 'prefix' => 'MR/CIB', 'year' => 2026, 'last_number' => 6,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_copies_go_and_the_next_receipt_takes_their_first_number(): void
    {
        $ids = $this->savedTwelveTimes();
        $later = $this->receive($this->otherEmployee, 1000, '2026-11-30', 'رد جزء من عهدة');
        $this->assertSame('MR/CIB/2026/11/00019', $this->serial($later));
        $this->assertEqualsWithDelta(19000, $this->bankEndBalance(), 0.001, 'before: 12 × 1,500 + 1,000');
        $this->assertEqualsWithDelta(-18000, $this->employeeEndBalance($this->employee), 0.001);

        $this->migration($ids)->up();

        $this->assertSame([$ids[0], $later], MoneyReceived::query()->where('company_id', $this->company->id)->orderBy('id')->pluck('id')->all());
        $this->assertSame('MR/CIB/2026/11/00007', $this->serial($ids[0]));
        $this->assertSame('MR/CIB/2026/11/00008', $this->serial($later));
        $this->assertSame(8, $this->counter());

        // Every row the copies made is gone, and the balances after them were worked out again.
        $copies = array_slice($ids, 1);
        $this->assertSame(0, DB::table('cash_in_banks')->whereIn('money_received_id', $copies)->count());
        $this->assertSame(0, DB::table('current_account_bank_statements')->whereIn('money_received_id', $copies)->count());
        $this->assertSame(0, DB::table('employee_statements')->whereIn('money_received_id', $copies)->count());
        $this->assertEqualsWithDelta(2500, $this->bankEndBalance(), 0.001);
        $this->assertBankRowsFollowOn();
        $this->assertEqualsWithDelta(-1500, $this->employeeEndBalance($this->employee), 0.001);
        $this->assertEqualsWithDelta(-1000, $this->employeeEndBalance($this->otherEmployee), 0.001);

        // The audit log keeps the original and the later receipt, under its new number, and nothing of the copies.
        $this->assertSame(0, DB::table('record_activities')->where('subject_type', MoneyReceived::class)->whereIn('subject_id', $copies)->count());
        $this->assertSame(['MR/CIB/2026/11/00007'], $this->activitySerials($ids[0]));
        $this->assertSame(['MR/CIB/2026/11/00008'], $this->activitySerials($later));

        $next = $this->receive($this->otherEmployee, 200, '2026-12-01', 'receipt after the fix');
        $this->assertSame('MR/CIB/2026/12/00009', $this->serial($next));

        $this->migration($ids)->up();
        $this->assertSame('MR/CIB/2026/11/00008', $this->serial($later), 'running it again changes nothing');
        $this->assertSame('MR/CIB/2026/12/00009', $this->serial($next));
        $this->assertSame(9, $this->counter());
    }

    /** The month sits before the number in a serial: /11/00021 must not be moved before /12/00020. */
    public function test_later_receipts_move_down_in_the_order_of_their_numbers(): void
    {
        $ids = $this->savedTwelveTimes();
        $december = $this->receive($this->otherEmployee, 1000, '2026-12-02', 'december');
        $november = $this->receive($this->otherEmployee, 1000, '2026-11-30', 'november');
        $this->assertSame('MR/CIB/2026/12/00019', $this->serial($december));
        $this->assertSame('MR/CIB/2026/11/00020', $this->serial($november));

        $this->migration($ids)->up();

        $this->assertSame('MR/CIB/2026/12/00008', $this->serial($december));
        $this->assertSame('MR/CIB/2026/11/00009', $this->serial($november));
        $this->assertSame(9, $this->counter());
    }

    /** The copies were deleted from the screen before the deploy: only the numbers are given back. */
    public function test_numbers_are_given_back_when_the_copies_were_already_deleted(): void
    {
        $ids = $this->savedTwelveTimes();
        $later = $this->receive($this->otherEmployee, 1000, '2026-11-30', 'رد جزء من عهدة');
        foreach (array_slice($ids, 1) as $id) {
            MoneyReceived::find($id)->delete();
        }

        $this->migration($ids)->up();

        $this->assertSame('MR/CIB/2026/11/00008', $this->serial($later));
        $this->assertSame(8, $this->counter());
    }

    public function test_without_later_receipts_the_counter_goes_back_to_the_original(): void
    {
        $ids = $this->savedTwelveTimes();

        $this->migration($ids)->up();

        $this->assertSame(7, $this->counter());
        $this->assertSame('MR/CIB/2026/11/00008', $this->serial($this->receive($this->otherEmployee, 50, '2026-11-30', 'next')));
    }

    #[DataProvider('changedCopies')]
    public function test_nothing_changes_when_a_copy_is_not_the_same_as_the_original(callable $change): void
    {
        $ids = $this->savedTwelveTimes();
        $later = $this->receive($this->otherEmployee, 1000, '2026-11-30', 'رد جزء من عهدة');
        $change($ids[5]);
        $bankBefore = $this->bankEndBalance();

        $this->migration($ids)->up();

        $this->assertSame(13, MoneyReceived::query()->where('company_id', $this->company->id)->count());
        $this->assertSame('MR/CIB/2026/11/00019', $this->serial($later));
        $this->assertSame(19, $this->counter());
        $this->assertEqualsWithDelta($bankBefore, $this->bankEndBalance(), 0.001);
    }

    public static function changedCopies(): array
    {
        return [
            'another amount' => [fn (int $id) => DB::table('money_received')->where('id', $id)->update(['received_amount' => 1600])],
            'another partner' => [fn (int $id) => DB::table('money_received')->where('id', $id)->update(['partner_id' => DB::table('money_received')->max('partner_id') + 1])],
            'reviewed' => [fn (int $id) => DB::table('money_received')->where('id', $id)->update(['is_reviewed' => 1])],
            'sent to Odoo' => [fn (int $id) => DB::table('money_received')->where('id', $id)->update(['odoo_id' => 991])],
            'another account' => [fn (int $id) => DB::table('cash_in_banks')->where('money_received_id', $id)->update(['account_number' => 'OTHER'])],
            'settles an invoice' => [fn (int $id) => DB::table('settlements')->insert(['money_received_id' => $id, 'company_id' => MoneyReceived::find($id)->company_id, 'settlement_amount' => 1500])],
        ];
    }

    public function test_a_database_without_these_receipts_is_left_alone(): void
    {
        $id = $this->receive($this->employee, 1500, '2026-11-26', 'رد جزء من العهدة');
        $before = DB::table('money_received')->where('id', $id)->first();

        (require $this->migrationFile())->up();

        $this->assertEquals($before, DB::table('money_received')->where('id', $id)->first());
        $this->assertSame(7, $this->counter());
    }

    /** The first one is the original. @return int[] */
    private function savedTwelveTimes(): array
    {
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $ids[] = $this->receive($this->employee, 1500, '2026-11-26', 'رد جزء من العهدة');
        }
        $this->assertSame('MR/CIB/2026/11/00007', $this->serial($ids[0]));
        $this->assertSame('MR/CIB/2026/11/00018', $this->serial($ids[11]));

        return $ids;
    }

    /** Saves a Cash In Bank receipt from an employee the way the screen does. */
    private function receive(int $employee, float $amount, string $date, string $comment): int
    {
        $type = MoneyReceived::CASH_IN_BANK;
        $request = StoreMoneyReceivedRequest::create('/en/'.$this->company->id.'/money-received/create', 'POST', [
            'receiving_date' => $date,
            'partner_type' => 'is_employee',
            'customer_id' => $employee,
            'currency' => 'EGP',
            'receiving_currency' => 'EGP',
            'type' => $type,
            'transaction_type' => 'refund-custody',
            'user_comment' => $comment,
            'received_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $amount],
            'receiving_bank_id' => [$type => $this->bank->id],
            'account_type' => [$type => $this->accountTypeId(AccountType::CURRENT_ACCOUNT)],
            'account_number' => [$type => $this->account->account_number],
            'settlements' => [],
            'unapplied_amount' => 0,
            'sales_orders_amounts' => [],
        ]);
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);

        $receipt = app(MoneyReceivedController::class)->store($this->company, $request, true);
        $this->app->instance('request', Request::create('/'));

        return $receipt->id;
    }

    /** @param int[] $ids the original first, then its copies */
    private function migration(array $ids): object
    {
        $migration = require $this->migrationFile();
        $migration->companyId = $this->company->id;
        $migration->originalSerial = $this->serial($ids[0]);
        $migration->copies = [];
        foreach (array_slice($ids, 1) as $n => $id) {
            $migration->copies[$id] = sprintf('MR/CIB/2026/11/%05d', 8 + $n);
        }

        return $migration;
    }

    private function migrationFile(): string
    {
        return database_path('migrations/2026_12_09_120000_remove_duplicate_money_received_00008_to_00018.php');
    }

    private function employee(string $name): int
    {
        return (int) DB::table('partners')->insertGetId([
            'company_id' => $this->company->id, 'name' => $name, 'is_employee' => 1, 'is_customer' => 0, 'is_supplier' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function serial(int $id): ?string
    {
        return DB::table('money_received')->where('id', $id)->value('serial');
    }

    private function counter(): int
    {
        return (int) DB::table('serial_sequences')->where('company_id', $this->company->id)->where('prefix', 'MR/CIB')->where('year', 2026)->value('last_number');
    }

    private function bankRows(): \Illuminate\Support\Collection
    {
        return DB::table('current_account_bank_statements')
            ->where('financial_institution_account_id', $this->account->id)
            ->where('is_active', 1)
            ->orderBy('full_date')->orderBy('id')
            ->get(['id', 'debit', 'credit', 'end_balance']);
    }

    private function bankEndBalance(): float
    {
        return (float) $this->bankRows()->last()->end_balance;
    }

    /** Each row starts where the row before it ended (a second way of reading the balance). */
    private function assertBankRowsFollowOn(): void
    {
        $running = 0.0;
        foreach ($this->bankRows() as $row) {
            $running += (float) $row->debit - (float) $row->credit;
            $this->assertEqualsWithDelta($running, (float) $row->end_balance, 0.001, 'bank row '.$row->id);
        }
    }

    private function employeeEndBalance(int $employee): float
    {
        return (float) DB::table('employee_statements')->where('partner_id', $employee)
            ->orderByDesc('full_date')->orderByDesc('id')->value('end_balance');
    }

    /** @return string[] */
    private function activitySerials(int $id): array
    {
        return DB::table('record_activities')->where('subject_type', MoneyReceived::class)->where('subject_id', $id)
            ->pluck('subject_serial')->unique()->values()->all();
    }
}
