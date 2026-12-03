<?php

namespace App\Services\DemoCompany\Steps;

use App\Enums\LcTypes;
use App\Enums\LgTypes;
use App\Models\AccountType;
use App\Models\FactoringContract;
use App\Models\LetterOfCreditFacility;
use App\Models\LetterOfGuaranteeFacility;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * LG facilities (terms for each LG type), LC facilities (unsecured and fully secured against a
 * CD), and factoring contracts (with and without recourse). One of each was renewed during the
 * year. Every bank that still has no LG or LC facility then gets a plain EGP one (unsecured for LCs)
 * running a year from today; no LG or LC is issued on those.
 *
 * Saved in context: lg_facilities => [['fi', 'id', 'currency', 'limit', 'bank']], lc_facilities.{type} => [...],
 * factoring_contracts.{recourse} => ['id', 'company', 'currency', 'limit']
 */
class TradeFacilitiesStep implements DemoStep
{
    public function name(): string
    {
        return 'LG and LC facilities, factoring contracts';
    }

    public function covers(): array
    {
        return [
            'store.letter.of.guarantee.facility', 'letter-of-guarantee-facility.renew',
            'store.letter.of.credit.facility', 'letter-of-credit-facility.renew',
            'factoring.contracts.store', 'factoring.contracts.renew',
        ];
    }

    public function run(DemoContext $context): void
    {
        $open = $context->openingDate;

        $this->lgFacility($context, 'nbe', 'NBE LG Facility 2026', 'EGP', 40000000, $open->subMonths(5), $this->endedDuringTheYear($context, 50), renew: true);
        $this->lgFacility($context, 'cib', 'CIB Guarantees Line', 'EGP', 25000000, $open->addDays(3), $open->addYear()->addDays(3));
        $this->lgFacility($context, 'hsbc', 'HSBC USD Guarantees', 'USD', 1500000, $open->addDays(8), $open->addYear()->addDays(8));

        $this->lcFacility($context, 'misr', 'Banque Misr Import LC Line', LetterOfCreditFacility::UNSECURED, 'EGP', 120000000, $open->subMonths(3), $this->endedDuringTheYear($context, 70), renew: true);
        $this->lcFacility($context, 'nbe', 'NBE Secured LC Line', LetterOfCreditFacility::FULLY_SECURED, 'EGP', 3500000, $open->addDays(6), $open->addYear()->addDays(6));

        $companies = $context->get('factoring_companies');
        $this->factoringContract($context, $companies[0], FactoringContract::WITH_RECOURSE, 'EGP', 12000000, 1800000, $open->subMonths(2), $this->endedDuringTheYear($context, 80), renew: true);
        $this->factoringContract($context, $companies[1], FactoringContract::WITHOUT_RECOURSE, 'EGP', 8000000, 0, $open->addDays(4), $open->addYear()->addDays(4));

        $this->fillTheOtherBanks($context);
    }

    private function fillTheOtherBanks(DemoContext $context): void
    {
        $end = $context->today->addMonthsNoOverflow(12);
        foreach (array_keys(BanksStep::BANKS) as $index => $bank) {
            $fi = $context->get("banks.{$bank}");
            $name = BanksStep::SHORT_NAMES[$bank];
            $start = $context->openingDate->addDays(10 + $index);

            if (! LetterOfGuaranteeFacility::query()->where('company_id', $context->company->id)->where('financial_institution_id', $fi)->exists()) {
                $this->lgFacility($context, $bank, "{$name} Guarantees Line", 'EGP', 15000000, $start, $end, issueLgs: false);
            }
            if (! LetterOfCreditFacility::query()->where('company_id', $context->company->id)->where('financial_institution_id', $fi)->exists()) {
                $this->lcFacility($context, $bank, "{$name} Import LC Line", LetterOfCreditFacility::UNSECURED, 'EGP', 20000000, $start, $end, issueLcs: false);
            }
        }
    }

    private function endedDuringTheYear(DemoContext $context, int $daysAfterOpening): CarbonImmutable
    {
        $end = $context->openingDate->addDays($daysAfterOpening);

        return $end->greaterThanOrEqualTo($context->today) ? $context->today->subDays(3) : $end;
    }

    private function lgTerms(): array
    {
        $rates = [
            LgTypes::BID_BOND => [10, 0.5, 'quarterly', 500, 250],
            LgTypes::FINAL_LGS => [15, 0.75, 'quarterly', 750, 300],
            LgTypes::ADVANCED_PAYMENT_LGS => [20, 1.0, 'annually', 1000, 400],
            LgTypes::PERFORMANCE_LG => [15, 0.75, 'annually', 750, 300],
        ];

        return array_map(fn ($type) => [
            'lg_type' => $type,
            'cash_cover_rate' => $rates[$type][0],
            'commission_rate' => $rates[$type][1],
            'commission_interval' => $rates[$type][2],
            'min_commission_fees' => $rates[$type][3],
            'issuance_fees' => $rates[$type][4],
            'outstanding_balance' => 0,
        ], array_keys(LgTypes::getAll()));
    }

    private function lgFacility(DemoContext $context, string $bank, string $name, string $currency, float $limit, CarbonImmutable $start, CarbonImmutable $end, bool $renew = false, bool $issueLgs = true): void
    {
        $fi = $context->get("banks.{$bank}");
        $context->client->post('store.letter.of.guarantee.facility', $context->companyRoute(['financialInstitution' => $fi]), [
            'name' => $name,
            'contract_start_date' => $start->format('Y-m-d'),
            'contract_end_date' => $end->format('Y-m-d'),
            'currency' => $currency,
            'limit' => $limit,
            'outstanding_date' => $context->openingDate->format('Y-m-d'),
            'outstanding_amount' => 0,
            'termAndConditions' => $this->lgTerms(),
        ]);

        $id = (int) LetterOfGuaranteeFacility::query()->where('company_id', $context->company->id)->where('name', $name)->value('id');

        if ($renew) {
            $context->client->post('letter-of-guarantee-facility.renew', $context->companyRoute(['financialInstitution' => $fi, 'letterOfGuaranteeFacility' => $id]), [
                'effective_date' => $end->addDay()->format('Y-m-d'),
                'contract_end_date' => $end->addYear()->format('Y-m-d'),
                'limit' => $limit * 1.2,
                'notes' => 'Renewed with a higher limit for the New Capital projects.',
                'termAndConditions' => $this->lgTerms(),
            ]);
        }

        if (! $issueLgs) {
            return;
        }

        $context->push('lg_facilities', ['fi' => $fi, 'id' => $id, 'currency' => $currency, 'limit' => $renew ? $limit * 1.2 : $limit, 'bank' => $bank]);
    }

    private function lcTerms(bool $fullySecured): array
    {
        return array_map(fn ($type) => [
            'lc_type' => $type,
            'cash_cover_rate' => $fullySecured ? 0 : 25,
            'commission_rate' => 0.5,
            'min_commission_fees' => 600,
            'issuance_fees' => 350,
        ], array_keys(LcTypes::getAll()));
    }

    private function lcFacility(DemoContext $context, string $bank, string $name, string $type, string $currency, float $limit, CarbonImmutable $start, CarbonImmutable $end, bool $renew = false, bool $issueLcs = true): void
    {
        $fi = $context->get("banks.{$bank}");
        $fullySecured = $type === LetterOfCreditFacility::FULLY_SECURED;
        $cd = $context->get('deposits.cd.collateral');

        $context->client->post('store.letter.of.credit.facility', $context->companyRoute(['financialInstitution' => $fi]), [
            'name' => $name,
            'contract_start_date' => $start->format('Y-m-d'),
            'contract_end_date' => $end->format('Y-m-d'),
            'type' => $type,
            'currency' => $currency,
            'limit' => $limit,
            'cd_or_td_currency' => $fullySecured ? $cd['currency'] : '',
            'cd_or_td_account_type_id' => $fullySecured ? AccountType::query()->where('slug', AccountType::CERTIFICATE_OF_DEPOSIT)->value('id') : '',
            'cd_or_td_id' => $fullySecured ? $cd['id'] : '',
            'cd_or_td_amount' => $fullySecured ? $cd['amount'] : 0,
            'cd_or_td_interest' => 0,
            'cd_or_td_lending_percentage' => $fullySecured ? 87.5 : 0,
            'cd_or_td_limit' => $fullySecured ? $limit : 0,
            'borrowing_rate' => 21.25,
            'bank_margin_rate' => 1.75,
            'interest_rate' => 23,
            'min_interest_rate' => 20,
            'highest_debt_balance_rate' => 0.5,
            'financial_institution_id' => $fi,
            'termAndConditions' => $this->lcTerms($fullySecured),
        ]);

        $id = (int) LetterOfCreditFacility::query()->where('company_id', $context->company->id)->where('name', $name)->value('id');

        if ($renew) {
            $context->client->post('letter-of-credit-facility.renew', $context->companyRoute(['financialInstitution' => $fi, 'letterOfCreditFacility' => $id]), [
                'effective_date' => $end->addDay()->format('Y-m-d'),
                'contract_end_date' => $end->addYear()->format('Y-m-d'),
                'limit' => $limit * 1.25,
                'notes' => 'Annual renewal.',
                'termAndConditions' => $this->lcTerms($fullySecured),
            ]);
        }

        if (! $issueLcs) {
            return;
        }

        $context->push("lc_facilities.{$type}", ['fi' => $fi, 'id' => $id, 'currency' => $currency, 'bank' => $bank]);
    }

    private function factoringContract(DemoContext $context, int $factoringCompanyId, string $recourse, string $currency, float $limit, float $outstanding, CarbonImmutable $start, CarbonImmutable $end, bool $renew = false): void
    {
        $context->client->post('factoring.contracts.store', $context->companyRoute(['factoringCompany' => $factoringCompanyId]), [
            'contract_start_date' => $start->format('Y-m-d'),
            'contract_end_date' => $end->format('Y-m-d'),
            'recourse_type' => $recourse,
            'currency' => $currency,
            'limit' => $limit,
            'outstanding_balance' => $outstanding,
            'balance_date' => $context->openingDate->format('Y-m-d'),
            'borrowing_rate' => 22,
            'margin_rate' => 2,
            'interest_rate' => 24,
            'min_interest_rate' => 21,
            'highest_debt_balance_rate' => 0.5,
            'admin_fees_rate' => 0.5,
            'to_be_setteled_max_within_days' => 120,
            'outstanding_breakdowns' => $outstanding > 0 ? [
                ['settlement_date' => $context->openingDate->addMonth()->format('Y-m-d'), 'amount' => $outstanding / 2],
                ['settlement_date' => $context->openingDate->addMonths(2)->format('Y-m-d'), 'amount' => $outstanding / 2],
            ] : [['settlement_date' => '', 'amount' => 0]],
        ]);

        $id = (int) FactoringContract::query()->where('company_id', $context->company->id)->where('factoring_company_id', $factoringCompanyId)->orderByDesc('id')->value('id');

        if ($renew) {
            $context->client->post('factoring.contracts.renew', $context->companyRoute(['factoringCompany' => $factoringCompanyId, 'factoringContract' => $id]), [
                'effective_date' => $end->addDay()->format('Y-m-d'),
                'contract_end_date' => $end->addYear()->format('Y-m-d'),
                'limit' => $limit * 1.25,
                'notes' => 'Renewed after a clean first year.',
            ]);
        }

        $context->put("factoring_contracts.{$recourse}", ['id' => $id, 'company' => $factoringCompanyId, 'currency' => $currency, 'limit' => $renew ? $limit * 1.25 : $limit]);
    }
}
