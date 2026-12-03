<?php

namespace App\Traits\Reports;

use App\Models\Company;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/**
 * PrintsReport
 * ------------------------------------------------------------------
 * The controller half of Pages/Statements/Print.vue.
 *
 * Every report that can be exported to Excel already builds two things:
 * the column headings, and the rows for the WHOLE result set — the
 * export has never been page-bound. Printing reuses exactly that, which
 * is what makes "print all pages, not the one on screen" true by
 * construction rather than by remembering to do it in each report.
 *
 * A report therefore only has to say what it is (title), what was asked
 * for (meta), and which columns are numbers so they align right.
 */
trait PrintsReport
{
    /**
     * @param  array<int, string>  $headings
     * @param  Collection<int, array<string, mixed>>|array  $rows
     * @param  array<int, array{label: string, value: mixed}>  $meta
     * @param  array<int, string>  $numericHeadings
     * @param  array<string, mixed>|null  $totals
     * @param  array<int, array{title: string, headings: array, rows: array, numericHeadings: array, totals?: array|null}>|null  $sections
     *         several tables on one sheet; when given, the single-table
     *         arguments above are left empty
     */
    protected function renderReportPrint(
        Company $company,
        string $title,
        array $headings,
        $rows,
        array $meta = [],
        array $numericHeadings = [],
        ?array $totals = null,
        ?array $sections = null,
    ) {
        return Inertia::render('Statements/Print', [
            'company' => ['id' => $company->id, 'name' => $company->getName()],
            'title' => $title,
            'meta' => array_values(array_filter(
                $meta,
                fn (array $item) => $item['value'] !== null && $item['value'] !== ''
            )),
            'headings' => array_values($headings),
            'rows' => $rows instanceof Collection ? $rows->values()->all() : array_values($rows),
            'numericHeadings' => array_values($numericHeadings),
            'totals' => $totals,
            'sections' => array_values(array_map(fn (array $section) => [
                'title' => $section['title'],
                'headings' => array_values($section['headings']),
                'rows' => array_values($section['rows']),
                'numericHeadings' => array_values($section['numericHeadings']),
                'totals' => $section['totals'] ?? null,
            ], $sections ?? [])),
            'printedAt' => Carbon::now()->format('Y-m-d H:i'),
        ]);
    }

    /**
     * Split a report whose columns are periods into tables of at most
     * $perTable periods each.
     *
     * A weekly cash flow for a year is 52 period columns: on A4 they shrink
     * past reading. Each table repeats the leading columns (#, Item) so a
     * page still says what each line is, and the trailing columns (Total)
     * print once, on the last table. Every row keeps its `_type`.
     *
     * @param  array<int, string>  $leading
     * @param  array<int, string>  $periods
     * @param  array<int, string>  $trailing
     * @param  array<int, array<string, mixed>>  $rows  keyed by heading
     * @param  array<string, mixed>|null  $totals  keyed by heading
     * @return array<int, array{title: string, headings: array, rows: array, numericHeadings: array, totals: array|null}>
     */
    protected function chunkPeriodColumns(
        array $leading,
        array $periods,
        array $trailing,
        array $rows,
        ?array $totals = null,
        int $perTable = 12,
    ): array {
        $groups = $periods === [] ? [[]] : array_chunk(array_values($periods), $perTable);
        $last = count($groups) - 1;
        $sections = [];

        foreach ($groups as $index => $group) {
            $headings = array_merge($leading, $group, $index === $last ? $trailing : []);
            $pick = function (array $row) use ($headings): array {
                $picked = [];
                foreach ($headings as $heading) {
                    $picked[$heading] = $row[$heading] ?? null;
                }
                if (isset($row['_type'])) {
                    $picked['_type'] = $row['_type'];
                }

                return $picked;
            };

            $sections[] = [
                'title' => count($groups) > 1 && $group !== []
                    ? reset($group).' → '.end($group)
                    : '',
                'headings' => $headings,
                'rows' => array_map($pick, $rows),
                'numericHeadings' => array_merge($group, $index === $last ? $trailing : []),
                'totals' => $totals === null ? null : $pick($totals),
            ];
        }

        return $sections;
    }

    /**
     * The sheet of a cash flow matrix: one line per row the export builds
     * ({label, type, values, total}), the periods split into tables of
     * twelve. A row with fewer values than periods reads 0 for the rest,
     * a section title row prints no amounts, and only the report's own
     * lines are numbered.
     *
     * @param  array<int, string>  $periodLabels
     * @param  array<int, mixed>  $rows
     */
    protected function matrixPrintSections(array $periodLabels, array $rows): array
    {
        $periods = $this->uniqueHeadings($periodLabels);
        $item = __('Item');
        $total = __('Total');
        $counter = 0;
        $printed = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $type = is_string($row['type'] ?? null) ? $row['type'] : 'row';
            $isSection = $type === 'section';
            $values = array_values((array) ($row['values'] ?? []));

            $line = [
                '#' => in_array($type, ['sub', 'section'], true) ? '' : ++$counter,
                $item => is_scalar($row['label'] ?? null) ? (string) $row['label'] : '',
            ];
            foreach ($periods as $index => $period) {
                $line[$period] = $isSection ? '' : (is_numeric($values[$index] ?? null) ? (float) $values[$index] : 0.0);
            }
            $line[$total] = $isSection ? '' : (is_numeric($row['total'] ?? null) ? (float) $row['total'] : 0.0);
            if (in_array($type, ['section', 'sub', 'total', 'net'], true)) {
                $line['_type'] = $type;
            }
            $printed[] = $line;
        }

        return $this->chunkPeriodColumns(['#', $item], $periods, [$total], $printed);
    }

    /**
     * Two periods can carry the same label (the Cash Flow export sends
     * "Week 1" for week 1 of two years). Each one keeps its own column.
     *
     * @param  array<int, string>  $labels
     * @return array<int, string>
     */
    protected function uniqueHeadings(array $labels): array
    {
        $seen = [];

        return array_map(function (string $label) use (&$seen) {
            $seen[$label] = ($seen[$label] ?? 0) + 1;

            return $seen[$label] === 1 ? $label : $label.' ('.$seen[$label].')';
        }, array_values($labels));
    }

    /**
     * The period line every statement shows, in one place so they all
     * word it the same way.
     *
     * @return array{label: string, value: string}
     */
    protected function periodMeta(?string $from, ?string $to): array
    {
        return [
            'label' => __('Period'),
            'value' => trim((string) $from).' → '.trim((string) $to),
        ];
    }

    /**
     * Which of these columns are numbers, and so align right on paper.
     *
     * Matched by the heading's exact label — the same "find the column by
     * its heading" approach AbstractStatementExport already uses to decide
     * which columns get number formatting in the workbook. A report whose
     * columns do not include a given label simply skips it.
     *
     * @param  array<int, string>  $headings
     * @return array<int, string>
     */
    protected function numericHeadingsFor(array $headings): array
    {
        $numeric = [
            'Limit', 'Actual Limit', 'Beginning Balance', 'Debit', 'Credit', 'End Balance',
            'Room', 'Calculated Interest', 'Principle', 'Balance', 'Amount', 'Paid Amount',
            'Exchange Rate', 'Equivalent In Main Currency', 'Invoice Amount', 'Withhold Amount',
            'VAT Amount', 'Total Deductions', 'Net Balance', 'Total Collections', 'Total Payments',
            'Settlement Amount', 'Charge Amount', 'Outstanding Balance', 'Collected Amount',
            'Facility Amount', 'Cash Cover', 'Issuance Amount', 'Aging',
            'Interest', 'Commission', 'Charges', 'Total', 'Share %', 'Amount In Main Currency',
        ];

        return array_values(array_intersect($headings, $numeric));
    }

    /**
     * The criteria line: what was actually asked for, so a printed page
     * still says what it is once it leaves the screen.
     *
     * @return array<int, array{label: string, value: mixed}>
     */
    protected function requestMeta(\Illuminate\Http\Request $request, array $extra = []): array
    {
        $from = $request->get('start_date') ?? $request->get('from');
        $to = $request->get('end_date') ?? $request->get('to');

        $meta = [];

        if ($from || $to) {
            $meta[] = $this->periodMeta($from, $to);
        }

        if ($request->filled('currency')) {
            $meta[] = ['label' => __('Currency'), 'value' => strtoupper((string) $request->get('currency'))];
        }

        return array_merge($meta, $extra);
    }
}
