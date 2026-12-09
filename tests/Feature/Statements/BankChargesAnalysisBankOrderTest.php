<?php

namespace Tests\Feature\Statements;

use App\Models\Company;
use Database\Factories\BankFactory;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesBanks;
use Tests\TestCase;

/**
 * Bank Charges Analysis: the bank filter lists the banks A to Z, whatever
 * the case of the first letters ("AL Ahli" comes after "Abu Dhabi").
 */
class BankChargesAnalysisBankOrderTest extends TestCase
{
    use MakesBanks;

    public function test_the_bank_filter_ignores_letter_case(): void
    {
        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        /** @var Company $company */
        $company = $this->makeCompany();
        foreach (['AL Ahli Bank of Kuwait', 'Abu Dhabi Commercial Bank', 'Agricultural Bank of Egypt'] as $name) {
            $this->bank($company, ['bank_id' => BankFactory::new()->create(['view_name' => $name, 'name_en' => $name, 'name_ar' => $name])->id]);
        }
        $user = $this->makeUser(['report_bank_charges_analysis.view'], $company);

        $response = $this->actingAs($user)
            ->get(route('view.bank.charges.analysis.report', ['company' => $company->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Statements/BankChargesAnalysis/Index', false));

        $this->assertSame([
            'Abu Dhabi Commercial Bank',
            'Agricultural Bank of Egypt',
            'AL Ahli Bank of Kuwait',
        ], collect($response->viewData('page')['props']['banks'])->pluck('label')->all());
    }
}
