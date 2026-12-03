<?php

namespace Tests\Feature\Printing;

use App\Models\Company;
use App\Models\Partner;
use Inertia\Testing\AssertableInertia;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesInvoices;
use Tests\TestCase;

/**
 * * طباعة كشف حساب العميل / المورد (Balances/Statement.vue) .
 *
 * * الورقة بتطلع نفس صفوف الـ Excel للفترة اللي اتطبقت على الشاشة ، و
 * * تحتها إجمالي Debit و Credit و آخر رصيد .
 */
class InvoiceStatementPrintTest extends TestCase
{
    use MakesInvoices;

    private Company $company;

    private Partner $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        $this->company = $this->makeCompany();
        $this->customer = $this->customer($this->company, ['name' => 'Nile Trading']);

        $this->invoice($this->customer, ['invoice_number' => 'INV-1', 'invoice_date' => '2026-02-10', 'invoice_due_date' => '2026-03-10', 'invoice_amount' => 1000]);
        $this->invoice($this->customer, ['invoice_number' => 'INV-2', 'invoice_date' => '2026-05-10', 'invoice_due_date' => '2026-06-10', 'invoice_amount' => 500]);
        // خارج الفترة
        $this->invoice($this->customer, ['invoice_number' => 'INV-OLD', 'invoice_date' => '2025-06-10', 'invoice_due_date' => '2025-07-10', 'invoice_amount' => 9000]);
    }

    private function printUrl(int $partnerId, array $query = [], string $modelType = 'CustomerInvoice'): string
    {
        return route('print.invoice.statement.report', [
            'company' => $this->company->id, 'partnerId' => $partnerId, 'currency' => 'EGP', 'modelType' => $modelType,
        ] + $query);
    }

    public function test_the_sheet_prints_every_row_of_the_applied_period_with_its_totals(): void
    {
        $this->actingAs($this->makeUser(['invoice_report.view', 'invoice_report.export'], $this->company))
            ->get($this->printUrl($this->customer->id, ['start_date' => '2026-01-01', 'end_date' => '2026-12-31']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Statements/Print', false)
                ->where('headings', ['#', 'Date', 'Document Type', 'Document No', 'Debit', 'Credit', 'End Balance', 'Comment'])
                ->where('rows', function ($rows) {
                    $rows = collect($rows);
                    $numbers = $rows->pluck('Document No')->filter()->values()->all();

                    return in_array('INV-1', $numbers, true)
                        && in_array('INV-2', $numbers, true)
                        && ! in_array('INV-OLD', $numbers, true);
                })
                // زي صف الـ SUM في الـ Excel : رصيد أول المدة (فاتورة 2025
                // = 9,000) صف Debit زي الفواتير ، فبيدخل في المجموع
                ->where('rows.0.Document Type', 'Beginning Balance')
                ->where('rows.0.Debit', 9000)
                ->where('totals.Debit', number_format(10500, 2))
                ->where('totals.Credit', number_format(0, 2))
                ->where('totals.End Balance', fn ($balance) => $balance === number_format(10500, 2))
                ->where('meta', fn ($meta) => collect($meta)->pluck('value')->contains('Nile Trading')
                    && collect($meta)->pluck('value')->contains('2026-01-01 → 2026-12-31'))
                ->etc());
    }

    public function test_the_screen_hands_over_a_print_link_for_the_period_it_shows(): void
    {
        $this->actingAs($this->makeUser(['invoice_report.view', 'invoice_report.export'], $this->company))
            ->get(route('view.invoice.statement.report', [
                'company' => $this->company->id, 'partnerId' => $this->customer->id, 'currency' => 'EGP', 'modelType' => 'CustomerInvoice',
                'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Balances/Statement', false)
                ->where('printUrl', $this->printUrl($this->customer->id, ['start_date' => '2026-01-01', 'end_date' => '2026-12-31']))
                ->etc());
    }

    public function test_the_excel_from_the_screen_holds_the_period_the_screen_shows(): void
    {
        $user = $this->makeUser(['invoice_report.view', 'invoice_report.export'], $this->company);
        $screen = $this->actingAs($user)
            ->get(route('view.invoice.statement.report', [
                'company' => $this->company->id, 'partnerId' => $this->customer->id, 'currency' => 'EGP', 'modelType' => 'CustomerInvoice',
                'start_date' => '2026-01-01', 'end_date' => '2026-03-31',
            ]))
            ->assertOk()->viewData('page')['props'];

        $response = $this->actingAs($user)->get($screen['exportUrl'])->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $response->streamedContent() ?: $response->getContent());
        try {
            $cells = collect(\PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet()->toArray())->flatten()->filter()->all();
        } finally {
            @unlink($file);
        }

        $this->assertContains('INV-1', $cells);
        $this->assertNotContains('INV-2', $cells, 'INV-2 is dated May, after the period on screen');
    }

    public function test_a_customer_of_another_company_is_never_shown_or_printed(): void
    {
        $other = $this->customer($this->makeCompany(), ['name' => 'Someone Else Ltd']);
        $user = $this->makeUser(['invoice_report.view', 'invoice_report.export'], $this->company);

        $this->actingAs($user)
            ->get(route('view.invoice.statement.report', [
                'company' => $this->company->id, 'partnerId' => $other->id, 'currency' => 'EGP', 'modelType' => 'CustomerInvoice',
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('partnerName', null)->etc());

        $this->actingAs($user)
            ->from(route('view.balances', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']))
            ->get($this->printUrl($other->id))
            ->assertRedirect()
            ->assertSessionHas('fail', __('No Data Found'));

        $this->actingAs($user)
            ->from(route('view.balances', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']))
            ->get(route('export.invoice.statement.report', [
                'company' => $this->company->id, 'partnerId' => $other->id, 'currency' => 'EGP', 'modelType' => 'CustomerInvoice',
            ]))
            ->assertRedirect()
            ->assertSessionHas('fail', __('No Data Found'));
    }

    public function test_printing_needs_the_export_permission(): void
    {
        $this->actingAs($this->makeUser(['invoice_report.view'], $this->company))
            ->get($this->printUrl($this->customer->id))
            ->assertForbidden();
    }

    public function test_an_unknown_document_kind_is_not_found(): void
    {
        $this->actingAs($this->makeUser(['invoice_report.view', 'invoice_report.export'], $this->company))
            ->get('/'.$this->company->id.'/customer-balances/invoices-statement-report/'.$this->customer->id.'/EGP/Partner/print')
            ->assertNotFound();
    }
}
