<?php

namespace Tests\Feature\Printing;

use App\Models\Company;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * * طباعة تقرير الـ Cash Flow (CashFlowReport/Result.vue ، و معاه Contract Cash Flow) .
 *
 * * الإجماليات بتتحسب في المتصفح ، فالطباعة بتاخد نفس الجدول اللي الصفحة
 * * بتبعته للـ Excel export ، و السيرفر مابيعيدش الحساب . الفترات بتتقسم
 * * جداول كل واحد 12 فترة علشان الـ weekly مايطلعش 50 عمود في ورقة .
 */
class CashFlowPrintTest extends TestCase
{
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        $this->company = $this->makeCompany();
    }

    private function user(array $permissions = ['cash_flow_report.view', 'cash_flow_report.export'])
    {
        return $this->makeUser($permissions, $this->company);
    }

    private function weeks(int $count): array
    {
        return array_map(fn ($n) => 'Week '.$n.' (05-01-2026 – 11-01-2026)', range(1, $count));
    }

    private function printSheet(array $payload, ?array $permissions = null)
    {
        return $this->actingAs($this->user($permissions ?? ['cash_flow_report.view', 'cash_flow_report.export']))
            ->post(route('print.cashflow.report', ['company' => $this->company->id]), ['payload' => json_encode($payload)]);
    }

    private function props($response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    public function test_a_year_of_weeks_prints_in_tables_of_twelve_and_the_total_only_in_the_last(): void
    {
        $periods = $this->weeks(14);
        $sheet = $this->props($this->printSheet([
            'title' => 'Cash Flow Report',
            'currency' => 'EGP',
            'currencyLabel' => 'EGP',
            'periodLabels' => $periods,
            'rows' => [
                ['label' => 'Customers Due Invoices', 'type' => 'row', 'values' => array_fill(0, 14, 100), 'total' => 1400],
                ['label' => '— Delta Foods', 'type' => 'sub', 'values' => array_fill(0, 14, 100), 'total' => 1400],
                ['label' => 'Total Cash Inflow', 'type' => 'total', 'values' => array_fill(0, 14, 100), 'total' => 1400],
                ['label' => 'Net Cash (+/-)', 'type' => 'net', 'values' => array_fill(0, 14, 100), 'total' => 1400],
            ],
        ]));

        [$first, $last] = $sheet['sections'];
        $this->assertCount(2, $sheet['sections']);
        $this->assertSame(array_merge(['#', __('Item')], array_slice($periods, 0, 12)), $first['headings']);
        $this->assertSame(array_merge(['#', __('Item')], array_slice($periods, 12), [__('Total')]), $last['headings']);

        $this->assertSame(['Customers Due Invoices', '— Delta Foods', 'Total Cash Inflow', 'Net Cash (+/-)'], array_column($first['rows'], __('Item')));
        $this->assertSame([null, 'sub', 'total', 'net'], array_map(fn ($row) => $row['_type'] ?? null, $first['rows']));
        $this->assertEquals(1400, $last['rows'][0][__('Total')]);
        $this->assertEquals(100, $last['rows'][0][$periods[13]]);
        $this->assertSame('Statements/Print', $this->printSheet(['periodLabels' => [], 'rows' => []])->viewData('page')['component']);
    }

    public function test_a_row_with_fewer_or_more_values_than_periods_still_lines_up(): void
    {
        $sheet = $this->props($this->printSheet([
            'title' => 'Cash Flow Report',
            'currency' => 'EGP',
            'periodLabels' => ['01-2026', '02-2026', '03-2026'],
            'rows' => [
                ['label' => 'Projected Other Cash In Items', 'type' => 'section', 'values' => [0, 0, 0], 'total' => 0],
                ['label' => 'Rent', 'type' => 'row', 'values' => [500], 'total' => 500],
                ['label' => 'Grant', 'type' => 'row', 'values' => [1, 2, 3, 4, 5], 'total' => 15],
            ],
        ]));

        $rows = $sheet['sections'][0]['rows'];
        $this->assertSame('section', $rows[0]['_type']);
        $this->assertSame('', $rows[0]['01-2026'], 'a section title row has no amounts');
        $this->assertEquals([500, 0, 0], [$rows[1]['01-2026'], $rows[1]['02-2026'], $rows[1]['03-2026']]);
        $this->assertEquals([1, 2, 3], [$rows[2]['01-2026'], $rows[2]['02-2026'], $rows[2]['03-2026']]);
    }

    public function test_two_periods_with_the_same_label_keep_their_own_columns(): void
    {
        $sheet = $this->props($this->printSheet([
            'periodLabels' => ['Week 1', 'Week 1'],
            'rows' => [['label' => 'Checks Collected', 'type' => 'row', 'values' => [10, 20], 'total' => 30]],
        ]));

        $section = $sheet['sections'][0];
        $this->assertCount(2 + 2 + 1, array_unique($section['headings']));
        $this->assertEquals([10, 20], [$section['rows'][0][$section['headings'][2]], $section['rows'][0][$section['headings'][3]]]);
    }

    public function test_a_broken_payload_prints_an_empty_sheet_not_an_error(): void
    {
        $response = $this->actingAs($this->user())
            ->post(route('print.cashflow.report', ['company' => $this->company->id]), ['payload' => 'not json']);

        $props = $this->props($response);
        $this->assertSame(0, collect($props['sections'] ?? [])->sum(fn ($s) => count($s['rows'])));
    }

    public function test_values_of_the_wrong_shape_print_as_zero_not_an_error(): void
    {
        $sheet = $this->props($this->printSheet([
            'title' => ['not', 'text'],
            'periodLabels' => ['01-2026', ['x']],
            'rows' => [['label' => ['x'], 'type' => ['x'], 'values' => [['x'], 'abc'], 'total' => ['x']], 'junk'],
        ]));

        $row = $sheet['sections'][0]['rows'][0];
        $this->assertSame(0.0, (float) $row['01-2026']);
        $this->assertSame(0.0, (float) $row[__('Total')]);
        $this->assertCount(1, $sheet['sections'][0]['rows']);
    }

    public function test_the_currency_shows_in_the_meta(): void
    {
        $sheet = $this->props($this->printSheet([
            'title' => 'Contract Cash Flow — USD',
            'currency' => 'USD',
            'currencyLabel' => 'USD (EGP Equivalent)',
            'periodLabels' => ['01-2026'],
            'rows' => [],
        ]));

        $this->assertSame('Contract Cash Flow — USD', $sheet['title']);
        $this->assertContains('USD (EGP Equivalent)', array_column($sheet['meta'], 'value'));
    }

    public function test_both_cash_flow_pages_hand_over_the_print_link(): void
    {
        // result() needs a whole computed report, so the shared props it adds are read directly.
        $extras = (fn (...$args) => $this->resultViewExtras(...$args))
            ->call(new \App\Http\Controllers\CashFlowReportController, $this->company, null, 'EGP');

        $this->assertSame(route('print.cashflow.report', ['company' => $this->company->id]), $extras['urls']['print']);
    }

    public function test_printing_needs_an_export_permission(): void
    {
        $this->printSheet(['periodLabels' => [], 'rows' => []], ['cash_flow_report.view'])->assertForbidden();
        $this->printSheet(['periodLabels' => [], 'rows' => []], ['contract_cash_flow_report.export'])->assertOk();
    }

    public function test_the_contract_cash_flow_page_exports_with_its_own_permission(): void
    {
        // Contract Cash Flow shares the result page and its Export button with the company report.
        $payload = ['payload' => json_encode(['title' => 'Contract Cash Flow', 'periodLabels' => ['01-2026'], 'rows' => []])];

        $this->actingAs($this->user(['contract_cash_flow_report.view', 'contract_cash_flow_report.export']))
            ->post(route('export.cashflow.report', ['company' => $this->company->id]), $payload)
            ->assertOk();
        $this->actingAs($this->user(['contract_cash_flow_report.view']))
            ->post(route('export.cashflow.report', ['company' => $this->company->id]), $payload)
            ->assertForbidden();
    }
}
