<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\Company;
use App\Models\CurrentAccountBankStatement;
use App\Models\FinancialInstitutionAccount;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\User;
use Database\Factories\PartnerFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOdooSettings;
use Tests\Fakes\FakeOdooJournalEntries;
use Tests\TestCase;

/**
 * * أساس تستات عمولة خطاب الضمان
 *
 * * بيشتغل على cashvero_test الحقيقية (كل تست بيرجع في الآخر ، TestCase
 * * عامل DatabaseTransactions) ، وأودو متبدّل بـ FakeOdooJournalEntries فوق
 * * FakeOdooClientFactory ، فخدمة أودو الحقيقية هي اللي بتتنادي
 */
abstract class LgCommissionTestCase extends TestCase
{
    use MakesBanks;
    use MakesOdooSettings;

    /** كل صلاحيات خطاب الضمان + تعديل كشف الحساب (زرار Confirm) */
    protected const PERMISSIONS = [
        'lg_issuance.view', 'lg_issuance.create', 'lg_issuance.update', 'lg_issuance.delete',
        'lg_issuance.cancel', 'lg_issuance.renew', 'lg_issuance.import', 'report_bank_statement.update',
    ];

    protected Company $company;

    protected FinancialInstitutionAccount $account;

    protected User $user;

    protected int $bankId;

    protected int $partnerId;

    protected FakeOdooJournalEntries $odoo;

    /** ROUTING_LOCALE لازم يتظبط قبل ما التطبيق يقوم — راجع BankStatementRowOdooGuardTest */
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

        $this->odoo = FakeOdooJournalEntries::install($this->odoo());

        $this->buildCompany(withOdoo: true);
        $this->user = $this->makeLgUser(withOdooCredentials: true);
        $this->actingAs($this->user);
    }

    /* ───────────────────────── fixtures ───────────────────────── */

    protected function buildCompany(bool $withOdoo): void
    {
        $this->company = $this->makeCompany([
            'odoo_db_url' => $withOdoo ? 'https://odoo.invalid' : null,
            'odoo_db_name' => $withOdoo ? 'fake-db' : null,
            'odoo_integration_start_date' => '2025-01-01',
        ]);

        if ($withOdoo) {
            $this->odooSetting($this->company, [
                'letter_of_guarantee_commission_fees_id' => 501,
                'letter_of_guarantee_issuance_fees_id' => 502,
            ]);
        }

        $bank = $this->bank($this->company);
        $this->bankId = $bank->id;

        $this->account = $this->currentAccount($bank, 'EGP', [
            'account_number' => 'LG-COMMISSION-'.uniqid(),
            'balance_amount' => 0,
            'balance_date' => '2024-01-01',
            'odoo_id' => 301,
            'journal_id' => 302,
        ]);

        $this->partnerId = PartnerFactory::new()->customer()->create([
            'company_id' => $this->company->id,
            'name' => 'Beneficiary',
            'odoo_id' => 401,
        ])->id;
    }

    protected function makeLgUser(bool $withOdooCredentials, ?Company $company = null): User
    {
        // odoo_id متسجل عشان AuthTrait مايعملش authenticate
        $overrides = $withOdooCredentials ? ['odoo_username' => 'tester', 'odoo_db_password' => 'secret', 'odoo_id' => 7] : [];

        return $this->makeUser(self::PERMISSIONS, $company ?? $this->company, 'company-admin', $overrides);
    }

    protected function makeLg(array $attributes = []): LetterOfGuaranteeIssuance
    {
        $id = (int) DB::table('letter_of_guarantee_issuances')->insertGetId(array_merge([
            'company_id' => $this->company->id,
            'partner_id' => $this->partnerId,
            'financial_institution_id' => $this->bankId,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
            'lg_code' => 'LG-'.uniqid(),
            'transaction_name' => 'Commission Test',
            'lg_type' => 'final-lgs',
            'category_name' => LetterOfGuaranteeIssuance::NEW_ISSUANCE,
            'status' => LetterOfGuaranteeIssuance::RUNNING,
            'issuance_date' => '2026-01-10',
            'renewal_date' => '2027-01-10',
            'lg_duration_months' => 12,
            'lg_amount' => 1000000,
            'lg_currency' => 'EGP',
            'lg_commission_rate' => 0.5,
            'lg_commission_amount' => 5000,
            'min_lg_commission_fees' => 0,
            'lg_commission_interval' => 'quarterly',
            'issuance_fees' => 0,
            'lg_fees_and_commission_account_type' => 27,
            'lg_fees_and_commission_account_id' => $this->account->id,
            'is_activated' => 1,
        ], $attributes));

        return LetterOfGuaranteeIssuance::findOrFail($id);
    }

    /**
     * * بيبني صفوف العمولة بالكود الحقيقي (HasCommissionStatements) ، من
     * * تاريخ الحركة (تاريخ التفعيل في خطاب الدفعة المقدمة) زي store
     */
    protected function storeCommissionRows(LetterOfGuaranteeIssuance $lg, ?int $renewalHistoryId = null, ?string $fromDate = null, ?int $durationMonths = null): void
    {
        $months = $durationMonths ?? (int) $lg->lg_duration_months;
        $lg->storeCommissionAmountCreditBankStatement(
            (string) $lg->getLgCommissionInterval(),
            (int) ceil($months / 3),
            $fromDate ?? $lg->getMovementDate(),
            $this->account->getOpeningBalanceDate(),
            max((float) $lg->getMinLgCommissionFees(), (float) $lg->getLgCommissionAmount()),
            $this->account->id,
            'Commission Test',
            $lg->getLgType(),
            $lg->postsAsOpeningBalance(),
            $renewalHistoryId
        );
    }

    /**
     * @return Collection<int, CurrentAccountBankStatement>
     */
    protected function commissionRows(LetterOfGuaranteeIssuance $lg): Collection
    {
        return CurrentAccountBankStatement::withoutGlobalScope('only_active')
            ->where('letter_of_guarantee_issuance_id', $lg->id)
            ->where('is_commission_fees', 1)
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }
}
