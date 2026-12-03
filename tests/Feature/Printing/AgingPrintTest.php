<?php

namespace Tests\Feature\Printing;

use App\Models\Company;
use App\Models\Partner;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesInvoices;
use Tests\TestCase;

/**
 * * طباعة تقرير أعمار الديون (Aging/Result.vue) .
 *
 * * 24 عمود مايتقروش على A4 ، فالورقة فيها جدولين : المتأخر ، و الحالي و
 * * الجاي . و تحت كل عميل فواتيره (قرار المستخدم 2026-12-03) .
 */
class AgingPrintTest extends TestCase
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
        $this->customer = $this->customer($this->company, ['name' => 'Cairo Steel']);
        // يوم الـ aging هو 30-06-2026 : فاتورة متأخرة 10 أيام ، و فاتورة جاية بعد 5 أيام
        $this->invoice($this->customer, ['invoice_number' => 'INV-LATE', 'invoice_date' => '2026-05-20', 'invoice_due_date' => '2026-06-20', 'invoice_amount' => 3000, 'currency' => 'EGP']);
        $this->invoice($this->customer, ['invoice_number' => 'INV-SOON', 'invoice_date' => '2026-06-05', 'invoice_due_date' => '2026-07-05', 'invoice_amount' => 2000, 'currency' => 'EGP']);
    }

    private function filters(array $overrides = []): array
    {
        return array_merge(['again_date' => '2026-06-30', 'currency' => 'EGP'], $overrides);
    }

    private function user(array $permissions = ['customer_aging.view', 'customer_aging.export'])
    {
        return $this->makeUser($permissions, $this->company);
    }

    private function props($response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    public function test_the_sheet_prints_each_customer_with_its_invoices_in_two_tables(): void
    {
        $user = $this->user();
        $screen = $this->props($this->actingAs($user)->post(route('result.aging.analysis', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']), $this->filters()));
        $sheet = $this->props($this->actingAs($user)->post(route('print.aging.analysis', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']), $this->filters()));

        [$past, $coming] = $sheet['sections'];
        $name = $screen['clientNameText'];

        $this->assertSame(__('Past Due'), $past['title']);
        $this->assertSame(__('Current Due').' & '.__('Coming Due'), $coming['title']);
        $this->assertCount(2 + count($screen['pastDueColumns']) + 1, $past['headings']);
        $this->assertCount(2 + 1 + count($screen['comingDueColumns']) + 2, $coming['headings']);

        // العميل و تحته فواتيره
        $this->assertSame(['Cairo Steel', '— INV-LATE', '— INV-SOON'], array_column($past['rows'], $name));
        $this->assertSame(['total', 'sub', 'sub'], array_column($past['rows'], '_type'));

        $pastTotal = __('Past Due').' '.__('Total');
        $comingTotal = __('Coming Due').' '.__('Total');
        $this->assertEquals(3000, $past['rows'][0][$pastTotal]);
        $this->assertEquals(3000, $past['rows'][1][$pastTotal]);
        $this->assertEquals(2000, $coming['rows'][0][$comingTotal]);
        $this->assertEquals($screen['clientRows'][0]['total'], $coming['rows'][0][__('Grand Total')]);
        $this->assertSame(number_format($screen['totalsRow']['total'], 2), $coming['totals'][__('Grand Total')]);
        $this->assertSame(__('Total'), $past['totals'][$name]);

        // كل bucket في عمود بتاريخه زي الشاشة
        $interval = '8-15';
        $range = $screen['weeksDates']['past_due'][$interval];
        $this->assertContains($interval.' ('.$range['start_date'].' – '.$range['end_date'].')', $past['headings']);

        // The header counts the customers under their own name, not under the "Customer Name" column title.
        $meta = array_column($sheet['meta'], 'value', 'label');
        $this->assertSame(1, $meta[__('Customers')] ?? null);
        $this->assertArrayNotHasKey($name, $meta);
    }

    public function test_the_screen_hands_over_its_filters_to_print(): void
    {
        $screen = $this->props($this->actingAs($this->user())->post(
            route('result.aging.analysis', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']),
            $this->filters(['_token' => 'abc'])
        ));

        $this->assertSame(route('print.aging.analysis', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']), $screen['printUrl']);
        $this->assertSame($this->filters(), $screen['printParams']);
    }

    public function test_printing_needs_the_export_permission(): void
    {
        $this->actingAs($this->user(['customer_aging.view']))
            ->post(route('print.aging.analysis', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']), $this->filters())
            ->assertForbidden();
    }

    public function test_an_unknown_side_is_not_found(): void
    {
        $this->actingAs($this->user())
            ->post('/'.$this->company->id.'/aging-analysis/Partner/print', $this->filters())
            ->assertNotFound();
    }

    public function test_the_aging_screens_only_open_for_customer_or_supplier_invoices(): void
    {
        $user = $this->user();
        $base = '/'.$this->company->id;

        $this->actingAs($user)->get($base.'/aging-analysis/Partner')->assertNotFound();
        $this->actingAs($user)->post($base.'/aging-analysis/Partner', $this->filters())->assertNotFound();
        $this->actingAs($user)->get($base.'/get-customers-from-currencies/Partner')->assertNotFound();

        // The real kinds still open.
        $this->actingAs($user)->get($base.'/aging-analysis/CustomerInvoice')->assertOk();
    }
}
