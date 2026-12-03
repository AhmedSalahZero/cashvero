<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\MoneyPayment;
use App\Models\MoneyReceived;
use App\Models\OtherDue;
use App\Services\DemoCompany\DemoContext;

/**
 * Everything the company already had on the opening balance date:
 * - cash in each safe, customer cheques in the safe and under collection, payable cheques
 *   already handed to suppliers;
 * - open customer and supplier invoices (some already overdue, some due later), and advance
 *   down payments, general and over a contract;
 * - other dues from and to employees, shareholders, subsidiaries, other partners and taxes.
 */
class OpeningBalancesStep implements DemoStep
{
    public function name(): string
    {
        return 'Opening balances';
    }

    public function covers(): array
    {
        return [
            'opening-balance.store',
            'customers-opening-balance.store', 'suppliers-opening-balance.store', 'other-dues.store',
        ];
    }

    public function run(DemoContext $context): void
    {
        $this->treasury($context);
        $this->invoices($context, 'Customer');
        $this->invoices($context, 'Supplier');
        $this->otherDues($context);
    }

    private function rate(DemoContext $context, string $currency): float
    {
        return $context->rate($currency, $context->openingDate);
    }

    private function treasury(DemoContext $context): void
    {
        $open = $context->openingDate;
        $customers = $context->get('partners.customers');
        $suppliers = $context->get('partners.suppliers');
        $bankIds = array_map(fn ($key) => $context->get("bank_ids.{$key}"), array_keys(BanksStep::BANKS));
        $currentAccount = AccountType::query()->where('slug', AccountType::CURRENT_ACCOUNT)->value('id');

        $cash = [];
        foreach (['EGP' => 350000, 'USD' => 12000, 'EURO' => 6000] as $currency => $amount) {
            foreach ($context->has("safes.{$currency}") ? $context->get("safes.{$currency}") : [] as $index => $safeId) {
                $cash[] = [
                    'received_branch_id' => $safeId,
                    'received_amount' => $amount / ($index + 1),
                    'currency' => $currency,
                    'exchange_rate' => $this->rate($context, $currency),
                ];
            }
        }

        $inSafe = [];
        $underCollection = [];
        for ($i = 0; $i < 4; $i++) {
            $inSafe[] = [
                'customer_id' => $customers[$i % count($customers)],
                'currency' => 'EGP',
                'due_date' => $open->addDays(15 + 12 * $i)->format('Y-m-d'),
                'drawee_bank_id' => $bankIds[$i % count($bankIds)],
                'received_amount' => $context->amount(80000, 450000, 5000),
                'cheque_number' => (string) (40011200 + 37 * $i),
                'exchange_rate' => 1,
            ];
            $account = $context->get('accounts.EGP')[$i % count($context->get('accounts.EGP'))];
            $underCollection[] = [
                'customer_id' => $customers[($i + 4) % count($customers)],
                'currency' => 'EGP',
                'due_date' => $open->addDays(5 + 6 * $i)->format('Y-m-d'),
                'drawee_bank_id' => $bankIds[($i + 2) % count($bankIds)],
                'received_amount' => $context->amount(60000, 300000, 5000),
                'cheque_number' => (string) (51022400 + 41 * $i),
                'exchange_rate' => 1,
                'deposit_date' => $open->subDays(3 + $i)->format('Y-m-d'),
                'drawl_bank_id' => $account['fi'],
                'account_type' => $currentAccount,
                'account_number' => $account['number'],
                'clearance_days' => 2,
            ];
        }

        $payable = [];
        for ($i = 0; $i < 4; $i++) {
            $account = $context->get('accounts.EGP')[$i % count($context->get('accounts.EGP'))];
            $payable[] = [
                'supplier_id' => $suppliers[$i % count($suppliers)],
                'currency' => 'EGP',
                'due_date' => $open->addDays(10 + 14 * $i)->format('Y-m-d'),
                'paid_amount' => $context->amount(50000, 250000, 5000),
                'cheque_number' => (string) (70033100 + 29 * $i),
                'exchange_rate' => 1,
                'delivery_bank_id' => $account['fi'],
                'account_type' => $currentAccount,
                'account_number' => $account['number'],
            ];
        }

        $context->client->post('opening-balance.store', $context->companyRoute(), [
            'date' => $open->format('Y-m-d'),
            'cash-in-safe' => $cash,
            MoneyReceived::CHEQUE => $inSafe,
            MoneyReceived::CHEQUE_UNDER_COLLECTION => $underCollection,
            MoneyPayment::PAYABLE_CHEQUE => $payable,
        ]);
    }

    private function invoices(DemoContext $context, string $side): void
    {
        $open = $context->openingDate;
        $isCustomer = $side === 'Customer';
        $partners = $context->get($isCustomer ? 'partners.customers' : 'partners.suppliers');
        $amountKey = $isCustomer ? 'received_amount' : 'paid_amount';
        $orderKey = $isCustomer ? 'sales_order_number' : 'purchases_order_number';
        $contract = $context->get("contracts.{$side}")[0];

        $rows = [];
        foreach ([-40, -10, 0, 20, 45, 75] as $index => $dueInDays) {
            $currency = $index === 4 ? 'USD' : ($index === 5 ? 'EURO' : 'EGP');
            $withContract = $index < 2;
            $rows[] = [
                'partner_id' => $withContract ? $contract['partner_id'] : $partners[($index + 2) % count($partners)],
                $amountKey => $currency === 'EGP' ? $context->amount(120000, 1500000, 5000) : $context->amount(8000, 60000, 500),
                'currency' => $currency,
                'exchange_rate' => $this->rate($context, $currency),
                'invoice_number' => ($isCustomer ? 'OB-INV-' : 'OB-SUP-').str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                // A negative day means the invoice was already overdue on the opening date.
                'invoice_due_date' => $open->addDays($dueInDays)->format('Y-m-d'),
                'contract_name' => $withContract ? $contract['name'] : null,
                'contract_code' => $withContract ? $contract['code'] : null,
                'contract_date' => $withContract ? $contract['start']->format('Y-m-d') : null,
                $orderKey => $withContract && $contract['orders'] !== [] ? $contract['orders'][0]['number'] : null,
            ];
        }

        $advances = [
            [
                'partner_id' => $contract['partner_id'],
                $amountKey => $context->amount(200000, 800000, 10000),
                'currency' => $contract['currency'],
                'exchange_rate' => $this->rate($context, $contract['currency']),
                'down_payment_type' => MoneyReceived::DOWN_PAYMENT_OVER_CONTRACT,
                'contract_id' => $contract['id'],
            ],
            [
                'partner_id' => $partners[1 % count($partners)],
                $amountKey => $context->amount(50000, 200000, 5000),
                'currency' => 'EGP',
                'exchange_rate' => 1,
                'down_payment_type' => MoneyReceived::DOWN_PAYMENT_GENERAL,
                'contract_id' => null,
            ],
        ];

        $context->client->post($isCustomer ? 'customers-opening-balance.store' : 'suppliers-opening-balance.store', $context->companyRoute(), [
            'date' => $open->format('Y-m-d'),
            'opening-balances' => $rows,
            'advanced-opening-balances' => $advances,
        ]);
    }

    private function otherDues(DemoContext $context): void
    {
        $types = [
            'is_employee' => 'employees', 'is_shareholder' => 'shareholders', 'is_subsidiary_company' => 'subsidiaries',
            'is_other_partner' => 'other_partners', 'is_tax' => 'taxes',
        ];
        $comments = [
            'is_employee' => 'Salary advance', 'is_shareholder' => 'Current account balance', 'is_subsidiary_company' => 'Shared services recharge',
            'is_other_partner' => 'Rent deposit', 'is_tax' => 'Withholding tax payable',
        ];

        $rows = [];
        $index = 0;
        foreach ($types as $type => $key) {
            $partners = $context->get("partners.{$key}");
            $rows[] = [
                'direction' => $type === 'is_tax' ? OtherDue::DUE_TO : OtherDue::DUE_FROM,
                'partner_type' => $type,
                'partner_id' => $partners[0],
                'amount' => $context->amount(15000, 250000, 1000),
                'currency' => 'EGP',
                'exchange_rate' => null,
                'comment' => $comments[$type],
            ];
            if (count($partners) > 1 || $type === 'is_shareholder') {
                $rows[] = [
                    'direction' => $index % 2 ? OtherDue::DUE_FROM : OtherDue::DUE_TO,
                    'partner_type' => $type,
                    'partner_id' => $partners[count($partners) - 1],
                    'amount' => $context->amount(10000, 120000, 1000),
                    'currency' => $type === 'is_subsidiary_company' ? 'USD' : 'EGP',
                    'exchange_rate' => $type === 'is_subsidiary_company' ? $this->rate($context, 'USD') : null,
                    'comment' => $comments[$type],
                ];
            }
            $index++;
        }

        $context->client->post('other-dues.store', $context->companyRoute(), ['rows' => $rows]);
    }
}
