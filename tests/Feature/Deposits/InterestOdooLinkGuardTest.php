<?php

namespace Tests\Feature\Deposits;

use App\Models\CertificatesOfDeposit;
use App\Models\Company;
use App\Models\CurrentAccountBankStatement;
use App\Models\FinancialInstitution;
use App\Models\FinancialInstitutionAccount;
use App\Models\TdRenewalDateHistory;
use App\Models\TimeOfDeposit;
use App\Models\User;
use Database\Factories\CertificatesOfDepositFactory;
use Database\Factories\CompanyFactory;
use Database\Factories\TimeOfDepositFactory;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesBanks;
use Tests\Fakes\FakeOdooJournalEntries;
use Tests\TestCase;

/**
 * * قيد فايدة أودو بيحتاج البنك يكون مربوط بحساب إيراد فوائد ، والحساب البنكي
 * * يكون ليه Odoo Code. لما واحد منهم كان ناقص ، الحفظ كان بيكتب صفوف الكشف و
 * * يغيّر حالة الوديعة وبعدين يقع بـ 500 ("odoo_id" on null). دلوقتي الحفظ
 * * بيترفض قبل أي كتابة برسالة بتقول إيه اللي ناقص ومنين يتربط.
 *
 * * أودو هنا هو FakeOdooClientFactory : التستات اللي محتاجة أودو يقع بتخليه
 * * يرمي exception في execute_kw ، وتستات الرفض بتتأكد إن مفيش نداء وصله.
 */
class InterestOdooLinkGuardTest extends TestCase
{
    use MakesBanks;

    private Company $company;

    private FinancialInstitution $bank;

    private FinancialInstitutionAccount $account;

    private User $odooUser;

    private User $plainUser;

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

        $this->company = CompanyFactory::new()->withCashVero()->withOdoo()->create([
            'odoo_integration_start_date' => '2025-01-01',
        ]);
        $this->bank = $this->bank($this->company);
        $this->account = $this->makeAccount(['odoo_id' => 5501, 'journal_id' => 66]);
        $this->odooUser = $this->makeDepositUser(true);
        $this->plainUser = $this->makeDepositUser(false);
    }

    private function makeAccount(array $extra = []): FinancialInstitutionAccount
    {
        return $this->currentAccount($this->bank, 'EGP', array_merge([
            'account_number' => 'TEST-INTEREST-GUARD-'.uniqid(),
            'balance_amount' => 0,
            'balance_date' => '2024-01-01',
            'is_active' => 1,
        ], $extra));
    }

    private function makeDepositUser(bool $withOdoo): User
    {
        $user = $this->makeUser([
            'time_of_deposit.view',
            'time_of_deposit.update',
            'time_of_deposit.delete',
            'time_of_deposit.settle',
            'time_of_deposit.renew',
            'certificate_of_deposit.view',
            'certificate_of_deposit.update',
            'certificate_of_deposit.delete',
            'certificate_of_deposit.settle',
            'report_bank_statement.update',
        ], $this->company, null, [
            'odoo_username' => $withOdoo ? 'guard-user' : null,
            'odoo_db_password' => $withOdoo ? 'guard-password' : null,
            'odoo_id' => $withOdoo ? 7 : null,
        ]);

        $this->assertSame($withOdoo, $this->company->hasOdooIntegrationCredentials($user));

        return $user;
    }

    private function linkBank(): void
    {
        DB::table('interest_revenue_accounts')->insert([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bank->id,
            'odoo_code' => 'GUARD-REVENUE',
            'odoo_id' => 4401,
        ]);
        $this->company->unsetRelation('interestRevenuesAccounts');
    }

    /** أي نداء لأودو بيقع ، زي ما يكون السيرفر بتاعه واقع */
    private function odooIsDown(): void
    {
        $this->odoo()->respond('execute_kw', function () {
            throw new \RuntimeException('Odoo is down');
        });
    }

    /** @return TimeOfDeposit|CertificatesOfDeposit */
    private function makeDeposit(string $kind, array $extra = [])
    {
        $factory = $kind === 'td' ? TimeOfDepositFactory::new() : CertificatesOfDepositFactory::new();

        return $factory->at($this->bank)->currency('EGP')->maturingInto($this->account)->create(array_merge([
            'account_number' => strtoupper($kind).'-GUARD-'.uniqid(),
            'amount' => 100000,
            'interest_rate' => 10,
            'interest_amount' => 1000,
            'start_date' => '2026-01-01',
            'end_date' => '2026-03-01',
            'deducted_from_account_id' => $this->account->id,
            'odoo_id' => 5601,
            'odoo_code' => 'GUARD-DEPOSIT',
        ], $extra));
    }

    private function url(string $kind, string $action, $deposit): string
    {
        $name = str_replace('{kind}', $kind === 'td' ? 'time.of.deposit' : 'certificate.of.deposit', $action);
        if ($action === 'apply.period.interest.to.{kind}') {
            $name = $kind === 'td' ? 'apply.period.interest.to.time.of.deposit' : 'apply.period.interest.to.certificates.of.deposit';
        }

        return route($name, [
            'company' => $this->company->id,
            'financialInstitution' => $this->bank->id,
            $kind === 'td' ? 'timeOfDeposit' : 'certificatesOfDeposit' => $deposit->id,
        ]);
    }

    private function rowsOf($deposit)
    {
        $column = $deposit instanceof TimeOfDeposit ? 'time_of_deposit_id' : 'certificate_of_deposit_id';

        return CurrentAccountBankStatement::where($column, $deposit->id)->get();
    }

    private function assertRefusedWith($response, string $needle): void
    {
        $this->assertNull($response->exception, 'Odoo or the server failed: '.($response->exception ? $response->exception->getMessage() : ''));
        $response->assertRedirect();
        $response->assertSessionHas('fail');
        $this->assertStringContainsString($needle, (string) session('fail'));
        $this->odoo()->assertNothingCalled();
    }

    private function assertPassed($response): void
    {
        $this->assertNull($response->exception, 'Unexpected exception: '.($response->exception ? $response->exception->getMessage() : ''));
        $response->assertRedirect();
        $response->assertSessionMissing('fail');
    }

    public static function kinds(): array
    {
        return ['time of deposit' => ['td'], 'certificate of deposit' => ['cd']];
    }

    /* ───────────── P1: كشف الحساب > تعديل صف فايدة آخر الشهر ───────────── */

    private function statementRow(): CurrentAccountBankStatement
    {
        return CurrentAccountBankStatement::create([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $this->account->id,
            'date' => '2026-11-30',
            'debit' => 0,
            'credit' => 0,
            'beginning_balance' => 0,
            'comment_en' => 'Interest guard row',
            'comment_ar' => 'Interest guard row',
        ]);
    }

    private function editRow(User $user, CurrentAccountBankStatement $row, string $debit, string $credit = '0', ?string $date = null)
    {
        return $this->actingAs($user)->post(
            route('update.bank.statement.debit.or.credit', ['company' => $this->company->id]),
            [
                'statement_model_name' => 'CurrentAccountBankStatement',
                'statement_id' => $row->id,
                'debit' => $debit,
                'credit' => $credit,
                'date' => $date ?: $row->date,
            ]
        );
    }

    public function test_editing_an_interest_row_of_an_unlinked_bank_is_refused_with_the_bank_name(): void
    {
        $row = $this->statementRow();

        $response = $this->editRow($this->odooUser, $row, '254179.94');

        $this->assertRefusedWith($response, $this->bank->getName());
        $this->assertStringContainsString('Interest Revenues Accounts', (string) session('fail'));
        $this->assertSame(0.0, (float) $row->fresh()->debit, 'the row must stay as it was');
    }

    /** نفس الوقعة كانت بتحصل لو اتكتب credit والـ debit صفر */
    public function test_a_credit_only_edit_of_an_unlinked_bank_is_refused_too(): void
    {
        $row = $this->statementRow();

        $response = $this->editRow($this->odooUser, $row, '0', '500');

        $this->assertRefusedWith($response, $this->bank->getName());
        $this->assertSame(0.0, (float) $row->fresh()->credit);
    }

    public function test_editing_a_row_of_an_account_without_an_odoo_code_is_refused_with_the_account_number(): void
    {
        $this->linkBank();
        $this->account->update(['odoo_id' => null, 'journal_id' => null]);
        $row = $this->statementRow();

        $response = $this->editRow($this->odooUser, $row, '1000');

        $this->assertRefusedWith($response, $this->account->getAccountNumber());
        $this->assertSame(0.0, (float) $row->fresh()->debit);
    }

    /** الكود موجود بس أودو مارجعش دفتر يومية: الرسالة ماتقولش «أضف الكود» */
    public function test_an_account_with_a_code_but_no_odoo_journal_is_refused_with_the_journal_message(): void
    {
        $this->linkBank();
        $this->account->update(['journal_id' => null]);
        $row = $this->statementRow();

        $response = $this->editRow($this->odooUser, $row, '1000');

        $this->assertRefusedWith($response, 'has no Odoo journal');
        $this->assertStringContainsString($this->account->getAccountNumber(), (string) session('fail'));
        $this->assertSame(0.0, (float) $row->fresh()->debit);
    }

    /** الرسايل بالعربي بتسمي الشاشات والحقول زي ما الشاشة العربي بتعرضها */
    public function test_the_arabic_messages_use_the_arabic_screen_names(): void
    {
        app()->setLocale('ar');

        $bank = __('Bank :bank is not linked to an interest revenue account. Link it in the Interest Revenues Accounts section of the Other Odoo Integration Settings page, then try again.', ['bank' => 'X']);
        $this->assertStringContainsString(__('Interest Revenues Accounts'), $bank);
        $this->assertStringContainsString(__('Other Odoo Integration Settings'), $bank);
        foreach ([
            'Account :account at :bank is not linked to Odoo. Add its Odoo Code from the account edit page, then try again.',
            'Time deposit :number is not linked to Odoo. Add its Odoo Code from the deposit edit page, then try again.',
            'Certificate of deposit :number is not linked to Odoo. Add its Odoo Code from the certificate edit page, then try again.',
        ] as $key) {
            $this->assertStringContainsString(__('Odoo Code'), __($key));
        }
        $this->assertStringContainsString(__('View Periodic Interests'), __('Interest dated :date is already entered. To enter it again, delete it first from View Periodic Interests.'));
        $this->assertStringNotContainsString('Odoo', __('Account :account at :bank has no Odoo journal. In Odoo, make its Odoo Code the default account of a bank journal, then save the account again from the account edit page.'));
    }

    public function test_a_user_without_odoo_credentials_still_edits_the_row(): void
    {
        $row = $this->statementRow();

        $this->assertPassed($this->editRow($this->plainUser, $row, '1000'));
        $this->assertSame(1000.0, (float) $row->fresh()->debit);
    }

    public function test_a_row_dated_before_the_odoo_start_date_still_edits(): void
    {
        $this->company->update(['odoo_integration_start_date' => '2026-12-01']);
        $row = $this->statementRow();

        $this->assertPassed($this->editRow($this->odooUser, $row, '1000'));
        $this->assertSame(1000.0, (float) $row->fresh()->debit);
    }

    /* ───────────── P2 / P3: فايدة دورية ───────────── */

    #[DataProvider('kinds')]
    public function test_periodic_interest_of_an_unlinked_bank_is_refused_before_any_row(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);

        $response = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.period.interest.to.{kind}', $deposit), [
            'periodic_interest_amount' => '1500',
            'periodic_interest_date' => '2026-11-15',
        ]);

        $this->assertRefusedWith($response, $this->bank->getName());
        $this->assertCount(0, $this->rowsOf($deposit));
    }

    #[DataProvider('kinds')]
    public function test_periodic_interest_without_odoo_credentials_still_saves(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);

        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.period.interest.to.{kind}', $deposit), [
            'periodic_interest_amount' => '1500',
            'periodic_interest_date' => '2026-11-15',
        ]));
        $this->assertCount(1, $this->rowsOf($deposit));
    }

    #[DataProvider('kinds')]
    public function test_the_same_periodic_interest_date_is_refused_the_second_time(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);
        $payload = ['periodic_interest_amount' => '1500', 'periodic_interest_date' => '2026-11-15'];

        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.period.interest.to.{kind}', $deposit), $payload));
        $second = $this->actingAs($this->plainUser)->post($this->url($kind, 'apply.period.interest.to.{kind}', $deposit), $payload);

        $this->assertRefusedWith($second, '15-11-2026');
        $this->assertCount(1, $this->rowsOf($deposit));
    }

    /* ───────────── P4 / P6: تأكيد الاستحقاق ───────────── */

    #[DataProvider('kinds')]
    public function test_maturity_with_interest_of_an_unlinked_bank_changes_nothing(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);

        $response = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01',
            'actual_interest_amount' => '1500',
            'settlement_account_id' => $this->account->id,
        ]);

        $this->assertRefusedWith($response, $this->bank->getName());
        $this->assertSame($deposit::RUNNING, $deposit->fresh()->getStatus());
        $this->assertCount(0, $this->rowsOf($deposit));
        $this->assertNull($deposit->fresh()->store_break_journal_entry_id);
    }

    #[DataProvider('kinds')]
    public function test_maturity_to_a_settlement_account_without_an_odoo_code_changes_nothing(string $kind): void
    {
        $this->linkBank();
        $settlement = $this->makeAccount();
        $deposit = $this->makeDeposit($kind);

        $response = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01',
            'actual_interest_amount' => '0',
            'settlement_account_id' => $settlement->id,
        ]);

        $this->assertRefusedWith($response, $settlement->getAccountNumber());
        $this->assertSame($deposit::RUNNING, $deposit->fresh()->getStatus());
        $this->assertCount(0, $this->rowsOf($deposit));
    }

    #[DataProvider('kinds')]
    public function test_maturity_of_a_deposit_without_an_odoo_code_changes_nothing(string $kind): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit($kind, ['odoo_id' => null, 'odoo_code' => null]);

        $response = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01',
            'actual_interest_amount' => '0',
            'settlement_account_id' => $this->account->id,
        ]);

        $this->assertRefusedWith($response, $deposit->getAccountNumber());
        $this->assertSame($deposit::RUNNING, $deposit->fresh()->getStatus());
    }

    #[DataProvider('kinds')]
    public function test_maturity_without_odoo_credentials_still_saves(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);

        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01',
            'actual_interest_amount' => '1500',
            'settlement_account_id' => $this->account->id,
        ]));
        $this->assertSame($deposit::MATURED, $deposit->fresh()->getStatus());
    }

    #[DataProvider('kinds')]
    public function test_a_matured_deposit_cannot_be_matured_again(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);
        $payload = ['deposit_date' => '2026-03-01', 'actual_interest_amount' => '1500', 'settlement_account_id' => $this->account->id];

        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), $payload));
        $rowsAfterFirst = $this->rowsOf($deposit)->count();

        $second = $this->actingAs($this->plainUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), $payload);

        $this->assertNull($second->exception);
        $second->assertSessionHas('fail');
        $this->assertSame($rowsAfterFirst, $this->rowsOf($deposit)->count(), 'no second principal or interest row');
    }

    /* ───────────── P5 / P7: الكسر ───────────── */

    #[DataProvider('kinds')]
    public function test_a_break_with_interest_of_an_unlinked_bank_changes_nothing(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);

        $response = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.break.to.{kind}', $deposit), [
            'break_date' => '2026-02-01',
            'break_interest_amount' => '1500',
            'break_charge_amount' => '200',
            'amount' => '100000',
            'settlement_account_id' => $this->account->id,
        ]);

        $this->assertRefusedWith($response, $this->bank->getName());
        $this->assertSame($deposit::RUNNING, $deposit->fresh()->getStatus());
        $this->assertCount(0, $this->rowsOf($deposit));
    }

    #[DataProvider('kinds')]
    public function test_a_broken_deposit_cannot_be_broken_again(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);
        $payload = ['break_date' => '2026-02-01', 'break_interest_amount' => '0', 'break_charge_amount' => '0', 'amount' => '100000', 'settlement_account_id' => $this->account->id];

        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.break.to.{kind}', $deposit), $payload));
        $rowsAfterFirst = $this->rowsOf($deposit)->count();

        $second = $this->actingAs($this->plainUser)->post($this->url($kind, 'apply.break.to.{kind}', $deposit), $payload);

        $this->assertNull($second->exception);
        $second->assertSessionHas('fail');
        $this->assertSame($rowsAfterFirst, $this->rowsOf($deposit)->count(), 'no second principal row');
    }

    /**
     * * فايدة كسر الشهادة لازم تتعلم is_break_interest زي الوديعة ، عشان
     * * العكس يلاقيها ويمسح قيدها
     */
    public function test_the_break_interest_row_of_a_certificate_is_marked_as_break_interest(): void
    {
        $deposit = $this->makeDeposit('cd');

        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('cd', 'apply.break.to.{kind}', $deposit), [
            'break_date' => '2026-02-01',
            'break_interest_amount' => '1500',
            'break_charge_amount' => '0',
            'amount' => '100000',
            'settlement_account_id' => $this->account->id,
        ]));

        $interestRows = $this->rowsOf($deposit)->filter(fn ($row) => (float) $row->debit === 1500.0);
        $this->assertCount(1, $interestRows);
        $this->assertSame(1, (int) $interestRows->first()->is_break_interest);

        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('cd', 'reverse.broken.to.{kind}', $deposit)));
        $this->assertCount(0, $this->rowsOf($deposit)->filter(fn ($row) => (float) $row->debit === 1500.0));
    }

    /** فايدة كسر الشهادة بتروح أودو على حساب الإيراد بتاع البنك */
    public function test_the_break_interest_of_a_certificate_is_posted_to_odoo(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('cd');
        $odoo = FakeOdooJournalEntries::install($this->odoo());

        $response = $this->actingAs($this->odooUser)->post($this->url('cd', 'apply.break.to.{kind}', $deposit), [
            'break_date' => '2026-02-01',
            'break_interest_amount' => '1500',
            'break_charge_amount' => '0',
            'amount' => '100000',
            'settlement_account_id' => $this->account->id,
        ]);

        $this->assertNull($response->exception, $response->exception ? $response->exception->getMessage() : '');
        $interestRow = $this->rowsOf($deposit)->firstWhere('is_break_interest', 1);
        $this->assertNotNull($interestRow);
        $this->assertNotNull($interestRow->interest_journal_entry_id, 'the break interest got its Odoo entry');
        $this->assertContains(1500.0, $odoo->createdAmounts());
    }

    /* ───────────── P8: تجديد الوديعة ───────────── */

    private function renew(User $user, TimeOfDeposit $deposit, string $expiryDate, string $renewalDate, string $rate)
    {
        return $this->actingAs($user)->post(
            route('store.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id]),
            ['expiry_date' => $expiryDate, 'renewal_date' => $renewalDate, 'interest_rate' => $rate]
        );
    }

    private function renewalRows(TimeOfDeposit $deposit)
    {
        return CurrentAccountBankStatement::where('time_of_deposit_id', $deposit->id)->where('is_td_renewal', 1)->get();
    }

    /** 100,000 بـ 10% من 2026-03-01 لـ 2026-06-01 = 92 يوم = 2,520.55 */
    public function test_a_renewal_writes_a_positive_interest(): void
    {
        $deposit = $this->makeDeposit('td');

        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));

        $rows = $this->renewalRows($deposit);
        $this->assertCount(1, $rows);
        $this->assertEqualsWithDelta(2520.55, (float) $rows->first()->debit, 0.01);
        $this->assertSame('2026-03-01', (string) $rows->first()->date);
        $this->assertEqualsWithDelta(2520.55, (float) $deposit->fresh()->interest_amount, 0.01);
    }

    /**
     * * قيد التجديد بيتعمل بمبلغ الفايدة على حساب الاستحقاق وحساب إيراد البنك ،
     * * ورقمه بيتخزن على صف الكشف. قبل كده كان بيبعت سعر الفايدة (10) كمبلغ
     */
    public function test_a_renewal_posts_its_interest_amount_to_odoo_on_the_statement_row(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $odoo = FakeOdooJournalEntries::install($this->odoo());

        $response = $this->renew($this->odooUser, $deposit, '2026-03-01', '06/01/2026', '10');

        $this->assertNull($response->exception, $response->exception ? $response->exception->getMessage() : '');
        $row = $this->renewalRows($deposit)->first();
        $this->assertSame($odoo->lastCreatedJournalEntryId(), (int) $row->interest_journal_entry_id);
        $this->assertSame([2520.55], array_map(fn ($amount) => round($amount, 2), $odoo->createdAmounts()), 'the interest amount reached Odoo, not the rate');
        $this->assertNull($deposit->fresh()->renewal_journal_entry_id, 'the old storeRenewal entry is not made anymore');
    }

    public function test_the_same_renewal_is_refused_the_second_time(): void
    {
        $deposit = $this->makeDeposit('td');

        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $second = $this->renew($this->plainUser, $deposit->fresh(), '2026-03-01', '06/01/2026', '10');

        $this->assertNull($second->exception);
        $second->assertSessionHas('fail');
        $this->assertCount(1, $this->renewalRows($deposit));
        $this->assertSame(2, TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->count());
    }

    public function test_a_renewal_of_an_unlinked_bank_is_refused_before_any_history(): void
    {
        $deposit = $this->makeDeposit('td');

        $response = $this->renew($this->odooUser, $deposit, '2026-03-01', '06/01/2026', '10');

        $this->assertRefusedWith($response, $this->bank->getName());
        $this->assertSame(0, TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->count());
        $this->assertCount(0, $this->renewalRows($deposit));
        $this->assertSame('2026-03-01', (string) $deposit->fresh()->end_date);
    }

    public function test_a_renewal_can_be_edited(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $history = TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->orderByDesc('id')->first();

        $response = $this->actingAs($this->plainUser)->patch(
            route('update.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id]),
            ['expiry_date' => '2026-03-01', 'renewal_date' => '07/01/2026', 'interest_rate' => '12', 'interest_amount' => '3000']
        );

        $this->assertPassed($response);
        $rows = $this->renewalRows($deposit);
        $this->assertCount(1, $rows);
        $this->assertSame(3000.0, (float) $rows->first()->debit);
        $this->assertSame('2026-07-01', (string) $deposit->fresh()->end_date);
    }

    /** تجديدات قديمة اتسجلت من غير صف في الكشف */
    public function test_an_old_renewal_without_a_statement_row_can_be_edited(): void
    {
        $deposit = $this->makeDeposit('td');
        TdRenewalDateHistory::create(['company_id' => $this->company->id, 'renewal_date' => '2026-03-01', 'interest_rate' => 10, 'expiry_date' => '2026-01-01', 'time_of_deposit_id' => $deposit->id]);
        $history = TdRenewalDateHistory::create(['company_id' => $this->company->id, 'renewal_date' => '2026-06-01', 'interest_rate' => 10, 'expiry_date' => '2026-03-01', 'time_of_deposit_id' => $deposit->id]);

        $response = $this->actingAs($this->odooUser)->patch(
            route('update.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id]),
            ['expiry_date' => '2026-03-01', 'renewal_date' => '07/01/2026', 'interest_rate' => '12', 'interest_amount' => '3000']
        );

        $this->assertPassed($response);
        $this->assertSame('2026-07-01', (string) $deposit->fresh()->end_date);
        $this->assertCount(0, $this->renewalRows($deposit));
    }

    public function test_deleting_a_renewal_removes_its_statement_row(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $history = TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->orderByDesc('id')->first();

        $response = $this->actingAs($this->plainUser)->delete(
            route('delete.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id])
        );

        $this->assertNull($response->exception);
        $response->assertRedirect();
        $this->assertCount(0, $this->renewalRows($deposit));
    }

    /** فورم تعديل التجديد بيبعت المبلغ زي ما هو ، فلازم يبقى بالقروش ومن صف الكشف */
    public function test_the_renewal_edit_form_shows_the_interest_with_its_piasters(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $history = TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->orderByDesc('id')->first();

        $response = $this->actingAs($this->plainUser)->get(
            route('edit.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id])
        );

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('formDefaults.interest_amount', '2,520.55'));
    }

    /* ───────────── أودو بيقع في النص ───────────── */

    /**
     * * لو أودو وقع لازم مفيش حاجة تتغير ، عشان إعادة المحاولة تكمّل الشغل
     */
    private function snapshot($deposit): array
    {
        $fresh = $deposit->fresh();

        return [
            'status' => $fresh->status,
            'end_date' => (string) $fresh->end_date,
            'start_date' => (string) $fresh->start_date,
            'store_break' => $fresh->store_break_journal_entry_id,
            'rows' => $this->rowsOf($deposit)->map(fn ($row) => $row->id.':'.$row->date.':'.(float) $row->debit.':'.$row->interest_journal_entry_id)->sort()->values()->all(),
        ];
    }

    private function assertOdooFailedAndNothingChanged($response, array $before, $deposit): void
    {
        $this->assertNotNull($response->exception, 'Odoo was expected to be called and to fail');
        $this->assertSame($before, $this->snapshot($deposit));
    }

    public function test_reversing_a_certificate_break_changes_nothing_when_odoo_fails(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('cd');
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('cd', 'apply.break.to.{kind}', $deposit), [
            'break_date' => '2026-02-01', 'break_interest_amount' => '1500', 'break_charge_amount' => '0',
            'amount' => '100000', 'settlement_account_id' => $this->account->id,
        ]));
        DB::table('certificates_of_deposits')->where('id', $deposit->id)->update(['store_break_journal_entry_id' => 123]);
        CurrentAccountBankStatement::where('certificate_of_deposit_id', $deposit->id)->where('is_break_interest', 1)->update(['interest_journal_entry_id' => 456]);
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->actingAs($this->odooUser)->post($this->url('cd', 'reverse.broken.to.{kind}', $deposit));

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
    }

    public function test_reversing_a_time_deposit_break_changes_nothing_when_odoo_fails(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('td', 'apply.break.to.{kind}', $deposit), [
            'break_date' => '2026-02-01', 'break_interest_amount' => '1500', 'break_charge_amount' => '0',
            'amount' => '100000', 'settlement_account_id' => $this->account->id,
        ]));
        DB::table('time_of_deposits')->where('id', $deposit->id)->update(['store_break_journal_entry_id' => 123]);
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->actingAs($this->odooUser)->post($this->url('td', 'reverse.broken.to.{kind}', $deposit));

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
    }

    /** الاستحقاق اللي فايدته صفر: العكس بقى بيفك قيد الأصل ، فلازم يبقى قبل المسح */
    public function test_reversing_a_zero_interest_maturity_changes_nothing_when_odoo_fails(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('td', 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01', 'actual_interest_amount' => '0', 'settlement_account_id' => $this->account->id,
        ]));
        DB::table('time_of_deposits')->where('id', $deposit->id)->update(['store_break_journal_entry_id' => 987654]);
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->actingAs($this->odooUser)->post($this->url('td', 'reverse.deposit.to.{kind}', $deposit));

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
    }

    /** عكس استحقاق فايدته صفر بيفك قيد الأصل في أودو ويفضّي العمود */
    public function test_reversing_a_zero_interest_maturity_removes_the_principal_entry(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('td', 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01', 'actual_interest_amount' => '0', 'settlement_account_id' => $this->account->id,
        ]));
        DB::table('time_of_deposits')->where('id', $deposit->id)->update(['store_break_journal_entry_id' => 987654]);
        $odoo = FakeOdooJournalEntries::install($this->odoo());

        $response = $this->actingAs($this->odooUser)->post($this->url('td', 'reverse.deposit.to.{kind}', $deposit));

        $this->assertNull($response->exception, $response->exception ? $response->exception->getMessage() : '');
        $this->assertSame(['unlink:987654'], $odoo->calls);
        $this->assertNull($deposit->fresh()->store_break_journal_entry_id);
        $this->assertSame(TimeOfDeposit::RUNNING, $deposit->fresh()->getStatus());
    }

    public function test_reversing_a_certificate_maturity_changes_nothing_when_odoo_fails(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('cd');
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('cd', 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01', 'actual_interest_amount' => '1200', 'settlement_account_id' => $this->account->id,
        ]));
        DB::table('certificates_of_deposits')->where('id', $deposit->id)->update(['store_break_journal_entry_id' => 123]);
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->actingAs($this->odooUser)->post($this->url('cd', 'reverse.deposit.to.{kind}', $deposit));

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
    }

    /** المستخدمين بيعيدوا المحاولة لما الحفظ يقع: المحاولة التانية لازم توصل أودو تاني */
    public function test_a_renewal_writes_nothing_when_odoo_fails_so_a_retry_is_not_refused(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $this->odooIsDown();

        $first = $this->renew($this->odooUser, $deposit, '2026-03-01', '06/01/2026', '10');

        $this->assertNotNull($first->exception, 'Odoo was expected to be called and to fail');
        $this->assertSame(0, TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->count());
        $this->assertCount(0, $this->renewalRows($deposit));
        $this->assertSame('2026-03-01', (string) $deposit->fresh()->end_date);

        $retry = $this->renew($this->odooUser, $deposit->fresh(), '2026-03-01', '06/01/2026', '10');
        $this->assertNotNull($retry->exception, 'the retry reaches Odoo again instead of being refused as a duplicate');
    }

    public function test_editing_a_renewal_changes_nothing_when_odoo_fails(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $history = TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->orderByDesc('id')->first();
        $this->linkBank();
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->actingAs($this->odooUser)->patch(
            route('update.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id]),
            ['expiry_date' => '2026-03-05', 'renewal_date' => '06/01/2026', 'interest_rate' => '10', 'interest_amount' => '2,400']
        );

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
        $this->assertSame('2026-03-01', (string) $history->fresh()->expiry_date);
    }

    /* ───────────── أرصدة الكشف بعد المسح ───────────── */

    private function balancesOf(): array
    {
        return $this->balancesOfAccount($this->account->id, false);
    }

    private function balancesOfAccount(int $accountId, bool $withCredit = true): array
    {
        return CurrentAccountBankStatement::where('financial_institution_account_id', $accountId)
            ->orderBy('full_date')->get()
            ->map(fn ($row) => $row->date.':'.(float) $row->debit.($withCredit ? '/'.(float) $row->credit : '').':'.(float) $row->beginning_balance.':'.(float) $row->end_balance)
            ->all();
    }

    /** مسح التجديد بيعيد حساب الصفوف اللي بعده: فايدة 04-30 ترجع تبدأ من صفر */
    public function test_deleting_a_renewal_recalculates_the_balances_after_it(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('td', 'apply.period.interest.to.{kind}', $deposit->fresh()), [
            'periodic_interest_amount' => '1500', 'periodic_interest_date' => '2026-04-30',
        ]));
        $history = TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->orderByDesc('id')->first();

        $this->actingAs($this->plainUser)->delete(
            route('delete.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id])
        )->assertRedirect();

        $this->assertSame(['2026-04-30:1500:0:1500'], $this->balancesOf());
    }

    /** مسح فايدة مش آخر واحدة من View Periodic Interests */
    public function test_deleting_an_earlier_periodic_interest_recalculates_the_balances_after_it(): void
    {
        $deposit = $this->makeDeposit('td');
        foreach (['2026-03-31' => '1000', '2026-04-30' => '1500'] as $date => $amount) {
            $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('td', 'apply.period.interest.to.{kind}', $deposit->fresh()), [
                'periodic_interest_amount' => $amount, 'periodic_interest_date' => $date,
            ]));
        }
        $first = CurrentAccountBankStatement::where('time_of_deposit_id', $deposit->id)->where('date', '2026-03-31')->firstOrFail();

        $this->actingAs($this->plainUser)->delete(route('delete.period.interest.to.time.of.deposit', [
            'company' => $this->company->id, 'financialInstitution' => $this->bank->id, 'timeOfDeposit' => $deposit->id, 'currentAccountBankStatement' => $first->id,
        ]))->assertRedirect();

        $this->assertSame(['2026-04-30:1500:0:1500'], $this->balancesOf());
    }

    private function laterRow(string $date, float $debit, ?int $accountId = null): CurrentAccountBankStatement
    {
        return CurrentAccountBankStatement::create([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $accountId ?: $this->account->id,
            'date' => $date, 'debit' => $debit, 'credit' => 0, 'beginning_balance' => 0,
            'comment_en' => 'Later row', 'comment_ar' => 'Later row',
        ]);
    }

    private function destroyDeposit($deposit, ?User $user = null)
    {
        $kind = $deposit instanceof TimeOfDeposit ? 'td' : 'cd';

        return $this->actingAs($user ?: $this->plainUser)->delete(route($kind === 'td' ? 'delete.time.of.deposit' : 'delete.certificates.of.deposit', [
            'company' => $this->company->id, 'financialInstitution' => $this->bank->id, $kind === 'td' ? 'timeOfDeposit' : 'certificatesOfDeposit' => $deposit->id,
        ]));
    }

    /** مسح وديعة عليها فايدة وتجديد: الصف اللي بعدهم على نفس الحساب يرجع يبدأ من صفر */
    public function test_deleting_a_deposit_recalculates_the_balances_after_its_rows(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('td', 'apply.period.interest.to.{kind}', $deposit->fresh()), [
            'periodic_interest_amount' => '1000', 'periodic_interest_date' => '2026-02-15',
        ]));
        $this->assertPassed($this->renew($this->plainUser, $deposit->fresh(), '2026-03-01', '06/01/2026', '10'));
        $this->laterRow('2026-05-10', 100);

        $this->destroyDeposit($deposit)->assertRedirect();

        $this->assertSame(['2026-05-10:100:0:100'], $this->balancesOf());
    }

    /** فوايد الوديعة كلها بتتمسح مرة واحدة: الصف اللي بعدها بيتحسب مرة واحدة بس */
    public function test_deleting_a_deposit_with_several_interests_recalculates_the_later_rows_once(): void
    {
        $deposit = $this->makeDeposit('td');
        foreach (['2026-01-31' => '1000', '2026-02-28' => '900', '2026-03-31' => '800', '2026-04-30' => '700'] as $date => $amount) {
            $this->assertPassed($this->actingAs($this->plainUser)->post($this->url('td', 'apply.period.interest.to.{kind}', $deposit->fresh()), [
                'periodic_interest_amount' => $amount, 'periodic_interest_date' => $date,
            ]));
        }
        $later = $this->laterRow('2026-05-10', 100);
        $laterUpdates = 0;
        DB::listen(function ($query) use (&$laterUpdates, $later) {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update') && in_array($later->id, array_filter($query->bindings, 'is_scalar'))) {
                $laterUpdates++;
            }
        });

        $this->destroyDeposit($deposit)->assertRedirect();

        $this->assertSame(['2026-05-10:100:0:100'], $this->balancesOf());
        $this->assertLessThanOrEqual(2, $laterUpdates, "the later row was updated $laterUpdates times");
    }

    /** وديعة اتخصمت من حساب X ورجوعها على حساب الاستحقاق ($this->account) */
    private function depositDeductedFromAnotherAccount(string $kind): array
    {
        $deductedFrom = $this->makeAccount();
        $deposit = $this->makeDeposit($kind, ['deducted_from_account_id' => $deductedFrom->id]);
        $deposit->handleDeductedForBankStatement($this->bank->id, '2026-01-01', 100000, $this->company->id, $deductedFrom->id, $deposit->getAccountNumber());

        return [$deductedFrom, $deposit->fresh()];
    }

    /** مسح وديعة استحقت على حساب غير اللي اتخصمت منه: أصل الوديعة مايفضلش في رصيد حساب الاستحقاق */
    #[DataProvider('kinds')]
    public function test_deleting_a_matured_deposit_recalculates_the_maturity_account_too(string $kind): void
    {
        [$deductedFrom, $deposit] = $this->depositDeductedFromAnotherAccount($kind);
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01', 'actual_interest_amount' => '1500', 'settlement_account_id' => $this->account->id,
        ]));
        $this->laterRow('2026-05-10', 100);

        $this->destroyDeposit($deposit)->assertRedirect();

        $this->assertSame(['2026-05-10:100/0:0:100'], $this->balancesOfAccount($this->account->id));
        $this->assertSame([], $this->balancesOfAccount($deductedFrom->id));
    }

    /** مسح وديعة متجددة اتخصمت من حساب تاني: صف التجديد مايفضلش في رصيد حساب الاستحقاق */
    public function test_deleting_a_renewed_deposit_recalculates_the_maturity_account_too(): void
    {
        [, $deposit] = $this->depositDeductedFromAnotherAccount('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $this->laterRow('2026-05-10', 100);

        $this->destroyDeposit($deposit)->assertRedirect();

        $this->assertSame(['2026-05-10:100/0:0:100'], $this->balancesOfAccount($this->account->id));
    }

    /** لو أودو مارضيش يمسح قيد التجديد ، الوديعة ماتتمسحش */
    public function test_a_deposit_whose_renewal_entry_cannot_be_removed_from_odoo_is_not_deleted(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $this->renewalRows($deposit)->first()->update(['interest_journal_entry_id' => 142]);
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->destroyDeposit($deposit, $this->odooUser);

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
        $this->assertNotNull($deposit->fresh());
    }

    /** تعديل تاريخ بداية وديعة عليها تجديد: المبلغ يتخصم مرة واحدة بس من الحساب */
    public function test_moving_the_start_date_of_a_renewed_deposit_deducts_it_once(): void
    {
        [$deductedFrom, $deposit] = $this->depositDeductedFromAnotherAccount('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $this->laterRow('2026-02-01', 50, $deductedFrom->id);
        $deposit = $deposit->fresh();

        $response = $this->actingAs($this->plainUser)->put(route('update.time.of.deposit', [
            'company' => $this->company->id, 'financialInstitution' => $this->bank->id, 'timeOfDeposit' => $deposit->id,
        ]), [
            'start_date' => '2026-03-15', 'end_date' => '2026-06-01', 'account_number' => $deposit->account_number,
            'amount' => '100000', 'currency' => 'EGP', 'interest_rate' => '10', 'interest_amount' => '1000',
            'maturity_amount_added_to_account_id' => $this->account->id, 'deducted_from_account_id' => $deductedFrom->id,
            'is_at_maturity' => 1, 'odoo_code' => 'GUARD-DEPOSIT',
        ]);
        $this->assertNull($response->exception, $response->exception ? $response->exception->getMessage() : '');
        $response->assertRedirect();

        $this->assertSame([
            '2026-02-01:50/0:0:50',
            '2026-03-15:0/100000:50:-99950',
        ], $this->balancesOfAccount($deductedFrom->id));
    }

    /* ───────────── أودو بيقع وهو بينزّل فايدة أو استحقاق أو كسر ───────────── */

    /** المستخدم بيعيد المحاولة لما الحفظ يقع: المحاولة التانية لازم توصل أودو تاني مش تترفض كتكرار */
    #[DataProvider('kinds')]
    public function test_a_periodic_interest_writes_nothing_when_odoo_fails_so_a_retry_is_not_refused(string $kind): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit($kind);
        $this->odooIsDown();
        $payload = ['periodic_interest_amount' => '1000', 'periodic_interest_date' => '2026-01-31'];

        $first = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.period.interest.to.{kind}', $deposit), $payload);

        $this->assertNotNull($first->exception, 'Odoo was expected to be called and to fail');
        $this->assertCount(0, $this->rowsOf($deposit));

        $retry = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.period.interest.to.{kind}', $deposit), $payload);
        $this->assertNotNull($retry->exception, 'the retry reaches Odoo again instead of being refused as a duplicate');
    }

    #[DataProvider('kinds')]
    public function test_a_maturity_changes_nothing_when_odoo_fails(string $kind): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit($kind);
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01', 'actual_interest_amount' => '1500', 'settlement_account_id' => $this->account->id,
        ]);

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
    }

    #[DataProvider('kinds')]
    public function test_a_break_changes_nothing_when_odoo_fails(string $kind): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit($kind);
        $before = $this->snapshot($deposit);
        $this->odooIsDown();

        $response = $this->actingAs($this->odooUser)->post($this->url($kind, 'apply.break.to.{kind}', $deposit), [
            'break_date' => '2026-02-01', 'break_interest_amount' => '1500', 'break_charge_amount' => '200',
            'amount' => '100000', 'settlement_account_id' => $this->account->id,
        ]);

        $this->assertOdooFailedAndNothingChanged($response, $before, $deposit);
    }

    /* ───────────── تعديل وديعة استحقت أو اتكسرت ───────────── */

    private function updateDeposit($deposit)
    {
        $kind = $deposit instanceof TimeOfDeposit ? 'td' : 'cd';
        $deposit = $deposit->fresh();

        return $this->actingAs($this->plainUser)->put(route($kind === 'td' ? 'update.time.of.deposit' : 'update.certificates.of.deposit', [
            'company' => $this->company->id, 'financialInstitution' => $this->bank->id, $kind === 'td' ? 'timeOfDeposit' : 'certificatesOfDeposit' => $deposit->id,
        ]), [
            'start_date' => '2026-01-01', 'end_date' => '2026-03-01', 'account_number' => $deposit->account_number,
            'amount' => '100000', 'currency' => 'EGP', 'interest_rate' => '10', 'interest_amount' => '1000',
            'maturity_amount_added_to_account_id' => $this->account->id, 'deducted_from_account_id' => $this->account->id,
            'is_at_maturity' => 1, 'odoo_code' => 'GUARD-DEPOSIT', 'type' => $deposit->getStatus(),
        ]);
    }

    private function rowsWithDebit($deposit, float $debit)
    {
        return $this->rowsOf($deposit)->filter(fn ($row) => (float) $row->debit === $debit);
    }

    /** حفظ فورم التعديل من غير تغيير: فايدة الكسر تفضل في الكشف والوديعة لسه مكسورة */
    #[DataProvider('kinds')]
    public function test_editing_a_broken_deposit_keeps_its_break_interest(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.break.to.{kind}', $deposit), [
            'break_date' => '2026-02-01', 'break_interest_amount' => '1500', 'break_charge_amount' => '0',
            'amount' => '100000', 'settlement_account_id' => $this->account->id,
        ]));

        $this->assertPassed($this->updateDeposit($deposit));

        $this->assertSame($deposit::BROKEN, $deposit->fresh()->getStatus());
        $this->assertCount(1, $this->rowsWithDebit($deposit, 1500.0), 'the break interest row is still in the statement');
    }

    #[DataProvider('kinds')]
    public function test_editing_a_matured_deposit_keeps_its_maturity_interest(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.deposit.to.{kind}', $deposit), [
            'deposit_date' => '2026-03-01', 'actual_interest_amount' => '1500', 'settlement_account_id' => $this->account->id,
        ]));

        $this->assertPassed($this->updateDeposit($deposit));

        $this->assertSame($deposit::MATURED, $deposit->fresh()->getStatus());
        $this->assertCount(1, $this->rowsWithDebit($deposit, 1500.0), 'the maturity interest row is still in the statement');
    }

    /** السلوك القديم بيفضل: تعديل الوديعة بيشيل الفوايد الدورية */
    #[DataProvider('kinds')]
    public function test_editing_a_deposit_still_removes_its_periodic_interests(string $kind): void
    {
        $deposit = $this->makeDeposit($kind);
        $this->assertPassed($this->actingAs($this->plainUser)->post($this->url($kind, 'apply.period.interest.to.{kind}', $deposit), [
            'periodic_interest_amount' => '700', 'periodic_interest_date' => '2026-01-31',
        ]));

        $this->assertPassed($this->updateDeposit($deposit));

        $this->assertCount(0, $this->rowsWithDebit($deposit, 700.0));
    }

    /* ───────────── تفاصيل التجديد ───────────── */

    private function lastHistoryOf(TimeOfDeposit $deposit): TdRenewalDateHistory
    {
        return TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->orderByDesc('id')->first();
    }

    private function editRenewal(User $user, TimeOfDeposit $deposit, TdRenewalDateHistory $history, array $payload)
    {
        return $this->actingAs($user)->patch(
            route('update.time.of.deposit.renewal.date', ['company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id]),
            $payload
        );
    }

    /** نفس التجديد بتاريخ مكتوب MM/DD/YYYY (الشكل اللي الـ model بيقبله) */
    public function test_the_same_renewal_is_refused_when_the_expiry_date_is_written_another_way(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));

        $second = $this->renew($this->plainUser, $deposit->fresh(), '03/01/2026', '06/01/2026', '10');

        $this->assertNull($second->exception);
        $second->assertSessionHas('fail');
        $this->assertSame(2, TdRenewalDateHistory::where('time_of_deposit_id', $deposit->id)->count());
        $this->assertCount(1, $this->renewalRows($deposit));
    }

    /** تعديل التجديد بفايدة صفر: القيد القديم يتفك ومايتعملش قيد بصفر */
    public function test_editing_a_renewal_to_zero_interest_posts_no_odoo_entry(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $odoo = FakeOdooJournalEntries::install($this->odoo());
        $this->assertPassed($this->renew($this->odooUser, $deposit, '2026-03-01', '06/01/2026', '10'));

        $response = $this->editRenewal($this->odooUser, $deposit->fresh(), $this->lastHistoryOf($deposit), [
            'expiry_date' => '2026-03-01', 'renewal_date' => '06/01/2026', 'interest_rate' => '10', 'interest_amount' => '0',
        ]);

        $this->assertPassed($response);
        $this->assertSame([2520.55], array_map(fn ($amount) => round($amount, 2), $odoo->createdAmounts()), 'only the renewal entry was made');
        $this->assertNull($this->renewalRows($deposit)->first()->interest_journal_entry_id);
    }

    /** حساب الاستحقاق اتغيّر بعد التجديد: تعديله يفضل على الحساب اللي صفه عليه */
    public function test_editing_a_renewal_posts_to_the_account_of_its_statement_row(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $odoo = FakeOdooJournalEntries::install($this->odoo());
        $journals = [];
        $this->odoo()->respond('execute_kw', function (array $args) use ($odoo, &$journals) {
            if (($args[3] ?? null) === 'account.bank.statement.line' && ($args[4] ?? null) === 'create') {
                $journals[] = $args[5][0]['journal_id'] ?? null;
            }

            return $odoo->answer($args);
        });
        $this->assertPassed($this->renew($this->odooUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $accountB = $this->makeAccount(['odoo_id' => 5502, 'journal_id' => 67]);
        TimeOfDeposit::where('id', $deposit->id)->update(['maturity_amount_added_to_account_id' => $accountB->id]);

        $response = $this->editRenewal($this->odooUser, $deposit->fresh(), $this->lastHistoryOf($deposit), [
            'expiry_date' => '2026-03-01', 'renewal_date' => '06/01/2026', 'interest_rate' => '10', 'interest_amount' => '2,520.55',
        ]);

        $this->assertPassed($response);
        $this->assertSame($this->account->id, (int) $this->renewalRows($deposit)->first()->financial_institution_account_id);
        $this->assertSame([66, 66], $journals, 'both entries are on the journal of the row account');
    }

    /** تجديدين على حسابين مختلفين: مسح الوديعة بيعيد حساب الحسابين */
    public function test_deleting_a_deposit_renewed_on_two_accounts_recalculates_both(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $accountB = $this->makeAccount();
        TimeOfDeposit::where('id', $deposit->id)->update(['maturity_amount_added_to_account_id' => $accountB->id]);
        $this->assertPassed($this->renew($this->plainUser, $deposit->fresh(), '2026-06-01', '09/01/2026', '10'));
        $this->laterRow('2026-10-01', 100);
        $this->laterRow('2026-10-01', 100, $accountB->id);

        $this->destroyDeposit($deposit)->assertRedirect();

        $this->assertSame(['2026-10-01:100/0:0:100'], $this->balancesOfAccount($this->account->id));
        $this->assertSame(['2026-10-01:100/0:0:100'], $this->balancesOfAccount($accountB->id));
    }

    /** بعد تجديدين ، مسح التاني بيرجّع فايدة الوديعة لفايدة التجديد الأول */
    public function test_deleting_the_last_renewal_brings_back_the_interest_of_the_one_before(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $this->assertPassed($this->renew($this->plainUser, $deposit->fresh(), '2026-06-01', '09/01/2026', '12'));

        $this->actingAs($this->plainUser)->delete(route('delete.time.of.deposit.renewal.date', [
            'company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $this->lastHistoryOf($deposit)->id,
        ]))->assertRedirect();

        $fresh = $deposit->fresh();
        $this->assertSame('2026-06-01', (string) $fresh->end_date);
        $this->assertEqualsWithDelta(2520.55, (float) $fresh->interest_amount, 0.01);
    }

    /** مسح آخر تجديد بيرجّع الوديعة لفايدتها الأصلية */
    public function test_deleting_the_only_renewal_brings_back_the_original_interest(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));

        $this->actingAs($this->plainUser)->delete(route('delete.time.of.deposit.renewal.date', [
            'company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $this->lastHistoryOf($deposit)->id,
        ]))->assertRedirect();

        $fresh = $deposit->fresh();
        $this->assertSame('2026-03-01', (string) $fresh->end_date);
        $this->assertEqualsWithDelta(1000, (float) $fresh->interest_amount, 0.01);
    }

    /** تجديد وديعة تانية في نفس الشركة مايتعدلش ولا يتمسح من رابط الوديعة دي */
    public function test_a_renewal_of_another_deposit_cannot_be_edited_or_deleted_from_this_one(): void
    {
        $deposit = $this->makeDeposit('td');
        $other = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $other, '2026-03-01', '06/01/2026', '10'));
        $history = $this->lastHistoryOf($other);

        $edit = $this->editRenewal($this->plainUser, $deposit, $history, [
            'expiry_date' => '2026-03-01', 'renewal_date' => '07/01/2026', 'interest_rate' => '12', 'interest_amount' => '3000',
        ]);
        $delete = $this->actingAs($this->plainUser)->delete(route('delete.time.of.deposit.renewal.date', [
            'company' => $this->company->id, 'timeOfDeposit' => $deposit->id, 'TdRenewalDateHistory' => $history->id,
        ]));

        $edit->assertNotFound();
        $delete->assertNotFound();
        $this->assertSame('2026-06-01', (string) $history->fresh()->renewal_date);
        $this->assertSame('2026-03-01', (string) $deposit->fresh()->end_date);
    }

    /* ───────────── الودايع > تأكيد الاستحقاق بعد التجديد ───────────── */

    /** الصف اللي شاشة الودايع بتبعته لـ Vue ، ومنه بوب اب الاستحقاق بيتعبى */
    private function runningRowOf(TimeOfDeposit $deposit): array
    {
        $page = $this->actingAs($this->plainUser)->get(route('view.time.of.deposit', [
            'company' => $this->company->id, 'financialInstitution' => $this->bank->id, 'active' => TimeOfDeposit::RUNNING,
        ]));
        $this->assertNull($page->exception, $page->exception?->getMessage() ?? '');
        $row = collect($page->viewData('page')['props']['deposits'][TimeOfDeposit::RUNNING])->firstWhere('id', $deposit->id);
        $this->assertNotNull($row, 'The deposit is not on the running tab');

        return $row;
    }

    private function interestRowsOf(TimeOfDeposit $deposit): array
    {
        return CurrentAccountBankStatement::where('time_of_deposit_id', $deposit->id)
            ->where('debit', '>', 0)->where('debit', '<>', $deposit->amount)
            ->orderBy('date')->pluck('debit', 'date')->map(fn ($debit) => (float) $debit)->all();
    }

    /** 100,000 بـ 10% من 2026-03-01 لـ 2026-06-01 = 2,520.55 ، اتسجلت في الكشف وقت التجديد */
    public function test_accepting_the_suggested_interest_after_a_renewal_records_the_term_interest_once(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $row = $this->runningRowOf($deposit);

        $this->assertSame(0.0, (float) $row['maturity_interest_amount']);

        $this->assertPassed($this->actingAs($this->plainUser)->post($row['apply_deposit_url'], [
            'deposit_date' => '2026-06-01',
            'actual_interest_amount' => $row['maturity_interest_amount'],
            'settlement_account_id' => $row['settlement_account_id'],
        ]));
        $this->assertSame(['2026-03-01' => 2520.55], $this->interestRowsOf($deposit));
        $this->assertSame(TimeOfDeposit::MATURED, $deposit->fresh()->status);
    }

    public function test_a_deposit_that_was_never_renewed_still_suggests_its_interest(): void
    {
        $deposit = $this->makeDeposit('td');

        $this->assertSame(1000.0, (float) $this->runningRowOf($deposit)['maturity_interest_amount']);
    }

    public function test_only_the_renewal_of_the_current_term_counts_as_recorded(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        $this->assertPassed($this->renew($this->plainUser, $deposit->fresh(), '2026-06-01', '09/01/2026', '12'));

        $this->assertSame(0.0, (float) $this->runningRowOf($deposit)['maturity_interest_amount']);
    }

    /** تجديدات قديمة مالهاش صف في الكشف (زي الوديعتين 40 و 44 في vero) */
    public function test_a_renewal_without_a_statement_row_still_suggests_the_interest(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->assertPassed($this->renew($this->plainUser, $deposit, '2026-03-01', '06/01/2026', '10'));
        CurrentAccountBankStatement::where('time_of_deposit_id', $deposit->id)->where('is_td_renewal', 1)->delete();

        $this->assertSame(2520.55, (float) $this->runningRowOf($deposit)['maturity_interest_amount']);
    }

    /* ───────────── الفحص نفسه ───────────── */

    public function test_the_check_passes_when_everything_is_linked(): void
    {
        $this->linkBank();
        $deposit = $this->makeDeposit('td');
        $this->be($this->odooUser);

        $this->assertNull($deposit->interestOdooLinkError('2026-11-15'));
    }

    public function test_the_check_names_the_bank_when_the_revenue_link_is_missing(): void
    {
        $deposit = $this->makeDeposit('td');
        $this->be($this->odooUser);

        $this->assertStringContainsString($this->bank->getName(), (string) $deposit->interestOdooLinkError('2026-11-15'));
    }

    /** صف «All» القديم (بنك فاضي) مايتحسبش ربط للبنك ده */
    public function test_a_row_without_a_bank_does_not_count_as_a_link(): void
    {
        DB::table('interest_revenue_accounts')->insert([
            'company_id' => $this->company->id,
            'financial_institution_id' => null,
            'odoo_code' => 'GUARD-ALL',
            'odoo_id' => 4402,
        ]);
        $deposit = $this->makeDeposit('td');
        $this->be($this->odooUser);

        $this->assertNotNull($deposit->interestOdooLinkError('2026-11-15'));
    }

    public function test_the_check_is_silent_without_odoo_credentials_or_before_the_start_date(): void
    {
        $deposit = $this->makeDeposit('td');

        $this->be($this->plainUser);
        $this->assertNull($deposit->interestOdooLinkError('2026-11-15'));

        $this->be($this->odooUser);
        $this->assertNull($deposit->interestOdooLinkError('2024-12-31'));
    }
}
