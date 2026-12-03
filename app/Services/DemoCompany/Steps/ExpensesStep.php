<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\CashExpense;
use App\Models\MultipleCashExpense;
use App\Services\DemoCompany\DemoBalances;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoStepFailed;
use Carbon\CarbonImmutable;

/**
 * The company's running costs through the year:
 * - every month: salaries and the other usual costs, each paid the way companies pay it (salaries
 *   by bank transfer, the rent by a cheque dated a few days later, small items in cash from the
 *   safe), and the bank's monthly account fees (bank charges);
 * - transfers and cheques of past months are marked paid; the ones of this month, and cheques not
 *   due yet, are still pending;
 * - a USD expense paid from the USD account, and project costs allocated to customer contracts;
 * - multiple cash expenses: several expense lines paid in one go, in cash, by cheque and by
 *   transfer, some lines allocated to a contract.
 *
 * Every amount fits what the account or the safe holds on that day and every day after it
 * (DemoBalances): the multiple cash expense form does not check the balance at all.
 */
class ExpensesStep implements DemoStep
{
    /** Paid every month, first: [expense item, how it is paid, min amount, max amount]. */
    private const EVERY_MONTH = [
        ['Monthly Salaries', CashExpense::OUTGOING_TRANSFER, 380000, 520000],
        ['Office Rent', CashExpense::PAYABLE_CHEQUE, 85000, 85000],
    ];

    /** The other running costs, taken in turn month after month. */
    private const MONTHLY = [
        ['Electricity', CashExpense::CASH_PAYMENT, 6000, 14000],
        ['Fuel', CashExpense::CASH_PAYMENT, 4000, 9000],
        ['Internet & Telephone', CashExpense::OUTGOING_TRANSFER, 3500, 6000],
        ['Hospitality', CashExpense::CASH_PAYMENT, 1500, 4500],
        ['Consulting Fees', CashExpense::OUTGOING_TRANSFER, 25000, 60000],
        ['Advertising', CashExpense::PAYABLE_CHEQUE, 30000, 90000],
        ['Licenses', CashExpense::CASH_PAYMENT, 2000, 8000],
        ['Social Insurance Share', CashExpense::OUTGOING_TRANSFER, 60000, 90000],
        ['Car Maintenance', CashExpense::CASH_PAYMENT, 3000, 12000],
        ['Exhibitions', CashExpense::PAYABLE_CHEQUE, 40000, 120000],
        ['Stationery', CashExpense::CASH_PAYMENT, 1000, 3500],
        ['Audit Fees', CashExpense::OUTGOING_TRANSFER, 45000, 75000],
    ];

    /** Batches of small costs paid together: [comment, how it is paid, items]. */
    private const BATCHES = [
        ['Site visit costs', MultipleCashExpense::CASH_PAYMENT, ['Fuel', 'Hospitality', 'Travel Tickets', 'Courier']],
        ['Quarterly government fees', MultipleCashExpense::PAYABLE_CHEQUE, ['Licenses', 'Commercial Register', 'Stamp Fees']],
        ['Office running costs', MultipleCashExpense::OUTGOING_TRANSFER, ['Electricity', 'Water', 'Internet & Telephone', 'Cleaning Supplies']],
    ];

    private int $receipt = 0;

    private int $cheque = 0;

    public function name(): string
    {
        return 'Expenses';
    }

    public function covers(): array
    {
        return [
            'store.cash.expense', 'cash.expense.payable.cheque.mark.as.paid', 'cash.expense.outgoing.transfer.mark.as.paid',
            'multiple-cash-expenses.store',
        ];
    }

    public function run(DemoContext $context): void
    {
        $perMonth = $context->count('expenses_per_month');
        $turn = 0;
        foreach ($context->months() as $month) {
            for ($i = 0; $i < $perMonth; $i++) {
                [$item, $type, $min, $max] = self::EVERY_MONTH[$i] ?? self::MONTHLY[$turn++ % count(self::MONTHLY)];
                $this->expense($context, $item, $type, $context->dayIn($month, 3, 26), $context->amount($min, $max, 250), required: isset(self::EVERY_MONTH[$i]));
            }
            $this->bankCharges($context, $month);
        }

        $this->rentChequeNotDueYet($context);
        $this->paidInDollars($context);
        $this->projectCosts($context);
        $this->multipleExpenses($context);
    }

    /** The bank's monthly account fees, taken from the first EGP account at the month end. */
    private function bankCharges(DemoContext $context, CarbonImmutable $month): void
    {
        $on = $month->endOfMonth()->startOfDay()->min($context->today);
        $this->expense($context, 'Account Fees', CashExpense::OUTGOING_TRANSFER, $on, $context->amount(150, 450, 25), extra: ['is_bank_charges' => 1], comment: 'Monthly account maintenance fees.');
    }

    /** Next month's rent, given this month on a cheque that is not due yet. */
    private function rentChequeNotDueYet(DemoContext $context): void
    {
        $this->expense($context, 'Office Rent', CashExpense::PAYABLE_CHEQUE, $context->today, 85000, dueInDays: 25, comment: "Next month's rent.", required: true);
    }

    private function paidInDollars(DemoContext $context): void
    {
        $months = $context->months();
        $this->expense($context, 'Travel Tickets', CashExpense::OUTGOING_TRANSFER, $context->dayIn($months[intdiv(count($months), 2)], 3, 26), $context->amount(1800, 4200, 50), currency: 'USD', comment: 'Flights to the supplier factory in Italy.', required: true);
    }

    /** Costs spent for customer projects, split on their contracts. */
    private function projectCosts(DemoContext $context): void
    {
        $contracts = array_values(array_filter($context->get('contracts.Customer'), fn ($contract) => $contract['currency'] === 'EGP'));
        $months = $context->months();
        foreach ([['Legal Fees', 64000], ['Consulting Fees', 92000]] as $index => [$item, $amount]) {
            $first = $contracts[$index % count($contracts)];
            $second = $contracts[($index + 1) % count($contracts)];
            $this->expense($context, $item, CashExpense::OUTGOING_TRANSFER, $context->dayIn($months[$index + 1], 3, 26), $amount, extra: ['contracts' => [
                ['contract_id' => $first['id'], 'amount' => round($amount * 0.6, 2)],
                ['contract_id' => $second['id'], 'amount' => round($amount * 0.4, 2)],
            ]], comment: 'Project costs for '.$first['name'].' and '.$second['name'].'.', required: true);
        }
    }

    private function expense(DemoContext $context, string $item, string $type, CarbonImmutable $on, float $amount, string $currency = 'EGP', array $extra = [], string $comment = '', int $dueInDays = 0, bool $required = false): void
    {
        $payload = [
            'type' => $type,
            'cash_expense_category_name_id' => $this->itemId($context, $item),
            'payment_date' => $on->format('Y-m-d'),
            'currency' => $currency,
            'paid_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'user_comment' => $comment ?: $item.' - '.$on->format('F Y'),
        ];

        if ($type === CashExpense::CASH_PAYMENT) {
            $safe = $context->get("safes.{$currency}")[0];
            if (DemoBalances::safeRoom($safe, $currency, $on) < $amount) {
                $type = CashExpense::OUTGOING_TRANSFER; // Not enough cash in the safe that day: paid from the bank.
                $payload = ['type' => $type, 'paid_amount' => [$type => $amount], 'exchange_rate' => [$type => 1]] + $payload;
            } else {
                $this->receipt++;
                $payload += ['delivery_branch_id' => $safe, 'receipt_number' => 'EXP-'.str_pad((string) $this->receipt, 5, '0', STR_PAD_LEFT)];
            }
        }

        $due = $on->addDays($dueInDays ?: 7 + $this->cheque % 3 * 5);
        if ($type !== CashExpense::CASH_PAYMENT) {
            $account = $this->accountWithRoom($context, $currency, $on, $amount);
            if (! $account && $required) {
                throw new DemoStepFailed("No {$currency} account can pay the {$item} of {$amount} on {$on->format('Y-m-d')}.");
            }
            if (! $account) {
                return; // Not enough in the bank that day: the company would have postponed it.
            }
            $payload += [
                'delivery_bank_id' => [$type => $account['fi']],
                'account_type' => [$type => DemoBalances::accountTypeId(AccountType::CURRENT_ACCOUNT)],
                'account_number' => [$type => $account['number']],
            ];
        }
        if ($type === CashExpense::PAYABLE_CHEQUE) {
            $this->cheque++;
            $payload += ['due_date' => $due->format('Y-m-d'), 'cheque_number' => (string) (70300000 + 457 * $this->cheque)];
        }

        $context->client->post('store.cash.expense', $context->companyRoute(), $payload + $extra);
        $id = (int) CashExpense::query()->where('company_id', $context->company->id)->orderByDesc('id')->value('id');

        $this->markPaid($context, $id, $type, $on, $due);
    }

    /** Cheques are cashed on their due date once it has passed; transfers of past months went through. */
    private function markPaid(DemoContext $context, int $id, string $type, CarbonImmutable $on, CarbonImmutable $due): void
    {
        if ($type === CashExpense::PAYABLE_CHEQUE && $due->lessThanOrEqualTo($context->today)) {
            $context->client->post('cash.expense.payable.cheque.mark.as.paid', $context->companyRoute(), ['cheques' => [$id], 'actual_payment_date' => $due->format('Y-m-d')]);
        }
        if ($type === CashExpense::OUTGOING_TRANSFER && $on->lessThan($context->today->startOfMonth())) {
            $context->client->post('cash.expense.outgoing.transfer.mark.as.paid', $context->companyRoute(), ['cheques' => [$id], 'actual_payment_date' => $on->format('Y-m-d')]);
        }
    }

    /** Several small costs paid in one go, one batch of each kind, spread over the year. */
    private function multipleExpenses(DemoContext $context): void
    {
        $months = $context->months();
        $contracts = array_values(array_filter($context->get('contracts.Customer'), fn ($contract) => $contract['currency'] === 'EGP'));
        $count = max(count(self::BATCHES), $context->count('multiple_expenses'));

        for ($index = 0; $index < $count; $index++) {
            [$comment, $type, $items] = self::BATCHES[$index % count(self::BATCHES)];
            $on = $context->dayIn($months[$index % count($months)], 3, 26);
            $lines = array_map(fn ($item) => ['cash_expense_category_name_id' => $this->itemId($context, $item), 'paid_amount' => $context->amount(800, 9500, 50)], $items);
            $total = array_sum(array_column($lines, 'paid_amount'));

            $payload = [
                'type' => $type,
                'payment_date' => $on->format('Y-m-d'),
                'currency' => 'EGP',
                'exchange_rate' => 1,
                'user_comment' => $comment.' - '.$on->format('F Y'),
                'items' => $lines,
                // The first batches put their first line on a customer project.
                'allocations' => $index < 2 ? [['item_index' => 0, 'contract_id' => $contracts[$index % count($contracts)]['id'], 'amount' => $lines[0]['paid_amount']]] : [],
            ];

            if ($type === MultipleCashExpense::CASH_PAYMENT) {
                $safe = $context->get('safes.EGP')[0];
                if (DemoBalances::safeRoom($safe, 'EGP', $on) < $total) {
                    throw new DemoStepFailed("The EGP safe cannot pay the {$comment} on {$on->format('Y-m-d')}.");
                }
                $this->receipt++;
                $payload += ['delivery_branch_id' => $safe, 'receipt_number' => 'EXP-'.str_pad((string) $this->receipt, 5, '0', STR_PAD_LEFT)];
            } else {
                $account = $this->accountWithRoom($context, 'EGP', $on, $total) ?? throw new DemoStepFailed("No EGP account can pay the {$comment} on {$on->format('Y-m-d')}.");
                $payload += [
                    'delivery_bank_id' => $account['fi'],
                    'account_type' => DemoBalances::accountTypeId(AccountType::CURRENT_ACCOUNT),
                    'account_number' => $account['number'],
                ];
                if ($type === MultipleCashExpense::PAYABLE_CHEQUE) {
                    $this->cheque++;
                    $payload += ['cheque_number' => (string) (70300000 + 457 * $this->cheque), 'due_date' => $on->addDays(10)->format('Y-m-d')];
                }
            }

            $context->client->post('multiple-cash-expenses.store', $context->companyRoute(), $payload);
        }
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

    private function itemId(DemoContext $context, string $item): int
    {
        return (int) ($context->get('expense_items')[$item] ?? throw new DemoStepFailed("No expense item named {$item}."));
    }
}
