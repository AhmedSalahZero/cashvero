<?php

namespace Tests\Feature\DemoCompany;

use App\Services\DemoCompany\DemoCompanyBuilder;
use App\Services\DemoCompany\DemoScale;
use Illuminate\Support\Facades\DB;

/**
 * The whole demo build at the small scale, then: every type and status a screen can show has at
 * least one row in the demo company. The list of what is checked is read from the model
 * constants where they exist, so a new type added later fails here until the demo makes one.
 * All missing cases are reported together.
 */
class DemoCompanyBuildTest extends DemoCompanyTestCase
{
    private int $companyId;

    /** @var string[] */
    private array $missing = [];

    public function test_the_whole_demo_builds_with_every_case(): void
    {
        $this->makeOwner();
        $otherRowsBefore = $this->rowsOfOtherCompanies($this->aCompanyWithData());

        $result = app(DemoCompanyBuilder::class)->build(DemoScale::small());
        $this->assertSame('created', $result->status);
        $this->companyId = $result->companyId;
        $this->assertSame($otherRowsBefore, $this->rowsOfOtherCompanies(), 'The demo build changed rows of another company.');
        $this->assertTrue(DB::table('invoice_deductions as demo')->join('invoice_deductions as client', 'client.invoice_id', '=', 'demo.invoice_id')
            ->where('demo.company_id', $this->companyId)->whereIn('demo.invoice_type', ['CustomerInvoice', 'SupplierInvoice'])
            ->where('client.invoice_type', 'ClientRecord')->exists(), 'No demo invoice with deductions shares its id with a client row, so the check above proves nothing.');
        fwrite(STDERR, sprintf("\n[demo] %d forms in %.1f s\n", $result->requests, $result->seconds));

        $this->checkEveryClaimedRouteWasSent($result->sentRoutes);
        $this->checkBanks();
        $this->checkDeposits();
        $this->checkOverdrafts();
        $this->checkContracts();
        $this->checkLoans();
        $this->checkTradeFacilities();
        $this->checkOpeningBalances();
        $this->checkInvoices();
        $this->checkFactoring();
        $this->checkLetterOfGuarantees();
        $this->checkLetterOfCredits();
        $this->checkCollections();
        $this->checkPayments();
        $this->checkExpenses();
        $this->checkTransfers();
        $this->checkSettlements();
        $this->checkNoNegativeBalance();
        $this->checkDataAudit();
        $this->checkTheStoryAddsUp();

        $this->assertSame([], $this->missing, "The demo company is missing:\n".implode("\n", $this->missing));

        $this->checkFreshWipesTheWholeDemo($otherRowsBefore);
    }

    /** `--fresh` on a demo with a year of movements leaves no row of it anywhere, and other companies as they were. */
    private function checkFreshWipesTheWholeDemo(array $otherRowsBefore): void
    {
        $old = $this->companyId;

        $result = app(DemoCompanyBuilder::class)->onlySteps([])->build(DemoScale::small(), fresh: true);

        $this->assertNotSame($old, $result->companyId);
        $left = [];
        foreach (DB::select("SELECT c.table_name AS name FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name WHERE c.table_schema = ? AND c.column_name = 'company_id' AND t.table_type = 'BASE TABLE'", [DB::getDatabaseName()]) as $table) {
            $count = DB::table($table->name)->where('company_id', $old)->count();
            if ($count > 0) {
                $left[] = "{$table->name}: {$count}";
            }
        }
        $this->assertSame([], $left, 'Rows of the wiped demo company are left.');
        $this->assertSame($otherRowsBefore, $this->rowsOfOtherCompanies(), '--fresh changed rows of another company.');
    }

    /** A real company next to the demo one: banks, accounts, an overdraft, a deposit, partners, invoices and money in. */
    private function aCompanyWithData(): void
    {
        $company = $this->makeCompany(['name' => ['en' => 'Client Co', 'ar' => 'Client Co']]);
        $bank = \Database\Factories\FinancialInstitutionFactory::new()->forCompany($company)->create();
        $account = \Database\Factories\FinancialInstitutionAccountFactory::new()->at($bank)->create();
        \Database\Factories\CleanOverdraftFactory::new()->at($bank)->create();
        \Database\Factories\TimeOfDepositFactory::new()->forCompany($company)->at($bank)->maturingInto($account)->create();
        $customer = \Database\Factories\PartnerFactory::new()->customer()->create(['company_id' => $company->id]);
        \Database\Factories\CustomerInvoiceFactory::new()->forCompany($company)->forCustomer($customer)->create(['invoice_amount' => 50000, 'vat_amount' => 7000]);
        \Database\Factories\SupplierInvoiceFactory::new()->forCompany($company)->create();
        \Database\Factories\MoneyReceivedFactory::new()->forCompany($company)->from($customer)->cashInSafe()->create();

        // Customer and supplier invoices count their ids apart, and invoice_deductions tells their rows
        // apart only by invoice_type. Client rows sit on every id the demo's invoices of either kind
        // will get, so a demo deductions edit that deleted rows by id alone would show in the hash
        // below. Their invoice_type is neither model's, so no screen reads them as a deduction of a
        // demo invoice.
        $deductionId = DB::table('deductions')->insertGetId(['company_id' => $company->id, 'name' => 'Client deduction', 'created_at' => now(), 'updated_at' => now()]);
        $first = min((int) DB::table('customer_invoices')->max('id'), (int) DB::table('supplier_invoices')->max('id')) + 1;
        DB::table('invoice_deductions')->insert(array_map(fn ($invoiceId) => [
            'invoice_id' => $invoiceId, 'invoice_type' => 'ClientRecord', 'deduction_id' => $deductionId, 'amount' => 10,
            'date' => now()->format('Y-m-d'), 'company_id' => $company->id, 'created_at' => now(), 'updated_at' => now(),
        ], range($first, $first + 1200)));
    }

    /**
     * Every row of every company except the demo one, in every table with a company_id, as a hash
     * per table: a row added, removed or changed anywhere shows.
     *
     * @return array<string, string>
     */
    private function rowsOfOtherCompanies(): array
    {
        $database = DB::getDatabaseName();
        $tables = collect(DB::select("SELECT table_name AS name FROM information_schema.columns WHERE table_schema = ? AND column_name = 'company_id'", [$database]))->pluck('name')
            ->filter(fn ($table) => DB::selectOne('SELECT table_type AS type FROM information_schema.tables WHERE table_schema = ? AND table_name = ?', [$database, $table])?->type === 'BASE TABLE');
        $demo = DB::table('companies')->where('name->en', DemoCompanyBuilder::COMPANY_NAME)->pluck('id')->all();
        $hashes = [];
        foreach ($tables->sort() as $table) {
            $rows = DB::table($table)->whereNotNull('company_id')->whereNotIn('company_id', $demo ?: [0])->get()->map(fn ($row) => (array) $row)->sortBy(fn ($row) => json_encode($row))->values();
            if ($rows->isNotEmpty()) {
                $hashes[$table] = $rows->count().':'.md5(json_encode($rows));
            }
        }

        return $hashes;
    }

    /** A step's covers() is what the route coverage test trusts: each claim must really be sent. */
    private function checkEveryClaimedRouteWasSent(array $sentRoutes): void
    {
        foreach (\App\Services\DemoCompany\DemoSteps::ORDER as $class) {
            foreach (app($class)->covers() as $route) {
                if (! isset($sentRoutes[$route])) {
                    $this->missing[] = "{$route}: claimed by ".class_basename($class).' but never sent';
                }
            }
        }
    }

    private function checkOverdrafts(): void
    {
        foreach (['clean_overdraft', 'fully_secured_overdraft', 'overdraft_against_commercial_paper', 'overdraft_against_assignment_of_contract'] as $kind) {
            $this->expectRows("{$kind}s", DB::table("{$kind}s")->where('company_id', $this->companyId)->count());
            $this->expectRows("{$kind} rate changes", DB::table("{$kind}_rates")->where('company_id', $this->companyId)->count(), 2);
            $this->expectRows("{$kind} renewals", DB::table("{$kind}_terms_histories")->where('company_id', $this->companyId)->count(), 2);
        }
    }

    private function checkContracts(): void
    {
        $contracts = DB::table('contracts')->where('company_id', $this->companyId);
        $this->expectValues('contract statuses', (clone $contracts)->distinct()->pluck('status')->all(), [\App\Models\Contract::RUNNING, \App\Models\Contract::RUNNING_AND_AGAINST, \App\Models\Contract::FINISHED]);
        $this->expectValues('contract sides', (clone $contracts)->distinct()->pluck('model_type')->all(), ['Customer', 'Supplier']);
        $this->expectRows('monthly-executed contracts', (clone $contracts)->where('is_monthly_executed', 1)->count());
        $this->expectRows('sales orders', DB::table('sales_orders')->where('company_id', $this->companyId)->count(), 2);
        $this->expectRows('purchase orders', DB::table('purchase_orders')->where('company_id', $this->companyId)->count(), 2);
        $this->expectRows('contracts assigned to an overdraft', DB::table('lending_information_against_assignment_of_contracts')->where('company_id', $this->companyId)->count());
    }

    private function checkLoans(): void
    {
        $loans = DB::table('medium_term_loans')->where('company_id', $this->companyId);
        $this->expectValues('loan statuses', (clone $loans)->distinct()->pluck('status')->all(), [\App\Models\MediumTermLoan::RUNNING, \App\Models\MediumTermLoan::EARLY_SETTLED]);
        $this->expectValues('loan consumption', (clone $loans)->distinct()->pluck('consumption_status')->all(), [\App\Models\MediumTermLoan::CONSUMPTION_EXISTING, \App\Models\MediumTermLoan::CONSUMPTION_NEW]);
        $this->expectValues('loan installment intervals', (clone $loans)->distinct()->pluck('installment_payment_interval')->all(), ['monthly', 'quarterly']);
        $this->expectRows('loan installments paid', DB::table('loan_schedule_settlements')->where('company_id', $this->companyId)->count(), 2);
        $this->expectRows('loan installments still to pay', DB::table('loan_schedules')->where('company_id', $this->companyId)->where('remaining', '>', 0)->count());
        $this->expectRows('loan installments past due', DB::table('loan_schedules')->where('company_id', $this->companyId)->where('status', 'past_due')->count());
        $this->expectRows('early settlements', DB::table('medium_term_loan_early_settlements')->where('company_id', $this->companyId)->count());
        $this->expectRows('leasing contracts', DB::table('leasing_contracts')->where('company_id', $this->companyId)->count(), 3);
        $this->expectRows('leasing cheques paid', DB::table('contract_loan_schedule_settlements')->where('company_id', $this->companyId)->count(), 2);
        $this->expectRows('leasing cheques to come', DB::table('contract_loan_schedules')->where('company_id', $this->companyId)->where('date', '>', now()->format('Y-m-d'))->count());
    }

    private function checkTradeFacilities(): void
    {
        $count = fn (string $table) => DB::table($table)->where('company_id', $this->companyId)->count();
        $this->expectRows('LG facilities', $count('letter_of_guarantee_facilities'), 3);
        $this->expectRows('LG facility terms (one per LG type per facility)', $count('letter_of_guarantee_facility_term_and_conditions'), 3 * count(\App\Enums\LgTypes::getAll()));
        $this->expectRows('LG facility renewals', $count('letter_of_guarantee_facility_terms_histories'), 2);
        $this->expectValues('LC facility types', DB::table('letter_of_credit_facilities')->where('company_id', $this->companyId)->distinct()->pluck('type')->all(), array_keys(\App\Models\LetterOfCreditFacility::getTypes()));
        $this->expectRows('LC facility terms (one per LC type per facility)', $count('letter_of_credit_facility_term_and_conditions'), 2 * count(\App\Enums\LcTypes::getAll()));
        $this->expectRows('LC facility renewals', $count('letter_of_credit_facility_terms_histories'), 2);
        $this->expectValues('factoring recourse types', DB::table('factoring_contracts')->where('company_id', $this->companyId)->distinct()->pluck('recourse_type')->all(), [\App\Models\FactoringContract::WITH_RECOURSE, \App\Models\FactoringContract::WITHOUT_RECOURSE]);
        $this->expectRows('factoring contract renewals', $count('factoring_contract_terms_histories'), 2);
    }

    private function checkOpeningBalances(): void
    {
        $id = $this->companyId;
        $this->expectRows('opening cash in safes', DB::table('cash_in_safe_statements')->where('company_id', $id)->whereNotNull('opening_balance_id')->count(), 3);
        $this->expectValues('opening cheque statuses', DB::table('cheques')->join('money_received', 'money_received.id', '=', 'cheques.money_received_id')->where('money_received.company_id', $id)->whereNotNull('money_received.opening_balance_id')->distinct()->pluck('cheques.status')->all(), [\App\Models\Cheque::IN_SAFE, \App\Models\Cheque::UNDER_COLLECTION]);
        $this->expectRows('opening payable cheques', DB::table('money_payments')->where('company_id', $id)->whereNotNull('opening_balance_id')->count(), 4);
        $this->expectRows('opening customer invoices', DB::table('customer_invoices')->where('company_id', $id)->whereNotNull('opening_balance_id')->count(), 6);
        $this->expectRows('opening supplier invoices', DB::table('supplier_invoices')->where('company_id', $id)->whereNotNull('opening_balance_id')->count(), 6);
        $this->expectValues('opening invoice currencies', DB::table('customer_invoices')->where('company_id', $id)->whereNotNull('opening_balance_id')->distinct()->pluck('currency')->all(), ['EGP', 'USD', 'EURO']);
        $this->expectValues('opening customer advance types', DB::table('money_received')->where('company_id', $id)->whereNotNull('advanced_opening_balance_id')->distinct()->pluck('down_payment_type')->all(), [\App\Models\MoneyReceived::DOWN_PAYMENT_OVER_CONTRACT, \App\Models\MoneyReceived::DOWN_PAYMENT_GENERAL]);
        $this->expectValues('opening supplier advance types', DB::table('money_payments')->where('company_id', $id)->whereNotNull('advanced_opening_balance_id')->distinct()->pluck('down_payment_type')->all(), [\App\Models\MoneyPayment::DOWN_PAYMENT_OVER_CONTRACT, \App\Models\MoneyPayment::DOWN_PAYMENT_GENERAL]);
        $this->expectValues('other dues partner types', DB::table('other_dues')->where('company_id', $id)->distinct()->pluck('partner_type')->all(), array_keys(\App\Http\Controllers\OtherDuesController::PARTNER_TYPES));
        $this->expectValues('other dues directions', DB::table('other_dues')->where('company_id', $id)->distinct()->pluck('direction')->all(), [\App\Models\OtherDue::DUE_FROM, \App\Models\OtherDue::DUE_TO]);
    }

    private function checkInvoices(): void
    {
        $id = $this->companyId;
        foreach (['customer_invoices' => 'CustomerInvoice', 'supplier_invoices' => 'SupplierInvoice'] as $table => $model) {
            $manual = DB::table($table)->where('company_id', $id)->whereNull('opening_balance_id');
            $this->expectRows("{$table} entered by hand", (clone $manual)->count(), 8);
            $this->expectValues("{$table} currencies", (clone $manual)->distinct()->pluck('currency')->all(), ['EGP', 'USD', 'EURO']);
            $this->expectRows("{$table} linked to a contract", (clone $manual)->whereNotNull('contract_name')->count());
            $this->expectRows("{$table} with deductions", (clone $manual)->where('total_deductions', '>', 0)->count());
            $this->expectRows("{$table} months with invoices", (clone $manual)->distinct()->count(DB::raw("date_format(invoice_date, '%Y-%m')")), 3);
            $this->expectRows("{$model} due dates moved", DB::table('due_date_histories')->where('company_id', $id)->where('model_type', $model)->count(), 2);
            $this->expectRows("{$model} chosen fields", DB::table('customized_fields_exportations')->where('company_id', $id)->where('model_name', $model)->count());
        }
        $this->expectRows('customer invoices with a sales person', DB::table('customer_invoices')->where('company_id', $id)->whereNotNull('sales_person')->count());
    }

    private function checkFactoring(): void
    {
        $transactions = DB::table('factoring_transactions')->where('company_id', $this->companyId);
        $this->expectValues('factoring recourse types', (clone $transactions)->distinct()->pluck('recourse_type')->all(), [\App\Models\FactoringContract::WITH_RECOURSE, \App\Models\FactoringContract::WITHOUT_RECOURSE]);
        $this->expectRows('factoring collected', (clone $transactions)->where('is_collected', 1)->count());
        $this->expectRows('factoring rejected', (clone $transactions)->where('is_rejected', 1)->count());
        $this->expectRows('factoring still open', (clone $transactions)->where('is_collected', 0)->where('is_rejected', 0)->where('is_settled', 0)->count());
        $this->expectRows('factoring settled', (clone $transactions)->where('is_settled', 1)->count());
        $this->expectRows('factoring difference received', (clone $transactions)->where('is_difference_received', 1)->count());
    }

    private function checkLetterOfGuarantees(): void
    {
        $lgs = DB::table('letter_of_guarantee_issuances')->where('company_id', $this->companyId);
        $pairs = (clone $lgs)->selectRaw("distinct concat(source, ' x ', lg_type) as pair")->pluck('pair')->all();
        $expected = [];
        foreach ([\App\Models\LetterOfGuaranteeIssuance::LG_FACILITY, \App\Models\LetterOfGuaranteeIssuance::AGAINST_CD, \App\Models\LetterOfGuaranteeIssuance::AGAINST_TD, \App\Models\LetterOfGuaranteeIssuance::HUNDRED_PERCENTAGE_CASH_COVER] as $source) {
            foreach (array_keys(\App\Enums\LgTypes::getAll()) as $type) {
                $expected[] = "{$source} x {$type}";
            }
        }
        $this->expectValues('LG source x type', $pairs, $expected);
        $this->expectValues('LG categories', (clone $lgs)->distinct()->pluck('category_name')->all(), array_keys(\App\Models\LetterOfGuaranteeIssuance::getCategories()));
        $this->expectValues('LG commission intervals', (clone $lgs)->distinct()->pluck('lg_commission_interval')->all(), ['quarterly', 'annually']);
        $this->expectRows('LG cancelled', (clone $lgs)->where('status', \App\Models\LetterOfGuaranteeIssuance::CANCELLED)->count());
        $this->expectRows('LG expired', (clone $lgs)->where('status', '!=', \App\Models\LetterOfGuaranteeIssuance::CANCELLED)->where('renewal_date', '<=', now()->format('Y-m-d'))->count());
        $this->expectRows('LG running', (clone $lgs)->where('status', '!=', \App\Models\LetterOfGuaranteeIssuance::CANCELLED)->where('renewal_date', '>', now()->format('Y-m-d'))->count(), 5);
        $this->expectRows('LG advance payment not activated yet', (clone $lgs)->where('lg_type', \App\Enums\LgTypes::ADVANCED_PAYMENT_LGS)->whereNull('activation_date')->count());
        $this->expectRows('LG renewal history', DB::table('lg_renewal_date_histories')->where('company_id', $this->companyId)->count(), 2);
        $this->expectRows('LG advance payment released', DB::table('lg_issuance_advanced_payment_histories')->where('company_id', $this->companyId)->count());
        $this->expectRows('LG statements', DB::table('letter_of_guarantee_statements')->where('company_id', $this->companyId)->count(), 10);
        $this->expectRows('LG cash cover statements', DB::table('letter_of_guarantee_cash_cover_statements')->where('company_id', $this->companyId)->count(), 5);
        $this->expectRows('LG commission rows', DB::table('current_account_bank_statements')->where('company_id', $this->companyId)->whereNotNull('letter_of_guarantee_issuance_id')->where('is_commission_fees', 1)->count(), 5);
    }

    private function checkLetterOfCredits(): void
    {
        $lcs = DB::table('letter_of_credit_issuances')->where('company_id', $this->companyId);
        $pairs = (clone $lcs)->selectRaw("distinct concat(source, ' x ', lc_type) as pair")->pluck('pair')->all();
        $expected = [];
        foreach ([\App\Models\LetterOfCreditIssuance::LC_FACILITY, \App\Models\LetterOfCreditIssuance::HUNDRED_PERCENTAGE_CASH_COVER] as $source) {
            foreach (array_keys(\App\Enums\LcTypes::getAll()) as $type) {
                $expected[] = "{$source} x {$type}";
            }
        }
        $this->expectValues('LC source x type', $pairs, $expected);
        $this->expectValues('LC categories', (clone $lcs)->distinct()->pluck('category_name')->all(), [\App\Models\LetterOfCreditIssuance::NEW_ISSUANCE, \App\Models\LetterOfCreditIssuance::OPENING_BALANCE]);
        $this->expectValues('LC financing', (clone $lcs)->whereNotNull('financed_by_bank_or_self')->distinct()->pluck('financed_by_bank_or_self')->all(), ['bank', 'self']);
        $this->expectValues('LC currencies', (clone $lcs)->distinct()->pluck('lc_currency')->all(), ['EGP', 'USD', 'EURO']);
        $this->expectRows('LC paid against a supplier invoice', (clone $lcs)->where('status', \App\Models\LetterOfCreditIssuance::PAID)->whereNotNull('supplier_invoice_id')->count(), 3);
        $this->expectRows('LC still running', (clone $lcs)->where('status', '!=', \App\Models\LetterOfCreditIssuance::PAID)->count(), 3);
        $this->expectRows('LC expenses', DB::table('lc_issuance_expenses')->where('company_id', $this->companyId)->count());
        $this->expectRows('LC settled with the bank', DB::table('lc_settlement_internal_money_transfers')->where('company_id', $this->companyId)->count());
        $this->expectRows('LC statements', DB::table('letter_of_credit_statements')->where('company_id', $this->companyId)->count(), 7);
        $this->expectRows('LC cash cover statements', DB::table('letter_of_credit_cash_cover_statements')->where('company_id', $this->companyId)->count(), 5);
        $this->expectRows('supplier invoices paid through an LC', DB::table('payment_settlements')->where('company_id', $this->companyId)->where('letter_of_credit_issuance_id', '>', 0)->count(), 3);
    }

    private function checkCollections(): void
    {
        $id = $this->companyId;
        // Opening balance rows and opening advances are the opening step's; these checks are about the year's movements.
        $received = DB::table('money_received')->where('company_id', $id)->whereNull('opening_balance_id')->whereNull('advanced_opening_balance_id');
        $this->expectValues('money received types', (clone $received)->distinct()->pluck('type')->all(), [\App\Models\MoneyReceived::CASH_IN_SAFE, \App\Models\MoneyReceived::CASH_IN_BANK, \App\Models\MoneyReceived::INCOMING_TRANSFER, \App\Models\MoneyReceived::CHEQUE]);
        $this->expectValues('money received from', (clone $received)->distinct()->pluck('partner_type')->all(), ['is_customer', 'is_employee', 'is_shareholder', 'is_subsidiary_company', 'is_other_partner']);
        $this->expectValues('customer down payments', (clone $received)->whereNull('advanced_opening_balance_id')->whereNotNull('down_payment_type')->distinct()->pluck('down_payment_type')->all(), [\App\Models\MoneyReceived::DOWN_PAYMENT_OVER_CONTRACT, \App\Models\MoneyReceived::DOWN_PAYMENT_GENERAL]);
        $this->expectRows('collected in another currency', (clone $received)->whereColumn('currency', '!=', 'receiving_currency')->count());
        $this->expectRows('collected into an overdraft account', DB::table('incoming_transfers')->where('company_id', $id)->where('account_type', \App\Services\DemoCompany\DemoBalances::accountTypeId(\App\Models\AccountType::CLEAN_OVERDRAFT))->count());
        $this->expectRows('collections in every month', (clone $received)->distinct()->count(DB::raw("date_format(receiving_date, '%Y-%m')")), 4);
        $this->expectValues('cheque statuses', DB::table('cheques')->whereIn('money_received_id', (clone $received)->pluck('id'))->distinct()->pluck('status')->all(), [\App\Models\Cheque::IN_SAFE, \App\Models\Cheque::UNDER_COLLECTION, \App\Models\Cheque::COLLECTED, \App\Models\Cheque::REJECTED]);
        $this->expectRows('collections with withholding tax', DB::table('settlements')->where('company_id', $id)->where('withhold_amount', '>', 0)->count());
        $this->expectRows('cheques on the commercial paper overdraft', DB::table('cheques')->where('company_id', $id)->where('account_type', \App\Services\DemoCompany\DemoBalances::accountTypeId(\App\Models\AccountType::OVERDRAFT_AGAINST_COMMERCIAL_PAPER))->count(), 2);

        $invoices = DB::table('customer_invoices')->where('company_id', $id);
        $today = now()->format('Y-m-d');
        $this->expectRows('customer invoices fully collected', (clone $invoices)->where('net_balance', '<=', 0)->count(), 5);
        $this->expectRows('customer invoices partly collected', (clone $invoices)->where('net_balance', '>', 0)->where('collected_amount', '>', 0)->count());
        // Partly collected on purpose (half in cash, the rest later) is fine; a remainder under 1% is a leftover.
        foreach ((clone $invoices)->where('net_balance', '>', 0)->where('collected_amount', '>', 0)->whereRaw('net_balance < net_invoice_amount * 0.01')->pluck('net_balance', 'invoice_number') as $number => $left) {
            $this->missing[] = "customer invoice {$number} left open by {$left} after being collected";
        }
        $this->expectRows('customer invoices overdue', (clone $invoices)->where('net_balance', '>', 0)->where('invoice_due_date', '<', $today)->count(), 2);
        $this->expectRows('customer invoices not due yet', (clone $invoices)->where('net_balance', '>', 0)->where('invoice_due_date', '>', $today)->count(), 2);
    }

    private function checkPayments(): void
    {
        $id = $this->companyId;
        $paid = DB::table('money_payments')->where('company_id', $id)->whereNull('opening_balance_id')->whereNull('advanced_opening_balance_id');
        $this->expectValues('money payment types', (clone $paid)->distinct()->pluck('type')->all(), [\App\Models\MoneyPayment::CASH_PAYMENT, \App\Models\MoneyPayment::PAYABLE_CHEQUE, \App\Models\MoneyPayment::OUTGOING_TRANSFER, \App\Models\MoneyPayment::LEASING]);
        $this->expectValues('money paid to', (clone $paid)->distinct()->pluck('partner_type')->all(), ['is_supplier', 'is_employee', 'is_shareholder', 'is_subsidiary_company', 'is_other_partner', 'is_tax']);
        $this->expectValues('supplier down payments', (clone $paid)->whereNull('advanced_opening_balance_id')->whereNotNull('down_payment_type')->distinct()->pluck('down_payment_type')->all(), [\App\Models\MoneyPayment::DOWN_PAYMENT_OVER_CONTRACT, \App\Models\MoneyPayment::DOWN_PAYMENT_GENERAL]);
        $this->expectRows('paid in another currency', (clone $paid)->whereColumn('currency', '!=', 'payment_currency')->count());
        $this->expectRows('payments in every month', (clone $paid)->distinct()->count(DB::raw("date_format(delivery_date, '%Y-%m')")), 4);
        $this->expectValues('payable cheque statuses', DB::table('payable_cheques')->whereIn('money_payment_id', (clone $paid)->pluck('id'))->distinct()->pluck('status')->all(), [\App\Models\PayableCheque::PENDING, \App\Models\PayableCheque::PAID]);
        $this->expectRows('payments with withholding tax', DB::table('payment_settlements')->where('company_id', $id)->where('withhold_amount', '>', 0)->count());
        foreach (['clean_overdraft_withdrawals', 'fully_secured_overdraft_withdrawals', 'overdraft_against_commercial_paper_withdrawals', 'overdraft_against_assignment_of_contract_withdrawals'] as $table) {
            $this->expectRows("paid from the overdraft ({$table})", DB::table($table)->where('company_id', $id)->count());
        }
        $this->expectRows('paid from the new loan', DB::table('medium_term_loan_bank_statements')->where('company_id', $id)->count());
        $this->expectRows('paid through leasing', DB::table('leasing_payments')->where('company_id', $id)->count());

        $invoices = DB::table('supplier_invoices')->where('company_id', $id);
        $today = now()->format('Y-m-d');
        $this->expectRows('supplier invoices fully paid', (clone $invoices)->where('net_balance', '<=', 0)->count(), 5);
        $this->expectRows('supplier invoices overdue', (clone $invoices)->where('net_balance', '>', 0)->where('invoice_due_date', '<', $today)->count(), 2);
        $this->expectRows('supplier invoices not due yet', (clone $invoices)->where('net_balance', '>', 0)->where('invoice_due_date', '>', $today)->count(), 2);
        foreach ((clone $invoices)->where('net_balance', '>', 0)->where('paid_amount', '>', 0)->whereRaw('net_balance < net_invoice_amount * 0.01')->pluck('net_balance', 'invoice_number') as $number => $left) {
            $this->missing[] = "supplier invoice {$number} left open by {$left} after being paid";
        }
    }

    private function checkExpenses(): void
    {
        $id = $this->companyId;
        $expenses = DB::table('cash_expenses')->where('company_id', $id);
        $this->expectValues('cash expense types', (clone $expenses)->distinct()->pluck('type')->all(), [\App\Models\CashExpense::CASH_PAYMENT, \App\Models\CashExpense::PAYABLE_CHEQUE, \App\Models\CashExpense::OUTGOING_TRANSFER]);
        $this->expectRows('cash expenses in every month', (clone $expenses)->distinct()->count(DB::raw("date_format(payment_date, '%Y-%m')")), 4);
        $this->expectRows('cash expense categories used', (clone $expenses)->distinct()->count('cash_expense_category_name_id'), 6);
        $this->expectRows('bank charges', DB::table('outgoing_transfers')->whereIn('cash_expense_id', (clone $expenses)->pluck('id'))->where('is_bank_charges', 1)->count());
        $this->expectValues('expense cheque statuses', DB::table('payable_cheques')->where('company_id', $id)->whereNotNull('cash_expense_id')->distinct()->pluck('status')->all(), [\App\Models\PayableCheque::PENDING, \App\Models\PayableCheque::PAID]);
        $this->expectValues('expense transfer statuses', DB::table('outgoing_transfers')->whereIn('cash_expense_id', (clone $expenses)->pluck('id'))->distinct()->pluck('status')->all(), [\App\Models\OutgoingTransfer::PENDING, \App\Models\OutgoingTransfer::PAID]);
        $this->expectRows('expenses allocated to contracts', DB::table('cash_expense_contract')->whereIn('cash_expense_id', (clone $expenses)->pluck('id'))->count(), 2);
        $this->expectRows('paid from a foreign account', (clone $expenses)->where('currency', '!=', 'EGP')->count());

        $multiple = DB::table('multiple_cash_expenses')->where('company_id', $id);
        $this->expectValues('multiple cash expense types', (clone $multiple)->distinct()->pluck('type')->all(), [\App\Models\MultipleCashExpense::CASH_PAYMENT, \App\Models\MultipleCashExpense::PAYABLE_CHEQUE, \App\Models\MultipleCashExpense::OUTGOING_TRANSFER]);
        $this->expectRows('multiple cash expense lines', DB::table('multiple_cash_expense_items')->where('company_id', $id)->count(), 8);
        $this->expectRows('multiple cash expense allocations', DB::table('multiple_cash_expense_allocations')->where('company_id', $id)->count(), 2);
    }

    private function checkTransfers(): void
    {
        $id = $this->companyId;
        $transfers = DB::table('internal_money_transfers')->where('company_id', $id);
        $this->expectValues('internal transfer types', (clone $transfers)->distinct()->pluck('type')->all(), [\App\Models\InternalMoneyTransfer::BANK_TO_BANK, \App\Models\InternalMoneyTransfer::BANK_TO_SAFE, \App\Models\InternalMoneyTransfer::SAFE_TO_BANK, \App\Models\InternalMoneyTransfer::SAFE_TO_SAFE]);
        $this->expectRows('internal transfers in every month', (clone $transfers)->distinct()->count(DB::raw("date_format(transfer_date, '%Y-%m')")), 4);
        $this->expectRows('bank transfers that take days to arrive', (clone $transfers)->where('transfer_days', '>', 0)->count());

        $deals = DB::table('buy_or_sell_currencies')->where('company_id', $id);
        $this->expectValues('currency deal types', (clone $deals)->distinct()->pluck('type')->all(), [\App\Models\BuyOrSellCurrency::BANK_TO_BANK, \App\Models\BuyOrSellCurrency::BANK_TO_SAFE, \App\Models\BuyOrSellCurrency::SAFE_TO_BANK, \App\Models\BuyOrSellCurrency::SAFE_TO_SAFE]);
        $this->expectValues('currencies sold', (clone $deals)->distinct()->pluck('currency_to_sell')->all(), ['EGP', 'USD']);
        $this->expectValues('currencies bought', (clone $deals)->distinct()->pluck('currency_to_buy')->all(), ['EGP', 'USD', 'EURO']);
    }

    private function checkSettlements(): void
    {
        $id = $this->companyId;
        $this->expectRows('internal settlements', DB::table('internal_settlements')->where('company_id', $id)->count());
        $this->expectRows('purchase orders allocated to customer contracts', DB::table('po_allocations')->join('purchase_orders', 'purchase_orders.id', '=', 'po_allocations.purchase_order_id')->where('purchase_orders.company_id', $id)->count(), 2);
        $this->expectRows('general down payments settled on invoices', DB::table('money_received')->where('company_id', $id)->where('down_payment_type', \App\Models\MoneyReceived::DOWN_PAYMENT_GENERAL)->whereNotNull('down_payment_settlement_date')->count());
    }

    /**
     * The read-only data audit the team runs on production finds nothing in the demo company,
     * except one known issue of the overdraft statement triggers: a month-end interest row gets its
     * interest in credit after its end_balance was worked out, so the row does not add up. The
     * system makes these rows itself (the demo never sends one), and the client data has the same
     * (7 of the 9 clean overdraft month-end rows with interest in the local copy). They are
     * printed, not failed; any other row or check fails. Every row the audit found is read, not
     * only the printed examples.
     */
    private function checkDataAudit(): void
    {
        if (\Illuminate\Support\Facades\Artisan::call('cashvero:audit-data', ['--company' => $this->companyId, '--show' => 100000]) === 0) {
            return;
        }

        $check = null;
        $found = [];
        $read = [];
        foreach (preg_split('/\R/', \Illuminate\Support\Facades\Artisan::output()) as $line) {
            $line = trim(strip_tags($line));
            if (str_starts_with($line, '✗')) {
                $check = $line;
                preg_match('/(\d+) found$/', $line, $count);
                $found[$check] = (int) ($count[1] ?? -1);
                $read[$check] = 0;

                continue;
            }
            if (! str_starts_with($line, '·') || $check === null) {
                continue;
            }
            $read[$check]++;
            preg_match('/source=(\w+), id=(\d+)/', $line, $row);
            if (str_contains($check, 'closing balance does not follow') && $row && $this->isOverdraftMonthEndInterestRow($row[1], (int) $row[2])) {
                fwrite(STDERR, "\n[audit] known month-end interest row: {$line}\n");

                continue;
            }
            $this->missing[] = "data audit: {$check} {$line}";
        }
        foreach ($found as $check => $count) {
            if ($count !== $read[$check]) {
                $this->missing[] = "data audit: {$check}: {$count} found but {$read[$check]} rows read";
            }
        }
    }

    /** A month-end interest row of an overdraft statement, the kind of row the system makes itself. */
    private function isOverdraftMonthEndInterestRow(string $table, int $id): bool
    {
        $overdraftTables = ['clean_overdraft_bank_statements', 'fully_secured_overdraft_bank_statements', 'overdraft_against_commercial_paper_bank_statements', 'overdraft_against_assignment_of_contract_bank_statements'];
        if (! in_array($table, $overdraftTables, true)) {
            return false;
        }
        $record = DB::table($table)->where('id', $id)->first();

        return $record && $record->type === 'interest' && $record->interest_type === 'end_of_month';
    }

    /**
     * Things a client would notice when the demo is shown: data the real screens always fill, dates
     * that come before the company opened, debts nobody paid, a running deposit already past its end.
     */
    private function checkTheStoryAddsUp(): void
    {
        $id = $this->companyId;
        $today = now()->format('Y-m-d');
        $opening = DB::table('companies')->where('id', $id)->value('opening_balance_date');
        $this->problems = [];

        // The invoice form fills the contract code and date when a contract is chosen (InvoiceForm.vue).
        foreach (['customer_invoices', 'supplier_invoices'] as $table) {
            $linked = DB::table($table)->where('company_id', $id)->whereNull('opening_balance_id')->whereNotNull('contract_name');
            $this->expectNone("{$table} linked to a contract without its code", (clone $linked)->where(fn ($q) => $q->whereNull('contract_code')->orWhere('contract_code', ''))->pluck('invoice_number')->all());
        }
        $this->expectNone('customer invoices linked to a contract without its date', DB::table('customer_invoices')->where('company_id', $id)->whereNull('opening_balance_id')->whereNotNull('contract_name')->whereNull('contract_date')->pluck('invoice_number')->all());

        // Every running overdraft has its interest row on the last month end, and the month ends to
        // come for a while: the demo is built once, on deploy, and is looked at in the months after it.
        $lastMonthEnd = now()->startOfMonth()->subDay()->format('Y-m-d');
        $inThreeMonths = now()->addMonthsNoOverflow(3)->endOfMonth()->format('Y-m-d');
        foreach (['clean_overdraft', 'fully_secured_overdraft', 'overdraft_against_commercial_paper', 'overdraft_against_assignment_of_contract'] as $kind) {
            foreach (DB::table("{$kind}s")->where('company_id', $id)->where('contract_end_date', '>=', $today)->get(['id', 'account_number', 'contract_end_date']) as $overdraft) {
                [$overdraftId, $number] = [$overdraft->id, $overdraft->account_number];
                $monthEnds = DB::table("{$kind}_bank_statements")->where("{$kind}_id", $overdraftId)->where('interest_type', 'end_of_month')->pluck('date')->all();
                // A line that expires without renewal has no month ends after its term.
                foreach (array_filter([$lastMonthEnd, $inThreeMonths], fn ($monthEnd) => $monthEnd < $overdraft->contract_end_date) as $monthEnd) {
                    if (! in_array($monthEnd, $monthEnds, true)) {
                        $this->problems[] = "{$kind} {$number}: no month-end interest row on {$monthEnd}";
                    }
                }
            }
        }

        // An early settlement settles what is still to come, not installments already past due.
        foreach (DB::table('medium_term_loan_early_settlements')->where('company_id', $id)->get() as $settlement) {
            $this->expectNone('loan installments past due when the loan was settled early', DB::table('loan_schedules')->where('medium_term_loan_id', $settlement->medium_term_loan_id)
                ->where('status', 'early_settled')->where('date', '<', $settlement->date)->pluck('date')->all());
        }
        // Only the equipment loan keeps one installment past due on purpose.
        $this->expectNone('the new loan has installments past due', DB::table('loan_schedules')->join('medium_term_loans', 'medium_term_loans.id', '=', 'loan_schedules.medium_term_loan_id')
            ->where('medium_term_loans.company_id', $id)->where('medium_term_loans.consumption_status', \App\Models\MediumTermLoan::CONSUMPTION_NEW)->where('loan_schedules.status', 'past_due')->pluck('loan_schedules.date')->all());

        // Nothing is collected before the company opened or before the invoice was issued.
        $this->expectNone('money received before the opening date', DB::table('money_received')->where('company_id', $id)->whereNull('opening_balance_id')->whereNull('advanced_opening_balance_id')->where('receiving_date', '<', $opening)->pluck('receiving_date')->all());
        // An advance received earlier and applied to a later invoice is fine.
        $this->expectNone('money received before its invoice date', DB::table('settlements')->join('money_received', 'money_received.id', '=', 'settlements.money_received_id')->join('customer_invoices', 'customer_invoices.id', '=', 'settlements.invoice_id')
            ->where('settlements.company_id', $id)->whereNull('money_received.down_payment_type')->whereColumn('money_received.receiving_date', '<', 'customer_invoices.invoice_date')->pluck('customer_invoices.invoice_number')->all());

        // A deposit past its end date is matured or renewed, not still running.
        foreach (['time_of_deposits' => \App\Models\TimeOfDeposit::RUNNING, 'certificates_of_deposits' => \App\Models\CertificatesOfDeposit::RUNNING] as $table => $running) {
            $this->expectNone("{$table} running after their end date", DB::table($table)->where('company_id', $id)->where('status', $running)->where('end_date', '<', $today)->pluck('account_number')->all());
        }

        // A foreign invoice carries the rate of its own date, from the company's rates table.
        foreach (['customer_invoices', 'supplier_invoices'] as $table) {
            foreach (DB::table($table)->where('company_id', $id)->whereNull('opening_balance_id')->where('currency', '!=', 'EGP')->get(['invoice_number', 'invoice_date', 'currency', 'exchange_rate']) as $invoice) {
                $rate = DB::table('foreign_exchange_rates')->where('company_id', $id)->where('from_currency', $invoice->currency)->where('date', '<=', $invoice->invoice_date)->orderByDesc('date')->value('exchange_rate');
                if (abs((float) $rate - (float) $invoice->exchange_rate) > 0.00001) {
                    $this->problems[] = "{$table} {$invoice->invoice_number} on {$invoice->invoice_date}: rate {$invoice->exchange_rate}, the rates table says {$rate}";
                }
            }
        }

        // Salaries and rent are paid every month.
        $items = DB::table('cash_expense_category_names')->where('company_id', $id)->whereIn('name', ['Monthly Salaries', 'Office Rent'])->pluck('name', 'id');
        $months = DB::table('cash_expenses')->where('company_id', $id)->distinct()->pluck(DB::raw("date_format(payment_date, '%Y-%m')"))->all();
        foreach ($months as $month) {
            $paid = DB::table('cash_expenses')->where('company_id', $id)->whereIn('cash_expense_category_name_id', $items->keys())->whereRaw("date_format(payment_date, '%Y-%m') = ?", [$month])->distinct()->pluck('cash_expense_category_name_id')->count();
            if ($paid < 2) {
                $this->problems[] = "{$month}: salaries or rent not paid";
            }
        }

        // Safe to safe transfers reach every other EGP safe.
        $otherSafes = count(array_filter(\App\Services\DemoCompany\DemoNames::SAFES, fn ($safe) => $safe['currency'] === 'EGP')) - 1;
        $this->expectRows('EGP safes receiving safe to safe transfers', DB::table('internal_money_transfers')->where('company_id', $id)
            ->where('type', \App\Models\InternalMoneyTransfer::SAFE_TO_SAFE)->distinct()->count('to_branch_id'), $otherSafes);

        // Paid in full means no cents left.
        foreach (['customer_invoices', 'supplier_invoices'] as $table) {
            $this->expectNone("{$table} left open by less than 1", DB::table($table)->where('company_id', $id)->where('net_balance', '>', 0)->where('net_balance', '<', 1)->pluck('invoice_number')->all());
        }

        // Withholding tax is 1% of the amount before VAT, give or take the 3 cents
        // DemoBalances::withholdingThatFits may move it by.
        foreach (['settlements' => 'customer_invoices', 'payment_settlements' => 'supplier_invoices'] as $settlements => $invoices) {
            $this->expectNone("{$settlements} withholding not 1% before VAT", DB::table($settlements)->join($invoices, "{$invoices}.id", '=', "{$settlements}.invoice_id")
                ->where("{$settlements}.company_id", $id)->where("{$settlements}.withhold_amount", '>', 0)
                ->whereRaw("abs({$settlements}.withhold_amount - round(({$invoices}.invoice_amount - {$invoices}.discount_amount) * 0.01, 2)) > 0.035")
                ->pluck("{$invoices}.invoice_number")->all());
        }

        // A currency deal buys what it sells times its own rate, as the deal screen computes it; the
        // screen keeps four decimals of a typed rate (BuyOrSellCurrencies/Form.vue onExchangeRateBlur).
        $this->expectNone('currency deals whose bought amount is not the sold amount times the rate', DB::table('buy_or_sell_currencies')->where('company_id', $id)
            ->where(fn ($q) => $q->whereRaw('abs(currency_to_buy_amount - round(currency_to_sell_amount * exchange_rate, 2)) > 0.005')->orWhereRaw('exchange_rate != round(exchange_rate, 4)'))
            ->pluck('id')->all());

        // An invoice is withheld once: as a deduction on the invoice or when it is collected, not both.
        $deducted = DB::table('invoice_deductions')->join('deductions', 'deductions.id', '=', 'invoice_deductions.deduction_id')
            ->where('invoice_deductions.company_id', $id)->where('invoice_deductions.invoice_type', 'CustomerInvoice')->where('deductions.name', 'like', 'Withholding%')
            ->pluck('invoice_deductions.invoice_id')->all();
        $this->expectNone('customer invoices withheld as a deduction and again when collected', DB::table('settlements')->join('customer_invoices', 'customer_invoices.id', '=', 'settlements.invoice_id')
            ->where('settlements.company_id', $id)->whereIn('settlements.invoice_id', $deducted)->where('settlements.withhold_amount', '>', 0)->pluck('customer_invoices.invoice_number')->all());

        // An invoice billed under a contract is not dated before the contract starts.
        foreach (['customer_invoices', 'supplier_invoices'] as $table) {
            $this->expectNone("{$table} dated before their contract starts", DB::table($table)->join('contracts', fn ($join) => $join->on('contracts.code', '=', "{$table}.contract_code")->where('contracts.company_id', $id))
                ->where("{$table}.company_id", $id)->whereColumn("{$table}.invoice_date", '<', 'contracts.start_date')->pluck("{$table}.invoice_number")->all());
        }

        foreach ($this->problems as $problem) {
            $this->missing[] = "story: {$problem}";
        }
    }

    /** @var string[] */
    private array $problems = [];

    private function expectNone(string $what, array $found): void
    {
        if ($found !== []) {
            $this->problems[] = "{$what}: ".implode(', ', array_slice(array_map('strval', $found), 0, 8)).(count($found) > 8 ? ' and '.(count($found) - 8).' more' : '');
        }
    }

    /** No current account and no safe ever goes below zero, on any day, in any currency, and no invoice is paid more than it owes. */
    private function checkNoNegativeBalance(): void
    {
        $accounts = DB::table('current_account_bank_statements as s')->join('financial_institution_accounts as a', 'a.id', '=', 's.financial_institution_account_id')
            ->where('s.company_id', $this->companyId)->where('s.end_balance', '<', 0)
            ->selectRaw("concat(a.account_number, ' on ', min(s.date), ' (', min(s.end_balance), ')') as what")->groupBy('a.account_number')->pluck('what')->all();
        foreach ($accounts as $what) {
            $this->missing[] = "current account below zero: {$what}";
        }
        $safes = DB::table('cash_in_safe_statements')->where('company_id', $this->companyId)->where('end_balance', '<', 0)
            ->selectRaw("concat(branch_id, ' ', currency, ' on ', min(date), ' (', min(end_balance), ')') as what")->groupBy('branch_id', 'currency')->pluck('what')->all();
        foreach ($safes as $what) {
            $this->missing[] = "safe below zero: {$what}";
        }
        foreach (['customer_invoices', 'supplier_invoices'] as $table) {
            foreach (DB::table($table)->where('company_id', $this->companyId)->where('net_balance', '<', 0)->pluck('net_balance', 'invoice_number') as $number => $balance) {
                $this->missing[] = "{$table} {$number} paid more than it owes: net balance {$balance}";
            }
        }
    }

    private function checkBanks(): void
    {
        $accounts = DB::table('financial_institution_accounts')->where('company_id', $this->companyId);
        $this->expectRows('bank accounts', (clone $accounts)->count(), 11);
        $this->expectValues('bank account currencies', (clone $accounts)->distinct()->pluck('currency')->all(), ['EGP', 'USD', 'EURO']);
        $this->expectRows('shareholder account', (clone $accounts)->where('is_shareholder_account', 1)->count());
        $this->expectRows('opening balance rows', DB::table('current_account_bank_statements')->where('company_id', $this->companyId)->where('is_beginning_balance', 1)->count(), 11);
        $this->expectRows('leasing companies', DB::table('leasing_companies')->where('company_id', $this->companyId)->count(), 2);
        $this->expectRows('factoring companies', DB::table('factoring_companies')->where('company_id', $this->companyId)->count(), 2);
    }

    private function checkDeposits(): void
    {
        foreach (['time_of_deposits' => \App\Models\TimeOfDeposit::class, 'certificates_of_deposits' => \App\Models\CertificatesOfDeposit::class] as $table => $model) {
            $this->expectValues("{$table} statuses", DB::table($table)->where('company_id', $this->companyId)->distinct()->pluck('status')->all(), [$model::RUNNING, $model::MATURED, $model::BROKEN]);
        }
        $this->expectRows('TD renewals', DB::table('td_renewal_date_histories')->where('company_id', $this->companyId)->count());
        $this->expectRows('TD period interest', DB::table('current_account_bank_statements')->where('company_id', $this->companyId)->whereNotNull('time_of_deposit_id')->where('is_period_cd_or_td_interest', 1)->count());
    }

    private function expectRows(string $what, int $actual, int $atLeast = 1): void
    {
        if ($actual < $atLeast) {
            $this->missing[] = "{$what}: {$actual} rows, expected at least {$atLeast}";
        }
    }

    private function expectValues(string $what, array $actual, array $expected): void
    {
        $absent = array_values(array_diff($expected, $actual));
        if ($absent !== []) {
            $this->missing[] = "{$what}: no row for ".implode(', ', $absent);
        }
    }
}
