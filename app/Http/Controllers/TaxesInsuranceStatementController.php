<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Partner;
use App\Support\ShareholderAccounts\AccountNumberLabel;
use App\Traits\Reports\PrintsReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * TaxesInsuranceStatementController
 * ------------------------------------------------------------------
 * Feature (client requested, 2026-08-15): Taxes & Insurance used to be
 * one of the "Partner Type" options inside the generic Partner Statement
 * report, sharing that page's running-balance ledger layout (Beginning
 * Balance / Debit / Credit / End Balance). But Taxes & Insurance isn't a
 * real two-sided statement the way Employee/Shareholder/etc. are —
 * handlePartnerCreditStatement() (money received) never had an is_tax
 * branch at all, so this was always payments-only. Dressing it up as a
 * balanced ledger was misleading.
 *
 * This gives it its own dedicated page instead, with the simpler shape
 * the client asked for: Date / Currency / Paid To / Amount / Accumulated
 * Amount / Comment. "Accumulated Amount" is a plain running total of
 * payments (per partner + currency, in date order) — not the signed
 * ledger end_balance from tax_statements (which — after the companion
 * debit/credit fix in HasPartnerStatement.php — trends negative as
 * payments accrue, since it's modelling a payable; a business user
 * asking "how much have we paid this partner so far" expects a plain
 * growing total, not a negative payable balance).
 */
class TaxesInsuranceStatementController extends Controller
{
    use PrintsReport;

    public function index(Company $company)
    {
        return \Inertia\Inertia::render('Statements/TaxesInsurance/Index', [
            'company' => ['id' => $company->id],
            'currencies' => getCurrency(),
            'partners' => Partner::onlyForCompany($company->id)
                ->where('is_tax', 1)
                ->get()
                ->map(fn (Partner $p) => ['id' => $p->id, 'name' => $p->getName()])
                ->values(),
            'urls' => [
                'result' => route('result.taxes.insurance.statement', ['company' => $company->id]),
            ],
        ]);
    }

    public function result(Company $company, Request $request)
    {
        [$filters, $result, $totalsByCurrency] = $this->statementPayload($company, $request);

        return \Inertia\Inertia::render('Statements/TaxesInsurance/Index', [
            'company' => ['id' => $company->id],
            'currencies' => getCurrency(),
            'partners' => Partner::onlyForCompany($company->id)
                ->where('is_tax', 1)
                ->get()
                ->map(fn (Partner $p) => ['id' => $p->id, 'name' => $p->getName()])
                ->values(),
            'urls' => [
                'result' => route('result.taxes.insurance.statement', ['company' => $company->id]),
                // The filters the list was built with, not the inputs,
                // which can change without being applied.
                'print' => route('print.taxes.insurance.statement', ['company' => $company->id] + array_filter(
                    $filters,
                    fn ($value) => $value !== null && $value !== '' && $value !== []
                )),
            ],
            'filters' => $filters,
            'rows' => $result,
            // One total per currency: with "All currencies" a single sum would add
            // pounds to dollars.
            'totalsByCurrency' => $totalsByCurrency,
        ]);
    }

    /**
     * Print the statement: every payment of the applied filters.
     *
     * The total is per currency. With "All currencies" the payments come in
     * different currencies, and one sum of them is not an amount anyone
     * paid, so each currency gets its own total line instead.
     */
    public function print(Company $company, Request $request)
    {
        [$filters, $result, $totalsByCurrency] = $this->statementPayload($company, $request);

        $rows = $result->values()->map(fn (array $row, int $index) => [
            '#' => $index + 1,
            'Date' => $row['date'],
            'Currency' => $row['currency'],
            'Paid To' => $row['paid_to'],
            'Amount' => $row['amount'],
            'Accumulated Amount' => $row['accumulated_amount'],
            'Comment' => $row['comment'],
        ]);

        $format = fn ($value) => number_format((float) $value, 2);

        $partnerNames = $filters['partner_id'] === []
            ? null
            : Partner::onlyForCompany($company->id)->whereIn('id', $filters['partner_id'])->get()
                ->map(fn (Partner $p) => $p->getName())->implode(', ');

        $meta = [
            $this->periodMeta($filters['start_date'], $filters['end_date']),
            ['label' => __('Currency'), 'value' => $filters['currency'] ? strtoupper($filters['currency']) : __('All currencies')],
            ['label' => __('Paid To'), 'value' => $partnerNames],
        ];

        if ($totalsByCurrency->count() > 1) {
            foreach ($totalsByCurrency as $currency => $total) {
                $meta[] = ['label' => __('Total Paid').' ('.$currency.')', 'value' => $format($total)];
            }
        }

        return $this->renderReportPrint(
            company: $company,
            title: __('Taxes & Insurance'),
            headings: ['#', 'Date', 'Currency', 'Paid To', 'Amount', 'Accumulated Amount', 'Comment'],
            rows: $rows,
            meta: $meta,
            numericHeadings: ['Amount', 'Accumulated Amount'],
            totals: $totalsByCurrency->count() === 1
                ? ['Paid To' => __('Total'), 'Amount' => $format($totalsByCurrency->first())]
                : null,
        );
    }

    /**
     * The payments of the applied filters, shared by the page and by Print
     * so the two can never disagree.
     *
     * @return array{0: array{currency: ?string, start_date: ?string, end_date: ?string, partner_id: array<int, int>}, 1: \Illuminate\Support\Collection, 2: \Illuminate\Support\Collection<string, float|int>}
     */
    private function statementPayload(Company $company, Request $request): array
    {
        $currency = $request->get('currency');
        $startDate = $request->get('start_date');
        $endDate = $request->get('end_date');
        $partnerIds = array_values(array_filter(
            array_map('intval', (array) $request->get('partner_id', [])),
            fn (int $id) => $id > 0
        ));

        $query = DB::table('tax_statements')
            ->join('partners', 'partners.id', '=', 'tax_statements.partner_id')
            ->where('tax_statements.company_id', $company->id);

        if ($currency) {
            $query->where('tax_statements.currency_name', $currency);
        }
        if ($startDate) {
            $query->where('tax_statements.date', '>=', $startDate);
        }
        if ($endDate) {
            $query->where('tax_statements.date', '<=', $endDate);
        }
        if ($partnerIds !== []) {
            $query->whereIn('tax_statements.partner_id', $partnerIds);
        }

        $rows = $query
            ->orderBy('tax_statements.partner_id')
            ->orderBy('tax_statements.currency_name')
            ->orderBy('tax_statements.full_date')
            ->orderBy('tax_statements.id')
            ->get([
                'tax_statements.id',
                'tax_statements.date',
                'tax_statements.currency_name',
                'tax_statements.partner_id',
                'partners.name as partner_name',
                /**
                 * * كل صف هنا دفعة (الصفحة دي مدفوعات بس — شوف الـ docblock) .
                 * * cashvero بتكتب الدفعة في credit (HasPartnerStatement) ، لكن
                 * * الصفوف الجاية من system.veroanalysisb.com مكتوبة بالطريقة
                 * * القديمة في debit و credit صفر — فكانت بتظهر كلها بصفر (الشركة
                 * * 92 : 61 دفعة بـ 13,717,722.47) . البيانات نفسها بتتنقل زي ما
                 * * هي ، فالقراءة هي اللي بتتعامل مع الطريقتين
                 */
                DB::raw('CASE WHEN ifnull(tax_statements.credit, 0) <> 0 THEN tax_statements.credit ELSE ifnull(tax_statements.debit, 0) END as amount'),
                'tax_statements.comment_en',
                'tax_statements.comment_ar',
            ]);

        // Running total per partner + currency, in the order already
        // fetched (chronological within each group).
        $accumulated = [];
        $lang = lang();
        $result = $rows->map(function ($row) use (&$accumulated, $lang, $company) {
            $key = $row->partner_id.'|'.$row->currency_name;
            $accumulated[$key] = ($accumulated[$key] ?? 0) + (float) $row->amount;

            return [
                'id' => $row->id,
                'date' => $row->date,
                'currency' => $row->currency_name,
                'paid_to' => $row->partner_name,
                'amount' => (float) $row->amount,
                'accumulated_amount' => $accumulated[$key],
                'comment' => AccountNumberLabel::decorateText(
                    (int) $company->id,
                    $lang === 'ar' ? ($row->comment_ar ?: $row->comment_en) : ($row->comment_en ?: $row->comment_ar)
                ),
            ];
        })->values();

        $filters = [
            'currency' => $currency,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'partner_id' => $partnerIds,
        ];

        return [$filters, $result, $result->groupBy('currency')->map(fn ($payments) => $payments->sum('amount'))];
    }
}
