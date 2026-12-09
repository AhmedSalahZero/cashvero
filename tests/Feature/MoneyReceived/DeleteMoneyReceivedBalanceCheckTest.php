<?php

namespace Tests\Feature\MoneyReceived;

use App\Http\Controllers\MoneyReceivedController;
use App\Http\Requests\StoreMoneyReceivedRequest;
use App\Models\AccountType;
use App\Models\CleanOverdraft;
use App\Models\Company;
use App\Models\FinancialInstitution;
use App\Models\FinancialInstitutionAccount;
use App\Models\MoneyReceived;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOverdraftFacilities;
use Tests\TestCase;

/**
 * Company 148, 2026-12-09: a 500 Cash In Bank receipt could not be deleted although the account
 * held 1,169,012.25 that day. Pending payable cheques dated after today took the statement below
 * zero from 15-12 on, and the check read the whole future. The client's rule: only the days from
 * the receipt date up to today count.
 */
class DeleteMoneyReceivedBalanceCheckTest extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;
    use MakesOverdraftFacilities;

    private const REFUSED = 'This Money Received Can Not Be Deleted .. There Is No Enough Balance';

    private Company $company;

    private User $user;

    private FinancialInstitution $bank;

    private FinancialInstitutionAccount $account;

    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        // Just after midnight on purpose: Cairo is UTC+2, so in UTC it is still 08-12 and a
        // "today" taken in UTC would leave out the rows dated today.
        Carbon::setTestNow('2026-12-09 00:30:00');

        $this->company = $this->makeCompany();
        $this->bank = $this->bank($this->company);
        $this->account = $this->currentAccount($this->bank, 'EGP', ['account_number' => 'DEL-MR-'.uniqid()]);
        $this->user = $this->makeUser(['money_received.view', 'money_received.delete'], $this->company);
        $this->employee = (int) DB::table('partners')->insertGetId([
            'company_id' => $this->company->id, 'name' => 'Employee A', 'is_employee' => 1, 'is_customer' => 0, 'is_supplier' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_pending_payable_cheque_after_today_does_not_block_the_delete(): void
    {
        $this->receive(1000, '2026-12-01');
        $receipt = $this->receive(500, '2026-12-09');
        $this->payableChequeRow('2026-12-10', 5000);
        $this->assertEqualsWithDelta(-3500, $this->lastBankBalance(), 0.001, 'the cheque takes the account below zero tomorrow');

        $this->deleteReceipt($receipt)->assertSessionHasNoErrors();

        $this->assertNull(MoneyReceived::find($receipt));
        $this->assertEqualsWithDelta(-4000, $this->lastBankBalance(), 0.001);
    }

    public function test_the_delete_is_refused_when_today_would_go_below_zero(): void
    {
        $this->receive(1000, '2026-12-01');
        $receipt = $this->receive(500, '2026-12-08');
        $this->payableChequeRow('2026-12-09', 1200); // due today: 1,500 - 1,200 = 300 left, less than 500

        $this->deleteReceipt($receipt)->assertSessionHasErrors(['net_balance' => self::REFUSED]);

        $this->assertNotNull(MoneyReceived::find($receipt));
    }

    public function test_the_delete_is_refused_when_a_day_between_the_receipt_and_today_would_go_below_zero(): void
    {
        $receipt = $this->receive(500, '2026-12-04');
        $this->payableChequeRow('2026-12-06', 400); // 100 left on 06-12
        $this->receive(2000, '2026-12-08');         // 2,100 today

        $this->deleteReceipt($receipt)->assertSessionHasErrors(['net_balance' => self::REFUSED]);

        $this->assertNotNull(MoneyReceived::find($receipt));
    }

    public function test_an_overdraft_payment_after_today_does_not_block_the_delete(): void
    {
        $facility = $this->makeOverdraft(CleanOverdraft::class, $this->company, $this->bank->id, '2026-01-01', '2027-12-31');
        $accountNumber = DB::table('clean_overdrafts')->where('id', $facility)->value('account_number');
        $receipt = $this->receive(500, '2026-12-09', AccountType::CLEAN_OVERDRAFT, $accountNumber);
        // Tomorrow's payment uses more than the whole limit of 1,000,000.
        $this->movement(CleanOverdraft::class, $this->company->id, $facility, '2026-12-10', 0, 1000600);
        $this->assertLessThan(0, (float) DB::table('clean_overdraft_bank_statements')->where('clean_overdraft_id', $facility)->min('room'));

        $this->deleteReceipt($receipt)->assertSessionHasNoErrors();

        $this->assertNull(MoneyReceived::find($receipt));
    }

    /** The screen refuses safe movements dated after today, so this row is put in by hand. */
    public function test_a_safe_movement_after_today_does_not_block_the_delete(): void
    {
        $receipt = $this->receive(500, '2026-12-09', null, null, MoneyReceived::CASH_IN_SAFE);
        $branchId = MoneyReceived::find($receipt)->getCashInSafeReceivingBranchId();
        DB::table('cash_in_safe_statements')->insert([
            'company_id' => $this->company->id, 'branch_id' => $branchId, 'currency' => 'EGP',
            'date' => '2026-12-10', 'full_date' => '2026-12-10 10:00:00', 'debit' => 0, 'credit' => 2000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertLessThan(0, (float) DB::table('cash_in_safe_statements')->where('branch_id', $branchId)->min('end_balance'));

        $this->deleteReceipt($receipt)->assertSessionHasNoErrors();

        $this->assertNull(MoneyReceived::find($receipt));
    }

    public function test_a_safe_delete_is_refused_when_today_would_go_below_zero(): void
    {
        $receipt = $this->receive(500, '2026-12-08', null, null, MoneyReceived::CASH_IN_SAFE);
        $branchId = MoneyReceived::find($receipt)->getCashInSafeReceivingBranchId();
        DB::table('cash_in_safe_statements')->insert([
            'company_id' => $this->company->id, 'branch_id' => $branchId, 'currency' => 'EGP',
            'date' => '2026-12-09', 'full_date' => '2026-12-09 00:10:00', 'debit' => 0, 'credit' => 400,
            'created_at' => now(), 'updated_at' => now(),
        ]); // 100 left today, less than 500

        $this->deleteReceipt($receipt)->assertSessionHasErrors(['net_balance' => self::REFUSED]);

        $this->assertNotNull(MoneyReceived::find($receipt));
    }

    private function deleteReceipt(int $id): \Illuminate\Testing\TestResponse
    {
        return $this->from('/')->delete(route('delete.money.receive', ['company' => $this->company->id, 'moneyReceived' => $id]));
    }

    /** Saves a receipt from an employee the way the screen does. */
    private function receive(float $amount, string $date, ?string $accountType = null, ?string $accountNumber = null, string $type = MoneyReceived::CASH_IN_BANK): int
    {
        $data = [
            'receiving_date' => $date,
            'partner_type' => 'is_employee',
            'customer_id' => $this->employee,
            'currency' => 'EGP',
            'receiving_currency' => 'EGP',
            'type' => $type,
            'transaction_type' => 'refund-custody',
            'received_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $amount],
            'settlements' => [],
            'unapplied_amount' => 0,
            'sales_orders_amounts' => [],
        ];
        if ($type === MoneyReceived::CASH_IN_SAFE) {
            $data['receiving_branch_id'] = 'Main Safe';
        } else {
            $data['receiving_bank_id'] = [$type => $this->bank->id];
            $data['account_type'] = [$type => $this->accountTypeId($accountType ?? AccountType::CURRENT_ACCOUNT)];
            $data['account_number'] = [$type => $accountNumber ?? $this->account->account_number];
        }
        $request = StoreMoneyReceivedRequest::create('/en/'.$this->company->id.'/money-received/create', 'POST', $data);
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);

        $receipt = app(MoneyReceivedController::class)->store($this->company, $request, true);
        $this->app->instance('request', Request::create('/'));

        return $receipt->id;
    }

    /** A pending payable cheque's row: dated on its due date and counted in the balance (is_active = 1). */
    private function payableChequeRow(string $dueDate, float $amount): void
    {
        DB::table('current_account_bank_statements')->insert([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $this->account->id,
            'money_received_id' => 0,
            'money_payment_id' => 0,
            'is_active' => 1,
            'is_credit' => 1,
            'date' => $dueDate,
            'full_date' => $dueDate.' 00:01:00',
            'debit' => 0,
            'credit' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function lastBankBalance(): float
    {
        return (float) DB::table('current_account_bank_statements')
            ->where('financial_institution_account_id', $this->account->id)
            ->where('is_active', 1)
            ->orderByDesc('full_date')->orderByDesc('id')
            ->value('end_balance');
    }
}
