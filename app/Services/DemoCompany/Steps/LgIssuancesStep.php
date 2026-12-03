<?php

namespace App\Services\DemoCompany\Steps;

use App\Enums\LgTypes;
use App\Models\AccountType;
use App\Models\CertificatesOfDeposit;
use App\Models\CurrentAccountBankStatement;
use App\Models\LetterOfGuaranteeFacility;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\TimeOfDeposit;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * Letters of guarantee from every source (an LG facility, against a CD, against a TD, 100% cash
 * cover) and of every type, for customers' projects:
 * - one LG from before the opening balance date (category opening balance), the rest new issuances;
 * - bid bonds are short (two months), so the older ones are expired by now; one of them was renewed;
 * - commission paid quarterly on some and annually on others;
 * - advance payment LGs activated some days after issuance, one still waiting for activation,
 *   one with part of its amount released;
 * - one cancelled when the project was handed over;
 * - one quarterly commission the bank charged differently, confirmed from the bank statement.
 */
class LgIssuancesStep implements DemoStep
{
    /** The terms the facilities were opened with (TradeFacilitiesStep::lgTerms): cash cover %, commission %, min fees, issuance fees. */
    private const TERMS = [
        LgTypes::BID_BOND => [10, 0.5, 500, 250],
        LgTypes::FINAL_LGS => [15, 0.75, 750, 300],
        LgTypes::ADVANCED_PAYMENT_LGS => [20, 1.0, 1000, 400],
        LgTypes::PERFORMANCE_LG => [15, 0.75, 750, 300],
    ];

    private const PROJECTS = [
        'New Capital Tower B', 'Sokhna Port Warehouses', 'October Water Plant', 'Mansoura Ring Road',
        'Zayed Medical Center', 'Alamein Hotel Fit-Out', 'Assiut Solar Farm', 'Tanta Cold Stores',
    ];

    private int $sequence = 0;

    public function name(): string
    {
        return 'Letters of guarantee';
    }

    public function covers(): array
    {
        return [
            'store.letter.of.guarantee.issuance', 'cancel.letter.of.guarantee.issuance',
            'store.letter.of.issuance.renewal.date', 'advanced.lg.payment.apply.amount.to.be.decreased',
            'update.commission.fees',
        ];
    }

    public function run(DemoContext $context): void
    {
        foreach ($context->get('lg_facilities') as $facility) {
            for ($n = 0; $n < $context->count('lgs_per_facility_type'); $n++) {
                foreach (array_keys(LgTypes::getAll()) as $type) {
                    $openingBalance = $facility['bank'] === 'nbe' && $type === LgTypes::BID_BOND && $n === 0;
                    $this->issue($context, LetterOfGuaranteeIssuance::LG_FACILITY, $type, $facility['bank'], $facility['currency'], $openingBalance, facility: $facility);
                }
            }
        }

        foreach (['cd' => LetterOfGuaranteeIssuance::AGAINST_CD, 'td' => LetterOfGuaranteeIssuance::AGAINST_TD] as $kind => $source) {
            $deposit = $context->get("deposits.{$kind}.collateral");
            foreach (array_keys(LgTypes::getAll()) as $type) {
                $bank = collect(array_keys(BanksStep::BANKS))->first(fn ($key) => (int) $context->get("banks.{$key}") === (int) $deposit['fi']);
                // The advance payment LG against the TD: the customer has not paid the advance yet.
                $activated = ! ($kind === 'td' && $type === LgTypes::ADVANCED_PAYMENT_LGS);
                $this->issue($context, $source, $type, $bank, $deposit['currency'], deposit: ['kind' => $kind] + $deposit, activated: $activated);
            }
        }

        foreach (array_keys(LgTypes::getAll()) as $type) {
            $this->issue($context, LetterOfGuaranteeIssuance::HUNDRED_PERCENTAGE_CASH_COVER, $type, 'cib', 'EGP');
        }

        $this->cancelOne($context);
        $this->renewOne($context);
        $this->releasePartOfAnAdvancePayment($context);
        $this->confirmOneCommission($context);
    }

    private function issue(DemoContext $context, string $source, string $type, string $bank, string $currency, bool $openingBalance = false, ?array $facility = null, ?array $deposit = null, bool $activated = true): void
    {
        $this->sequence++;
        // Any month before this one; bid bonds from the first half of the year, so the older ones have expired by now.
        $months = array_slice($context->months(), 0, -1);
        $months = $type === LgTypes::BID_BOND ? array_slice($months, 0, max(1, intdiv(count($months), 2))) : $months;
        $issuedOn = $openingBalance
            ? $context->openingDate->subDays(45)
            : $context->dayIn($context->pick($months));
        // Bid bonds cover a tender for a couple of months; the others last a year.
        $renewal = $type === LgTypes::BID_BOND ? $issuedOn->addMonths(2) : $issuedOn->addYear();
        $activatedOn = $type === LgTypes::ADVANCED_PAYMENT_LGS && $activated ? $issuedOn->addDays(10)->min($context->today) : null;

        [$coverRate, $commissionRate, $minFees, $issuanceFees] = self::TERMS[$type];
        $isHundred = $source === LetterOfGuaranteeIssuance::HUNDRED_PERCENTAGE_CASH_COVER;
        $coverRate = $isHundred ? 100 : $coverRate;
        $amount = $currency === 'EGP' ? $context->amount(250000, $isHundred ? 900000 : 2500000, 25000) : $context->amount(20000, 120000, 5000);
        if ($deposit) {
            $amount = $context->amount(150000, 800000, 25000);
        }

        $contract = $type === LgTypes::BID_BOND ? null : $context->get('contracts.Customer')[$this->sequence % count($context->get('contracts.Customer'))];
        $customers = $context->get('partners.customers');
        $account = collect($context->get("accounts.{$currency}"))->firstWhere('bank', $bank);
        $currentAccountType = (int) AccountType::query()->where('slug', AccountType::CURRENT_ACCOUNT)->value('id');
        $project = self::PROJECTS[$this->sequence % count(self::PROJECTS)];

        $payload = [
            'category_name' => $openingBalance ? LetterOfGuaranteeIssuance::OPENING_BALANCE : LetterOfGuaranteeIssuance::NEW_ISSUANCE,
            'transaction_name' => $project.' - '.LgTypes::getAll()[$type],
            'financial_institution_id' => $context->get("banks.{$bank}"),
            'lg_type' => $type,
            'lg_code' => 'LG-'.strtoupper($bank).'-'.$issuedOn->format('y').'-'.str_pad((string) $this->sequence, 4, '0', STR_PAD_LEFT),
            'partner_id' => $contract['partner_id'] ?? $customers[$this->sequence % count($customers)],
            'transaction_reference' => '1',
            'contract_id' => $contract['id'] ?? 'null',
            'purchase_order_id' => $contract['orders'][0]['id'] ?? 'null',
            'purchase_order_date' => $contract ? $contract['start']->format('Y-m-d') : 'null',
            'transaction_date' => $issuedOn->subDays(7)->format('Y-m-d'),
            'activation_date' => $activatedOn?->format('Y-m-d') ?? 'null',
            'issuance_date' => $issuedOn->format('Y-m-d'),
            'renewal_date' => $renewal->format('Y-m-d'),
            'lg_duration_months' => LetterOfGuaranteeIssuance::monthsBetweenCeil(($activatedOn ?? $issuedOn)->format('Y-m-d'), $renewal->format('Y-m-d')),
            'lg_amount' => $amount,
            'lg_currency' => $currency,
            'lg_commission_rate' => $commissionRate,
            'lg_commission_amount' => round($amount * $commissionRate / 100, 2),
            'min_lg_commission_fees' => $minFees,
            'issuance_fees' => $issuanceFees,
            'lg_commission_interval' => $this->sequence % 3 === 0 ? 'annually' : 'quarterly',
            'lg_fees_and_commission_account_id' => $account['id'],
            'user_comment' => '',
        ];

        if ($deposit) {
            $model = $deposit['kind'] === 'cd' ? CertificatesOfDeposit::class : TimeOfDeposit::class;
            $payload += [
                'cd_or_td_account_type_id' => (int) AccountType::query()->where('slug', $deposit['kind'] === 'cd' ? AccountType::CERTIFICATE_OF_DEPOSIT : AccountType::TIME_OF_DEPOSIT)->value('id'),
                'cd_or_td_id' => $deposit['id'],
                'lg_currency' => (string) $model::query()->whereKey($deposit['id'])->value('currency'),
            ];
        } else {
            $payload += [
                'cash_cover_rate' => $coverRate,
                'cash_cover_amount' => round($amount * $coverRate / 100, 2),
                'cash_cover_deducted_from_account_type' => $currentAccountType,
                'cash_cover_deducted_from_account_id' => $account['id'],
                'lg_fees_and_commission_account_type' => $currentAccountType,
            ];
        }
        if ($facility) {
            $payload['lg_facility_id'] = $facility['id'];
            $payload['lg_currency'] = (string) LetterOfGuaranteeFacility::query()->whereKey($facility['id'])->value('currency');
        }

        $context->client->post('store.letter.of.guarantee.issuance', $context->companyRoute(['source' => $source]), $payload);
    }

    private function issuances(DemoContext $context)
    {
        return LetterOfGuaranteeIssuance::query()->where('company_id', $context->company->id);
    }

    /** The project was handed over, so the bank released the final LG and its cash cover. */
    private function cancelOne(DemoContext $context): void
    {
        $lg = $this->issuances($context)->where('lg_type', LgTypes::FINAL_LGS)->where('source', LetterOfGuaranteeIssuance::LG_FACILITY)
            ->where('category_name', LetterOfGuaranteeIssuance::NEW_ISSUANCE)->orderBy('issuance_date')->firstOrFail();

        $context->client->post('cancel.letter.of.guarantee.issuance', $context->companyRoute(['letterOfGuaranteeIssuance' => $lg->id, 'source' => $lg->source]), [
            'cancellation_date' => CarbonImmutable::parse($lg->issuance_date)->addDays(15)->min($context->today)->format('Y-m-d'),
            'lg_type' => $lg->lg_type,
        ]);
    }

    /** The tender took longer than planned: the opening balance bid bond was extended three months when it expired. */
    private function renewOne(DemoContext $context): void
    {
        $lg = $this->issuances($context)->where('category_name', LetterOfGuaranteeIssuance::OPENING_BALANCE)->firstOrFail();
        $expiry = CarbonImmutable::parse($lg->renewal_date);

        $context->client->post('store.letter.of.issuance.renewal.date', $context->companyRoute(['letterOfGuaranteeIssuance' => $lg->id]), [
            'renewal_date' => $expiry->addMonths(3)->format('m/d/Y'),
            'expiry_date' => $expiry->format('Y-m-d'),
            'fees_amount' => 350,
            'cash_cover_amount' => '',
            'lg_commission_amount' => '',
            'min_lg_commission_fees' => '',
        ]);
    }

    /** The customer recovered part of the advance from the first progress invoice, so the bank reduced the LG. */
    private function releasePartOfAnAdvancePayment(DemoContext $context): void
    {
        $lg = $this->issuances($context)->where('lg_type', LgTypes::ADVANCED_PAYMENT_LGS)->where('source', LetterOfGuaranteeIssuance::LG_FACILITY)
            ->whereNotNull('activation_date')->orderBy('activation_date')->firstOrFail();

        $context->client->post('advanced.lg.payment.apply.amount.to.be.decreased', $context->companyRoute(['letterOfGuaranteeIssuance' => $lg->id, 'source' => $lg->source]), [
            'date' => CarbonImmutable::parse($lg->activation_date)->addDays(15)->min($context->today)->format('Y-m-d'),
            'amount' => round((float) $lg->lg_amount * 0.2, 2),
        ]);
    }

    /** The bank charged a slightly different quarterly commission than expected; the accountant confirmed the real amount. */
    private function confirmOneCommission(DemoContext $context): void
    {
        $row = CurrentAccountBankStatement::query()->where('company_id', $context->company->id)->where('is_commission_fees', 1)
            ->whereNotNull('letter_of_guarantee_issuance_id')->where('date', '<=', $context->today->format('Y-m-d'))
            ->where('is_active', 1)->orderBy('date')->firstOrFail();

        $context->client->post('update.commission.fees', $context->companyRoute(), [
            'statement_model_name' => 'CurrentAccountBankStatement',
            'statement_id' => $row->id,
            'credit' => round((float) $row->credit + 125, 2),
            'date' => CarbonImmutable::parse($row->date)->format('Y-m-d'),
        ]);
    }
}
