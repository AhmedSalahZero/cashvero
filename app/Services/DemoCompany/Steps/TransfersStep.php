<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\BuyOrSellCurrency;
use App\Models\InternalMoneyTransfer;
use App\Services\DemoCompany\DemoBalances;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoStepFailed;
use Carbon\CarbonImmutable;

/**
 * Money moved between the company's own accounts and safes:
 * - internal transfers every month, in the four directions: between two banks (arriving the next
 *   day), cash withdrawn from the bank to the safe, cash deposited from the safe to the bank, and
 *   cash sent from the head office safe to the branch and site safes;
 * - currency deals in the four directions: EGP sold for dollars at the bank, dollars bought in cash
 *   for travel, the cash dollars left sold back to the bank, and euros bought in cash.
 *
 * Every amount fits what the account or the safe holds on that day and every day after it.
 */
class TransfersStep implements DemoStep
{
    private const DIRECTIONS = [
        InternalMoneyTransfer::BANK_TO_BANK, InternalMoneyTransfer::BANK_TO_SAFE,
        InternalMoneyTransfer::SAFE_TO_BANK, InternalMoneyTransfer::SAFE_TO_SAFE,
    ];

    private int $cheque = 0;

    /** Safe to safe transfers go to the other safes in turn. */
    private int $safeToSafe = 0;

    public function name(): string
    {
        return 'Internal transfers and currency deals';
    }

    public function covers(): array
    {
        return ['internal-money-transfers.store', 'buy-or-sell-currencies.store'];
    }

    public function run(DemoContext $context): void
    {
        $months = $context->months();
        $count = max(count(self::DIRECTIONS), count($months) * $context->count('internal_transfers_per_month'));
        for ($index = 0; $index < $count; $index++) {
            $month = $months[intdiv($index * count($months), $count)];
            $this->transfer($context, self::DIRECTIONS[$index % count(self::DIRECTIONS)], $context->dayIn($month, 3, 26), $index);
        }

        $this->currencyDeals($context);
    }

    private function transfer(DemoContext $context, string $type, CarbonImmutable $on, int $index): void
    {
        [$amount, $comment] = match ($type) {
            InternalMoneyTransfer::BANK_TO_BANK => [$context->amount(250000, 900000, 5000), 'Funding the payroll account.'],
            InternalMoneyTransfer::BANK_TO_SAFE => [$context->amount(40000, 120000, 1000), 'Cash withdrawn for petty cash.'],
            InternalMoneyTransfer::SAFE_TO_BANK => [$context->amount(25000, 90000, 1000), 'Cash collections deposited at the bank.'],
            InternalMoneyTransfer::SAFE_TO_SAFE => [$context->amount(8000, 30000, 500), 'Cash for the branch and site expenses.'],
        };
        $safes = $context->get('safes.EGP');
        $accounts = $context->get('accounts.EGP');
        $from = $this->accountWithRoom($context, 'EGP', $on, $amount);
        $to = $accounts[($index + 1) % count($accounts)];
        if ($from && $to['id'] === $from['id']) {
            $to = $accounts[($index + 2) % count($accounts)];
        }

        $payload = [
            'type' => $type,
            'transfer_date' => $on->format('Y-m-d'),
            'transfer_days' => 0,
            'amount' => $amount,
            'currency' => 'EGP',
            'cheque_number' => 0,
            'user_comment' => $comment,
            'company_id' => $context->company->id,
            'created_by' => $context->owner->id,
            'from_bank_id' => null, 'from_account_type_id' => null, 'from_account_number' => null, 'from_branch_id' => null,
            'to_bank_id' => null, 'to_account_type_id' => null, 'to_account_number' => null, 'to_branch_id' => null,
        ];

        if (str_starts_with($type, 'bank-to-')) {
            $from ?? throw new DemoStepFailed("No EGP account can send {$amount} on {$on->format('Y-m-d')}.");
            $payload = array_merge($payload, $this->side('from', $from));
        } else {
            $payload['from_branch_id'] = $safes[0];
            if (DemoBalances::safeRoom($safes[0], 'EGP', $on) < $amount) {
                throw new DemoStepFailed("The head office safe cannot send {$amount} on {$on->format('Y-m-d')}.");
            }
        }
        if (str_ends_with($type, '-to-bank')) {
            $payload = array_merge($payload, $this->side('to', $to));
        } else {
            // Bank to safe fills the head office safe; safe to safe sends to the branch and site safes.
            $payload['to_branch_id'] = $type === InternalMoneyTransfer::SAFE_TO_SAFE ? $safes[1 + $this->safeToSafe++ % (count($safes) - 1)] : $safes[0];
        }
        if ($type === InternalMoneyTransfer::BANK_TO_BANK) {
            $payload['transfer_days'] = 1;
        }
        if ($type === InternalMoneyTransfer::BANK_TO_SAFE) {
            $this->cheque++;
            $payload['cheque_number'] = (string) (60500000 + 211 * $this->cheque);
        }

        $context->client->post('internal-money-transfers.store', $context->companyRoute(['type' => $type]), $payload);
    }

    /**
     * EGP sold for dollars at the bank, dollars bought in cash for a business trip and the part left
     * sold back to the bank, euros bought in cash; more bank deals at the full scale.
     */
    private function currencyDeals(DemoContext $context): void
    {
        $months = $context->months();
        $usdSafe = $context->get('safes.USD')[0];
        $euroSafe = $context->get('safes.EURO')[0];
        $egpSafe = $context->get('safes.EGP')[0];
        $usdAccount = $context->get('accounts.USD')[0];
        $egpAccounts = $context->get('accounts.EGP');

        $deals = [
            [BuyOrSellCurrency::BANK_TO_SAFE, $months[0], 'EGP', 'USD', $context->amount(150000, 300000, 5000), 'buy', null, $usdSafe, 'Dollars in cash for the supplier visit.'],
            [BuyOrSellCurrency::SAFE_TO_BANK, $months[1], 'USD', 'EGP', $context->amount(1000, 2000, 100), 'sell', $usdSafe, null, 'Dollars left from the trip sold back to the bank.'],
            [BuyOrSellCurrency::SAFE_TO_SAFE, $months[2], 'EGP', 'EURO', $context->amount(40000, 80000, 1000), 'buy', $egpSafe, $euroSafe, 'Euros in cash for the exhibition in Milan.'],
        ];
        $bankDeals = max(1, $context->count('currency_deals') - count($deals));
        for ($index = 0; $index < $bankDeals; $index++) {
            $month = $months[intdiv($index * count($months), $bankDeals)];
            $deals[] = $index % 3 === 2
                // Export proceeds: dollars sold for pounds.
                ? [BuyOrSellCurrency::BANK_TO_BANK, $month, 'USD', 'EGP', $context->amount(8000, 25000, 500), 'sell', null, null, 'Export proceeds converted to pounds.']
                : [BuyOrSellCurrency::BANK_TO_BANK, $month, 'EGP', 'USD', $context->amount(800000, 2500000, 50000), 'buy', null, null, 'Dollars bought for the import payments.'];
        }

        foreach ($deals as $index => [$type, $month, $sell, $buy, $amount, $side, $fromSafe, $toSafe, $comment]) {
            $on = $context->dayIn($month, 3, 26);
            // Pounds for foreign currency at that day's rate, or foreign currency sold for pounds. The deal
            // screen keeps four decimals of the rate typed and computes the amount bought from it.
            $rate = round($side === 'buy' ? 1 / $context->rate($buy, $on) : $context->rate($sell, $on), 4);
            // The extra bank deals are cut to what the accounts can spare that day, or skipped; the
            // first ones (one of each kind) must go through.
            if (! $fromSafe) {
                while ($amount >= 2000 && ! $this->accountWithRoom($context, $sell, $on, $amount)) {
                    $amount = round($amount / 2, -2);
                }
                if ($index > 3 && ! $this->accountWithRoom($context, $sell, $on, $amount)) {
                    continue;
                }
            }
            $payload = [
                'type' => $type,
                'transaction_date' => $on->format('Y-m-d'),
                'currency_to_sell' => $sell,
                'currency_to_buy' => $buy,
                'currency_to_sell_amount' => $amount,
                'exchange_rate' => $rate,
                'currency_to_buy_amount' => round($amount * $rate, 2),
                'user_comment' => $comment,
                'company_id' => $context->company->id,
                'created_by' => $context->owner->id,
                'from_bank_id' => null, 'from_account_type_id' => null, 'from_account_number' => null, 'from_branch_id' => null,
                'to_account_type_id' => null, 'to_account_number' => null, 'to_branch_id' => null,
                // NOT NULL in the table even when the money goes to a safe; the form sends the first bank then.
                'to_bank_id' => $egpAccounts[0]['fi'],
            ];

            if ($fromSafe) {
                if (DemoBalances::safeRoom($fromSafe, $sell, $on) < $amount) {
                    throw new DemoStepFailed("The {$sell} safe cannot sell {$amount} on {$on->format('Y-m-d')}.");
                }
                $payload['from_branch_id'] = $fromSafe;
            } else {
                $from = $this->accountWithRoom($context, $sell, $on, $amount) ?? throw new DemoStepFailed("No {$sell} account can sell {$amount} on {$on->format('Y-m-d')}.");
                $payload = array_merge($payload, $this->side('from', $from));
            }
            if ($toSafe) {
                $payload['to_branch_id'] = $toSafe;
            } else {
                $payload = array_merge($payload, $this->side('to', $buy === 'USD' ? $usdAccount : $egpAccounts[1]));
            }

            $context->client->post('buy-or-sell-currencies.store', $context->companyRoute(), $payload);
        }
    }

    /** @return array<string, mixed> the from_ or to_ bank fields of a current account */
    private function side(string $side, array $account): array
    {
        return [
            "{$side}_bank_id" => $account['fi'],
            "{$side}_account_type_id" => DemoBalances::accountTypeId(AccountType::CURRENT_ACCOUNT),
            "{$side}_account_number" => $account['number'],
        ];
    }

    /** The first current account in the currency with enough on that day and after it, or null. */
    private function accountWithRoom(DemoContext $context, string $currency, CarbonImmutable $on, float $amount): ?array
    {
        foreach ($context->get("accounts.{$currency}") as $account) {
            if (DemoBalances::currentAccountRoom($account['id'], $on) >= $amount) {
                return $account;
            }
        }

        return null;
    }
}
