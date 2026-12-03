<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\CurrentAccountBankStatement;
use App\Models\CustomerInvoice;
use App\Models\MoneyReceived;
use App\Models\SupplierInvoice;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoStepFailed;
use Carbon\CarbonImmutable;

/**
 * The settlements a treasurer does by hand at the end:
 * - an internal settlement: a partner who is both a customer and a supplier, what it owes the
 *   company set off against what the company owes it;
 * - a purchase order of a supplier contract allocated to the customer projects it is bought for;
 * - the customer's general down payment applied to one of its invoices;
 * - last month's interest on the main account corrected to the figure on the bank's statement.
 */
class SettlementsStep implements DemoStep
{
    public function name(): string
    {
        return 'Settlements';
    }

    public function covers(): array
    {
        return ['store.internal.settlement', 'store.po.allocations', 'store.down.payment.settlement', 'update.bank.statement.debit.or.credit'];
    }

    public function run(DemoContext $context): void
    {
        $this->internalSettlement($context);
        $this->allocatePurchaseOrder($context);
        $this->settleGeneralDownPayment($context);
        $this->correctInterest($context);
    }

    /** The two invoices CollectionsStep kept open for it, one on each side of the same partner. */
    private function internalSettlement(DemoContext $context): void
    {
        ['partner_id' => $partnerId, 'customer_invoice_id' => $owedId, 'supplier_invoice_id' => $owingId] = $context->get('internal_settlement');
        $owed = CustomerInvoice::query()->where('id', $owedId)->where('net_balance', '>', 0)->first();
        $owing = SupplierInvoice::query()->where('id', $owingId)->where('net_balance', '>', 0)->first();
        if (! $owed || ! $owing) {
            throw new DemoStepFailed('The invoices kept for the internal settlement were paid by another step.');
        }
        // Half of the smaller side: both invoices stay partly open.
        $amount = round(min((float) $owed->net_balance, (float) $owing->net_balance) / 2, 2);
        $on = CarbonImmutable::parse($owed->invoice_date)->max(CarbonImmutable::parse($owing->invoice_date))->addDays(3)->min($context->today);

        $context->client->post('store.internal.settlement', $context->companyRoute(), [
            'partner_id' => $partnerId,
            'currency' => 'EGP',
            'settlement_date' => $on->format('Y-m-d'),
            'user_comment' => 'Set off against our purchases from them, agreed in the monthly reconciliation.',
            'customer_allocations' => [$owed->id => $amount],
            'supplier_allocations' => [$owing->id => $amount],
        ]);
    }

    /** The first purchase order of a supplier contract, split 60/40 on two customer projects. */
    private function allocatePurchaseOrder(DemoContext $context): void
    {
        $order = collect($context->get('contracts.Supplier'))->pluck('orders')->flatten(1)->first();
        $projects = array_values(array_filter($context->get('contracts.Customer'), fn ($contract) => $contract['currency'] === 'EGP'));
        if (! $order || count($projects) < 2) {
            throw new DemoStepFailed('No purchase order or not two customer projects to allocate it to.');
        }

        $context->client->post('store.po.allocations', $context->companyRoute(), [
            'po_id' => $order['id'],
            'poAllocations' => array_map(fn ($project, $percentage) => [
                'partner_id' => $project['partner_id'],
                'contract_id' => $project['id'],
                'allocation_percentage' => $percentage,
                'allocation_amount' => round($order['amount'] * $percentage / 100, 2),
            ], array_slice($projects, 0, 2), [60, 40]),
        ]);
    }

    /** The advance the customer paid with no contract, applied to half of its next invoice. */
    private function settleGeneralDownPayment(DemoContext $context): void
    {
        $partnerId = $context->get('down_payments.customer_general')['partner_id'];
        $downPayment = MoneyReceived::query()->where('company_id', $context->company->id)->where('partner_id', $partnerId)
            ->where('down_payment_type', MoneyReceived::DOWN_PAYMENT_GENERAL)->latest('id')->firstOrFail();
        $received = CarbonImmutable::parse($downPayment->getDate());
        $invoice = CustomerInvoice::query()->where('company_id', $context->company->id)->where('customer_id', $partnerId)->where('currency', 'EGP')
            ->where('net_balance', '>', 0)->where('invoice_due_date', '>', $context->today->format('Y-m-d'))
            ->whereNotIn('id', $context->get('factored_invoice_ids'))->orderBy('invoice_date')->first()
            ?? throw new DemoStepFailed('The general down payment customer has no open invoice to settle it on.');
        $amount = round(min((float) $downPayment->getDownPaymentAmount(), (float) $invoice->net_balance / 2), 2);
        $on = $received->max(CarbonImmutable::parse($invoice->invoice_date))->min($context->today);

        $context->client->post('store.down.payment.settlement', $context->companyRoute([
            'downPaymentId' => $downPayment->id, 'partnerId' => $partnerId, 'modelType' => 'CustomerInvoice',
        ]), [
            'model_type' => 'CustomerInvoice',
            'down_payment_id' => $downPayment->id,
            'received_amount' => (float) $downPayment->getDownPaymentAmount(),
            'settlement_date' => $on->format('Y-m-d'),
            'settlements' => [[
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'settlement_amount' => $amount,
                'withhold_amount' => 0,
            ]],
        ]);
    }

    /**
     * The treasurer types the interest the bank actually credited into last month's interest row, as
     * the bank statement screen sends it.
     *
     * The figure does not stay: the current_account_bank_statements trigger sets the debit of every
     * 'end_of_month' row back to the month's computed interest on each update, and only an
     * 'end_of_month_final' row keeps a typed figure; that type needs is_end_of_month_final in the
     * request, which the current page no longer sends. Reported as an existing issue, not changed here.
     */
    private function correctInterest(DemoContext $context): void
    {
        $account = $context->get('accounts.EGP')[0];
        $row = CurrentAccountBankStatement::query()->where('financial_institution_account_id', $account['id'])
            ->where('interest_type', 'end_of_month')->where('debit', '>', 0)->where('date', '<', $context->today->startOfMonth()->format('Y-m-d'))
            ->orderByDesc('date')->first() ?? throw new DemoStepFailed('No month end interest row on the main account to correct.');

        $context->client->post('update.bank.statement.debit.or.credit', $context->companyRoute(), [
            'statement_model_name' => 'CurrentAccountBankStatement',
            'statement_id' => $row->id,
            'credit' => 0,
            'debit' => round((float) $row->debit * 1.012, 2),
            'date' => $row->date,
        ]);
    }
}
