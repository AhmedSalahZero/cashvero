<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\ContractLoanSchedule;
use App\Models\LeasingContract;
use App\Models\LoanSchedule;
use App\Models\MediumTermLoan;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * Medium term loans with their installment schedules: one being repaid month by month, one
 * still unused ("new", so supplier payments can be made out of it), and one settled early.
 * Every bank that still has no loan running then gets a working capital loan signed two months ago, its
 * passed installments paid. Leasing contracts with their cheque schedules, the passed cheques paid.
 *
 * Saved in context: loans.new => ['fi', 'id', 'number'], leasing.contracts => [['id', 'company', 'currency', 'name'], ...]
 */
class LoansStep implements DemoStep
{
    public function name(): string
    {
        return 'Medium term loans and leasing contracts';
    }

    public function covers(): array
    {
        return [
            'loans.store', 'admin.store.analysis', 'store.loan.schedule.settlements', 'loans.early.settlement.store',
            'leasing.contracts.store', 'contract.loan.schedule.mark.as.paid',
        ];
    }

    public function run(DemoContext $context): void
    {
        $open = $context->openingDate;

        $repaid = $this->loan($context, 'nbe', 'Equipment Finance Loan', 6000000, 23.5, $open->addDays(4), 24, 'monthly', MediumTermLoan::CONSUMPTION_EXISTING);
        // Every passed installment paid except the last one: the bank has not debited it yet, so it is past due.
        $this->settlePassedInstallments($context, $repaid, 'nbe', leaveLastUnpaid: true);

        // Signed two months ago, so its first quarterly installment is still to come.
        $new = $this->loan($context, 'cib', 'New Capital Project Loan', 15000000, 22.0, $context->today->subMonths(2)->max($open->addDays(10)), 12, 'quarterly', MediumTermLoan::CONSUMPTION_NEW);
        $context->put('loans.new', $new);

        $early = $this->loan($context, 'misr', 'Vehicles Fleet Loan', 2400000, 24.0, $open->addDays(2), 12, 'monthly', MediumTermLoan::CONSUMPTION_EXISTING);
        $this->settlePassedInstallments($context, $early, 'misr', only: 1);
        $this->settleEarly($context, $early, 'misr');

        foreach (array_keys(BanksStep::BANKS) as $index => $bank) {
            // The loans page lists only loans ending after today (filterByLoanEndDate). A loan settled
            // early does not count: it is closed, and drops off the page once its end date passes.
            if (MediumTermLoan::query()->where('company_id', $context->company->id)->where('financial_institution_id', $context->get("banks.{$bank}"))
                ->where('status', MediumTermLoan::RUNNING)->where('end_date', '>', $context->today->format('Y-m-d'))->exists()) {
                continue;
            }
            $loan = $this->loan($context, $bank, BanksStep::SHORT_NAMES[$bank].' Working Capital Loan', 3000000, 23.0, $context->today->subMonths(2)->subDays($index)->max($open->addDays(10)), 12, 'monthly', MediumTermLoan::CONSUMPTION_EXISTING);
            $this->settlePassedInstallments($context, $loan, $bank);
        }

        $this->leasing($context);
    }

    private function loan(DemoContext $context, string $bank, string $name, float $amount, float $rate, CarbonImmutable $start, int $installments, string $interval, string $consumption): array
    {
        $fi = $context->get("banks.{$bank}");
        $months = ['monthly' => 1, 'quarterly' => 3][$interval];
        $number = 'MTL-'.strtoupper($bank).'-'.$start->format('ym');

        $context->client->post('loans.store', $context->companyRoute(['financialInstitution' => $fi]), [
            'name' => $name,
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $start->addMonths($months * $installments)->format('Y-m-d'),
            'currency' => 'EGP',
            'limit' => $amount,
            'account_number' => $number,
            'borrowing_rate' => $rate - 2,
            'margin_rate' => 2,
            'duration' => $installments * $months,
            'installment_payment_interval' => $interval,
            'already_paid_amount' => 0,
            'first_installment_date' => $start->addMonths($months)->format('Y-m-d'),
            'remaining_installment_count' => $installments,
            'consumption_status' => $consumption,
            'is_shareholder_account' => false,
            'shareholder_partner_id' => null,
            'odoo_code' => '',
            'company_id' => $context->company->id,
            'financial_institution_id' => $fi,
        ]);

        $id = (int) MediumTermLoan::query()->where('company_id', $context->company->id)->where('account_number', $number)->value('id');

        foreach ($this->annuity($amount, $rate / 100 * $months / 12, $installments) as $i => $row) {
            $context->client->post('admin.store.analysis', $context->companyRoute(['model' => 'LoanSchedule']), $row + [
                'medium_term_loan_id' => $id,
                'date' => $start->addMonths($months * ($i + 1))->format('Y-m-d'),
            ]);
        }

        return ['fi' => $fi, 'id' => $id, 'number' => $number, 'bank' => $bank];
    }

    /** Equal installments: interest on the balance, the rest pays the principal. */
    private function annuity(float $principal, float $ratePerPeriod, int $periods): array
    {
        $payment = round($principal * $ratePerPeriod / (1 - (1 + $ratePerPeriod) ** -$periods), 2);
        $balance = $principal;
        $rows = [];
        for ($i = 1; $i <= $periods; $i++) {
            $interest = round($balance * $ratePerPeriod, 2);
            $principle = $i === $periods ? $balance : round($payment - $interest, 2);
            $end = round($balance - $principle, 2);
            $rows[] = [
                'beginning_balance' => round($balance, 2),
                'schedule_payment' => round($principle + $interest, 2),
                'interest_amount' => $interest,
                'principle_amount' => round($principle, 2),
                'end_balance' => max($end, 0),
            ];
            $balance = $end;
        }

        return $rows;
    }

    private function settlePassedInstallments(DemoContext $context, array $loan, string $bank, ?int $only = null, bool $leaveLastUnpaid = false): void
    {
        $account = collect($context->get('accounts.EGP'))->firstWhere('bank', $bank);
        $installments = LoanSchedule::query()->where('medium_term_loan_id', $loan['id'])
            ->where('date', '<=', $context->today->format('Y-m-d'))->orderBy('date')->get();
        if ($only !== null) {
            $installments = $installments->take($only);
        }
        if ($leaveLastUnpaid) {
            $installments = $installments->slice(0, -1);
        }

        foreach ($installments as $installment) {
            $context->client->post('store.loan.schedule.settlements', $context->companyRoute(['loanSchedule' => $installment->id]), [
                'date' => $installment->date,
                'amount' => $installment->schedule_payment,
                'current_account_number' => $account['number'],
            ]);
        }
    }

    /** The company paid off the rest of the fleet loan in one go, with an early settlement fee. */
    private function settleEarly(DemoContext $context, array $loan, string $bank): void
    {
        $account = collect($context->get('accounts.EGP'))->firstWhere('bank', $bank);
        // After the last installment the bank debited: settling on a later date would close past-due ones too.
        $lastPaid = LoanSchedule::query()->where('medium_term_loan_id', $loan['id'])->where('status', 'paid')
            ->orderByDesc('date')->value('date');
        $date = CarbonImmutable::parse($lastPaid ?? $context->openingDate)->addDays(10)->min($context->today);
        $open = (float) LoanSchedule::query()->where('medium_term_loan_id', $loan['id'])->where('remaining', '>', 0)->orderBy('date')->value('beginning_balance');

        $context->client->post('loans.early.settlement.store', $context->companyRoute(['financialInstitution' => $loan['fi'], 'mediumTermLoan' => $loan['id']]), [
            'date' => $date->format('Y-m-d'),
            'amount' => round($open, 2),
            'fee_amount' => round($open * 0.01, 2),
            'account_type_id' => AccountType::query()->where('slug', AccountType::CURRENT_ACCOUNT)->value('id'),
            'account_number' => $account['number'],
        ]);
    }

    private function leasing(DemoContext $context): void
    {
        $companies = $context->get('leasing_companies');
        $contracts = [
            [$companies[0], 'Head Office Fit-Out Lease', 'EGP', 4800000, 24, 'nbe'],
            [$companies[0], 'Generators Lease', 'EGP', 1800000, 12, 'cib'],
            [$companies[1], 'Imported Machinery Lease', 'USD', 120000, 18, 'hsbc'],
        ];

        foreach ($contracts as $index => [$leasingCompanyId, $name, $currency, $limit, $months, $bank]) {
            $start = $context->openingDate->addDays(5 + 3 * $index);
            $context->client->post('leasing.contracts.store', $context->companyRoute(['leasingCompany' => $leasingCompanyId]), [
                'name' => $name,
                'start_date' => $start->format('Y-m-d'),
                'end_date' => $start->addMonths($months)->format('Y-m-d'),
                'currency' => $currency,
                'limit' => $limit,
                'borrowing_rate' => $currency === 'EGP' ? 21 : 7,
                'margin_rate' => 2,
                'duration' => $months,
                'installment_payment_interval' => 'monthly',
                'already_paid_amount' => 0,
                'first_installment_date' => $start->addMonth()->format('Y-m-d'),
                'remaining_installment_count' => $months,
                'company_id' => $context->company->id,
                'leasing_company_id' => $leasingCompanyId,
            ]);

            $contract = LeasingContract::query()->where('company_id', $context->company->id)->where('name', $name)->firstOrFail();
            $context->push('leasing.contracts', ['id' => $contract->id, 'company' => $leasingCompanyId, 'currency' => $currency, 'name' => $name]);

            // The third contract is not drawn yet: its whole limit is still available for "Through Leasing" payments.
            if ($index === 2) {
                continue;
            }

            $account = collect($context->get("accounts.{$currency}"))->firstWhere('bank', $bank);
            $rate = (($currency === 'EGP' ? 21 : 7) + 2) / 100 / 12;
            foreach ($this->annuity($limit * 0.6, $rate, $months) as $i => $row) {
                $context->client->post('admin.store.analysis', $context->companyRoute(['model' => 'ContractLoanSchedule']), [
                    'leasing_contract_id' => $contract->id,
                    'date' => $start->addMonths($i + 1)->format('Y-m-d'),
                    'beginning_balance' => $row['beginning_balance'],
                    'cheque_amount' => $row['schedule_payment'],
                    'interest_amount' => $row['interest_amount'],
                    'principle_amount' => $row['principle_amount'],
                    'end_balance' => $row['end_balance'],
                    'cheque_number' => 'LS'.$contract->id.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT),
                    'drawee_bank' => $context->get("bank_view_names.{$bank}"),
                    'account_number' => $account['number'],
                ]);
            }

            ContractLoanSchedule::query()->where('leasing_contract_id', $contract->id)
                ->where('date', '<=', $context->today->format('Y-m-d'))->orderBy('date')->get()
                ->each(fn ($cheque) => $context->client->post('contract.loan.schedule.mark.as.paid', $context->companyRoute(['contractLoanSchedule' => $cheque->id]), [
                    'actual_payment_date' => $cheque->date,
                ]));
        }
    }
}
