<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\MoneyPayment;
use App\Models\SupplierInvoice;
use App\Services\DemoCompany\DemoBalances;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoStepFailed;
use Carbon\CarbonImmutable;

/**
 * Money paid during the year:
 * - supplier invoices paid the way the company deals with each supplier: a bank transfer on the
 *   due date, a cheque given a few days after the invoice and cashed on its date (later ones
 *   still pending), cash from the safe for the small ones, a transfer some weeks late, or not paid
 *   yet (overdue). Invoices not due yet stay open. Some payments withhold 1% tax;
 * - one invoice paid from each overdraft, one from the new medium term loan, one through the
 *   leasing contract, one USD invoice paid from an EGP account;
 * - supplier down payments over a contract's purchase orders and general;
 * - the monthly tax payments, and money to employees (custody, loans), shareholders (funding,
 *   dividends), subsidiaries (funding, investment) and other partners (insurance).
 *
 * Every amount taken from an account, an overdraft or a safe fits what it holds on that day and
 * every day after it (DemoBalances), so no balance goes negative anywhere in the year.
 */
class PaymentsStep implements DemoStep
{
    private const SUPPLIER_HABITS = ['transfer', 'cheque', 'cash', 'late_transfer', 'transfer', 'cheque'];

    private const OVERDRAFT_TYPES = [
        'clean' => AccountType::CLEAN_OVERDRAFT,
        'fully_secured' => AccountType::FULLY_SECURED_OVERDRAFT,
        'commercial_paper' => AccountType::OVERDRAFT_AGAINST_COMMERCIAL_PAPER,
        'assignment' => AccountType::OVERDRAFT_AGAINST_ASSIGNMENT_OF_CONTRACTS,
    ];

    private int $receipt = 0;

    private int $cheque = 0;

    /** @var int[] invoices a special case already paid */
    private array $taken = [];

    /** @var int[] invoices kept unpaid for the aging screens */
    private array $reserved = [];

    public function name(): string
    {
        return 'Payments';
    }

    public function covers(): array
    {
        return ['store.money.payment', 'payable.cheque.mark.as.paid'];
    }

    public function run(DemoContext $context): void
    {
        $this->reserveForTheAgingScreens($context);
        foreach (array_keys(self::OVERDRAFT_TYPES) as $kind) {
            $this->fromOverdraft($context, $kind);
        }
        $this->fromTheNewLoan($context);
        $this->throughLeasing($context);
        $this->crossCurrencyPayment($context);
        $this->supplierInvoices($context);
        $this->downPayments($context);
        $this->taxes($context);
        $this->partners($context);
    }

    private function openInvoices(DemoContext $context)
    {
        return SupplierInvoice::query()->where('company_id', $context->company->id)->where('net_balance', '>', 0)
            ->whereNotIn('id', [...$this->taken, ...$this->reserved]);
    }

    /**
     * Two due invoices left unpaid, whatever the habits give, and the supplier invoice kept for the
     * internal settlement (CollectionsStep::reserveForTheInternalSettlement).
     */
    private function reserveForTheAgingScreens(DemoContext $context): void
    {
        $this->reserved = [$context->get('internal_settlement')['supplier_invoice_id']];
        $aging = $this->openInvoices($context)->where('currency', 'EGP')->where('invoice_due_date', '<', $context->today->format('Y-m-d'))
            ->orderByDesc('invoice_due_date')->limit(2)->pluck('id')->all();
        $this->reserved = [...$this->reserved, ...$aging];
        if (count($aging) < 2) {
            throw new DemoStepFailed('Not enough due supplier invoices for the aging screens.');
        }
    }

    private function supplierInvoices(DemoContext $context): void
    {
        $suppliers = array_flip($context->get('partners.suppliers'));
        foreach ($this->openInvoices($context)->orderBy('invoice_due_date')->orderBy('id')->get() as $invoice) {
            $habit = self::SUPPLIER_HABITS[($suppliers[$invoice->supplier_id] ?? 0) % count(self::SUPPLIER_HABITS)];
            // Opening balance invoices can be due before the opening date; they are paid after it.
            $due = CarbonImmutable::parse($invoice->invoice_due_date)->max($context->openingDate->addDays(5));
            $issued = CarbonImmutable::parse($invoice->invoice_date ?? $due)->max($context->openingDate)->min($due);
            $amount = round((float) $invoice->net_balance, 2);
            $foreign = $invoice->currency !== 'EGP';

            if ($habit === 'cheque' && ! $foreign) {
                $this->byCheque($context, $invoice, $issued->addDays(5)->min($context->today), $due, $amount);

                continue;
            }
            if ($habit === 'cash' && ! $foreign && $amount <= 150000) {
                $this->ifDue($context, $due, fn ($on) => $this->inCash($context, $invoice, $on, $amount));

                continue;
            }
            $on = $habit === 'late_transfer' ? $due->addDays(25) : $due;
            $this->ifDue($context, $on, fn ($on) => $this->byTransfer($context, $invoice, $on, $amount));
        }
    }

    private function ifDue(DemoContext $context, CarbonImmutable $on, \Closure $then): void
    {
        if ($on->lessThanOrEqualTo($context->today)) {
            $then($on);
        }
    }

    private function settlement(SupplierInvoice $invoice, float $amount, float $withhold = 0): array
    {
        return [$invoice->id => [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'net_balance' => (float) $invoice->net_balance,
            'settlement_amount' => round($amount - $withhold, 2),
            'withhold_amount' => $withhold,
        ]];
    }

    private function base(SupplierInvoice $invoice, string $type, CarbonImmutable $on, float $amount, float $withhold = 0, string $comment = ''): array
    {
        $paid = round($amount - $withhold, 2);

        return [
            'delivery_date' => $on->format('Y-m-d'),
            'partner_type' => 'is_supplier',
            'currency' => $invoice->currency,
            'supplier_id' => $invoice->supplier_id,
            'payment_currency' => $invoice->currency,
            'type' => $type,
            'transaction_type' => '',
            'user_comment' => $comment,
            'paid_amount' => [$type => $paid],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $paid],
            'settlements' => $this->settlement($invoice, $amount, $withhold),
            'unapplied_amount' => 0,
            'contract_id' => null,
            'purchases_orders_amounts' => [],
        ];
    }

    /** 1% withheld on full EGP payments to every third supplier: the company pays it to the tax authority. */
    private function withholdFor(DemoContext $context, SupplierInvoice $invoice, float $amount): float
    {
        $position = array_search($invoice->supplier_id, $context->get('partners.suppliers'));

        $withhold = $invoice->currency === 'EGP' && $position !== false && $position % 3 === 2 && abs($amount - (float) $invoice->net_balance) < 0.01
            ? CollectionsStep::withholdingOf($invoice) : 0.0;

        return DemoBalances::withholdingThatFits((float) $invoice->net_balance, $withhold);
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

    private function bankFields(string $type, array $account, ?int $accountTypeId = null): array
    {
        return [
            'delivery_bank_id' => [$type => $account['fi']],
            'account_type' => [$type => $accountTypeId ?? DemoBalances::accountTypeId(AccountType::CURRENT_ACCOUNT)],
            'account_number' => [$type => $account['number']],
        ];
    }

    private function byTransfer(DemoContext $context, SupplierInvoice $invoice, CarbonImmutable $on, float $amount): void
    {
        $withhold = $this->withholdFor($context, $invoice, $amount);
        $account = $this->accountWithRoom($context, $invoice->currency, $on, $amount - $withhold);
        if (! $account) {
            return; // Not enough in the bank that day: the invoice stays open, as it would.
        }
        $type = MoneyPayment::OUTGOING_TRANSFER;
        $this->send($context, $this->base($invoice, $type, $on, $amount, $withhold) + $this->bankFields($type, $account));
    }

    private function inCash(DemoContext $context, SupplierInvoice $invoice, CarbonImmutable $on, float $amount): void
    {
        $safe = $context->get('safes.EGP')[0];
        if (DemoBalances::safeRoom($safe, 'EGP', $on) < $amount) {
            $this->byTransfer($context, $invoice, $on, $amount);

            return;
        }
        $this->receipt++;
        $type = MoneyPayment::CASH_PAYMENT;
        $this->send($context, $this->base($invoice, $type, $on, $amount) + [
            'delivery_branch_id' => $safe,
            'receipt_number' => 'PV-'.str_pad((string) $this->receipt, 5, '0', STR_PAD_LEFT),
        ]);
    }

    /** A cheque handed to the supplier, dated on the due date; cashed on that date when it has passed. */
    private function byCheque(DemoContext $context, SupplierInvoice $invoice, CarbonImmutable $given, CarbonImmutable $due, float $amount): void
    {
        $withhold = $this->withholdFor($context, $invoice, $amount);
        $cashOn = $due->min($context->today);
        $account = $this->accountWithRoom($context, 'EGP', $cashOn->max($given), $amount - $withhold);
        if (! $account) {
            return;
        }
        $this->cheque++;
        $type = MoneyPayment::PAYABLE_CHEQUE;
        $id = $this->send($context, $this->base($invoice, $type, $given, $amount, $withhold) + $this->bankFields($type, $account) + [
            'due_date' => $due->format('Y-m-d'),
            'cheque_number' => (string) (80200000 + 619 * $this->cheque),
        ]);
        if ($due->lessThanOrEqualTo($context->today)) {
            $context->client->post('payable.cheque.mark.as.paid', $context->companyRoute(), [
                'cheques' => [$id],
                'actual_payment_date' => $due->format('Y-m-d'),
            ]);
        }
    }

    private function send(DemoContext $context, array $payload): int
    {
        $context->client->post('store.money.payment', $context->companyRoute(), $payload);

        return (int) MoneyPayment::query()->where('company_id', $context->company->id)->orderByDesc('id')->value('id');
    }

    /**
     * A supplier invoice paid from the overdraft, on the first day it has room for it (the
     * commercial paper one only has room once cheques are deposited on it), partly when the room
     * is smaller than the invoice.
     */
    private function fromOverdraft(DemoContext $context, string $kind): void
    {
        $overdraft = $context->get("overdrafts.{$kind}");
        $candidates = $this->openInvoices($context)->where('currency', 'EGP')
            ->where('invoice_date', '>=', $overdraft['start']->format('Y-m-d'))
            ->where('invoice_date', '<=', $context->today->subDays(3)->format('Y-m-d'))->orderBy('invoice_date')->get();

        foreach ($candidates as $invoice) {
            $on = CarbonImmutable::parse($invoice->invoice_date)->addDays(3)->min($context->today);
            $room = DemoBalances::overdraftRoom($kind, $overdraft['id'], $on);
            if ($room < 50000) {
                continue;
            }
            $amount = round(min((float) $invoice->net_balance, $room * 0.8), 2);
            $type = MoneyPayment::OUTGOING_TRANSFER;
            $this->taken[] = $invoice->id;
            $this->send($context, $this->base($invoice, $type, $on, $amount, comment: 'Paid from the overdraft.')
                + $this->bankFields($type, $overdraft, DemoBalances::accountTypeId(self::OVERDRAFT_TYPES[$kind])));

            return;
        }

        throw new DemoStepFailed("No supplier invoice could be paid from the {$kind} overdraft: it never had room on an invoice date.");
    }

    /** The new loan's first drawdown paid a supplier for the New Capital project, before its first installment. */
    private function fromTheNewLoan(DemoContext $context): void
    {
        $loan = $context->get('loans.new');
        $model = \App\Models\MediumTermLoan::query()->findOrFail($loan['id']);
        $from = CarbonImmutable::parse($model->start_date)->addDay();
        $before = CarbonImmutable::parse($model->first_installment_date)->subDay()->min($context->today);
        $invoice = $this->openInvoices($context)->where('currency', 'EGP')->where('invoice_date', '<=', $before->format('Y-m-d'))
            ->orderByRaw('CAST(net_balance AS DECIMAL(20,2)) DESC')->first();
        if (! $invoice) {
            throw new DemoStepFailed('No supplier invoice to pay from the new loan.');
        }
        $on = CarbonImmutable::parse($invoice->invoice_date)->max($from)->min($before);
        $type = MoneyPayment::OUTGOING_TRANSFER;
        $this->taken[] = $invoice->id;
        $this->send($context, $this->base($invoice, $type, $on, round((float) $invoice->net_balance, 2), comment: 'First drawdown of the project loan.')
            + $this->bankFields($type, $loan, DemoBalances::accountTypeId(AccountType::MEDIUM_TERM_LOAN)));
    }

    /** Imported machinery paid by the leasing company under the leasing contract that was not drawn yet. */
    private function throughLeasing(DemoContext $context): void
    {
        $lease = collect($context->get('leasing.contracts'))->firstWhere('currency', 'USD');
        $contract = \App\Models\LeasingContract::query()->findOrFail($lease['id']);
        $start = CarbonImmutable::parse($contract->start_date);
        $invoice = $this->openInvoices($context)->where('currency', 'USD')
            // net_balance is a string column: compared as a number, not as text.
            ->whereRaw('CAST(net_balance AS DECIMAL(20,2)) <= ?', [(float) $contract->limit * 0.9])
            ->where('invoice_date', '<=', $context->today->format('Y-m-d'))->orderByDesc('invoice_date')->first();
        if (! $invoice) {
            throw new DemoStepFailed('No USD supplier invoice to pay through the leasing contract.');
        }
        $on = CarbonImmutable::parse($invoice->invoice_date)->max($start->addDay())->min($context->today);
        $type = MoneyPayment::LEASING;
        $this->taken[] = $invoice->id;
        $this->send($context, $this->base($invoice, $type, $on, round((float) $invoice->net_balance, 2), comment: 'Paid by the leasing company.') + [
            'leasing_company_id' => $lease['company'],
            'leasing_contract_id' => $lease['id'],
        ]);
    }

    /** A USD invoice paid from an EGP account at the bank's rate. */
    private function crossCurrencyPayment(DemoContext $context): void
    {
        $invoice = $this->openInvoices($context)->where('currency', 'USD')->where('invoice_due_date', '<=', $context->today->format('Y-m-d'))
            ->orderBy('invoice_due_date')->first() ?? $this->openInvoices($context)->where('currency', 'USD')->orderBy('invoice_date')->first();
        if (! $invoice) {
            throw new DemoStepFailed('No USD supplier invoice to pay in EGP.');
        }
        $on = CarbonImmutable::parse($invoice->invoice_due_date)->min($context->today)->max(CarbonImmutable::parse($invoice->invoice_date ?? $context->openingDate))->max($context->openingDate->addDays(5));
        $amount = round((float) $invoice->net_balance, 2);
        $rate = $context->rate('USD', $on);
        $inEgp = round($amount * $rate, 2);
        $account = $this->accountWithRoom($context, 'EGP', $on, $inEgp) ?? throw new DemoStepFailed('No EGP account can pay the USD invoice.');
        $type = MoneyPayment::OUTGOING_TRANSFER;
        $this->taken[] = $invoice->id;
        $this->send($context, [
            'payment_currency' => 'EGP',
            'paid_amount' => [$type => $inEgp],
            'exchange_rate' => [$type => $rate],
            'amount_in_invoice_currency' => [$type => $amount],
        ] + $this->base($invoice, $type, $on, $amount, comment: 'Paid in EGP at the bank rate.') + $this->bankFields($type, $account));
    }

    /** Advances to suppliers: one over a contract's purchase orders, one general. */
    private function downPayments(DemoContext $context): void
    {
        $contract = collect($context->get('contracts.Supplier'))->first(fn ($c) => $c['orders'] !== [] && $c['currency'] === 'EGP');
        $on = $contract['start']->addDays(7)->max($context->openingDate->addDays(5))->min($context->today);
        $perOrder = array_map(fn ($order) => round(min($order['amount'], 1500000) * 0.15, 2), $contract['orders']);
        $this->downPayment($context, $contract['partner_id'], MoneyPayment::DOWN_PAYMENT_OVER_CONTRACT, $on, array_sum($perOrder), $contract['id'],
            array_map(fn ($order, $amount) => ['purchases_order_id' => $order['id'], 'purchases_order_name' => $order['number'], 'net_invoice_amount' => $order['amount'], 'paid_amount' => $amount], $contract['orders'], $perOrder),
            'Advance on the purchase orders.');

        $supplier = $context->get('partners.suppliers')[1 % count($context->get('partners.suppliers'))];
        $this->downPayment($context, $supplier, MoneyPayment::DOWN_PAYMENT_GENERAL, $context->openingDate->addDays(25)->min($context->today), $context->amount(80000, 250000, 5000), null, [], 'Advance to reserve the steel quota.');
    }

    private function downPayment(DemoContext $context, int $supplier, string $kind, CarbonImmutable $on, float $amount, ?int $contractId, array $orders, string $comment): void
    {
        $type = MoneyPayment::OUTGOING_TRANSFER;
        $account = $this->accountWithRoom($context, 'EGP', $on, $amount) ?? throw new DemoStepFailed('No EGP account can pay the supplier advance.');
        $this->send($context, [
            'delivery_date' => $on->format('Y-m-d'),
            'down_payment_type' => $kind,
            'currency' => 'EGP',
            'supplier_id' => $supplier,
            'payment_currency' => 'EGP',
            'type' => $type,
            'is_down_payment' => 1,
            'user_comment' => $comment,
            'paid_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $amount],
            'contract_id' => $contractId,
            'purchases_orders_amounts' => $orders,
        ] + $this->bankFields($type, $account));
    }

    /** VAT and withholding tax paid every month for the month before. */
    private function taxes(DemoContext $context): void
    {
        $taxes = $context->get('partners.taxes');
        foreach (array_slice($context->months(), 1) as $index => $month) {
            $on = $context->dayIn($month, 10, 15);
            foreach (array_slice($taxes, 0, 2) as $n => $taxId) {
                $this->toPartner($context, 'is_tax', $taxId, 'pay-to', MoneyPayment::OUTGOING_TRANSFER, $on, $context->amount(40000, 220000, 1000),
                    ($n === 0 ? 'VAT return ' : 'Withholding tax ').$month->subMonth()->format('M Y'));
            }
        }
    }

    /** Money out to people and companies that are not suppliers. */
    private function partners(DemoContext $context): void
    {
        $kinds = [
            ['is_employee', 'employees', 'custody', MoneyPayment::CASH_PAYMENT, 'Site custody.'],
            ['is_employee', 'employees', 'loan', MoneyPayment::CASH_PAYMENT, 'Employee loan.'],
            ['is_shareholder', 'shareholders', 'funding-to', MoneyPayment::OUTGOING_TRANSFER, 'Repayment of shareholder funding.'],
            ['is_shareholder', 'shareholders', 'dividend-payment', MoneyPayment::OUTGOING_TRANSFER, 'Dividends for last year.'],
            ['is_subsidiary_company', 'subsidiaries', 'funding-to', MoneyPayment::OUTGOING_TRANSFER, 'Funding to the subsidiary.'],
            ['is_subsidiary_company', 'subsidiaries', 'investment-in-subsidiary-company', MoneyPayment::OUTGOING_TRANSFER, 'Capital increase in the subsidiary.'],
            ['is_other_partner', 'other_partners', 'insurance-to', MoneyPayment::OUTGOING_TRANSFER, 'Rent insurance for the new warehouse.'],
        ];
        $months = $context->months();
        $total = max(count($months) * $context->count('partner_movements_per_month'), count($kinds));
        for ($n = 0; $n < $total; $n++) {
            [$partnerType, $key, $transaction, $type, $comment] = $kinds[$n % count($kinds)];
            $partners = $context->get("partners.{$key}");
            $amount = $type === MoneyPayment::CASH_PAYMENT ? $context->amount(2000, 20000, 500) : $context->amount(100000, 600000, 10000);
            $this->toPartner($context, $partnerType, $partners[$n % count($partners)], $transaction, $type, $context->dayIn($months[$n % count($months)]), $amount, $comment);
        }
    }

    private function toPartner(DemoContext $context, string $partnerType, int $partnerId, string $transaction, string $type, CarbonImmutable $on, float $amount, string $comment): void
    {
        $where = [];
        if ($type === MoneyPayment::CASH_PAYMENT) {
            $safe = $context->get('safes.EGP')[0];
            if (DemoBalances::safeRoom($safe, 'EGP', $on) < $amount) {
                return;
            }
            $this->receipt++;
            $where = ['delivery_branch_id' => $safe, 'receipt_number' => 'PV-'.str_pad((string) $this->receipt, 5, '0', STR_PAD_LEFT)];
        } else {
            $account = $this->accountWithRoom($context, 'EGP', $on, $amount);
            if (! $account) {
                return;
            }
            $where = $this->bankFields($type, $account);
        }

        $this->send($context, [
            'delivery_date' => $on->format('Y-m-d'),
            'partner_type' => $partnerType,
            'currency' => 'EGP',
            'supplier_id' => $partnerId,
            'payment_currency' => 'EGP',
            'type' => $type,
            'transaction_type' => $transaction,
            'user_comment' => $comment,
            'paid_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $amount],
            'settlements' => [],
            'unapplied_amount' => 0,
            'contract_id' => null,
            'purchases_orders_amounts' => [],
        ] + $where);
    }
}
