<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\CleanOverdraft;
use App\Models\FullySecuredOverdraft;
use App\Models\OverdraftAgainstAssignmentOfContract;
use App\Models\OverdraftAgainstCommercialPaper;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * The four overdraft kinds. Each one has an opening outstanding balance with its settlement
 * breakdown and a rate change; the EGP ones are already renewed for another year, starting the day
 * after their current term ends in five to eight months; a USD clean overdraft expires in 45 days
 * with no renewal (facility expiry notification).
 *
 * The current terms run past today on purpose: renewing a line does not add the month-end interest
 * rows of the new term (only saving the line does), so a line renewed in the past would show no
 * interest after its first term ended.
 *
 * Every bank that still has no overdraft of a kind then gets a plain EGP line of that kind: no
 * opening outstanding and no renewal, its current term running a year from today.
 *
 * Saved in context: overdrafts.{kind} => ['fi' => id, 'id' => id, 'number' => account number, 'currency' => ...]
 */
class OverdraftsStep implements DemoStep
{
    public const KINDS = [
        'clean' => ['store.clean.overdraft', 'clean-overdraft-apply.rates', 'clean-overdraft.renew', 'cleanOverdraft', CleanOverdraft::class],
        'fully_secured' => ['store.fully.secured.overdraft', 'fully-secured-overdraft-apply.rates', 'fully-secured-overdraft.renew', 'fullySecuredOverdraft', FullySecuredOverdraft::class],
        'commercial_paper' => ['store.overdraft.against.commercial.paper', 'overdraft-against-commercial-paper-apply.rates', 'overdraft-against-commercial-paper.renew', 'overdraftAgainstCommercialPaper', OverdraftAgainstCommercialPaper::class],
        'assignment' => ['store.overdraft.against.assignment.of.contract', 'overdraft-against-assignment-of-contract-apply.rates', 'overdraft-against-assignment-of-contract.renew', 'odAgainstAssignmentOfContract', OverdraftAgainstAssignmentOfContract::class],
    ];

    public function name(): string
    {
        return 'Overdrafts (clean, fully secured, commercial paper, assignment of contract)';
    }

    public function covers(): array
    {
        $routes = [];
        foreach (self::KINDS as [$store, $rate, $renew]) {
            array_push($routes, $store, $rate, $renew);
        }

        return $routes;
    }

    public function run(DemoContext $context): void
    {
        $open = $context->openingDate;

        $this->overdraft($context, 'clean', 'nbe', 'EGP', 6000000, 2000000, $open->subMonths(6), $this->renewedAhead($context, 5), renew: true);
        $this->overdraft($context, 'clean_usd', 'hsbc', 'USD', 150000, 0, $open->subMonths(9), $context->today->addDays(45), kind: 'clean');

        $td = $context->get('deposits.td.collateral');
        $this->overdraft($context, 'fully_secured', 'nbe', 'EGP', $td['amount'] * 0.9, 0, $open->addDays(5), $this->renewedAhead($context, 6), renew: true, extra: [
            'cd_or_td_account_type_id' => AccountType::query()->where('slug', AccountType::TIME_OF_DEPOSIT)->value('id'),
            'cd_or_td_id' => $td['id'],
            'cd_or_td_amount' => $td['amount'],
            'cd_or_td_interest' => 0,
            'cd_or_td_lending_percentage' => 90,
        ]);

        // No opening outstanding: this line's limit comes from the cheques lodged on it, which the
        // collections step lodges later in the year, so any opening debt would put it over its limit.
        $this->overdraft($context, 'commercial_paper', 'misr', 'EGP', 8000000, 0, $open->subMonths(4), $this->renewedAhead($context, 7), renew: true, extra: [
            'max_lending_limit_per_customer' => 2500000,
            'infos' => [
                ['for_commercial_papers_due_within_days' => 90, 'lending_rate' => 80],
                ['for_commercial_papers_due_within_days' => 180, 'lending_rate' => 70],
            ],
        ]);

        $this->overdraft($context, 'assignment', 'cib', 'EGP', 10000000, 0, $open->subMonths(3), $this->renewedAhead($context, 8), renew: true, extra: [
            'max_lending_limit_per_contract' => 4000000,
        ]);

        $this->fillTheOtherBanks($context);
    }

    private function fillTheOtherBanks(DemoContext $context): void
    {
        foreach (array_keys(BanksStep::BANKS) as $index => $bank) {
            foreach (self::KINDS as $kind => [, , , , $model]) {
                if ($model::query()->where('company_id', $context->company->id)->where('financial_institution_id', $context->get("banks.{$bank}"))->exists()) {
                    continue;
                }

                $limit = 5000000;
                $extra = match ($kind) {
                    'fully_secured' => $this->backedBy($context->get("deposits.td.backing.{$bank}")),
                    'commercial_paper' => ['max_lending_limit_per_customer' => 1500000, 'infos' => [['for_commercial_papers_due_within_days' => 90, 'lending_rate' => 80]]],
                    'assignment' => ['max_lending_limit_per_contract' => 2000000],
                    default => [],
                };
                $start = $context->openingDate->addDays(15 + $index);
                $this->overdraft($context, "{$kind}_{$bank}", $bank, 'EGP', $extra['limit'] ?? $limit, 0, $start, $context->today->addMonthsNoOverflow(12), extra: array_diff_key($extra, ['limit' => 0]), kind: $kind);
            }
        }
    }

    /** A fully secured line lends 90% of its TD. */
    private function backedBy(array $td): array
    {
        return [
            'limit' => $td['amount'] * 0.9,
            'cd_or_td_account_type_id' => AccountType::query()->where('slug', AccountType::TIME_OF_DEPOSIT)->value('id'),
            'cd_or_td_id' => $td['id'],
            'cd_or_td_amount' => $td['amount'],
            'cd_or_td_interest' => 0,
            'cd_or_td_lending_percentage' => 90,
        ];
    }

    /**
     * The current term ends some months from today and the bank has already agreed the next one.
     * The system makes the month-end interest rows only up to the term in force when the line is
     * saved (a renewal adds none), and the last one falls on the term end instead of its month end,
     * so a term ending soon would leave the coming month ends without interest. The demo is built
     * once, on deploy, and has to stay right for the months it is shown after that.
     */
    private function renewedAhead(DemoContext $context, int $monthsFromToday): CarbonImmutable
    {
        return $context->today->addMonthsNoOverflow($monthsFromToday);
    }

    private function overdraft(DemoContext $context, string $key, string $bank, string $currency, float $limit, float $outstanding, CarbonImmutable $start, CarbonImmutable $end, bool $renew = false, array $extra = [], ?string $kind = null): void
    {
        $kind ??= $key;
        [$storeRoute, $rateRoute, $renewRoute, $parameter, $model] = self::KINDS[$kind];
        $fi = $context->get("banks.{$bank}");
        $number = strtoupper($kind).'-'.strtoupper($bank).'-'.$currency.'-'.$start->format('ym');
        $balanceDate = $context->openingDate;

        $context->client->post($storeRoute, $context->companyRoute(['financialInstitution' => $fi]), $extra + [
            'contract_start_date' => $start->format('Y-m-d'),
            'contract_end_date' => $end->format('Y-m-d'),
            'account_number' => $number,
            'odoo_code' => '',
            'currency' => $currency,
            'limit' => round($limit, 2),
            'outstanding_balance' => $outstanding,
            'balance_date' => $balanceDate->format('Y-m-d'),
            // Whole percent rates: the statement triggers keep the rate as decimal(5,2) after dividing
            // by 100, so a 22.75% rate would be charged as 23% (cashvero:audit-data flags it).
            'borrowing_rate' => 21.5,
            'margin_rate' => 1.5,
            'interest_rate' => 23,
            'min_interest_rate' => 20,
            'highest_debt_balance_rate' => 0.5,
            'admin_fees_rate' => 0.25,
            'to_be_setteled_max_within_days' => 90,
            'outstanding_breakdowns' => $outstanding > 0 ? [
                ['settlement_date' => $balanceDate->addMonth()->format('Y-m-d'), 'amount' => round($outstanding * 0.6, 2)],
                ['settlement_date' => $balanceDate->addMonths(2)->format('Y-m-d'), 'amount' => round($outstanding * 0.4, 2)],
            ] : [['settlement_date' => '', 'amount' => 0]],
        ]);

        $id = (int) $model::query()->where('company_id', $context->company->id)->where('account_number', $number)->value('id');
        $route = $context->companyRoute(['financialInstitution' => $fi, $parameter => $id]);

        // The central bank moved rates a few weeks in.
        $context->client->post($rateRoute, $route, [
            'company_id' => $context->company->id,
            'date_create' => $context->openingDate->addDays(40)->min($context->today)->format('Y-m-d'),
            'borrowing_rate_create' => 22.5,
            'margin_rate_create' => 1.5,
            'min_interest_rate_create' => 21,
        ]);

        if ($renew) {
            $context->client->post($renewRoute, $route, (isset($extra['infos']) ? ['tiers' => $extra['infos']] : []) + [
                'effective_date' => $end->addDay()->format('Y-m-d'),
                'contract_end_date' => $end->addYear()->format('Y-m-d'),
                'limit' => round($limit * 1.25, 2),
                'notes' => 'Annual renewal.',
            ]);
        }

        $context->put("overdrafts.{$key}", ['fi' => $fi, 'id' => $id, 'number' => $number, 'currency' => $currency, 'kind' => $kind, 'start' => $start]);
    }
}
