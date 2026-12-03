<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\FactoringCompany;
use App\Models\FinancialInstitution;
use App\Models\FinancialInstitutionAccount;
use App\Models\LeasingCompany;
use App\Services\DemoCompany\DemoContext;

/**
 * Banks with their current accounts (EGP, USD and EURO), one account owned by a shareholder,
 * and the leasing and factoring companies.
 *
 * Saved in context:
 *  - banks: [bank key => financial institution id]
 *  - accounts.{CURRENCY}: [['bank' => key, 'fi' => id, 'number' => account number], ...]
 */
class BanksStep implements DemoStep
{
    /**
     * key => [bank name in the banks table, branch, accounts as [currency, opening balance, interest %]].
     * The first account of each bank is created with the bank, the rest through "Add Account".
     */
    public const BANKS = [
        'nbe' => ['National Bank of Egypt (NBE)', 'Smart Village Branch', [['EGP', 18500000, 4.5], ['USD', 240000, 0.5]]],
        'misr' => ['Banque Misr', 'Mohandessin Branch', [['EGP', 9800000, 4.0], ['EURO', 160000, 0.25], ['USD', 220000, 0.5]]],
        'cib' => ['Commercial International Bank  (CIB)', 'Nile City Branch', [['EGP', 28000000, 5.0], ['USD', 310000, 0.75]]],
        'hsbc' => ['HSBC Bank Egypt S.A.E', 'Maadi Branch', [['EGP', 4200000, 3.5], ['USD', 485000, 0.5]]],
        'aaib' => ['Arab African International Bank (AAIB)', 'Garden City Branch', [['EGP', 6300000, 4.25], ['EURO', 90000, 0.25]]],
    ];

    /** How a facility of each bank is named ("CIB Guarantees Line"). */
    public const SHORT_NAMES = ['nbe' => 'NBE', 'misr' => 'Banque Misr', 'cib' => 'CIB', 'hsbc' => 'HSBC', 'aaib' => 'AAIB'];

    public const LEASING_COMPANIES = ['Nile Capital Leasing', 'Horizon Lease Finance'];

    public const FACTORING_COMPANIES = ['Delta Factoring Co.', 'Pyramid Receivables Finance'];

    public function name(): string
    {
        return 'Banks, current accounts, leasing and factoring companies';
    }

    public function covers(): array
    {
        return ['store.financial.institutions', 'financial.institution.store.account', 'leasing.companies.store', 'factoring.companies.store'];
    }

    public function run(DemoContext $context): void
    {
        $sequence = 1;
        foreach (self::BANKS as $key => [$bankName, $branch, $accounts]) {
            $bankId = (int) \DB::table('banks')->where('name_en', $bankName)->value('id');
            if (! $bankId) {
                throw new \App\Services\DemoCompany\DemoStepFailed("The bank [{$bankName}] is not in the banks table.");
            }

            $rows = [];
            foreach ($accounts as [$currency, $balance, $interest]) {
                $rows[] = $this->accountRow($context, $key, $sequence++, $currency, $balance, $interest);
            }

            $context->client->post('store.financial.institutions', $context->companyRoute(), [
                'type' => 'bank',
                'bank_id' => $bankId,
                'branch_name' => $branch,
                'company_account_number' => '1000'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT),
                'accounts' => [array_shift($rows)],
            ]);

            $fiId = (int) FinancialInstitution::query()->where('company_id', $context->company->id)->where('bank_id', $bankId)->value('id');
            $context->put("banks.{$key}", $fiId);
            $context->put("bank_ids.{$key}", $bankId);
            $context->put("bank_view_names.{$key}", (string) \DB::table('banks')->where('id', $bankId)->value('view_name'));

            if ($rows !== []) {
                $context->client->post('financial.institution.store.account', $context->companyRoute(['financialInstitution' => $fiId]), ['accounts' => $rows]);
            }
        }

        $this->shareholderAccount($context, $sequence);
        $this->rememberAccounts($context);

        foreach (self::LEASING_COMPANIES as $name) {
            $context->client->post('leasing.companies.store', $context->companyRoute(), ['name' => $name]);
            $context->push('leasing_companies', (int) LeasingCompany::query()->where('company_id', $context->company->id)->where('name', $name)->value('id'));
        }

        foreach (self::FACTORING_COMPANIES as $name) {
            $context->client->post('factoring.companies.store', $context->companyRoute(), ['name' => $name]);
            $context->push('factoring_companies', (int) FactoringCompany::query()->where('company_id', $context->company->id)->where('name', $name)->value('id'));
        }
    }

    /** A personal account of the first shareholder, kept at CIB (the shareholder-accounts feature). */
    private function shareholderAccount(DemoContext $context, int $sequence): void
    {
        $row = $this->accountRow($context, 'cib', $sequence, 'EGP', 750000, 0);
        $row['is_shareholder_account'] = true;
        $row['shareholder_partner_id'] = $context->get('partners.shareholders')[0];

        $context->client->post('financial.institution.store.account', $context->companyRoute(['financialInstitution' => $context->get('banks.cib')]), ['accounts' => [$row]]);
    }

    private function accountRow(DemoContext $context, string $bankKey, int $sequence, string $currency, float $balance, float $interest): array
    {
        $number = strtoupper($bankKey).'-'.$currency.'-'.str_pad((string) (40000 + $sequence * 137), 6, '0', STR_PAD_LEFT);

        return [
            'account_number' => $number,
            'odoo_code' => '',
            'iban' => 'EG'.str_pad((string) (380019000500000000 + $sequence * 7919), 27, '0', STR_PAD_LEFT),
            'balance_amount' => $balance,
            'balance_date' => $context->openingDate->format('Y-m-d'),
            'currency' => $currency,
            'exchange_rate' => $currency === 'EGP' ? 1 : $this->openingRate($context, $currency),
            'interest_rate' => $interest,
            'min_balance' => $currency === 'EGP' ? 100000 : 5000,
            'is_shareholder_account' => false,
            'shareholder_partner_id' => null,
        ];
    }

    private function openingRate(DemoContext $context, string $currency): float
    {
        return (float) \App\Models\ForeignExchangeRate::query()->where('company_id', $context->company->id)
            ->where('from_currency', $currency)->orderBy('date')->value('exchange_rate');
    }

    private function rememberAccounts(DemoContext $context): void
    {
        $banks = array_flip(array_map('intval', array_filter([
            'nbe' => $context->get('banks.nbe'), 'misr' => $context->get('banks.misr'), 'cib' => $context->get('banks.cib'),
            'hsbc' => $context->get('banks.hsbc'), 'aaib' => $context->get('banks.aaib'),
        ])));

        FinancialInstitutionAccount::query()->where('company_id', $context->company->id)->orderBy('id')->get()
            ->each(function (FinancialInstitutionAccount $account) use ($context, $banks) {
                $entry = ['bank' => $banks[$account->financial_institution_id] ?? null, 'fi' => (int) $account->financial_institution_id, 'number' => $account->account_number, 'id' => $account->id];
                if ($account->is_shareholder_account) {
                    $context->put('accounts.shareholder', $entry);

                    return;
                }
                $context->push('accounts.'.$account->currency, $entry);
            });
    }
}
