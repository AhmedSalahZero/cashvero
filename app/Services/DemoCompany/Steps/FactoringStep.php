<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\AccountType;
use App\Models\CustomerInvoice;
use App\Models\FactoringContract;
use App\Models\FactoringTransaction;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * Customer invoices sold to the factoring companies before they were due:
 * - with recourse: one the customer paid in the end (collected), one the customer never paid
 *   (rejected, the money went back to the factoring company), one still open;
 * - without recourse: one settled with the factoring company and its difference received, one
 *   settled only.
 *
 * The amounts come from the same calculate endpoint the screen calls, so they match the
 * server's interest formula. Runs before the treasury step, which leaves factored invoices alone.
 *
 * Saved in context: factored_invoice_ids => [int, ...]
 */
class FactoringStep implements DemoStep
{
    public function name(): string
    {
        return 'Factoring transactions';
    }

    public function covers(): array
    {
        return [
            'factoring.with-recourse.calculate', 'factoring.with-recourse.store',
            'factoring.with-recourse.mark-collected', 'factoring.with-recourse.mark-rejected',
            'factoring.without-recourse.calculate', 'factoring.without-recourse.store',
            'factoring.without-recourse.mark-as-settled', 'factoring.without-recourse.mark-difference-received',
        ];
    }

    public function run(DemoContext $context): void
    {
        $context->put('factored_invoice_ids', []);

        $with = $context->get('factoring_contracts.'.FactoringContract::WITH_RECOURSE);
        foreach (['collected', 'rejected', 'open'] as $index => $outcome) {
            [$transaction, $factoredOn] = $this->factor($context, 'with-recourse', $with, $index, 80);
            $this->finishWithRecourse($context, $transaction, $factoredOn, $outcome, $index);
        }

        $without = $context->get('factoring_contracts.'.FactoringContract::WITHOUT_RECOURSE);
        foreach ([true, false] as $index => $differenceReceived) {
            [$transaction, $factoredOn] = $this->factor($context, 'without-recourse', $without, $index + 3, 90);
            $settledOn = $factoredOn->addDays(20)->min($context->today);
            $context->client->post('factoring.without-recourse.mark-as-settled', $context->companyRoute(['factoringTransaction' => $transaction->id]), [
                'settlement_date' => $settledOn->format('Y-m-d'),
            ]);
            if ($differenceReceived) {
                $context->client->post('factoring.without-recourse.mark-difference-received', $context->companyRoute(['factoringTransaction' => $transaction->id]), [
                    'difference_received_date' => $settledOn->format('Y-m-d'),
                ] + $this->account($context, $index));
            }
        }
    }

    /** @return array{0: FactoringTransaction, 1: CarbonImmutable} */
    private function factor(DemoContext $context, string $type, array $contractEntry, int $index, float $percentage): array
    {
        $contract = FactoringContract::query()->findOrFail($contractEntry['id']);
        $invoice = $this->invoiceToFactor($context, $contract);
        // A few days after the invoice was issued, never before the contract started.
        $factoredOn = CarbonImmutable::parse($invoice->invoice_date)->addDays(5)
            ->max(CarbonImmutable::parse($contract->contract_start_date))->min($context->today);
        $otherCharges = 750 + 250 * $index;

        $request = [
            'factoring_date' => $factoredOn->format('Y-m-d'),
            'factoring_company_id' => $contractEntry['company'],
            'factoring_contract_id' => $contract->id,
            'customer_id' => $invoice->customer_id,
            'invoice_currency' => $invoice->getCurrency(),
            'customer_invoice_id' => $invoice->id,
            'factoring_percentage' => $percentage,
            'other_charges' => $otherCharges,
        ];
        $amounts = json_decode((string) $context->client->post("factoring.{$type}.calculate", $context->companyRoute(), $request)->getContent(), true);

        $context->client->post("factoring.{$type}.store", $context->companyRoute(), $request + [
            'factoring_interest_amount' => $amounts['factoring_interest_amount'],
            'received_amount' => round($amounts['factoring_amount'] - $amounts['factoring_interest_amount'] - $otherCharges, 2),
        ] + $this->account($context, $index));

        $context->put('factored_invoice_ids', [...$context->get('factored_invoice_ids'), $invoice->id]);

        return [FactoringTransaction::query()->where('customer_invoice_id', $invoice->id)->firstOrFail(), $factoredOn];
    }

    /**
     * An EGP invoice nothing was collected on yet and with no deductions, issued while the contract
     * was running, with enough days before its due date to be worth factoring.
     */
    private function invoiceToFactor(DemoContext $context, FactoringContract $contract): CustomerInvoice
    {
        $taken = $context->get('factored_invoice_ids');
        $start = CarbonImmutable::parse($contract->contract_start_date);
        $end = CarbonImmutable::parse($contract->contract_end_date)->min($context->today->subDays(3));

        foreach ($context->get('invoices.Customer') as $entry) {
            if ($entry['currency'] !== 'EGP' || in_array($entry['id'], $taken, true)) {
                continue;
            }
            $factoredOn = $entry['date']->addDays(5)->max($start);
            if ($factoredOn->greaterThan($end) || $factoredOn->greaterThanOrEqualTo($entry['due'])) {
                continue;
            }
            $invoice = CustomerInvoice::query()->findOrFail($entry['id']);
            // Not one with deductions: the factoring screens settle the invoice's full net amount
            // (getNetInvoiceAmount), so its deductions would leave it with a negative balance.
            if ((float) $invoice->getCollectedOrPaidAmount() == 0.0 && (float) $invoice->net_balance > 0 && (float) $invoice->total_deductions == 0.0) {
                return $invoice;
            }
        }

        throw new \App\Services\DemoCompany\DemoStepFailed("No customer invoice left to factor under contract {$contract->id}.");
    }

    private function finishWithRecourse(DemoContext $context, FactoringTransaction $transaction, CarbonImmutable $factoredOn, string $outcome, int $index): void
    {
        $due = CarbonImmutable::parse($transaction->customerInvoice?->invoice_due_date ?? $factoredOn->addDays(30));
        $date = $due->min($context->today)->max($factoredOn);
        $route = $context->companyRoute(['factoringTransaction' => $transaction->id]);

        if ($outcome === 'collected') {
            $context->client->post('factoring.with-recourse.mark-collected', $route, ['collection_date' => $date->format('Y-m-d')] + $this->account($context, $index));
        }
        if ($outcome === 'rejected') {
            $context->client->post('factoring.with-recourse.mark-rejected', $route, [
                'rejection_date' => $date->format('Y-m-d'),
                'uncollected_invoice_charges' => 1500,
            ] + $this->account($context, $index));
        }
    }

    /** @return array{financial_institution_id: int, account_type_id: int, account_number: string} */
    private function account(DemoContext $context, int $index): array
    {
        $accounts = $context->get('accounts.EGP');
        $account = $accounts[$index % count($accounts)];

        return [
            'financial_institution_id' => $account['fi'],
            'account_type_id' => (int) AccountType::query()->where('slug', AccountType::CURRENT_ACCOUNT)->value('id'),
            'account_number' => $account['number'],
        ];
    }
}
