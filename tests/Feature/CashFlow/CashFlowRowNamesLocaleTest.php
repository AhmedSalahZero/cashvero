<?php

namespace Tests\Feature\CashFlow;

use App\Http\Controllers\CashFlowReportController;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Tests\Concerns\MakesInvoices;
use Tests\TestCase;

/**
 * * أسماء صفوف تقرير الـ Cash Flow لازم تبقى نفسها في العربي و الإنجليزي .
 *
 * * الصفحة (CashFlowReport/Result.vue) بتقارن بالأسماء الإنجليزي
 * * ('Total Cash Inflow' ، 'Net Cash (+/-)') ، و الهيكل الأولي للتقرير
 * * مكتوب بالإنجليزي . لو الصفوف اتبنت بـ __() في العربي ، فواتير العملاء
 * * كانت بتطلع في صف عربي جديد بعد "إجمالي التدفق النقدي الداخل" ، و صف
 * * "Customers Invoices" يفضل أصفار . الترجمة بقت في العرض بس .
 */
class CashFlowRowNamesLocaleTest extends TestCase
{
    use MakesInvoices;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(\Carbon\Carbon::parse('2026-09-17 10:00:00'));
        $this->company = $this->makeCompany();
        $this->user = $this->makeUser([], $this->company);

        $customer = $this->customer($this->company);
        $this->invoice($customer, [
            'invoice_amount' => 1000,
            'vat_amount' => 0,
            'currency' => 'EGP',
            'invoice_date' => '2026-09-01',
            'invoice_due_date' => '2026-09-24',
        ]);
    }

    protected function tearDown(): void
    {
        app()->setLocale('en');
        $this->travelBack();

        parent::tearDown();
    }

    private function report(string $locale): array
    {
        app()->setLocale($locale);
        $request = Request::create('/x', 'GET', [
            'start_date' => '2026-09-01',
            'end_date' => '2026-10-31',
            'report_interval' => 'monthly',
            'currency' => 'EGP',
        ]);
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $this->user);
        $this->app->instance('request', $request);
        auth()->setUser($this->user);

        return (new CashFlowReportController)->result($this->company, $request, true, null, -1)['result'];
    }

    public function test_the_rows_keep_their_english_names_when_the_screen_is_arabic(): void
    {
        $english = $this->report('en');
        $arabic = $this->report('ar');

        $this->assertNotSame('Customers Invoices', __('Customers Invoices'), 'the Arabic translation must exist for the test to mean anything');
        $this->assertSame(array_keys($english['customers']), array_keys($arabic['customers']));
        $this->assertSame(array_keys($english['cash_expenses']), array_keys($arabic['cash_expenses']));
        $this->assertEquals(1000, array_sum($arabic['customers']['Customers Invoices']['total'] ?? []));
        $this->assertEquals(
            $english['cash_expenses']['Accumulated Net Cash (+/-)']['total'],
            $arabic['cash_expenses']['Accumulated Net Cash (+/-)']['total'] ?? null,
        );
    }

    public function test_the_forecast_dashboard_charts_the_same_cash_in_arabic(): void
    {
        $this->withoutMiddleware([
            \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
            \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
        ]);
        $user = $this->makeUser(['dashboard_forecast.view'], $this->company);
        $chart = function (string $locale) use ($user) {
            app()->setLocale($locale);
            $props = $this->actingAs($user)
                ->get(route('view.customer.invoice.dashboard.forecast', [
                    'company' => $this->company->id,
                    'start_date' => '2026-09-01',
                    'end_date' => '2026-10-31',
                    'report_interval' => 'monthly',
                ]))
                ->assertOk()->viewData('page')['props'];

            return array_sum(array_column($props['cashFlowReport'][$props['currencyName']]['total_cash_in_out_flow'], 'cash_in'));
        };

        $this->assertEquals(1000, $chart('en'));
        $this->assertEquals(1000, $chart('ar'));
    }
}
