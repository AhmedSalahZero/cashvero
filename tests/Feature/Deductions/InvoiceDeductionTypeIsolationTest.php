<?php

namespace Tests\Feature\Deductions;

use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\SupplierInvoice;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesInvoices;
use Tests\TestCase;

/**
 * Customer and supplier invoices count their ids apart, so a customer invoice and a supplier
 * invoice can have the same id, in one company or in two. invoice_deductions keeps the
 * deductions of both, told apart by invoice_type. Saving the deductions of one invoice replaces
 * its own rows only and leaves the other invoice's deductions alone.
 */
class InvoiceDeductionTypeIsolationTest extends TestCase
{
    use MakesInvoices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);
    }

    public function test_saving_a_supplier_invoice_keeps_the_deductions_of_another_companys_customer_invoice(): void
    {
        $this->checkSavingTheSupplierInvoiceKeepsTheCustomerDeductions($this->makeCompany(), $this->makeCompany());
    }

    public function test_saving_a_supplier_invoice_keeps_the_deductions_of_a_customer_invoice_of_the_same_company(): void
    {
        $company = $this->makeCompany();

        $this->checkSavingTheSupplierInvoiceKeepsTheCustomerDeductions($company, $company);
    }

    private function checkSavingTheSupplierInvoiceKeepsTheCustomerDeductions(Company $customerCompany, Company $supplierCompany): void
    {
        $sharedId = max((int) CustomerInvoice::max('id'), (int) SupplierInvoice::max('id')) + 1;

        $customerInvoice = $this->invoice($this->customer($customerCompany), ['id' => $sharedId, 'invoice_amount' => 10000, 'vat_amount' => 1400]);
        $this->deduct($customerInvoice, 500, $this->deductionType($customerCompany, ['name' => 'Retention']), '2020-02-01');
        $customerInvoice->refresh();
        $this->assertEqualsWithDelta(500, (float) $customerInvoice->total_deductions, 0.01);
        $this->assertEqualsWithDelta(10900, (float) $customerInvoice->net_balance, 0.01, '11,400 - 500');

        $supplierInvoice = $this->supplierInvoice($this->supplier($supplierCompany), ['id' => $sharedId, 'invoice_amount' => 5000, 'vat_amount' => 700]);
        $penalty = $this->deductionType($supplierCompany, ['name' => 'Late Delivery Penalty']);
        $this->deduct($supplierInvoice, 100, $penalty, '2020-02-01');

        $this->actingAs($this->makeUser(['supplier_balance.update'], $supplierCompany));
        $this->patch(route('update.invoice.deductions', ['company' => $supplierCompany->id, 'modelId' => $sharedId, 'modelType' => 'SupplierInvoice']), [
            'deductions' => [['deduction_id' => $penalty->id, 'date' => '2020-02-10', 'amount' => 200]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([200.0], $this->amountsOf('SupplierInvoice', $sharedId), 'the supplier invoice keeps only the new deduction: the old 100 is replaced');
        $this->assertEqualsWithDelta(200, (float) $supplierInvoice->fresh()->total_deductions, 0.01);

        $this->assertSame([500.0], $this->amountsOf('CustomerInvoice', $sharedId), 'the customer invoice with the same id keeps its deduction');
        $customerInvoice->refresh();
        $this->assertEqualsWithDelta(500, (float) $customerInvoice->total_deductions, 0.01);
        $this->assertEqualsWithDelta(10900, (float) $customerInvoice->net_balance, 0.01);
    }

    /** @return list<float> */
    private function amountsOf(string $invoiceType, int $invoiceId): array
    {
        return DB::table('invoice_deductions')->where('invoice_type', $invoiceType)->where('invoice_id', $invoiceId)
            ->orderBy('id')->pluck('amount')->map(fn ($amount) => (float) $amount)->all();
    }
}
