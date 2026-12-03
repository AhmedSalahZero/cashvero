<?php

namespace Tests\Feature\Printing;

use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\Partner;
use App\Models\SupplierInvoice;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesInvoices;
use Tests\TestCase;

/**
 * * طباعة مؤشر كفاءة التحصيل / السداد (CollectionEffectiveness/Result.vue) .
 *
 * * الصفحة بتوصل بـ POST ، فالطباعة POST بنفس الفلاتر . و نوع التقرير
 * * (تحصيل ولا سداد) بييجي من الـ route نفسه ، علشان صلاحية كل route تحمي
 * * التقرير بتاعها .
 */
class EffectivenessPrintTest extends TestCase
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
        $this->customer = $this->customer($this->company, ['name' => 'Delta Foods']);
        // The statement reads what was collected off the invoice itself
        // (HasBalances::appendBalances), so 400 of 1,600 → 25 %.
        $this->invoice($this->customer, ['invoice_date' => '2026-02-01', 'invoice_due_date' => '2026-03-01', 'invoice_amount' => 1000, 'currency' => 'EGP', 'excel_collected_amount' => 400]);
        $this->invoice($this->customer, ['invoice_date' => '2026-04-01', 'invoice_due_date' => '2026-05-01', 'invoice_amount' => 600, 'currency' => 'EGP']);
    }

    private function filters(array $overrides = []): array
    {
        return array_merge([
            'model_type' => 'CustomerInvoice',
            'report_type' => 'whole_interval',
            'start_date' => '2026-01-01',
            'end_date' => '2026-06-30',
            'currency' => 'EGP',
            'clients' => ['Delta Foods'],
        ], $overrides);
    }

    private function props($response): array
    {
        return $response->assertOk()->viewData('page')['props'];
    }

    private function user(array $permissions = ['collection_effectiveness.view'])
    {
        return $this->makeUser($permissions, $this->company);
    }

    public function test_the_sheet_prints_the_same_percentages_as_the_screen(): void
    {
        $user = $this->user();
        $screen = $this->props($this->actingAs($user)->post(route('result.collections.effectiveness.index', ['company' => $this->company->id]), $this->filters()));
        $sheet = $this->props($this->actingAs($user)->post(route('print.collections.effectiveness.index', ['company' => $this->company->id]), $this->filters()));

        $this->assertSame('Statements/Print', $this->actingAs($user)->post(route('print.collections.effectiveness.index', ['company' => $this->company->id]), $this->filters())->viewData('page')['component']);
        $this->assertCount(1, $screen['rows']);

        $header = $screen['tableHeaders'][0];
        $this->assertEqualsWithDelta(25.0, $screen['rows'][0]['values'][$header], 0.001);
        $printedHeader = str_replace('/', ' → ', $header);
        $section = $sheet['sections'][0];

        $this->assertSame(['#', $screen['customerOrSupplierNameText'], $printedHeader], $section['headings']);
        $this->assertSame('Delta Foods', $section['rows'][0][$screen['customerOrSupplierNameText']]);
        $this->assertSame(number_format($screen['rows'][0]['values'][$header], 2).' %', $section['rows'][0][$printedHeader]);
        $this->assertSame(number_format($screen['allCompanyRow']['values'][$header], 2).' %', $section['totals'][$printedHeader]);
        $this->assertSame(__('All Company'), $section['totals'][$screen['customerOrSupplierNameText']]);
        $this->assertSame($screen['reportName'], $sheet['title']);
    }

    public function test_the_screen_hands_over_the_filters_to_print_without_the_token(): void
    {
        $screen = $this->props($this->actingAs($this->user())->post(
            route('result.collections.effectiveness.index', ['company' => $this->company->id]),
            $this->filters(['_token' => 'abc'])
        ));

        $this->assertSame(route('print.collections.effectiveness.index', ['company' => $this->company->id]), $screen['printUrl']);
        $this->assertSame($this->filters(), $screen['printParams']);
    }

    public function test_a_monthly_report_prints_a_column_per_month_and_the_total(): void
    {
        $sheet = $this->props($this->actingAs($this->user())->post(
            route('print.collections.effectiveness.index', ['company' => $this->company->id]),
            $this->filters(['report_type' => 'monthly'])
        ));

        $headings = $sheet['sections'][0]['headings'];
        $this->assertCount(2 + 6 + 1, $headings, '#, name, Jan … Jun, Total');
        $this->assertSame(__('Total'), end($headings));
    }

    public function test_the_total_column_is_named_in_the_language_of_the_sheet(): void
    {
        app()->setLocale('ar');
        $user = $this->user();

        $screen = $this->props($this->actingAs($user)->post(route('result.collections.effectiveness.index', ['company' => $this->company->id]), $this->filters(['report_type' => 'monthly'])));
        $sheet = $this->props($this->actingAs($user)->post(route('print.collections.effectiveness.index', ['company' => $this->company->id]), $this->filters(['report_type' => 'monthly'])));

        $section = $sheet['sections'][0];
        $this->assertSame('الإجمالي', end($section['headings']));
        $this->assertSame(number_format($screen['rows'][0]['total'], 2).' %', $section['rows'][0]['الإجمالي']);
        $this->assertSame(number_format($screen['allCompanyRow']['total'], 2).' %', $section['totals']['الإجمالي']);
    }

    public function test_the_collection_route_prints_collections_whatever_the_form_says(): void
    {
        $sheet = $this->props($this->actingAs($this->user())->post(
            route('print.collections.effectiveness.index', ['company' => $this->company->id]),
            $this->filters(['model_type' => 'SupplierInvoice'])
        ));

        $this->assertSame((new CustomerInvoice)->getEffectivenessText(), $sheet['title']);
        $this->assertNotSame((new SupplierInvoice)->getEffectivenessText(), $sheet['title']);
    }

    public function test_the_collection_screen_shows_collections_whatever_the_form_says(): void
    {
        // A user allowed only the collection report posts model_type=SupplierInvoice to its route.
        $screen = $this->props($this->actingAs($this->user())->post(
            route('result.collections.effectiveness.index', ['company' => $this->company->id]),
            $this->filters(['model_type' => 'SupplierInvoice'])
        ));

        $this->assertSame((new CustomerInvoice)->getEffectivenessText(), $screen['reportName']);
        $this->assertSame(route('print.collections.effectiveness.index', ['company' => $this->company->id]), $screen['printUrl']);
    }

    public function test_a_report_without_clients_goes_back_with_a_message_not_an_error_page(): void
    {
        foreach (['result.collections.effectiveness.index', 'print.collections.effectiveness.index'] as $route) {
            $this->actingAs($this->user())
                ->from(route('view.collections.effectiveness.index', ['company' => $this->company->id]))
                ->post(route($route, ['company' => $this->company->id]), array_diff_key($this->filters(), ['clients' => true]))
                ->assertRedirect(route('view.collections.effectiveness.index', ['company' => $this->company->id]))
                ->assertSessionHasErrors('clients');
        }
    }

    public function test_each_side_needs_its_own_permission(): void
    {
        $this->actingAs($this->user(['payment_effectiveness.view']))
            ->post(route('print.collections.effectiveness.index', ['company' => $this->company->id]), $this->filters())
            ->assertForbidden();

        $this->actingAs($this->user(['collection_effectiveness.view']))
            ->post(route('print.payments.effectiveness.index', ['company' => $this->company->id]), $this->filters(['model_type' => 'SupplierInvoice']))
            ->assertForbidden();
    }
}
