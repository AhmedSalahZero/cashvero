<?php

namespace Tests\Feature\InvoiceUpload;

use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\CustomizedFieldsExportation;
use App\Models\DueDateHistory;
use App\Models\Partner;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesInvoices;
use Tests\TestCase;

/**
 * An invoice always has a real invoice date and a real due date, whichever
 * screen or file it came from. A due date nobody gave is invoice date + days.
 */
class InvoiceDueDateTest extends TestCase
{
    use MakesInvoices;

    private Company $company;

    private Partner $customer;

    private Partner $supplier;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        $this->company = $this->makeCompany(['opening_balance_date' => '2026-01-01']);
        $this->user = $this->makeSuperAdmin($this->company);
        $this->customer = $this->customer($this->company, ['name' => 'Due Customer']);
        $this->supplier = $this->supplier($this->company, ['name' => 'Due Supplier']);
        $this->actingAs($this->user);
        $this->template('CustomerInvoice', ['customer_name', 'invoice_number', 'invoice_date', 'currency', 'exchange_rate', 'invoice_amount']);
        $this->template('SupplierInvoice', ['supplier_name', 'invoice_number', 'invoice_date', 'currency', 'exchange_rate', 'invoice_amount']);
    }

    private function template(string $modelName, array $fields): void
    {
        CustomizedFieldsExportation::updateOrCreate(
            ['company_id' => $this->company->id, 'model_name' => $modelName],
            ['fields' => $fields]
        );
    }

    public static function models(): array
    {
        return ['customer' => ['CustomerInvoice', 'expected_collection_days'], 'supplier' => ['SupplierInvoice', 'contracted_payment_days']];
    }

    public static function badDates(): array
    {
        $cases = [];
        foreach (self::models() as $side => [$model]) {
            foreach (['0006-07-04', '2026-02-31', '2150-01-01', '1999-12-31', 'abc'] as $date) {
                $cases["$side $date"] = [$model, $date];
            }
        }

        return $cases;
    }

    private function payload(string $modelName, array $overrides = []): array
    {
        return $overrides + [
            $modelName === 'CustomerInvoice' ? 'customer_id' : 'supplier_id' => $modelName === 'CustomerInvoice' ? $this->customer->id : $this->supplier->id,
            'invoice_number' => 'DUE-1', 'invoice_date' => '2026-06-30', 'currency' => 'EGP',
            'exchange_rate' => 1, 'invoice_amount' => 1000,
        ];
    }

    private function store(string $modelName, array $overrides = [])
    {
        return $this->post(route('admin.store.analysis', ['company' => $this->company->id, 'model' => $modelName]), $this->payload($modelName, $overrides));
    }

    private function edit(string $modelName, $invoice, array $overrides = [])
    {
        return $this->post(route('admin.update.analysis', ['company' => $this->company->id, 'model' => $modelName, 'modelId' => $invoice->id]),
            $this->payload($modelName, $overrides));
    }

    private function row(string $modelName, string $number = 'DUE-1')
    {
        return ('App\\Models\\'.$modelName)::where('company_id', $this->company->id)->where('invoice_number', $number)->first();
    }

    private function make(string $modelName, array $overrides = [])
    {
        $overrides += ['invoice_number' => 'DUE-1', 'invoice_date' => '2026-06-30', 'invoice_due_date' => '2026-08-15'];

        return $modelName === 'CustomerInvoice' ? $this->invoice($this->customer, $overrides) : $this->supplierInvoice($this->supplier, $overrides);
    }

    // ── the form ────────────────────────────────────────────────

    #[DataProvider('models')]
    public function test_create_keeps_the_chosen_due_date(string $modelName, string $days): void
    {
        $this->store($modelName, ['invoice_due_date' => '2026-08-15', $days => 30])->assertSessionHasNoErrors();

        $this->assertSame('2026-08-15', $this->row($modelName)->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_create_without_a_due_date_adds_the_days(string $modelName, string $days): void
    {
        $this->store($modelName, ['invoice_due_date' => '', $days => 30])->assertSessionHasNoErrors();

        $this->assertSame('2026-07-30', $this->row($modelName)->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_create_without_days_either_uses_the_invoice_date(string $modelName, string $days): void
    {
        $this->store($modelName)->assertSessionHasNoErrors();

        $this->assertSame('2026-06-30', $this->row($modelName)->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_create_without_an_invoice_date_is_refused_even_with_a_due_date(string $modelName): void
    {
        $this->store($modelName, ['invoice_date' => '', 'invoice_due_date' => '2026-08-15'])->assertSessionHasErrors('invoice_date');

        $this->assertNull($this->row($modelName));
    }

    #[DataProvider('badDates')]
    public function test_create_refuses_a_bad_date(string $modelName, string $date): void
    {
        $this->store($modelName, ['invoice_due_date' => $date])->assertSessionHasErrors('invoice_due_date');
        $this->store($modelName, ['invoice_date' => $date, 'invoice_due_date' => '2026-08-15'])->assertSessionHasErrors('invoice_date');

        $this->assertNull($this->row($modelName));
    }

    public function test_the_first_and_last_allowed_days_are_accepted(): void
    {
        $this->store('CustomerInvoice', ['invoice_date' => '2000-01-01', 'invoice_due_date' => '2100-12-31'])->assertSessionHasNoErrors();

        $this->assertSame('2100-12-31', $this->row('CustomerInvoice')->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_unusable_days_are_refused_only_when_they_are_needed(string $modelName, string $days): void
    {
        $this->store($modelName, [$days => '46367'])->assertSessionHasErrors($days);
        $this->assertNull($this->row($modelName));

        $this->store($modelName, [$days => '46367', 'invoice_due_date' => '2026-08-15'])->assertSessionHasNoErrors();
        $this->assertSame('2026-08-15', $this->row($modelName)->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_clearing_the_due_date_on_edit_works_it_out_again(string $modelName, string $days): void
    {
        $invoice = $this->make($modelName);

        $this->edit($modelName, $invoice, ['invoice_due_date' => '', $days => 10])->assertSessionHasNoErrors();

        $this->assertSame('2026-07-10', $invoice->fresh()->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_edit_refuses_bad_or_missing_dates(string $modelName): void
    {
        $invoice = $this->make($modelName);

        $this->edit($modelName, $invoice, ['invoice_due_date' => '0006-07-04'])->assertSessionHasErrors('invoice_due_date');
        $this->edit($modelName, $invoice, ['invoice_date' => ''])->assertSessionHasErrors('invoice_date');

        $this->assertSame('2026-06-30', $invoice->fresh()->invoice_date);
        $this->assertSame('2026-08-15', $invoice->fresh()->invoice_due_date);
    }

    public function test_editing_an_invoice_with_odd_old_days_leaves_its_due_date(): void
    {
        $invoice = $this->make('CustomerInvoice', ['expected_collection_days' => '46367']);

        $this->edit('CustomerInvoice', $invoice, ['invoice_due_date' => '2026-08-15', 'expected_collection_days' => '46367', 'invoice_amount' => 2000])
            ->assertSessionHasNoErrors();

        $this->assertSame('2026-08-15', $invoice->fresh()->invoice_due_date);
        $this->assertEquals(2000, $invoice->fresh()->invoice_amount);
    }

    private function formFields(string $modelName, $invoice = null): \Illuminate\Support\Collection
    {
        $route = $invoice
            ? route('edit.sales.form', ['company' => $this->company->id, 'model' => $modelName, 'modelId' => $invoice->id])
            : route('create.sales.form', ['company' => $this->company->id, 'model' => $modelName]);

        return collect($this->get($route)->assertOk()->original->getData()['page']['props']['fields']);
    }

    #[DataProvider('models')]
    public function test_the_form_always_offers_the_dates_and_the_days(string $modelName, string $days): void
    {
        $this->template($modelName, ['invoice_number']);
        $fields = $this->formFields($modelName)->keyBy('field');

        $this->assertSame('date', $fields['invoice_date']['type']);
        $this->assertSame('date', $fields['invoice_due_date']['type']);
        $this->assertSame('2000-01-01', $fields['invoice_due_date']['min']);
        $this->assertSame('2100-12-31', $fields['invoice_due_date']['max']);
        $this->assertSame('number', $fields[$days]['type']);
        $this->assertSame(0, $fields[$days]['value']);

        $this->template($modelName, ['invoice_number', 'invoice_date', 'invoice_due_date', $days]);
        foreach (['invoice_date', 'invoice_due_date', $days] as $name) {
            $this->assertCount(1, $this->formFields($modelName)->where('field', $name));
        }
    }

    #[DataProvider('models')]
    public function test_the_edit_form_shows_the_stored_days(string $modelName, string $days): void
    {
        $invoice = $this->make($modelName, [$days => null]);
        $this->assertNull($this->formFields($modelName, $invoice)->keyBy('field')[$days]['value']);

        $invoice->update([$days => '10 days']);
        $this->assertSame(10, $this->formFields($modelName, $invoice)->keyBy('field')[$days]['value']);
    }

    // ── upload ──────────────────────────────────────────────────

    private function upload(string $modelName, array $rows, string $format = 'Y-m-d')
    {
        $csv = implode("\n", array_map(fn ($r) => implode(',', $r), $rows));

        return $this->post(route('salesGatheringImport', ['company' => $this->company->id, 'model' => $modelName]), [
            'excel_file' => UploadedFile::fake()->createWithContent('invoices.csv', $csv),
            'format' => $format,
        ]);
    }

    private function saveUpload(string $modelName): void
    {
        $this->post(route('salesGatheringTest.insertToMainTable', ['company' => $this->company->id, 'modelName' => $modelName]))->assertRedirect();
    }

    private function failures(string $modelName): array
    {
        return Cache::get(generateCacheKeyForValidationRow($this->company->id, $modelName), []);
    }

    private function headers(string $modelName, array $extra = []): array
    {
        return array_merge([$modelName === 'CustomerInvoice' ? 'Customer Name' : 'Supplier Name', 'Invoice Number', 'Invoice Date', 'Currency', 'Exchange Rate', 'Invoice Amount'], $extra);
    }

    private function line(string $modelName, string $number, string $date, array $extra = []): array
    {
        return array_merge([$modelName === 'CustomerInvoice' ? 'Due Customer' : 'Due Supplier', $number, $date, 'EGP', '1', '1000'], $extra);
    }

    #[DataProvider('models')]
    public function test_a_file_without_the_column_gets_the_invoice_date(string $modelName): void
    {
        $this->upload($modelName, [$this->headers($modelName), $this->line($modelName, 'DUE-1', '2026-06-30')]);
        $this->saveUpload($modelName);

        $this->assertSame('2026-06-30', $this->row($modelName)?->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_every_row_is_filled_and_a_column_outside_the_template_is_still_read(string $modelName, string $days): void
    {
        $label = $days === 'expected_collection_days' ? 'Expected Collection Days' : 'Contracted Payment Days';
        $this->upload($modelName, [
            $this->headers($modelName, [$label, 'Invoice Due Date']),
            $this->line($modelName, 'DUE-1', '2026-06-30', ['30', '']),
            $this->line($modelName, 'DUE-2', '2026-06-30', ['30', '2026-09-01']),
            $this->line($modelName, 'DUE-3', '2026-12-31', ['1', '']),
        ]);
        $this->assertSame([], $this->failures($modelName));
        $this->saveUpload($modelName);

        $this->assertSame('2026-07-30', $this->row($modelName, 'DUE-1')?->invoice_due_date);
        $this->assertSame('2026-09-01', $this->row($modelName, 'DUE-2')->invoice_due_date);
        $this->assertSame('2027-01-01', $this->row($modelName, 'DUE-3')->invoice_due_date);
    }

    public static function badUploads(): array
    {
        return [
            'short year' => ['04-07-06', 'Invoice Due Date'],
            'overflow' => ['45-13-2026', 'Invoice Due Date'],
            'unreadable' => ['soon', 'Invoice Due Date'],
        ];
    }

    #[DataProvider('badUploads')]
    public function test_a_bad_due_date_in_the_file_is_refused_and_shown(string $value, string $header): void
    {
        $this->template('CustomerInvoice', ['customer_name', 'invoice_number', 'invoice_date', 'invoice_due_date', 'currency']);
        $this->upload('CustomerInvoice', [$this->headers('CustomerInvoice', ['Invoice Due Date']), $this->line('CustomerInvoice', 'DUE-1', '30-06-2026', [$value])], 'd-m-Y');

        $cells = collect($this->failedCells('CustomerInvoice'))->where('failed', true);
        $this->assertSame([$value], $cells->pluck('value')->all());
        $this->saveUpload('CustomerInvoice');
        $this->assertNull($this->row('CustomerInvoice'));
    }

    /** The failed page lists template columns only, so the reason must land on one of them. */
    public function test_a_file_row_without_an_invoice_date_is_refused_and_shown(): void
    {
        $this->template('CustomerInvoice', ['customer_name', 'invoice_number']);
        $this->upload('CustomerInvoice', [['Customer Name', 'Invoice Number', 'Invoice Due Date'], ['Due Customer', 'DUE-1', '2026-08-15']]);

        $this->assertCount(1, collect($this->failedCells('CustomerInvoice'))->where('failed', true));
        $this->saveUpload('CustomerInvoice');
        $this->assertNull($this->row('CustomerInvoice'));
    }

    public function test_days_that_cannot_be_used_are_refused_when_the_due_date_is_blank(): void
    {
        $this->upload('CustomerInvoice', [$this->headers('CustomerInvoice', ['Expected Collection Days', 'Invoice Due Date']), $this->line('CustomerInvoice', 'DUE-1', '2026-06-30', ['46367', ''])]);

        $this->assertCount(1, collect($this->failedCells('CustomerInvoice'))->where('failed', true));
    }

    public function test_a_note_line_at_the_end_of_the_file_is_still_skipped(): void
    {
        $import = new \App\Imports\ImportData($this->company->id, 'Y-m-d', 'SalesGatheringTest', ['customer_name' => 'Customer Name', 'invoice_number' => 'Invoice Number', 'invoice_date' => 'Invoice Date'], 1, 1, 'CustomerInvoice');
        $data = $import->dataCustomizationImport(['Customer Name' => null, 'Notes' => 'end of list'], 3);

        $this->assertArrayNotHasKey('validations', $data);
        $this->assertTrue(isMappedImportRowEmpty($data));
    }

    private function failedCells(string $modelName): array
    {
        $rows = $this->get(route('last.upload.failed', ['company' => $this->company->id, 'model' => $modelName]))
            ->assertOk()->original->getData()['page']['props']['rows'];

        return collect($rows)->flatMap(fn ($row) => $row['cells'])->all();
    }

    public function test_the_row_editor_before_saving_checks_the_dates(): void
    {
        $this->upload('CustomerInvoice', [$this->headers('CustomerInvoice'), $this->line('CustomerInvoice', 'DUE-1', '2026-06-30')]);
        $key = DB::table('caching_company')->where('company_id', $this->company->id)->value('key_name');
        $id = Cache::get($key)[0]['id'];
        $params = ['company' => $this->company->id, 'model' => 'CustomerInvoice', 'rowId' => $id];

        $fields = collect($this->get(route('salesGatheringTest.editCachedRow', $params))->assertOk()->original->getData()['page']['props']['fields'])->pluck('field');
        $this->assertContains('invoice_due_date', $fields);
        $this->assertContains('expected_collection_days', $fields);

        $update = fn (array $data) => $this->put(route('salesGatheringTest.updateCachedRow', $params), $data);
        $update(['invoice_date' => ''])->assertSessionHasErrors('invoice_date');
        $update(['invoice_due_date' => '0006-07-04'])->assertSessionHasErrors('invoice_due_date');
        $update(['invoice_date' => '2026-06-30', 'invoice_due_date' => '', 'expected_collection_days' => '5'])->assertSessionHasNoErrors();

        $this->saveUpload('CustomerInvoice');
        $this->assertSame('2026-07-05', $this->row('CustomerInvoice')->invoice_due_date);
    }

    // ── a due date is never before the invoice date ─────────────

    #[DataProvider('models')]
    public function test_create_refuses_a_due_date_before_the_invoice_date(string $modelName): void
    {
        $this->store($modelName, ['invoice_due_date' => '2026-06-29'])->assertSessionHasErrors('invoice_due_date');
        $this->assertNull($this->row($modelName));

        $this->store($modelName, ['invoice_due_date' => '2026-06-30'])->assertSessionHasNoErrors();
        $this->assertSame('2026-06-30', $this->row($modelName)->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_edit_refuses_a_due_date_before_the_invoice_date(string $modelName): void
    {
        $invoice = $this->make($modelName);

        $this->edit($modelName, $invoice, ['invoice_due_date' => '2026-06-29'])->assertSessionHasErrors('invoice_due_date');
        // moving the invoice date past the stored due date is the same mistake
        $this->edit($modelName, $invoice, ['invoice_date' => '2026-09-01'])->assertSessionHasErrors('invoice_due_date');

        $this->assertSame(['2026-06-30', '2026-08-15'], [$invoice->fresh()->invoice_date, $invoice->fresh()->invoice_due_date]);
    }

    public static function exempt(): array
    {
        return [
            'customer opening balance' => ['CustomerInvoice', 'opening_balance_id'], 'supplier opening balance' => ['SupplierInvoice', 'opening_balance_id'],
            'customer odoo' => ['CustomerInvoice', 'odoo_id'], 'supplier odoo' => ['SupplierInvoice', 'odoo_id'],
        ];
    }

    /** They hold an invoice date that is not the invoice's own (opening day), or Odoo's. */
    #[DataProvider('exempt')]
    public function test_opening_balance_and_odoo_invoices_may_be_due_earlier(string $modelName, string $column): void
    {
        $invoice = $this->make($modelName, [$column => 5]);

        $this->edit($modelName, $invoice, ['invoice_due_date' => '2026-01-01'])->assertSessionHasNoErrors();
        $this->assertSame('2026-01-01', $invoice->fresh()->invoice_due_date);

        $this->post(route('store.adjust.due.dates', ['company' => $this->company->id, 'modelId' => $invoice->id, 'modelType' => $modelName]), ['due_date' => '02/02/2026'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-02-02', $invoice->fresh()->invoice_due_date);
    }

    /** The flag comes from the stored invoice, so it cannot be posted. */
    public function test_the_exemption_cannot_be_posted(): void
    {
        $this->store('CustomerInvoice', ['invoice_due_date' => '2026-01-01', 'opening_balance_id' => 5])->assertSessionHasErrors('invoice_due_date');

        $invoice = $this->make('CustomerInvoice');
        $this->edit('CustomerInvoice', $invoice, ['invoice_due_date' => '2026-01-01', 'opening_balance_id' => 5])->assertSessionHasErrors('invoice_due_date');
    }

    #[DataProvider('models')]
    public function test_adjusting_refuses_a_due_date_before_the_invoice_date(string $modelName): void
    {
        $invoice = $this->make($modelName);
        $params = ['company' => $this->company->id, 'modelId' => $invoice->id, 'modelType' => $modelName];

        $this->post(route('store.adjust.due.dates', $params), ['due_date' => '06/29/2026'])->assertSessionHasErrors('due_date');
        $this->assertSame(0, DueDateHistory::count());

        $this->post(route('store.adjust.due.dates', $params), ['due_date' => '09/20/2026'])->assertSessionHasNoErrors();
        $history = DueDateHistory::latest('id')->first();
        $this->patch(route('update.adjust.due.dates', $params + ['dueDateHistory' => $history->id]), ['due_date' => '06/29/2026'])->assertSessionHasErrors('due_date');
        $this->assertSame('2026-09-20', $invoice->fresh()->invoice_due_date);
    }

    public function test_a_file_row_due_before_its_invoice_date_is_refused_and_shown(): void
    {
        $this->template('CustomerInvoice', ['customer_name', 'invoice_number', 'invoice_date', 'invoice_due_date']);
        $this->upload('CustomerInvoice', [$this->headers('CustomerInvoice', ['Invoice Due Date']),
            $this->line('CustomerInvoice', 'DUE-1', '2026-06-30', ['2026-06-30']), $this->line('CustomerInvoice', 'DUE-2', '2026-09-11', ['2025-11-11'])]);

        $this->assertSame(['2025-11-11'], collect($this->failedCells('CustomerInvoice'))->where('failed', true)->pluck('value')->all());
        $this->saveUpload('CustomerInvoice');
        $this->assertNull($this->row('CustomerInvoice', 'DUE-2'));
    }

    public function test_the_form_is_told_when_the_order_does_not_apply(): void
    {
        $props = fn ($invoice) => $this->get(route('edit.sales.form', ['company' => $this->company->id, 'model' => 'CustomerInvoice', 'modelId' => $invoice->id]))
            ->original->getData()['page']['props']['allowDueBeforeInvoiceDate'];

        $this->assertFalse($props($this->make('CustomerInvoice')));
        $this->assertTrue($props($this->make('CustomerInvoice', ['invoice_number' => 'DUE-2', 'opening_balance_id' => 5])));
    }

    // ── an invoice number is entered once ───────────────────────

    #[DataProvider('models')]
    public function test_create_refuses_a_number_that_exists(string $modelName): void
    {
        $this->store($modelName)->assertSessionHasNoErrors();
        $this->store($modelName, ['invoice_number' => 'due-1'])->assertSessionHasErrors('invoice_number');
        $this->assertSame(1, $this->company_count($modelName));

        // another currency is another invoice, as in the upload
        $this->store($modelName, ['currency' => 'USD'])->assertSessionHasNoErrors();
        $this->store($modelName, ['invoice_number' => 'DUE-2'])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->company_count($modelName));
    }

    private function company_count(string $modelName): int
    {
        return ('App\\Models\\'.$modelName)::where('company_id', $this->company->id)->count();
    }

    #[DataProvider('models')]
    public function test_eur_and_euro_are_the_same_currency(string $modelName): void
    {
        $this->make($modelName, ['currency' => 'EURO']);

        $this->store($modelName, ['currency' => 'EUR'])->assertSessionHasErrors('invoice_number');
    }

    #[DataProvider('models')]
    public function test_another_company_may_use_the_same_number(string $modelName): void
    {
        $other = $this->makeCompany();
        $modelName === 'CustomerInvoice'
            ? $this->invoice($this->customer($other), ['invoice_number' => 'DUE-1'])
            : $this->supplierInvoice($this->supplier($other), ['invoice_number' => 'DUE-1']);

        $this->store($modelName)->assertSessionHasNoErrors();
        $this->assertNotNull($this->row($modelName));
    }

    /** Our own numbers are unique; two suppliers may well both send us invoice 1. */
    public function test_the_partner_matters_for_suppliers_only(): void
    {
        $this->make('CustomerInvoice');
        $this->store('CustomerInvoice', ['customer_id' => $this->customer($this->company)->id])->assertSessionHasErrors('invoice_number');

        $this->make('SupplierInvoice');
        $this->store('SupplierInvoice', ['supplier_id' => $this->supplier($this->company)->id])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->company_count('SupplierInvoice'));
    }

    #[DataProvider('models')]
    public function test_an_empty_number_is_not_a_duplicate(string $modelName): void
    {
        $this->make($modelName, ['invoice_number' => null]);

        $this->store($modelName, ['invoice_number' => ''])->assertSessionHasNoErrors();
    }

    #[DataProvider('models')]
    public function test_edit_refuses_taking_another_invoices_number(string $modelName): void
    {
        $this->make($modelName);
        $second = $this->make($modelName, ['invoice_number' => 'DUE-2']);

        $this->edit($modelName, $second, ['invoice_number' => 'DUE-1', 'invoice_due_date' => '2026-08-15'])->assertSessionHasErrors('invoice_number');
        $this->assertSame('DUE-2', $second->fresh()->invoice_number);

        $this->edit($modelName, $second, ['invoice_number' => 'DUE-2', 'invoice_due_date' => '2026-08-15', 'invoice_amount' => 500])->assertSessionHasNoErrors();
        $this->assertEquals(500, $second->fresh()->invoice_amount);
    }

    /** Old duplicates must stay editable, or they could never be corrected. */
    #[DataProvider('models')]
    public function test_an_old_duplicate_can_still_be_edited(string $modelName): void
    {
        $this->make($modelName);
        $twin = $this->make($modelName);

        $this->edit($modelName, $twin, ['invoice_due_date' => '2026-08-20'])->assertSessionHasNoErrors();
        $this->assertSame('2026-08-20', $twin->fresh()->invoice_due_date);
    }

    // ── everything else that writes it ──────────────────────────

    private function fromOdoo(string $modelName, string $date, string $due): void
    {
        $partner = $modelName === 'CustomerInvoice' ? $this->customer : $this->supplier;
        ('App\\Models\\'.$modelName)::createForOdoo(77, $partner->id, $partner->name, $date, $due, 'DUE-1', 'EGP', 1000, 0, 0, 0, 0, 0, 1, null, $this->company->id);
    }

    #[DataProvider('models')]
    public function test_odoo_without_a_due_date(string $modelName): void
    {
        $this->fromOdoo($modelName, '2026-06-30', '');
        $this->assertSame('2026-06-30', $this->row($modelName)->invoice_due_date);

        // a date somebody adjusted is not thrown away by a sync that has none
        $this->row($modelName)->update(['invoice_due_date' => '2026-09-09']);
        $this->fromOdoo($modelName, '2026-06-30', '');
        $this->assertSame('2026-09-09', $this->row($modelName)->invoice_due_date);

        $this->fromOdoo($modelName, '2026-06-30', '2026-10-10');
        $this->assertSame('2026-10-10', $this->row($modelName)->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_saving_a_partly_loaded_invoice_leaves_its_due_date(string $modelName): void
    {
        $invoice = $this->make($modelName);
        $partial = ('App\\Models\\'.$modelName)::select('id', 'invoice_date', 'invoice_number')->find($invoice->id);
        $partial->update(['invoice_number' => 'DUE-9']);

        $this->assertSame('2026-08-15', $invoice->fresh()->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_adjusting_the_due_date_refuses_a_bad_date(string $modelName): void
    {
        $invoice = $this->make($modelName);
        $params = ['company' => $this->company->id, 'modelId' => $invoice->id, 'modelType' => $modelName];

        foreach (['07/04/0006', '02/31/2026', '01/01/2150', 'abc', ''] as $bad) {
            $this->post(route('store.adjust.due.dates', $params), ['due_date' => $bad])->assertSessionHasErrors('due_date');
        }
        $this->assertSame(0, DueDateHistory::count());
        $this->assertSame('2026-08-15', $invoice->fresh()->invoice_due_date);

        $this->post(route('store.adjust.due.dates', $params), ['due_date' => '09/20/2026'])->assertSessionHasNoErrors();
        $this->assertSame('2026-09-20', $invoice->fresh()->invoice_due_date);

        $history = DueDateHistory::latest('id')->first();
        $this->patch(route('update.adjust.due.dates', $params + ['dueDateHistory' => $history->id]), ['due_date' => '07/04/0006'])->assertSessionHasErrors('due_date');
        $this->assertSame('2026-09-20', $invoice->fresh()->invoice_due_date);
        $this->assertSame('2026-09-20', $history->fresh()->due_date);
    }

    #[DataProvider('models')]
    public function test_opening_balance(string $modelName): void
    {
        $isCustomer = $modelName === 'CustomerInvoice';
        $post = fn ($due) => $this->post(route($isCustomer ? 'customers-opening-balance.store' : 'suppliers-opening-balance.store', ['company' => $this->company->id]), [
            'date' => '2026-01-01',
            'opening-balances' => [[
                'id' => 0, 'partner_id' => $isCustomer ? $this->customer->id : $this->supplier->id, 'invoice_number' => 'DUE-1',
                $isCustomer ? 'received_amount' : 'paid_amount' => '1000', 'currency' => 'EGP', 'exchange_rate' => 1, 'invoice_due_date' => $due,
            ]],
        ]);

        $post('0006-07-04')->assertSessionHasErrors('opening-balances.0.invoice_due_date');
        $this->assertNull($this->row($modelName));

        $post('')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('2026-01-01', $this->row($modelName)->invoice_due_date);
    }

    #[DataProvider('models')]
    public function test_the_net_balance_page_survives_an_old_row_with_no_due_date(string $modelName): void
    {
        $invoice = $this->make($modelName);
        DB::table($invoice->getTable())->where('id', $invoice->id)->update(['invoice_due_date' => null]);

        $rows = $this->get(route('show.total.net.balance.in', ['company' => $this->company->id, 'currency' => 'EGP', 'modelType' => $modelName]))
            ->assertOk()->original->getData()['page']['props']['invoicesBalances'];

        $this->assertNull($rows[0]['invoice_due_date_formatted']);
    }

    // ── the repair migration ────────────────────────────────────

    #[DataProvider('models')]
    public function test_the_migration_repairs_empty_and_impossible_due_dates(string $modelName, string $days): void
    {
        $rows = [
            'null' => [['invoice_due_date' => null, $days => '30'], '2026-07-30'],
            'zero' => [['invoice_due_date' => '0000-00-00', $days => '10 days'], '2026-07-10'],
            'typo' => [['invoice_due_date' => '0006-07-04', $days => '60', 'invoice_date' => '2026-05-05'], '2026-07-04'],
            'no days' => [['invoice_due_date' => null, $days => null], '2026-06-30'],
            'serial' => [['invoice_due_date' => null, $days => '46367'], '2026-06-30'],
            'fine' => [['invoice_due_date' => '2026-08-15', $days => '30'], '2026-08-15'],
            'no invoice date' => [['invoice_due_date' => null, 'invoice_date' => null, $days => '30'], null],
            'only a due date' => [['invoice_due_date' => '2026-12-07', 'invoice_date' => null, $days => '30'], '2026-12-07'],
        ];
        $ids = [];
        $money = [];
        foreach ($rows as $name => [$values]) {
            $invoice = $this->make($modelName, ['invoice_number' => $name]);
            DB::table($invoice->getTable())->where('id', $invoice->id)->update($values);
            $ids[$name] = $invoice->id;
            $money[$name] = [$invoice->fresh()->net_balance, $invoice->fresh()->net_invoice_amount];
        }

        $migration = require database_path('migrations/2026_11_30_120000_fill_empty_invoice_due_dates.php');
        foreach ([1, 2] as $run) {
            $migration->up();
            foreach ($rows as $name => [, $expected]) {
                $fresh = ('App\\Models\\'.$modelName)::find($ids[$name]);
                $this->assertSame($expected, $fresh->invoice_due_date, "$name run $run");
                $this->assertSame($money[$name], [$fresh->net_balance, $fresh->net_invoice_amount], $name);
            }
        }
    }

    /** Only the two known invoices change, and only while they still hold the wrong date. */
    public function test_the_migration_repairs_invoices_4331_and_4339_only_while_they_are_wrong(): void
    {
        $water = ['id' => 4331, 'company_id' => 148, 'invoice_number' => '5156-5157-5158-5235', 'invoice_date' => '2026-09-11', 'invoice_due_date' => '2025-11-11'];
        $bank = ['id' => 4339, 'company_id' => 148, 'invoice_number' => '5475', 'invoice_date' => '2026-05-05', 'invoice_due_date' => '0006-07-04'];
        $cases = [
            'both wrong' => [$water, $bank, ['2025-09-11', '2025-11-11'], ['2026-05-05', '2026-07-04']],
            'already right' => [
                ['invoice_date' => '2025-09-11'] + $water, ['invoice_due_date' => '2026-07-04'] + $bank,
                ['2025-09-11', '2025-11-11'], ['2026-05-05', '2026-07-04'],
            ],
            'corrected by hand to other dates' => [
                ['invoice_due_date' => '2026-11-10'] + $water, ['invoice_due_date' => '2026-06-01'] + $bank,
                ['2026-09-11', '2026-11-10'], ['2026-05-05', '2026-06-01'],
            ],
            'other company' => [
                ['company_id' => 5] + $water, ['company_id' => 5] + $bank,
                ['2026-09-11', '2025-11-11'], ['2026-05-05', '0006-07-04'],
            ],
            'other invoice number' => [
                ['invoice_number' => 'A'] + $water, ['invoice_number' => 'B'] + $bank,
                ['2026-09-11', '2025-11-11'], ['2026-05-05', '0006-07-04'],
            ],
        ];
        $other = $this->make('CustomerInvoice', ['invoice_number' => 'other']);
        DB::table('customer_invoices')->where('id', $other->id)->update(['invoice_date' => '2026-09-11', 'invoice_due_date' => '2025-11-11']);
        $first = $this->make('CustomerInvoice', ['invoice_number' => 'first']);
        $second = $this->make('CustomerInvoice', ['invoice_number' => 'second']);
        DB::table('customer_invoices')->where('id', $first->id)->update(['id' => 4331]);
        DB::table('customer_invoices')->where('id', $second->id)->update(['id' => 4339]);
        $migration = require database_path('migrations/2026_11_30_130000_fix_wrong_dates_of_invoices_4331_and_4339.php');

        $dates = fn (int $id) => array_values((array) DB::table('customer_invoices')->where('id', $id)->first(['invoice_date', 'invoice_due_date']));
        foreach ($cases as $name => [$waterRow, $bankRow, $waterDates, $bankDates]) {
            DB::table('customer_invoices')->where('id', 4331)->update($waterRow);
            DB::table('customer_invoices')->where('id', 4339)->update($bankRow);
            foreach ([1, 2] as $run) {
                $migration->up();
                $this->assertSame($waterDates, $dates(4331), "$name 4331 run $run");
                $this->assertSame($bankDates, $dates(4339), "$name 4339 run $run");
            }
        }
        $this->assertSame(['2026-09-11', '2025-11-11'], $dates($other->id));

        DB::table('customer_invoices')->whereIn('id', [4331, 4339])->delete();
        $migration->up();
    }
}
