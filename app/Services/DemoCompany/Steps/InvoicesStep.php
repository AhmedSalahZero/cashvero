<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\CustomerInvoice;
use App\Models\Deduction;
use App\Models\InvoiceDeduction;
use App\Models\SupplierInvoice;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoNames;
use Carbon\CarbonImmutable;

/**
 * Customer and supplier invoices entered from the manual invoice form, every month of the year,
 * in EGP, USD and EURO, some linked to a contract and its sales / purchase order. Before that,
 * the company picks the invoice columns it works with (the field selection screen), as the real
 * companies did: without it the manual form shows the three date fields only.
 * A few invoices get deductions, and a few get their due date moved.
 *
 * Collections and payments come later (treasury step), so the statuses (collected, partly
 * collected, overdue, not due yet) come from the money movements, not from here.
 *
 * Saved in context: invoices.Customer / invoices.Supplier =>
 *   [['id', 'partner_id', 'currency', 'date' => CarbonImmutable, 'due' => CarbonImmutable, 'number', 'contract_id'], ...]
 */
class InvoicesStep implements DemoStep
{
    private const FIELDS = [
        'CustomerInvoice' => [
            'customer_name', 'sales_person', 'business_unit', 'business_sector', 'project_name', 'contract_code', 'contract_date',
            'sales_order_number', 'invoice_date', 'invoice_number', 'currency', 'exchange_rate', 'invoice_amount', 'discount_amount',
            'vat_amount', 'withhold_amount', 'net_invoice_amount', 'contracted_collection_days', 'expected_collection_days', 'invoice_due_date',
        ],
        'SupplierInvoice' => [
            'supplier_name', 'contract_name', 'contract_code', 'purchases_order_number', 'invoice_date', 'invoice_number', 'currency',
            'exchange_rate', 'invoice_amount', 'discount_amount', 'vat_amount', 'withhold_amount', 'net_invoice_amount',
            'contracted_payment_days', 'invoice_due_date',
        ],
    ];

    public function name(): string
    {
        return 'Customer and supplier invoices';
    }

    public function covers(): array
    {
        return ['table.fields.selection.save', 'update.invoice.deductions', 'store.adjust.due.dates'];
    }

    public function run(DemoContext $context): void
    {
        foreach (self::FIELDS as $model => $fields) {
            $context->client->post('table.fields.selection.save', $context->companyRoute(['model' => $model, 'modelName' => lcfirst($model)]), [
                'model_name' => $model,
                'fields' => $fields,
            ]);
        }

        $this->invoices($context, 'Customer');
        $this->invoices($context, 'Supplier');
        $this->deductions($context);
        $this->moveDueDates($context);
    }

    private function invoices(DemoContext $context, string $side): void
    {
        $isCustomer = $side === 'Customer';
        $model = $isCustomer ? 'CustomerInvoice' : 'SupplierInvoice';
        $partners = $context->get($isCustomer ? 'partners.customers' : 'partners.suppliers');
        $contracts = array_values(array_filter($context->get("contracts.{$side}"), fn ($c) => $c['orders'] !== [] && $c['currency'] === 'EGP'));
        $perMonth = $context->count($isCustomer ? 'customer_invoices_per_month' : 'supplier_invoices_per_month');
        $prefix = $isCustomer ? 'INV-' : 'SINV-';
        $sequence = 0;

        foreach ($context->months() as $month) {
            for ($i = 0; $i < $perMonth; $i++) {
                $sequence++;
                $date = $context->dayIn($month);
                // Mostly EGP; every fifth invoice is in USD and every eleventh in EURO.
                $currency = $sequence % 11 === 0 ? 'EURO' : ($sequence % 5 === 0 ? 'USD' : 'EGP');
                $contract = $currency === 'EGP' && $contracts !== [] && $sequence % 3 === 0 ? $contracts[$sequence % count($contracts)] : null;
                // Nothing is billed under a contract before it starts.
                if ($contract && $contract['start']->greaterThan($date)) {
                    $contract = null;
                }
                $partnerId = $contract['partner_id'] ?? $partners[$sequence % count($partners)];
                $days = [30, 45, 60, 90][$sequence % 4];
                $amount = $currency === 'EGP' ? $context->amount(40000, 1800000, 500) : $context->amount(3000, 90000, 100);
                $discount = $sequence % 7 === 0 ? round($amount * 0.02, 2) : 0;
                $vat = round(($amount - $discount) * 0.14, 2);
                // Withholding is not typed on the invoice: one typed here is replaced by the collections'
                // total at the first collection (settlements trigger), which would leave it open by that
                // amount. It is recorded when the money comes in (CollectionsStep), or as a deduction on
                // the invoice (deductions() below), never both.
                $withhold = 0;
                $number = $prefix.$date->format('ym').'-'.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
                $due = $date->addDays($days);

                $row = [
                    $isCustomer ? 'customer_id' : 'supplier_id' => $partnerId,
                    'invoice_date' => $date->format('Y-m-d'),
                    'invoice_number' => $number,
                    'currency' => $currency,
                    'exchange_rate' => $context->rate($currency, $date),
                    'invoice_amount' => $amount,
                    'discount_amount' => $discount,
                    'vat_amount' => $vat,
                    'withhold_amount' => $withhold,
                    'invoice_due_date' => $due->format('Y-m-d'),
                    'contract_id' => $contract['id'] ?? '',
                ];
                if ($contract) {
                    // Filled by the invoice form when a contract is chosen (InvoiceForm.vue applyProjectAutoFill),
                    // for the fields the invoice screen shows (FIELDS).
                    $row['contract_code'] = $contract['code'];
                    if ($isCustomer) {
                        $row['contract_date'] = $contract['start']->format('Y-m-d');
                    }
                }
                if ($isCustomer) {
                    $row += [
                        'contracted_collection_days' => $days,
                        'expected_collection_days' => $days + [0, 0, 15, 30][$sequence % 4],
                        'sales_person' => DemoNames::SALES_PERSONS[$sequence % count(DemoNames::SALES_PERSONS)],
                        'business_unit' => DemoNames::BUSINESS_UNITS[$sequence % count(DemoNames::BUSINESS_UNITS)],
                        'business_sector' => DemoNames::BUSINESS_SECTORS[$sequence % count(DemoNames::BUSINESS_SECTORS)],
                        'sales_order_id' => $contract['orders'][0]['id'] ?? '',
                    ];
                } else {
                    $row += [
                        'contracted_payment_days' => $days,
                        'purchases_order_id' => $contract['orders'][0]['id'] ?? '',
                    ];
                }

                $context->client->post('admin.store.analysis', $context->companyRoute(['model' => $model]), $row);

                $id = (int) ('App\\Models\\'.$model)::query()->where('company_id', $context->company->id)
                    ->where('invoice_number', $number)->value('id');
                $context->push("invoices.{$side}", [
                    'id' => $id, 'partner_id' => $partnerId, 'currency' => $currency, 'date' => $date, 'due' => $due,
                    'number' => $number, 'contract_id' => $contract['id'] ?? null,
                ]);
            }
        }
    }

    /** Withholding tax and retention taken by the customer, a late delivery penalty taken from a supplier. */
    private function deductions(DemoContext $context): void
    {
        $deductions = Deduction::query()->where('company_id', $context->company->id)->pluck('id', 'name');

        foreach (['Customer' => ['Withholding Tax 1%', 'Retention 5%', 'Stamp Duty'], 'Supplier' => ['Late Delivery Penalty']] as $side => $names) {
            $model = $side === 'Customer' ? CustomerInvoice::class : SupplierInvoice::class;
            // The deductions screen deletes every invoice_deductions row with the invoice's id, of any
            // invoice type and any company (IsInvoice::deductions()->detach()), and customer and supplier
            // invoices count their ids apart. Only an invoice whose id no other row uses is edited, so a
            // client's deductions (or the demo's own of the other kind) are never wiped.
            $invoices = array_values(array_filter($context->get("invoices.{$side}"), fn ($i) => $i['currency'] === 'EGP' && $i['date']->lessThan($context->today->subDays(20))
                && InvoiceDeduction::query()->where('invoice_id', $i['id'])->doesntExist()));

            foreach (array_slice($invoices, 0, 3) as $index => $entry) {
                $invoice = $model::query()->findOrFail($entry['id']);
                $rows = [];
                foreach ($names as $n => $name) {
                    if ($n > $index) {
                        break;
                    }
                    $rows[] = [
                        'deduction_id' => $deductions[$name],
                        'date' => $entry['date']->addDays(10 + 3 * $n)->min($context->today)->format('Y-m-d'),
                        'amount' => match ($name) {
                            'Withholding Tax 1%' => CollectionsStep::withholdingOf($invoice),
                            'Retention 5%' => round((float) $invoice->net_balance * 0.05, 2),
                            default => round((float) $invoice->net_balance * 0.01, 2),
                        },
                    ];
                }

                $context->client->send('PATCH', 'update.invoice.deductions', $context->companyRoute([
                    'modelId' => $entry['id'], 'modelType' => class_basename($model),
                ]), ['deductions' => $rows]);
            }
        }
    }

    /** The customer asked for more time on two invoices, and one supplier agreed to be paid later. */
    private function moveDueDates(DemoContext $context): void
    {
        foreach (['Customer' => 2, 'Supplier' => 1] as $side => $count) {
            $invoices = array_values(array_filter($context->get("invoices.{$side}"), fn ($i) => $i['due']->greaterThan($context->today)));
            foreach (array_slice($invoices, 0, $count) as $entry) {
                $context->client->post('store.adjust.due.dates', $context->companyRoute([
                    'modelId' => $entry['id'], 'modelType' => $side.'Invoice',
                ]), ['due_date' => $entry['due']->addDays(30)->format('m/d/Y')]);
            }
        }
    }
}
