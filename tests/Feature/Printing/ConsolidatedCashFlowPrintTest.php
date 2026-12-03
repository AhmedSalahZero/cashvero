<?php

namespace Tests\Feature\Printing;

use App\Models\Company;
use App\Models\Contract;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * * طباعة الـ Consolidated Cash Flow (ConsolidatedCashFlowReport/Result.vue) .
 *
 * * الزرار القديم كان window.print() على الصفحة كلها . دلوقتي ورقة طباعة
 * * زي باقي التقارير ، مبنية على السيرفر من نفس build() بنفس الفلاتر ،
 * * و الفترات متقسمة جداول كل واحد 12 فترة .
 */
class ConsolidatedCashFlowPrintTest extends TestCase
{
    private Company $company;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        // The report refuses a window that does not include today.
        $this->travelTo(\Carbon\Carbon::parse('2026-09-17 10:00:00'));

        $this->company = $this->makeCompany();
        $this->contract = $this->customerContract(60000);
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    private function customerContract(float $amount): Contract
    {
        $partnerId = (int) DB::table('partners')->insertGetId([
            'company_id' => $this->company->id,
            'name' => 'Print Customer',
            'is_customer' => 1,
            'is_supplier' => 0,
        ]);

        $contractId = (int) DB::table('contracts')->insertGetId([
            'company_id' => $this->company->id,
            'partner_id' => $partnerId,
            'status' => Contract::RUNNING,
            'model_type' => 'Customer',
            'name' => 'Print Project',
            'code' => 'c-print-'.$this->company->id,
            'start_date' => '2026-09-01',
            'end_date' => '2026-11-30',
            'amount' => $amount,
            'currency' => 'EGP',
            'exchange_rate' => 1,
        ]);

        DB::table('sales_orders')->insert([
            'company_id' => $this->company->id,
            'contract_id' => $contractId,
            'so_number' => 'SO-PRINT',
            'amount' => $amount,
            'start_date_1' => '2026-09-01',
            'end_date_1' => '2026-11-30',
            'execution_percentage_1' => 100,
            'execution_days_1' => 0,
            'collection_days_1' => 0,
        ]);

        return Contract::find($contractId);
    }

    private function filters(array $overrides = []): array
    {
        return array_merge([
            'company' => $this->company->id,
            'start_date' => '09/01/2026',
            'end_date' => '01/31/2027',
            'report_interval' => 'monthly',
            'currencies' => ['EGP'],
            'contract_ids' => [(string) $this->contract->id],
        ], $overrides);
    }

    private function user(array $permissions = ['consolidated_cash_flow_report.view', 'consolidated_cash_flow_report.export'])
    {
        return $this->makeUser($permissions, $this->company);
    }

    private function props($response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    public function test_the_sheet_prints_the_numbers_of_the_screen(): void
    {
        $user = $this->user();
        $screen = $this->props($this->actingAs($user)->get(route('reports.consolidated-cash-flow.result', $this->filters())));
        $response = $this->actingAs($user)->get(route('reports.consolidated-cash-flow.print', $this->filters()));
        $sheet = $this->props($response);

        $this->assertSame('Statements/Print', $response->viewData('page')['component']);
        $this->assertCount(1, $sheet['sections'], 'five months fit one table');

        $section = $sheet['sections'][0];
        $item = __('Item');
        $this->assertSame(['#', $item, '09-2026', '10-2026', '11-2026', '12-2026', '01-2027', __('Total')], $section['headings']);

        $labels = array_column($section['rows'], $item);
        $this->assertContains('Print Project [c-print-'.$this->company->id.']', $labels);

        // The grand total Net Cash line is the screen's, period by period.
        $net = collect($section['rows'])->last(fn ($row) => $row[$item] === __('Net Cash (+/-)'));
        $this->assertSame('net', $net['_type']);
        $periodKeys = array_keys($screen['weeks']);
        $this->assertEqualsWithDelta((float) $screen['grandTotal']['net_cash'][$periodKeys[1]], $net['10-2026'], 0.01);
        $this->assertGreaterThan(0, array_sum(array_map('floatval', $screen['grandTotal']['cash_inflow'])), 'the fixture must produce real numbers');

        // The accumulated line ends where the screen ends, not at a sum of balances.
        $accumulated = collect($section['rows'])->last(fn ($row) => $row[$item] === __('Accumulated Net Cash (+/-)'));
        $this->assertEqualsWithDelta((float) $screen['grandTotal']['accumulated_net'][end($periodKeys)], $accumulated[__('Total')], 0.01);

        $this->assertContains($screen['displayCurrency'], array_column($sheet['meta'], 'value'));
    }

    public function test_weeks_carry_their_year_and_dates_and_split_into_tables_of_twelve(): void
    {
        $sheet = $this->props($this->actingAs($this->user())->get(route('reports.consolidated-cash-flow.print', $this->filters(['report_interval' => 'weekly']))));

        $periods = collect($sheet['sections'])
            ->flatMap(fn ($section) => array_slice($section['headings'], 2))
            ->reject(fn ($heading) => $heading === __('Total'))
            ->values();

        $this->assertGreaterThan(12, $periods->count());
        $this->assertCount((int) ceil($periods->count() / 12), $sheet['sections']);
        $this->assertSame($periods->count(), $periods->unique()->count());
        $this->assertMatchesRegularExpression('/^Week \d+ \[2026\] \(.+ – .+\)$/', $periods->first());
        $this->assertSame(__('Total'), last($sheet['sections'][count($sheet['sections']) - 1]['headings']));
        $this->assertNotContains(__('Total'), $sheet['sections'][0]['headings']);
    }

    public function test_the_screen_hands_over_a_print_link_with_its_filters(): void
    {
        $screen = $this->props($this->actingAs($this->user())->get(route('reports.consolidated-cash-flow.result', $this->filters())));

        parse_str((string) parse_url($screen['urls']['print'], PHP_URL_QUERY), $query);
        $this->assertStringStartsWith(route('reports.consolidated-cash-flow.print', ['company' => $this->company->id]), $screen['urls']['print']);
        $this->assertSame('monthly', $query['report_interval']);
        $this->assertSame([(string) $this->contract->id], $query['contract_ids']);
    }

    public function test_the_excel_export_still_downloads_after_sharing_its_rows(): void
    {
        $response = $this->actingAs($this->user())->get(route('reports.consolidated-cash-flow.export', $this->filters()));

        $response->assertOk();
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('content-disposition'));
    }

    public function test_the_excel_names_each_week_with_its_year_like_the_screen(): void
    {
        $response = $this->actingAs($this->user())->get(route('reports.consolidated-cash-flow.export', $this->filters([
            'end_date' => '01/31/2027',
            'report_interval' => 'weekly',
        ])))->assertOk();

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $response->streamedContent() ?: $response->getContent());
        try {
            $cells = collect(\PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet()->toArray())->flatten()->filter()->map(fn ($v) => (string) $v);
        } finally {
            @unlink($file);
        }

        // The window runs into 2027, so "Week 1" alone would be ambiguous.
        $this->assertTrue($cells->contains(fn ($v) => preg_match('/^Week \d+ \[2026\] \(.+ – .+\)$/', $v) === 1));
        $this->assertTrue($cells->contains(fn ($v) => preg_match('/^Week 1 \[2027\] \(.+ – .+\)$/', $v) === 1));
    }

    public function test_printing_needs_the_export_permission(): void
    {
        $this->actingAs($this->user(['consolidated_cash_flow_report.view']))
            ->get(route('reports.consolidated-cash-flow.print', $this->filters()))
            ->assertForbidden();
    }
}
