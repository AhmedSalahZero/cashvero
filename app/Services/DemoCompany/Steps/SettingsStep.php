<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\CashExpenseCategoryName;
use App\Models\CashVeroBranch;
use App\Models\Partner;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoNames;

/**
 * General Settings: safes, partners of every kind, expense categories, deductions, business
 * units / sectors, sales channels / persons, notification settings and exchange rates.
 */
class SettingsStep implements DemoStep
{
    /** Made-up monthly rates to EGP, rising slowly over the year. */
    private const RATES = [
        'USD' => [48.40, 0.12],
        'EURO' => [52.30, 0.15],
    ];

    /** Customers that are also suppliers: needed for internal settlement (customer vs supplier). */
    public const BOTH_SIDES = 3;

    public function name(): string
    {
        return 'General settings, partners and exchange rates';
    }

    public function covers(): array
    {
        return [
            'branches.store', 'partners.store', 'add.new.partner', 'cash.expense.category.store', 'deductions.store',
            'business.units.store', 'business.sectors.store', 'sales.channels.store', 'sales.persons.store',
            'notifications-settings.store', 'store.foreign.exchange.rate',
        ];
    }

    public function run(DemoContext $context): void
    {
        $this->exchangeRates($context);
        $this->safes($context);
        $this->partners($context);
        $this->masterLists($context);
        $this->expenseCategories($context);
        $this->notificationSettings($context);
    }

    private function exchangeRates(DemoContext $context): void
    {
        foreach (self::RATES as $currency => [$start, $monthlyRise]) {
            $rate = $start;
            $stored = [];
            $dates = array_map(fn ($month) => $month->format('Y-m-d'), $context->months());
            $dates[] = $context->today->format('Y-m-d');
            foreach (array_unique($dates) as $date) {
                $context->client->post('store.foreign.exchange.rate', $context->companyRoute(), [
                    'date' => $date,
                    'from_currency' => $currency,
                    'to_currency' => 'EGP',
                    'exchange_rate' => round($rate, 4),
                ]);
                $stored[$date] = round($rate, 4);
                $rate += $monthlyRise;
            }
            $context->put("rates.{$currency}", $stored);
        }
    }

    private function safes(DemoContext $context): void
    {
        $context->client->post('branches.store', $context->companyRoute(), [
            'safe' => array_map(fn ($safe) => ['name' => $safe['name'], 'currency' => $safe['currency']], DemoNames::SAFES),
        ]);

        foreach (DemoNames::SAFES as $safe) {
            $id = CashVeroBranch::query()->where('company_id', $context->company->id)->where('name', $safe['name'])->value('id');
            $context->push("safes.{$safe['currency']}", (int) $id);
        }
    }

    private function partners(DemoContext $context): void
    {
        $groups = [
            'customers' => [DemoNames::CUSTOMERS, 'is_customer', $context->count('customers')],
            'suppliers' => [DemoNames::SUPPLIERS, 'is_supplier', $context->count('suppliers')],
            'employees' => [DemoNames::EMPLOYEES, 'is_employee', $context->count('employees')],
            'shareholders' => [DemoNames::SHAREHOLDERS, 'is_shareholder', $context->count('shareholders')],
            'subsidiaries' => [DemoNames::SUBSIDIARIES, 'is_subsidiary_company', $context->count('subsidiaries')],
            'other_partners' => [DemoNames::OTHER_PARTNERS, 'is_other_partner', $context->count('other_partners')],
        ];

        foreach ($groups as $key => [$names, $flag, $count]) {
            foreach (array_slice($names, 0, $count) as $index => $name) {
                $payload = ['name' => $name, $flag => 1];
                if ($key === 'customers' && $index < self::BOTH_SIDES) {
                    $payload['is_supplier'] = 1;
                }
                $context->client->post('partners.store', $context->companyRoute(), $payload);
                $context->push("partners.{$key}", $this->partnerId($context, $name));
            }
        }

        foreach (array_slice($context->get('partners.customers'), 0, self::BOTH_SIDES) as $id) {
            $context->push('partners.suppliers', $id);
        }

        // The "+ new customer" button inside the money and invoice forms.
        $name = 'Walk-in Customer';
        $context->client->post('add.new.partner', $context->companyRoute(), ['customerName' => $name, 'type' => 'Customer']);
        $context->push('partners.customers', $this->partnerId($context, $name));

        $context->put('partners.taxes', Partner::query()->where('company_id', $context->company->id)->where('is_tax', 1)->orderBy('id')->pluck('id')->all());
    }

    private function partnerId(DemoContext $context, string $name): int
    {
        return (int) Partner::query()->where('company_id', $context->company->id)->where('name', $name)->value('id');
    }

    private function masterLists(DemoContext $context): void
    {
        $lists = [
            'business.units.store' => DemoNames::BUSINESS_UNITS,
            'business.sectors.store' => DemoNames::BUSINESS_SECTORS,
            'sales.channels.store' => DemoNames::SALES_CHANNELS,
            'sales.persons.store' => DemoNames::SALES_PERSONS,
            'deductions.store' => DemoNames::DEDUCTIONS,
        ];

        foreach ($lists as $route => $names) {
            foreach ($names as $name) {
                $context->client->post($route, $context->companyRoute(), ['id' => 0, 'company_id' => $context->company->id, 'name' => $name]);
            }
        }
    }

    private function expenseCategories(DemoContext $context): void
    {
        foreach (DemoNames::EXPENSE_CATEGORIES as $category => $items) {
            $context->client->post('cash.expense.category.store', $context->companyRoute(), [
                'company_id' => $context->company->id,
                'name' => $category,
                'cashExpenseCategoryNames' => array_map(fn ($item) => ['id' => 0, 'name' => $item], $items),
            ]);
        }

        $context->put('expense_items', CashExpenseCategoryName::query()
            ->where('company_id', $context->company->id)->orderBy('id')->pluck('id', 'name')->all());
    }

    private function notificationSettings(DemoContext $context): void
    {
        $context->client->post('notifications-settings.store', $context->companyRoute(), [
            'customer_coming_dues_invoices_notifications_days' => 7,
            'customer_past_dues_invoices_notifications_days' => 30,
            'cheques_in_safe_notifications_days' => 3,
            'coming_receivable_cheques_notifications_days' => 7,
            'supplier_coming_dues_invoices_notifications_days' => 7,
            'supplier_past_dues_invoices_notifications_days' => 30,
            'coming_payable_cheques_notifications_days' => 7,
            'lg_expiry_notification_days' => 30,
            'facility_expiry_notification_days' => 60,
        ]);
    }
}
