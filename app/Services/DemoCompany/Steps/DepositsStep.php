<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\CertificatesOfDeposit;
use App\Models\TimeOfDeposit;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * Time deposits (TD) and certificates of deposit (CD) in every state: running with monthly
 * interest, matured (deposited back), broken early, renewed (TD), and running ones kept as
 * collateral for the fully secured overdraft and the LGs against TD / CD.
 *
 * Every other bank also keeps a running TD (the collateral of its own fully secured overdraft) and a
 * running CD, so each bank's deposit pages list something on their Running tab.
 *
 * Saved in context: deposits.td.collateral / deposits.cd.collateral => ['fi' => id, 'id' => id, 'number' => account number],
 * deposits.td.backing.{bank} => the same, for the fully secured overdraft of each other bank
 */
class DepositsStep implements DemoStep
{
    public function name(): string
    {
        return 'Time deposits and certificates of deposit';
    }

    public function covers(): array
    {
        return [
            'store.time.of.deposit', 'apply.period.interest.to.time.of.deposit', 'apply.deposit.to.time.of.deposit', 'apply.break.to.time.of.deposit', 'store.time.of.deposit.renewal.date',
            'store.certificates.of.deposit', 'apply.period.interest.to.certificates.of.deposit', 'apply.deposit.to.certificate.of.deposit', 'apply.break.to.certificate.of.deposit',
        ];
    }

    public function run(DemoContext $context): void
    {
        $open = $context->openingDate;
        $today = $context->today;

        // Time deposits
        // Three years: it backs the fully secured overdraft past that line's renewal.
        $this->deposit($context, 'td', 'nbe', 'EGP', 5000000, 18.5, $open->addDays(3), $open->addYears(3), 'collateral', monthlyInterest: true);
        $this->deposit($context, 'td', 'cib', 'EGP', 3000000, 19.0, $open->addDays(10), $this->pastEnd($context, 3), 'matured');
        $this->deposit($context, 'td', 'misr', 'EGP', 2000000, 17.75, $open->addDays(5), $open->addMonths(18), 'broken');
        $this->deposit($context, 'td', 'hsbc', 'USD', 100000, 4.5, $open->addDays(15), $today->addDays(20), 'running');
        $renewed = $this->deposit($context, 'td', 'aaib', 'EGP', 1500000, 18.0, $open->addDays(7), $this->pastEnd($context, 2), 'running');
        $this->renewTimeDeposit($context, $renewed);

        // Certificates of deposit
        $this->deposit($context, 'cd', 'nbe', 'EGP', 4000000, 20.0, $open->addDays(2), $open->addYears(3), 'collateral', monthlyInterest: true);
        $this->deposit($context, 'cd', 'misr', 'EGP', 1000000, 19.5, $open->addDays(12), $this->pastEnd($context, 4), 'matured');
        $this->deposit($context, 'cd', 'cib', 'EGP', 2500000, 19.0, $open->addDays(20), $open->addYears(3), 'broken');
        $this->deposit($context, 'cd', 'hsbc', 'USD', 150000, 5.0, $open->addDays(25), $open->addYears(1)->addMonths(6), 'running', monthlyInterest: true);

        $this->fillTheOtherBanks($context);
    }

    /**
     * A running EGP TD at every bank but NBE (whose TD already backs its overdraft) for that bank's
     * fully secured overdraft, and a running CD at any bank that has no running one yet.
     */
    private function fillTheOtherBanks(DemoContext $context): void
    {
        $open = $context->openingDate;
        foreach (array_keys(BanksStep::BANKS) as $index => $bank) {
            if ($bank !== 'nbe') {
                $td = $this->deposit($context, 'td', $bank, 'EGP', 750000, 18.0, $open->addDays(20 + $index), $open->addYears(3), 'running');
                $context->put("deposits.td.backing.{$bank}", $td);
            }

            // The CD page opens on its Running tab: a bank whose only CD matured or was broken gets a running one.
            $hasRunningCd = CertificatesOfDeposit::query()->where('company_id', $context->company->id)->where('financial_institution_id', $context->get("banks.{$bank}"))
                ->where('status', CertificatesOfDeposit::RUNNING)->exists();
            if (! $hasRunningCd) {
                $this->deposit($context, 'cd', $bank, 'EGP', 500000, 19.0, $open->addDays(30 + $index), $open->addYears(2), 'running');
            }
        }
    }

    /** An end date already passed, $daysAgo days before today, and at least one month after opening. */
    private function pastEnd(DemoContext $context, int $daysAgo): CarbonImmutable
    {
        $end = $context->today->subDays($daysAgo);

        return $end->lessThan($context->openingDate->addMonth()) ? $context->openingDate->addMonth() : $end;
    }

    private function deposit(DemoContext $context, string $kind, string $bank, string $currency, float $amount, float $rate, CarbonImmutable $start, CarbonImmutable $end, string $state, bool $monthlyInterest = false): array
    {
        $fi = $context->get("banks.{$bank}");
        $account = collect($context->get("accounts.{$currency}"))->firstWhere('fi', $fi);
        $number = strtoupper($kind).'-'.strtoupper($bank).'-'.$start->format('ymd').'-'.((int) $amount / 1000);
        $days = $start->diffInDays($end);
        $interest = round($rate / 100 / 365 * $days * $amount, 2);

        $prefix = $kind === 'td' ? 'time.of.deposit' : 'certificates.of.deposit';
        $context->client->post("store.{$prefix}", $context->companyRoute(['financialInstitution' => $fi]), [
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'account_number' => $number,
            'amount' => $amount,
            'currency' => $currency,
            'interest_rate' => $rate,
            'interest_amount' => $interest,
            'maturity_amount_added_to_account_id' => $account['id'],
            'deducted_from_account_id' => $account['id'],
            'is_at_maturity' => $monthlyInterest ? 0 : 1,
            'odoo_code' => '',
            'type' => 'running',
        ]);

        $model = $kind === 'td' ? TimeOfDeposit::class : CertificatesOfDeposit::class;
        $id = (int) $model::query()->where('company_id', $context->company->id)->where('account_number', $number)->value('id');
        $route = $context->companyRoute(['financialInstitution' => $fi, ($kind === 'td' ? 'timeOfDeposit' : 'certificatesOfDeposit') => $id]);
        $routeKind = $kind === 'td' ? 'time.of.deposit' : 'certificate.of.deposit';

        if ($monthlyInterest) {
            $monthly = round($rate / 100 / 12 * $amount, 2);
            for ($date = $start->addMonth(); $date->lessThanOrEqualTo($context->today) && $date->lessThan($end); $date = $date->addMonth()) {
                $context->client->post('apply.period.interest.to.'.($kind === 'td' ? 'time.of.deposit' : 'certificates.of.deposit'), $route, [
                    'periodic_interest_amount' => $monthly,
                    'periodic_interest_date' => $date->format('Y-m-d'),
                ]);
            }
        }

        if ($state === 'matured') {
            $context->client->post("apply.deposit.to.{$routeKind}", $route, [
                'deposit_date' => $end->format('Y-m-d'),
                'actual_interest_amount' => $interest,
                'settlement_account_id' => $account['id'],
                'type' => 'matured',
            ]);
        }

        if ($state === 'broken') {
            $breakDate = $start->addMonths(2)->lessThan($context->today) ? $start->addMonths(2) : $context->today;
            $context->client->post("apply.break.to.{$routeKind}", $route, [
                'break_date' => $breakDate->format('Y-m-d'),
                'break_interest_amount' => round($rate / 100 / 365 * $start->diffInDays($breakDate) * $amount * 0.5, 2),
                'break_charge_amount' => round($amount * 0.005, 2),
                'amount' => $amount,
                'settlement_account_id' => $account['id'],
                'type' => 'broken',
            ]);
        }

        $deposit = ['fi' => $fi, 'id' => $id, 'number' => $number, 'currency' => $currency, 'amount' => $amount, 'end' => $end];
        if ($state === 'collateral') {
            $context->put("deposits.{$kind}.collateral", $deposit);
        }

        return $deposit;
    }

    /** The TD ended a few days ago and the bank renewed it for six more months at a new rate. */
    private function renewTimeDeposit(DemoContext $context, array $deposit): void
    {
        $context->client->post('store.time.of.deposit.renewal.date', $context->companyRoute(['timeOfDeposit' => $deposit['id']]), [
            'expiry_date' => $deposit['end']->format('Y-m-d'),
            'renewal_date' => $deposit['end']->addMonths(6)->format('m/d/Y'),
            'interest_rate' => 17.5,
        ]);
    }
}
