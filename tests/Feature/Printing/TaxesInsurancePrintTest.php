<?php

namespace Tests\Feature\Printing;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * * طباعة كشف الضرايب و التأمينات (Statements/TaxesInsurance/Index.vue) .
 *
 * * نفس صفوف الشاشة بالفلاتر اللي اتطبقت . و الإجمالي بيتحسب لكل عملة
 * * لوحدها : مبلغ بالجنيه و مبلغ بالدولار مايتجمعوش في رقم واحد .
 */
class TaxesInsurancePrintTest extends TestCase
{
    private Company $company;

    private int $taxAuthority;

    private int $insurance;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        $this->company = $this->makeCompany();
        $this->taxAuthority = $this->partner($this->company, 'Tax Authority');
        $this->insurance = $this->partner($this->company, 'Social Insurance');

        $this->payment($this->company, $this->taxAuthority, 'EGP', '2026-01-10', 1000);
        $this->payment($this->company, $this->taxAuthority, 'EGP', '2026-02-10', 250);
        $this->payment($this->company, $this->insurance, 'USD', '2026-03-10', 40);
        $this->payment($this->company, $this->insurance, 'EGP', '2025-12-10', 7000); // قبل الفترة

        // شركة تانية
        $other = $this->makeCompany();
        $this->payment($other, $this->partner($other, 'Other Tax'), 'EGP', '2026-01-15', 999);
    }

    private function partner(Company $company, string $name): int
    {
        return (int) DB::table('partners')->insertGetId(['company_id' => $company->id, 'name' => $name, 'is_tax' => 1]);
    }

    private function payment(Company $company, int $partnerId, string $currency, string $date, float $amount): void
    {
        DB::table('tax_statements')->insert([
            'company_id' => $company->id,
            'partner_id' => $partnerId,
            'currency_name' => $currency,
            'date' => $date,
            'full_date' => $date.' 00:00:00',
            'debit' => 0,
            'credit' => $amount,
            'comment_en' => 'payment',
        ]);
    }

    private function filters(array $overrides = []): array
    {
        return ['company' => $this->company->id, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'] + $overrides;
    }

    public function test_the_sheet_prints_the_payments_of_the_applied_filters(): void
    {
        $this->actingAs($this->makeUser(['report_taxes_insurance.view', 'report_taxes_insurance.export'], $this->company))
            ->get(route('print.taxes.insurance.statement', $this->filters(['currency' => 'EGP'])))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Statements/Print', false)
                ->where('headings', ['#', 'Date', 'Currency', 'Paid To', 'Amount', 'Accumulated Amount', 'Comment'])
                ->count('rows', 2)
                ->where('rows.0.Paid To', 'Tax Authority')
                ->where('rows.1.Accumulated Amount', 1250)
                ->where('totals.Amount', '1,250.00')
                ->etc());
    }

    public function test_all_currencies_print_one_total_per_currency_and_no_mixed_sum(): void
    {
        $this->actingAs($this->makeUser(['report_taxes_insurance.view', 'report_taxes_insurance.export'], $this->company))
            ->get(route('print.taxes.insurance.statement', $this->filters()))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->count('rows', 3)
                ->where('totals', null)
                ->where('meta', function ($meta) {
                    $values = collect($meta)->pluck('value', 'label');

                    return $values->get(__('Total Paid').' (EGP)') === '1,250.00'
                        && $values->get(__('Total Paid').' (USD)') === '40.00';
                })
                ->etc());
    }

    public function test_the_screen_shows_one_total_per_currency_and_no_mixed_sum(): void
    {
        // 1,250 EGP and 40 USD are two totals, not 1,290 of anything.
        $this->actingAs($this->makeUser(['report_taxes_insurance.view'], $this->company))
            ->get(route('result.taxes.insurance.statement', $this->filters()))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('totalsByCurrency', ['EGP' => 1250, 'USD' => 40])
                ->missing('totalAmount')
                ->etc());
    }

    public function test_the_screen_hands_over_a_print_link_with_the_applied_filters(): void
    {
        $this->actingAs($this->makeUser(['report_taxes_insurance.view', 'report_taxes_insurance.export'], $this->company))
            ->get(route('result.taxes.insurance.statement', $this->filters(['currency' => 'EGP', 'partner_id' => [$this->taxAuthority]])))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('urls.print', function (string $url) {
                    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

                    return str_starts_with($url, route('print.taxes.insurance.statement', ['company' => $this->company->id]))
                        && $query == ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'currency' => 'EGP', 'partner_id' => [(string) $this->taxAuthority]];
                })
                ->etc());
    }

    public function test_printing_needs_the_export_permission(): void
    {
        $this->actingAs($this->makeUser(['report_taxes_insurance.view'], $this->company))
            ->get(route('print.taxes.insurance.statement', $this->filters()))
            ->assertForbidden();
    }
}
