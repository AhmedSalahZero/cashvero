<?php

namespace Tests\Feature\Printing;

use App\Models\Company;
use Inertia\Testing\AssertableInertia;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesInvoices;
use Tests\TestCase;

/**
 * * طباعة صفحة أرصدة العملاء / الموردين (Balances/Index.vue) .
 *
 * * الصفحة بتعرض 50 عميل في الصفحة ، و الطباعة بتطلع كل عملاء العملة
 * * المفتوحة (و اللي بيطابقوا البحث لو فيه بحث) ، مترتبين بالـ Net
 * * Balance من الكبير للصغير زي الشاشة .
 */
class BalancesPrintTest extends TestCase
{
    use MakesInvoices;

    private const CUSTOMERS = 55;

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

        // عميل n عليه فاتورة بـ n × 100 — أكبر رصيد هو آخر عميل اتعمل
        for ($n = 1; $n <= self::CUSTOMERS; $n++) {
            $customer = $this->customer($this->company, ['name' => sprintf('Customer %02d', $n)]);
            $this->invoice($customer, ['invoice_amount' => $n * 100, 'currency' => 'EGP']);
        }
        $this->invoice($this->customer($this->company, ['name' => 'Dollar Client']), ['invoice_amount' => 70, 'currency' => 'USD']);

        // شركة تانية
        $this->invoice($this->customer($this->makeCompany(), ['name' => 'Foreign Client']), ['invoice_amount' => 999999, 'currency' => 'EGP']);
    }

    private function user(array $permissions = ['customer_balance.view', 'customer_balance.export'])
    {
        return $this->makeUser($permissions, $this->company);
    }

    private function printUrl(array $query, string $modelType = 'CustomerInvoice'): string
    {
        return route('print.balances', ['company' => $this->company->id, 'modelType' => $modelType] + $query);
    }

    public function test_the_sheet_prints_every_customer_of_the_currency_highest_balance_first(): void
    {
        $this->actingAs($this->user())
            ->get($this->printUrl(['currency' => 'EGP']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Statements/Print', false)
                ->where('headings', ['#', 'Name', 'Currency', 'Invoices', 'Down Payments', 'Internal Settlements', 'Net Balance'])
                ->count('rows', self::CUSTOMERS)
                ->where('rows.0.Name', 'Customer 55')
                ->where('rows.0.Net Balance', 5500)
                ->where('rows.54.Name', 'Customer 01')
                ->where('rows', fn ($rows) => ! collect($rows)->pluck('Name')->contains('Foreign Client')
                    && ! collect($rows)->pluck('Name')->contains('Dollar Client'))
                // 100 + 200 + ... + 5,500
                ->where('totals.Net Balance', number_format(100 * self::CUSTOMERS * (self::CUSTOMERS + 1) / 2, 2))
                ->where('totals.Invoices', number_format(100 * self::CUSTOMERS * (self::CUSTOMERS + 1) / 2, 2))
                ->where('meta', fn ($meta) => collect($meta)->pluck('value')->contains('EGP'))
                ->etc());
    }

    public function test_a_search_prints_every_match_not_only_one_page(): void
    {
        $this->actingAs($this->user())
            ->get($this->printUrl(['currency' => 'EGP', 'search' => 'customer 1']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                // Customer 10 … 19
                ->count('rows', 10)
                ->where('rows.0.Name', 'Customer 19')
                ->where('meta', fn ($meta) => collect($meta)->pluck('value')->contains('customer 1'))
                ->etc());
    }

    public function test_the_main_currency_tab_prints_under_its_own_name(): void
    {
        $mainCurrency = $this->company->getMainFunctionalCurrency();

        $this->actingAs($this->user())
            ->get($this->printUrl(['currency' => 'main_currency']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rows.0.Currency', __('Main Currency').' ('.$mainCurrency.')')
                ->where('meta', fn ($meta) => collect($meta)->pluck('value')->contains(__('Main Currency').' ('.$mainCurrency.')'))
                ->etc());
    }

    public function test_a_currency_with_no_tab_is_no_data(): void
    {
        $this->actingAs($this->user())
            ->from(route('view.balances', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']))
            ->get($this->printUrl(['currency' => 'GBP']))
            ->assertRedirect()
            ->assertSessionHas('fail', __('No Data Found'));
    }

    public function test_the_page_hands_over_the_print_link(): void
    {
        $this->actingAs($this->user())
            ->get(route('view.balances', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('printUrl', route('print.balances', ['company' => $this->company->id, 'modelType' => 'CustomerInvoice']))
                ->etc());
    }

    public function test_printing_needs_the_export_permission(): void
    {
        $this->actingAs($this->user(['customer_balance.view']))
            ->get($this->printUrl(['currency' => 'EGP']))
            ->assertForbidden();
    }

    public function test_an_unknown_side_is_not_found(): void
    {
        $this->actingAs($this->user())
            ->get('/'.$this->company->id.'/customer-balances/Partner/print?currency=EGP')
            ->assertNotFound();
    }
}
