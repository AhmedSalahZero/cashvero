<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\CustomerInvoice;
use App\Models\InvoiceDeduction;
use App\Models\MoneyReceived;
use App\Models\SupplierInvoice;
use App\Services\DemoCompany\DemoBalances;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * Money received during the year:
 * - customer invoices collected by the way each customer pays: a bank transfer on the due date,
 *   a cheque (kept in the safe, deposited, collected),
 *   a cash deposit at the bank some weeks late, half in cash at the safe and the rest later, or
 *   nothing at all (overdue). One cheque bounced and waits in the rejected list. Invoices not due yet stay open. One EURO invoice was paid in EGP,
 *   one transfer went to the clean overdraft account;
 * - cheques deposited on the overdraft against commercial paper, one sent back to the safe,
 *   one collected and then reversed back to under collection;
 * - customer down payments over a contract's sales orders and general;
 * - money from employees (custody returned, loan repaid), shareholders and subsidiaries
 *   (funding) and other partners (insurance returned).
 *
 * Factored invoices are left alone: the factoring company collects them.
 */
class CollectionsStep implements DemoStep
{
    private const CUSTOMER_HABITS = ['transfer', 'cheque', 'late_deposit', 'half_cash', 'never', 'transfer'];

    private int $receipt = 0;

    private int $cheque = 0;

    /** @var int[] invoices kept unpaid or partly paid, whatever the habits and special cases do */
    private array $reserved = [];

    private ?int $partlyPaid = null;

    public function name(): string
    {
        return 'Collections';
    }

    public function covers(): array
    {
        return [
            'store.money.receive', 'cheque.send.to.collection', 'cheque.apply.collection',
            'cheque.send.to.safe', 'cheque.send.to.rejected.safe', 'cheque.send.to.under.collection',
        ];
    }

    public function run(DemoContext $context): void
    {
        $this->reserveForTheInternalSettlement($context);
        $this->reserveForTheAgingScreens($context);
        // The special cases first, so the regular habits below do not use up their invoices.
        $this->commercialPaperCheques($context);
        $this->bouncedCheque($context);
        $this->intoTheOverdraft($context);
        $this->crossCurrencyCollection($context);
        $this->customerInvoices($context);
        $this->downPayments($context);
        $this->partners($context);
    }

    private function customerInvoices(DemoContext $context): void
    {
        $customers = array_flip($context->get('partners.customers'));
        $factored = $context->get('factored_invoice_ids');

        $invoices = CustomerInvoice::query()->where('company_id', $context->company->id)->where('net_balance', '>', 0)
            ->whereNotIn('id', $factored)->orderBy('invoice_due_date')->orderBy('id')->get();

        if ($this->partlyPaid) {
            $partly = CustomerInvoice::query()->findOrFail($this->partlyPaid);
            $on = CarbonImmutable::parse($partly->invoice_due_date)->max($context->openingDate->addDays(7));
            $this->receive($context, $partly, MoneyReceived::INCOMING_TRANSFER, $on, round((float) $partly->net_balance * 0.4, 2), userComment: 'First part. The rest is promised next month.');
        }
        $skip = $this->reserved;

        foreach ($invoices as $invoice) {
            if (in_array($invoice->id, $skip, true)) {
                continue;
            }
            $habit = self::CUSTOMER_HABITS[($customers[$invoice->customer_id] ?? 0) % count(self::CUSTOMER_HABITS)];
            // Opening balance invoices can be due before the opening date; the money comes in after it.
            $due = CarbonImmutable::parse($invoice->invoice_due_date)->max($context->openingDate->addDays(7));
            $issued = CarbonImmutable::parse($invoice->invoice_date ?? $due)->max($context->openingDate)->min($due);
            $foreign = $invoice->currency !== 'EGP';
            $invoice->refresh();
            $open = (float) $invoice->net_balance;
            if ($open <= 0) {
                continue;
            }

            match (true) {
                $habit === 'never' => null,
                $habit === 'cheque' && ! $foreign => $this->byCheque($context, $invoice, $issued, $due, $open),
                $habit === 'late_deposit' && ! $foreign => $this->ifDue($context, $due->addDays(20), fn ($on) => $this->receive($context, $invoice, MoneyReceived::CASH_IN_BANK, $on, $open)),
                $habit === 'half_cash' && ! $foreign => $this->halfInCash($context, $invoice, $due, $open),
                default => $this->ifDue($context, $due, fn ($on) => $this->receive($context, $invoice, MoneyReceived::INCOMING_TRANSFER, $on, $open)),
            };
        }
    }

    /** Whatever the habits give, the aging screens get two due invoices nobody paid and one paid only in part. */
    private function reserveForTheAgingScreens(DemoContext $context): void
    {
        $due = CustomerInvoice::query()->where('company_id', $context->company->id)->where('currency', 'EGP')->where('net_balance', '>', 0)
            ->whereNotIn('id', [...$context->get('factored_invoice_ids'), ...$this->reserved])->where('invoice_due_date', '<', $context->today->format('Y-m-d'))
            ->orderByDesc('invoice_due_date')->limit(3)->pluck('id')->all();
        if (count($due) < 3) {
            throw new \App\Services\DemoCompany\DemoStepFailed('Not enough due customer invoices for the aging screens.');
        }
        $this->reserved = [...$this->reserved, ...$due];
        $this->partlyPaid = $due[2];
    }

    /**
     * A partner who is both a customer and a supplier keeps one EGP invoice open on each side, so the
     * settlements step can set one off against the other, whatever the habits and special cases do.
     */
    private function reserveForTheInternalSettlement(DemoContext $context): void
    {
        foreach (array_slice($context->get('partners.customers'), 0, SettingsStep::BOTH_SIDES) as $partnerId) {
            $owed = CustomerInvoice::query()->where('company_id', $context->company->id)->where('customer_id', $partnerId)->where('currency', 'EGP')
                ->where('net_balance', '>', 0)->whereNotIn('id', $context->get('factored_invoice_ids'))->orderByDesc('invoice_date')->orderByDesc('id')->value('id');
            $owing = SupplierInvoice::query()->where('company_id', $context->company->id)->where('supplier_id', $partnerId)->where('currency', 'EGP')
                ->where('net_balance', '>', 0)->orderByDesc('invoice_date')->orderByDesc('id')->value('id');
            if ($owed && $owing) {
                $context->put('internal_settlement', ['partner_id' => $partnerId, 'customer_invoice_id' => $owed, 'supplier_invoice_id' => $owing]);
                $this->reserved[] = $owed;

                return;
            }
        }

        throw new \App\Services\DemoCompany\DemoStepFailed('No partner has open invoices on both sides to settle internally.');
    }

    private function ifDue(DemoContext $context, CarbonImmutable $on, \Closure $then): void
    {
        if ($on->lessThanOrEqualTo($context->today)) {
            $then($on);
        }
    }

    /** Half in cash at the head office safe on the due date, the rest by transfer six weeks later. */
    private function halfInCash(DemoContext $context, CustomerInvoice $invoice, CarbonImmutable $due, float $open): void
    {
        $half = round($open / 2, 2);
        $this->ifDue($context, $due, fn ($on) => $this->receive($context, $invoice, MoneyReceived::CASH_IN_SAFE, $on, $half));
        $this->ifDue($context, $due->addDays(45), fn ($on) => $this->receive($context, $invoice, MoneyReceived::INCOMING_TRANSFER, $on, round($open - $half, 2)));
    }

    /** A cheque handed over a week after the invoice, dated on the due date, deposited on the due date and cleared two days later. */
    private function byCheque(DemoContext $context, CustomerInvoice $invoice, CarbonImmutable $issued, CarbonImmutable $due, float $open): void
    {
        $handedOver = $issued->addDays(7)->min($due)->min($context->today);
        if ($handedOver->lessThan($issued)) {
            return;
        }
        $id = $this->receive($context, $invoice, MoneyReceived::CHEQUE, $handedOver, $open, chequeDue: $due);
        $this->ifDue($context, $due, function ($on) use ($context, $id) {
            $this->sendToCollection($context, $id, $on);
            $this->ifDue($context, $on->addDays(2), fn ($cleared) => $this->collect($context, $id, $cleared));
        });
    }

    /**
     * A customer's cheque bounced and waits in the rejected cheques list for the customer to
     * replace it. The system keeps the cheque's settlement on the invoice (a rejected cheque can be
     * sent to collection again from that list), so no second payment is entered for it.
     */
    private function bouncedCheque(DemoContext $context): void
    {
        $invoice = CustomerInvoice::query()->where('company_id', $context->company->id)->where('currency', 'EGP')
            ->where('net_balance', '>', 0)->whereNotIn('id', [...$context->get('factored_invoice_ids'), ...$this->reserved])
            ->where('invoice_due_date', '<=', $context->today->subDays(5)->format('Y-m-d'))->orderBy('invoice_due_date')->firstOrFail();
        // An opening balance invoice may be due before the opening date; the cheque came after it.
        $due = CarbonImmutable::parse($invoice->invoice_due_date)->max($context->openingDate->addDays(7));
        $issued = CarbonImmutable::parse($invoice->invoice_date ?? $due)->max($context->openingDate)->min($due);
        $open = round((float) $invoice->net_balance, 2);

        $id = $this->receive($context, $invoice, MoneyReceived::CHEQUE, $issued->addDays(5)->min($due), $open, chequeDue: $due);
        $this->sendToCollection($context, $id, $due);
        $context->client->get('cheque.send.to.rejected.safe', $context->companyRoute(['moneyReceived' => $id]));
    }

    /** @return int the money_received id */
    private function receive(DemoContext $context, CustomerInvoice $invoice, string $type, CarbonImmutable $on, float $amount, ?CarbonImmutable $chequeDue = null, string $userComment = ''): int
    {
        // Every fourth customer withholds 1% tax when paying an invoice in full; the money received is the rest.
        // Not when the tax is already a deduction on the invoice (InvoicesStep::deductions).
        $openBalance = (float) $invoice->net_balance;
        $position = array_search($invoice->customer_id, $context->get('partners.customers'));
        $withhold = $invoice->currency === 'EGP' && $position !== false && $position % 4 === 1 && abs($amount - $openBalance) < 0.01
            && ! self::hasWithholdingDeduction($invoice) ? self::withholdingOf($invoice) : 0.0;
        $withhold = \App\Services\DemoCompany\DemoBalances::withholdingThatFits($openBalance, $withhold);
        $amount = round($amount - $withhold, 2);
        $settlements = [$invoice->invoice_number => [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'net_balance' => $openBalance,
            'settlement_amount' => $amount,
            'withhold_amount' => $withhold,
        ]];

        return $this->send($context, [
            'receiving_date' => $on->format('Y-m-d'),
            'partner_type' => 'is_customer',
            'currency' => $invoice->currency,
            'customer_id' => $invoice->customer_id,
            'receiving_currency' => $invoice->currency,
            'type' => $type,
            'transaction_type' => '',
            'user_comment' => $userComment,
            'received_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $amount],
            'settlements' => $settlements,
            'unapplied_amount' => 0,
            'contract_id' => null,
            'sales_orders_amounts' => [],
        ] + $this->where($context, $type, $invoice->currency, $chequeDue, $invoice->customer_id));
    }

    /** The fields of each money type: the safe, the bank account, or the cheque. */
    private function where(DemoContext $context, string $type, string $currency, ?CarbonImmutable $chequeDue, int $partnerId, ?array $account = null): array
    {
        if ($type === MoneyReceived::CASH_IN_SAFE) {
            $this->receipt++;

            return ['receiving_branch_id' => $context->get("safes.{$currency}")[0], 'receipt_number' => 'RC-'.str_pad((string) $this->receipt, 5, '0', STR_PAD_LEFT)];
        }
        if ($type === MoneyReceived::CHEQUE) {
            $this->cheque++;
            $banks = array_keys(BanksStep::BANKS);

            return [
                'drawee_bank_id' => $context->get('bank_ids.'.$banks[($this->cheque + $partnerId) % count($banks)]),
                'due_date' => $chequeDue->format('Y-m-d'),
                'cheque_number' => (string) (60100000 + 731 * $this->cheque),
                'cheque_branch_id' => '',
            ];
        }
        $account ??= $this->account($context, $currency);

        return [
            'receiving_bank_id' => [$type => $account['fi']],
            'account_type' => [$type => $account['type'] ?? DemoBalances::accountTypeId(AccountType::CURRENT_ACCOUNT)],
            'account_number' => [$type => $account['number']],
        ];
    }

    private function account(DemoContext $context, string $currency): array
    {
        $accounts = $context->get("accounts.{$currency}");

        return $accounts[$this->receipt++ % count($accounts)];
    }

    private function send(DemoContext $context, array $payload): int
    {
        $context->client->post('store.money.receive', $context->companyRoute(), $payload);

        return (int) MoneyReceived::query()->where('company_id', $context->company->id)->orderByDesc('id')->value('id');
    }

    private function sendToCollection(DemoContext $context, int $moneyReceivedId, CarbonImmutable $on, ?array $account = null): void
    {
        $account ??= $context->get('accounts.EGP')[$moneyReceivedId % count($context->get('accounts.EGP'))];
        $context->client->post('cheque.send.to.collection', $context->companyRoute(), [
            'cheques' => [$moneyReceivedId],
            'deposit_date' => $on->format('Y-m-d'),
            'drawl_bank_id' => $account['fi'],
            'account_type' => $account['type'] ?? DemoBalances::accountTypeId(AccountType::CURRENT_ACCOUNT),
            'account_number' => $account['number'],
            'clearance_days' => 2,
        ]);
    }

    private function collect(DemoContext $context, int $moneyReceivedId, CarbonImmutable $on): void
    {
        $context->client->post('cheque.apply.collection', $context->companyRoute(['moneyReceived' => $moneyReceivedId]), [
            'actual_collection_date' => $on->format('Y-m-d'),
        ]);
    }

    /** A EURO invoice the customer paid in Egyptian pounds at the month's rate. */
    private function crossCurrencyCollection(DemoContext $context): void
    {
        $invoice = CustomerInvoice::query()->where('company_id', $context->company->id)->where('currency', 'EURO')
            ->where('net_balance', '>', 0)->whereNotIn('id', [...$context->get('factored_invoice_ids'), ...$this->reserved])
            ->where('invoice_due_date', '<=', $context->today->format('Y-m-d'))->orderBy('invoice_due_date')->first()
            ?? CustomerInvoice::query()->where('company_id', $context->company->id)->where('currency', 'EURO')->where('net_balance', '>', 0)->orderBy('invoice_date')->firstOrFail();
        $on = CarbonImmutable::parse($invoice->invoice_due_date)->min($context->today)->max(CarbonImmutable::parse($invoice->invoice_date));
        $amount = (float) $invoice->net_balance;
        $rate = $context->rate('EURO', $on);
        $type = MoneyReceived::CASH_IN_BANK;

        $this->send($context, [
            'receiving_date' => $on->format('Y-m-d'),
            'partner_type' => 'is_customer',
            'currency' => 'EURO',
            'customer_id' => $invoice->customer_id,
            'receiving_currency' => 'EGP',
            'type' => $type,
            'transaction_type' => '',
            'user_comment' => 'Paid in EGP at the bank rate.',
            'received_amount' => [$type => round($amount * $rate, 2)],
            'exchange_rate' => [$type => $rate],
            'amount_in_invoice_currency' => [$type => $amount],
            'settlements' => [$invoice->invoice_number => [
                'invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'net_balance' => $amount,
                'settlement_amount' => $amount, 'withhold_amount' => 0,
            ]],
            'unapplied_amount' => 0,
            'contract_id' => null,
            'sales_orders_amounts' => [],
        ] + $this->where($context, $type, 'EGP', null, $invoice->customer_id));
    }

    /** A customer paid straight into the clean overdraft account to bring it down. */
    private function intoTheOverdraft(DemoContext $context): void
    {
        $overdraft = $context->get('overdrafts.clean');
        $invoice = CustomerInvoice::query()->where('company_id', $context->company->id)->where('currency', 'EGP')
            ->where('net_balance', '>', 0)->whereNotIn('id', [...$context->get('factored_invoice_ids'), ...$this->reserved])
            ->where('invoice_due_date', '>=', $overdraft['start']->format('Y-m-d'))
            ->where('invoice_due_date', '<=', $context->today->format('Y-m-d'))->orderBy('invoice_due_date')->first();
        if (! $invoice) {
            $invoice = CustomerInvoice::query()->where('company_id', $context->company->id)->where('currency', 'EGP')
                ->where('net_balance', '>', 0)->whereNotIn('id', [...$context->get('factored_invoice_ids'), ...$this->reserved])->orderByDesc('invoice_due_date')->firstOrFail();
        }
        // Not before the overdraft opened, the company's opening date or the invoice itself.
        $on = CarbonImmutable::parse($invoice->invoice_due_date)->min($context->today)->max($overdraft['start'])
            ->max($context->openingDate)->max(CarbonImmutable::parse($invoice->invoice_date ?? $context->openingDate));
        $amount = round((float) $invoice->net_balance, 2);
        $type = MoneyReceived::INCOMING_TRANSFER;
        $account = ['fi' => $overdraft['fi'], 'number' => $overdraft['number'], 'type' => DemoBalances::accountTypeId(AccountType::CLEAN_OVERDRAFT)];

        $this->send($context, [
            'receiving_date' => $on->format('Y-m-d'),
            'partner_type' => 'is_customer',
            'currency' => 'EGP',
            'customer_id' => $invoice->customer_id,
            'receiving_currency' => 'EGP',
            'type' => $type,
            'transaction_type' => '',
            'user_comment' => 'Paid to the overdraft account.',
            'received_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $amount],
            'settlements' => [$invoice->invoice_number => [
                'invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'net_balance' => $amount,
                'settlement_amount' => $amount, 'withhold_amount' => 0,
            ]],
            'unapplied_amount' => 0,
            'contract_id' => null,
            'sales_orders_amounts' => [],
        ] + $this->where($context, $type, 'EGP', null, $invoice->customer_id, $account));
    }

    /**
     * Post-dated cheques from the customers. Two deposited on the overdraft against commercial
     * paper (they are its security): one cleared, one still under collection. Three deposited on a
     * current account: one taken back to the safe when the customer asked to delay it, one cleared
     * and then reversed to under collection when the bank cancelled the clearing. One still in the
     * safe. A cheque the overdraft's room relies on cannot leave it (OverdraftCollateralRemovalRule),
     * and a reversal needs the account balance (MoneyReceivedCanBackToUnderCollectionRule), so those
     * two happen on a current account.
     */
    private function commercialPaperCheques(DemoContext $context): void
    {
        $overdraft = $context->get('overdrafts.commercial_paper');
        $onOverdraft = ['fi' => $overdraft['fi'], 'number' => $overdraft['number'], 'type' => DemoBalances::accountTypeId(AccountType::OVERDRAFT_AGAINST_COMMERCIAL_PAPER)];
        $plans = [
            ['account' => $onOverdraft, 'then' => 'collect'],
            ['account' => $onOverdraft, 'then' => null],
            ['account' => null, 'then' => 'back_to_safe'],
            ['account' => null, 'then' => 'collect_and_reverse'],
            ['account' => null, 'then' => 'keep_in_safe'],
        ];
        $invoices = CustomerInvoice::query()->where('company_id', $context->company->id)->where('currency', 'EGP')
            ->where('net_balance', '>', 0)->whereNotIn('id', [...$context->get('factored_invoice_ids'), ...$this->reserved])
            ->where('invoice_date', '>=', $overdraft['start']->format('Y-m-d'))
            // Post-dated: the invoices due latest, so the cheques are dated in the coming weeks.
            ->where('invoice_date', '<=', $context->today->subDays(12)->format('Y-m-d'))->orderByDesc('invoice_due_date')->limit(count($plans))->get();
        if ($invoices->count() < count($plans)) {
            throw new \App\Services\DemoCompany\DemoStepFailed('Not enough open EGP invoices for the post-dated cheques.');
        }

        foreach ($invoices->values() as $index => $invoice) {
            $plan = $plans[$index];
            $received = CarbonImmutable::parse($invoice->invoice_date)->addDays(2);
            $id = $this->receive($context, $invoice, MoneyReceived::CHEQUE, $received, round((float) $invoice->net_balance, 2), chequeDue: CarbonImmutable::parse($invoice->invoice_due_date));
            if ($plan['then'] === 'keep_in_safe') {
                continue;
            }
            $this->sendToCollection($context, $id, $received->addDays(1), $plan['account']);
            if ($plan['then'] === 'back_to_safe') {
                $context->client->get('cheque.send.to.safe', $context->companyRoute(['moneyReceived' => $id]));
            }
            if (in_array($plan['then'], ['collect', 'collect_and_reverse'], true)) {
                // Cleared on its date, or today for one dated later that the bank cleared early.
                $this->collect($context, $id, CarbonImmutable::parse($invoice->invoice_due_date)->min($context->today)->max($received->addDays(1)));
            }
            if ($plan['then'] === 'collect_and_reverse') {
                $context->client->get('cheque.send.to.under.collection', $context->companyRoute(['moneyReceived' => $id]));
            }
        }
    }

    /** Advances from customers: one over a contract, split on its sales orders, and one general advance. */
    private function downPayments(DemoContext $context): void
    {
        $contract = collect($context->get('contracts.Customer'))->first(fn ($c) => $c['orders'] !== [] && $c['currency'] === 'EGP');
        $type = MoneyReceived::INCOMING_TRANSFER;
        $on = $contract['start']->addDays(5)->max($context->openingDate)->min($context->today);
        $perOrder = array_map(fn ($order) => round(min($order['amount'], 2000000) * 0.1, 2), $contract['orders']);
        $total = array_sum($perOrder);

        $this->send($context, [
            'receiving_date' => $on->format('Y-m-d'),
            'down_payment_type' => MoneyReceived::DOWN_PAYMENT_OVER_CONTRACT,
            'currency' => $contract['currency'],
            'customer_id' => $contract['partner_id'],
            'receiving_currency' => $contract['currency'],
            'type' => $type,
            'is_down_payment' => 1,
            'user_comment' => 'Advance on signing the contract.',
            'received_amount' => [$type => $total],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $total],
            'contract_id' => $contract['id'],
            'sales_orders_amounts' => array_map(fn ($order, $amount) => [
                'sales_order_id' => $order['id'], 'sales_order_name' => $order['number'], 'net_invoice_amount' => $order['amount'], 'received_amount' => $amount,
            ], $contract['orders'], $perOrder),
        ] + $this->where($context, $type, 'EGP', null, $contract['partner_id']));

        $customer = $context->get('partners.customers')[2 % count($context->get('partners.customers'))];
        $amount = $context->amount(100000, 400000, 10000);
        $this->send($context, [
            'receiving_date' => $context->openingDate->addDays(20)->min($context->today)->format('Y-m-d'),
            'down_payment_type' => MoneyReceived::DOWN_PAYMENT_GENERAL,
            'currency' => 'EGP',
            'customer_id' => $customer,
            'receiving_currency' => 'EGP',
            'type' => $type,
            'is_down_payment' => 1,
            'user_comment' => 'Advance against future orders.',
            'received_amount' => [$type => $amount],
            'exchange_rate' => [$type => 1],
            'amount_in_invoice_currency' => [$type => $amount],
            'contract_id' => null,
            'sales_orders_amounts' => [],
        ] + $this->where($context, $type, 'EGP', null, $customer));
        $context->put('down_payments.customer_general', ['partner_id' => $customer, 'amount' => $amount]);
    }

    /** Money in from people and companies that are not customers. */
    private function partners(DemoContext $context): void
    {
        $kinds = [
            ['is_employee', 'employees', 'refund-custody', MoneyReceived::CASH_IN_SAFE, 'Custody returned after the site visit.'],
            ['is_employee', 'employees', 'pay-loan', MoneyReceived::CASH_IN_SAFE, 'Loan installment paid in cash.'],
            ['is_shareholder', 'shareholders', 'funding-from', MoneyReceived::INCOMING_TRANSFER, 'Shareholder funding.'],
            ['is_subsidiary_company', 'subsidiaries', 'funding-from', MoneyReceived::INCOMING_TRANSFER, 'Funding from the subsidiary.'],
            ['is_other_partner', 'other_partners', 'insurance-from', MoneyReceived::INCOMING_TRANSFER, 'Rent insurance returned.'],
        ];
        $months = $context->months();
        // Every kind at least once, then spread over the year.
        $total = max(count($months) * $context->count('partner_movements_per_month'), count($kinds));
        for ($n = 0; $n < $total; $n++) {
            $month = $months[$n % count($months)];
            [$partnerType, $key, $transaction, $type, $comment] = $kinds[$n % count($kinds)];
            $partners = $context->get("partners.{$key}");
            $partnerId = $partners[$n % count($partners)];
            $amount = $type === MoneyReceived::CASH_IN_SAFE ? $context->amount(3000, 25000, 500) : $context->amount(150000, 900000, 10000);
            $this->send($context, [
                'receiving_date' => $context->dayIn($month)->format('Y-m-d'),
                'partner_type' => $partnerType,
                'currency' => 'EGP',
                'customer_id' => $partnerId,
                'receiving_currency' => 'EGP',
                'type' => $type,
                'transaction_type' => $transaction,
                'user_comment' => $comment,
                'received_amount' => [$type => $amount],
                'exchange_rate' => [$type => 1],
                'amount_in_invoice_currency' => [$type => $amount],
                'settlements' => [],
                'unapplied_amount' => 0,
                'contract_id' => null,
                'sales_orders_amounts' => [],
            ] + $this->where($context, $type, 'EGP', null, $partnerId));
        }
    }

    /** 1% of the invoice before VAT (amount less discount), the base the tax is withheld on. */
    private static function hasWithholdingDeduction(CustomerInvoice $invoice): bool
    {
        return InvoiceDeduction::query()->join('deductions', 'deductions.id', '=', 'invoice_deductions.deduction_id')
            ->where('invoice_deductions.invoice_id', $invoice->id)->where('invoice_deductions.invoice_type', class_basename($invoice))
            ->where('deductions.name', 'Withholding Tax 1%')->exists();
    }

    public static function withholdingOf(\Illuminate\Database\Eloquent\Model $invoice): float
    {
        return round(((float) $invoice->invoice_amount - (float) $invoice->discount_amount) * 0.01, 2);
    }
}
