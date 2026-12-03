<?php

namespace Tests\Feature\Reports;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesBanks;
use Tests\TestCase;

/**
 * * الـ Consolidated Cash Flow لشركة عندها قسط قرض متأخر .
 *
 * * الخدمة كانت بتنادي getPastDueLoanSchedules() من غير العملة الوظيفية
 * * للشركة ، فتحويل القسط لعملة الشركة كان بيوصله null و التقرير كله بيقع
 * * و يرجع للفورم برسالة خطأ تقنية ، لأي شركة عندها قسط متأخر واحد .
 */
class ConsolidatedPastDueLoanTest extends TestCase
{
    use MakesBanks;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);
        $this->travelTo(\Carbon\Carbon::parse('2026-09-17 10:00:00'));
        $this->company = $this->makeCompany();
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    private function pastDueInstallment(string $currency, float $remaining): void
    {
        $loanId = (int) DB::table('medium_term_loans')->insertGetId([
            'company_id' => $this->company->id,
            'financial_institution_id' => $this->bank($this->company)->id,
            'currency' => $currency,
            'name' => 'Equipment Loan',
            'installment_payment_interval' => 'monthly',
        ]);
        DB::table('loan_schedules')->insert([
            'company_id' => $this->company->id,
            'medium_term_loan_id' => $loanId,
            'date' => '2026-08-01',
            'schedule_payment' => $remaining,
            'remaining' => $remaining,
            'status' => 'past_due',
        ]);
    }

    public function test_a_company_with_a_past_due_loan_installment_still_gets_its_report(): void
    {
        $this->pastDueInstallment('EGP', 5000);

        $response = $this->actingAs($this->makeUser(['consolidated_cash_flow_report.view'], $this->company))
            ->get(route('reports.consolidated-cash-flow.result', [
                'company' => $this->company->id,
                'start_date' => '09/01/2026',
                'end_date' => '10/31/2026',
                'report_interval' => 'monthly',
            ]));

        $this->assertNull(session('fail'), 'the report went back with: '.session('fail'));
        $response->assertOk();
        $this->assertSame('ConsolidatedCashFlowReport/Result', $response->viewData('page')['component']);
    }
}
