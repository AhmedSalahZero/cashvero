<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\CashflowReport;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoStepFailed;

/**
 * The treasury plan on the Cash Flow report:
 * - a saved monthly report for the next six months (the saved reports list);
 * - the projected other cash in and cash out the treasurer adds by hand (a VAT refund, a capital
 *   increase, the annual bonus, a warehouse deposit);
 * - the past due customer and supplier invoices and loan installments moved to the month the
 *   treasurer expects them to be settled in.
 *
 * Sent the way the report page sends them: the report is opened first and its months are what the
 * projections and the moved dues are keyed on. Runs last, when every due exists.
 */
class CashFlowStep implements DemoStep
{
    public function name(): string
    {
        return 'Cash flow plan';
    }

    public function covers(): array
    {
        return ['result.cashflow.report', 'save.projection', 'adjust.customer.dues.invoices', 'adjust.loan.past.dues.installments'];
    }

    public function run(DemoContext $context): void
    {
        $report = $this->savedReport($context);
        $data = json_decode((string) $report->report_data, true);
        $dates = $data['dates'] ?? [];
        if (count($dates) < 3) {
            throw new DemoStepFailed('The cash flow report has fewer than three months.');
        }
        $starts = array_values(array_column($dates, 'start_date'));

        $this->projection($context, $dates, 'in', [
            ['Expected VAT refund', [0, 0, 1850000]],
            ['Shareholders capital increase', [0, 5000000, 0]],
        ]);
        $this->projection($context, $dates, 'out', [
            ['Annual bonus payment', [0, 0, 2400000]],
            ['New warehouse rent deposit', [750000, 0, 0]],
        ]);

        foreach (['CustomerInvoice' => 'pastDueCustomerInvoices', 'SupplierInvoice' => 'pastDueSupplierInvoices'] as $invoiceType => $key) {
            $rows = $data[$key]['EGP'] ?? $data[$key] ?? [];
            $rows = array_values(array_filter((array) $rows, fn ($row) => is_array($row) && isset($row['id'])));
            if ($rows === []) {
                throw new DemoStepFailed("The cash flow report shows no past due {$invoiceType} to move.");
            }
            $this->moveDues($context, 'adjust.customer.dues.invoices', 'customer_invoice_id', $rows, $starts, fn ($row) => $row['net_balance_in_main_currency'] ?? $row['net_balance'], [
                'cashFlowReportId' => 0,
                'invoiceType' => $invoiceType,
            ]);
        }

        $installments = array_values(array_filter((array) ($data['pastDueInstallments'] ?? []), fn ($row) => is_array($row) && isset($row['id'])));
        if ($installments === []) {
            throw new DemoStepFailed('The cash flow report shows no past due loan installment to move.');
        }
        $this->moveDues($context, 'adjust.loan.past.dues.installments', 'loan_schedule_id', $installments, $starts, fn ($row) => $row['remaining_in_main_currency'] ?? $row['remaining'], []);
    }

    /** The report run from the Cash Flow page with "save report" ticked: monthly, from today for six months. */
    private function savedReport(DemoContext $context): CashflowReport
    {
        $context->client->get('result.cashflow.report', $context->companyRoute(), [
            'report_interval' => 'monthly',
            'start_date' => $context->today->format('Y-m-d'),
            'end_date' => $context->today->addMonths(6)->format('Y-m-d'),
            'currency' => 'EGP',
            'save_report' => 1,
            'report_name' => 'Treasury Plan - '.$context->today->format('F Y'),
        ]);

        return CashflowReport::query()->where('company_id', $context->company->id)->latest('id')->firstOrFail();
    }

    /** @param  array<int, array{0: string, 1: float[]}>  $rows  name => amount for each of the first months */
    private function projection(DemoContext $context, array $dates, string $type, array $rows): void
    {
        $tableId = "projection-{$type}id";
        $context->client->post('save.projection', $context->companyRoute(), [
            'tableIds' => [$tableId],
            'dates' => [json_encode($dates)],
            'type' => $type,
            'cashFlowReportId' => 0,
            'is_contract' => 0,
            $tableId => array_map(fn ($row) => [
                'id' => 0,
                'type' => $type,
                'name' => $row[0],
                'amounts' => array_pad($row[1], count($dates), 0),
            ], $rows),
        ]);
    }

    /** Every past due row moved to one of the next months, all of it or most of it. */
    private function moveDues(DemoContext $context, string $route, string $idField, array $rows, array $starts, \Closure $amount, array $extra): void
    {
        $payload = $extra + [
            'currency_name' => 'EGP',
            'cashflow_report_id' => 0,
            'is_contract' => 0,
            $idField => array_column($rows, 'id'),
            'invoice_amount' => [],
            'percentage' => [],
            'week_start_date' => [],
        ];
        foreach ($rows as $index => $row) {
            $payload['invoice_amount'][$row['id']] = (float) $amount($row);
            $payload['percentage'][$row['id']] = $index % 2 === 0 ? 100 : 60;
            $payload['week_start_date'][$row['id']] = $starts[1 + $index % (count($starts) - 1)];
        }

        $context->client->post($route, $context->companyRoute(), $payload);
    }
}
