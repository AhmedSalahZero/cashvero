<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Enums\LgTypes;
use App\Jobs\LgIssuanceSaveImportJob;
use App\Models\FinancialInstitution;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LgIssuanceImportRun;
use Carbon\Carbon;
use Database\Factories\LetterOfGuaranteeFacilityFactory;

/**
 * The Renewal Date rule through the real create and edit routes: strictly after the Issuance Date, and
 * for an Advance Payment LG with an Activation Date, strictly after that too. Edit deletes the old LG
 * and saves a new one, so a refused edit must leave the old LG exactly as it was.
 *
 * Requests are plain (no Inertia header) so a refusal shows up as session errors; with the Inertia
 * header the test client gets a 422 and assertSessionHasNoErrors() would pass without proving anything.
 *
 * @see \App\Rules\LgRenewalDateOrderRule
 * @see \App\Http\Requests\StoreLetterOfGuaranteeIssuanceRequest
 */
class LgRenewalDateOrderRoutesTest extends LgCommissionTestCase
{
    private const SOURCE = LetterOfGuaranteeIssuance::LG_FACILITY;

    private int $facilityId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->facilityId = LetterOfGuaranteeFacilityFactory::new()->at(FinancialInstitution::findOrFail($this->bankId))->create(['limit' => 10000000])->id;
    }

    private function issuance(): string
    {
        return now()->subMonths(4)->format('Y-m-d');
    }

    private function activation(): string
    {
        return now()->subMonths(2)->format('Y-m-d');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'category_name' => LetterOfGuaranteeIssuance::NEW_ISSUANCE,
            'transaction_name' => 'Renewal Date Order',
            'partner_id' => $this->partnerId,
            'lg_type' => LgTypes::BID_BOND,
            'lg_code' => 'LG-ORDER-1',
            'lg_fees_and_commission_account_type' => 27,
            'lg_fees_and_commission_account_id' => $this->account->id,
            'issuance_date' => $this->issuance(),
            'renewal_date' => now()->addMonths(8)->format('Y-m-d'),
            'lg_amount' => 1000000,
            'lg_currency' => 'EGP',
            'lg_commission_rate' => 0.5,
            'lg_commission_amount' => 60,
            'min_lg_commission_fees' => 1250,
            'lg_commission_interval' => 'quarterly',
            'lg_duration_months' => 12,
            'financial_institution_id' => $this->bankId,
            'lg_facility_id' => $this->facilityId,
            'issuance_fees' => 0,
            'cash_cover_rate' => 0,
            'cash_cover_amount' => 0,
        ], $overrides);
    }

    private function store(array $overrides = [], array $without = [])
    {
        $payload = $this->payload($overrides);
        foreach ($without as $field) {
            unset($payload[$field]);
        }

        return $this->post(route('store.letter.of.guarantee.issuance', ['company' => $this->company->id, 'source' => self::SOURCE]), $payload);
    }

    private function update(LetterOfGuaranteeIssuance $lg, array $overrides = [])
    {
        return $this->put(route('update.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => self::SOURCE,
        ]), $this->payload($overrides + ['lg_code' => $lg->lg_code]));
    }

    private function savedCount(): int
    {
        return LetterOfGuaranteeIssuance::where('company_id', $this->company->id)->count();
    }

    private function issuanceMessage(): string
    {
        return __('Renewal Date Must Be Greater Than Issuance Date');
    }

    private function activationMessage(): string
    {
        return __('Renewal Date Must Be Greater Than Activation Date');
    }

    // ---------------------------------------------------------------
    // create
    // ---------------------------------------------------------------

    public function test_a_renewal_date_after_the_issuance_date_is_saved(): void
    {
        $this->store()->assertSessionHasNoErrors();

        $this->assertSame(1, $this->savedCount());
    }

    public function test_a_renewal_date_on_the_issuance_date_is_refused_and_nothing_is_saved(): void
    {
        $this->store(['renewal_date' => $this->issuance()])
            ->assertSessionHasErrors(['renewal_date' => $this->issuanceMessage()]);

        $this->assertSame(0, $this->savedCount());
    }

    public function test_a_renewal_date_before_the_issuance_date_is_refused(): void
    {
        $this->store(['renewal_date' => now()->subMonths(5)->format('Y-m-d')])
            ->assertSessionHasErrors(['renewal_date' => $this->issuanceMessage()]);

        $this->assertSame(0, $this->savedCount());
    }

    public function test_a_missing_renewal_date_is_refused(): void
    {
        $this->store(without: ['renewal_date'])->assertSessionHasErrors('renewal_date');
        $this->assertSame(0, $this->savedCount());
    }

    public function test_an_empty_renewal_date_is_refused(): void
    {
        // The Vue forms post '' for a field left blank.
        $this->store(['renewal_date' => ''])->assertSessionHasErrors('renewal_date');
        $this->assertSame(0, $this->savedCount());
    }

    public function test_a_renewal_date_that_is_not_a_date_is_refused_without_an_error_page(): void
    {
        $this->store(['renewal_date' => 'not-a-date'])
            ->assertRedirect()
            ->assertSessionHasErrors('renewal_date');

        $this->assertSame(0, $this->savedCount());
    }

    public function test_an_impossible_renewal_day_gets_one_message_not_two(): void
    {
        // 30 February fails the `date` rule, and Carbon would roll it over to 2 March, which is before the
        // issuance date: without `bail` this field would show two messages for one mistake.
        $this->store(['renewal_date' => '2026-02-30'])->assertSessionHasErrors('renewal_date');

        $this->assertCount(1, app('session.store')->get('errors')->get('renewal_date'));
        $this->assertSame(0, $this->savedCount());
    }

    public function test_a_renewal_date_as_an_array_is_refused_without_an_error_page(): void
    {
        $this->store(['renewal_date' => [$this->issuance()]])
            ->assertRedirect()
            ->assertSessionHasErrors('renewal_date');

        $this->assertSame(0, $this->savedCount());
    }

    // ---------------------------------------------------------------
    // Advance Payment: the Activation Date
    // ---------------------------------------------------------------

    public function test_an_advance_payment_renewal_date_on_the_activation_date_is_refused(): void
    {
        $this->store([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'activation_date' => $this->activation(),
            'renewal_date' => $this->activation(),
        ])->assertSessionHasErrors(['renewal_date' => $this->activationMessage()]);

        $this->assertSame(0, $this->savedCount());
    }

    public function test_an_advance_payment_renewal_date_between_issuance_and_activation_is_refused(): void
    {
        $this->store([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'activation_date' => $this->activation(),
            'renewal_date' => now()->subMonths(3)->format('Y-m-d'),
        ])->assertSessionHasErrors(['renewal_date' => $this->activationMessage()]);

        $this->assertSame(0, $this->savedCount());
    }

    public function test_an_advance_payment_renewal_date_after_the_activation_date_passes_this_rule(): void
    {
        $this->store([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'activation_date' => $this->activation(),
        ])->assertSessionDoesntHaveErrors('renewal_date');
    }

    public function test_an_unactivated_advance_payment_is_compared_with_the_issuance_date_only(): void
    {
        $this->store([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'activation_date' => null,
        ])->assertSessionDoesntHaveErrors('renewal_date');

        $this->store([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'activation_date' => null,
            'lg_code' => 'LG-ORDER-2',
            'renewal_date' => $this->issuance(),
        ])->assertSessionHasErrors(['renewal_date' => $this->issuanceMessage()]);
    }

    public function test_another_lg_type_ignores_a_stale_activation_date_after_the_renewal_date(): void
    {
        // The leftover activation date (today) is AFTER the renewal date (a month ago), so it would be
        // refused if it were compared. Only the issuance date (4 months ago) binds a Bid Bond.
        $this->store([
            'lg_type' => LgTypes::BID_BOND,
            'activation_date' => now()->format('Y-m-d'),
            'renewal_date' => now()->subMonth()->format('Y-m-d'),
        ])->assertSessionDoesntHaveErrors(['renewal_date', 'activation_date']);
    }

    // ---------------------------------------------------------------
    // Excel import, second stage: LgIssuanceSaveImportJob builds this same request for every row
    // ---------------------------------------------------------------

    private function runImportSaveStage(array $rows): LgIssuanceImportRun
    {
        $run = LgIssuanceImportRun::create([
            'company_id' => $this->company->id,
            'created_by' => $this->user->id,
            'source' => self::SOURCE,
            'file_path' => 'lg-imports/none.xlsx',
            'status' => 'saving',
            'valid_rows_json' => json_encode($rows),
        ]);

        (new LgIssuanceSaveImportJob($run->id))->handle();

        return $run->fresh();
    }

    public function test_the_import_save_stage_saves_a_row_with_a_valid_renewal_date(): void
    {
        $run = $this->runImportSaveStage([$this->payload()]);

        $this->assertSame([], $run->errors);
        $this->assertSame('completed', $run->status);
        $this->assertSame(1, $this->savedCount());
    }

    public function test_the_import_save_stage_stops_at_a_row_whose_renewal_date_is_not_after_the_issuance_date(): void
    {
        $run = $this->runImportSaveStage([
            $this->payload(['lg_code' => 'LG-IMPORT-OK']),
            $this->payload(['lg_code' => 'LG-IMPORT-BAD', 'renewal_date' => $this->issuance()]),
        ]);

        $this->assertSame('failed_validation', $run->status);
        // assertEquals: the JSON column hands the keys back in its own order.
        $this->assertEquals(
            [['row_number' => 3, 'column' => 'renewal_date', 'value' => $this->issuance(), 'message' => $this->issuanceMessage()]],
            $run->errors
        );
        $this->assertSame(0, $this->savedCount(), 'the whole file is rolled back, including the row before the bad one');
    }

    public function test_the_import_save_stage_compares_an_advance_payment_row_with_its_activation_date(): void
    {
        $run = $this->runImportSaveStage([$this->payload([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'activation_date' => $this->activation(),
            'renewal_date' => $this->activation(),
        ])]);

        $this->assertSame('failed_validation', $run->status);
        $this->assertSame($this->activationMessage(), $run->errors[0]['message'] ?? null);
        $this->assertSame(0, $this->savedCount());
    }

    // ---------------------------------------------------------------
    // edit: delete + save again
    // ---------------------------------------------------------------

    public function test_a_refused_edit_leaves_the_old_lg_untouched(): void
    {
        $lg = $this->makeLg(['transaction_name' => 'Original']);

        $this->update($lg, ['renewal_date' => $this->issuance(), 'transaction_name' => 'Edited'])
            ->assertSessionHasErrors(['renewal_date' => $this->issuanceMessage()]);

        $kept = LetterOfGuaranteeIssuance::find($lg->id);
        $this->assertNotNull($kept, 'the old LG must not be deleted by a refused edit');
        $this->assertSame('Original', $kept->transaction_name);
        $this->assertSame('2027-01-10', Carbon::parse($kept->renewal_date)->format('Y-m-d'));
        $this->assertSame(1, $this->savedCount());
        $this->assertSame([], $this->odoo->unlinked, 'nothing is unlinked from Odoo by a refused edit');
    }

    public function test_an_edit_with_a_valid_renewal_date_replaces_the_lg(): void
    {
        $lg = $this->makeLg(['transaction_name' => 'Original']);

        $this->update($lg, ['transaction_name' => 'Edited'])->assertSessionHasNoErrors();

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id), 'edit deletes the old row and saves a new one');
        $this->assertSame(1, $this->savedCount());
        $this->assertSame('Edited', LetterOfGuaranteeIssuance::where('company_id', $this->company->id)->firstOrFail()->transaction_name);
    }

    public function test_an_old_lg_whose_saved_dates_break_the_rule_cannot_be_edited_until_the_date_is_fixed(): void
    {
        // Data saved before this rule existed: the renewal date sits on the issuance date.
        $lg = $this->makeLg(['issuance_date' => $this->issuance(), 'renewal_date' => $this->issuance()]);

        $this->update($lg, ['renewal_date' => $this->issuance()])
            ->assertSessionHasErrors(['renewal_date' => $this->issuanceMessage()]);
        $this->assertNotNull(LetterOfGuaranteeIssuance::find($lg->id));

        $this->update($lg)->assertSessionHasNoErrors();
        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id), 'fixing the date lets the edit through');
    }
}
