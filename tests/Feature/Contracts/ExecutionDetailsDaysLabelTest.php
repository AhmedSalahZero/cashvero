<?php

namespace Tests\Feature\Contracts;

use App\Models\Company;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * The days column of the Execution Details popup counts until the money
 * moves. On a customer contract the company collects it, on a supplier
 * contract the company pays it, so the column name follows the type.
 */
class ExecutionDetailsDaysLabelTest extends TestCase
{
    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        $this->company = $this->makeCompany();
        $this->user = $this->makeSuperAdmin($this->company);
    }

    public function test_a_supplier_contract_names_the_column_payment_days(): void
    {
        $this->actingAs($this->user)
            ->get(route('contracts.create', ['company' => $this->company->id, 'type' => 'Supplier']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Contracts/Form', false)
                ->where('collectionOrPaymentDaysText', 'Payment Days')
            );
    }

    public function test_a_customer_contract_keeps_the_column_collection_days(): void
    {
        $this->actingAs($this->user)
            ->get(route('contracts.create', ['company' => $this->company->id, 'type' => 'Customer']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Contracts/Form', false)
                ->where('collectionOrPaymentDaysText', 'Collection Days')
            );
    }
}
