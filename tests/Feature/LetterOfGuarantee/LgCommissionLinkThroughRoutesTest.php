<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use Database\Factories\LetterOfGuaranteeFacilityFactory;
use App\Models\FinancialInstitution;

/**
 * * ربط قيد عمولة أول ربع بصف أول ربع ، من الـ routes الحقيقية : الإصدار ،
 * * والتعديل (اللي بيمسح الخطاب ويعمله من جديد). قيد الخطاب القديم بيتمسح
 * * مرة واحدة ، والقيد الجديد بيتربط بأول ربع في الخطاب الجديد
 */
class LgCommissionLinkThroughRoutesTest extends LgCommissionTestCase
{
    private const SOURCE = LetterOfGuaranteeIssuance::LG_FACILITY;

    private int $facilityId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->facilityId = LetterOfGuaranteeFacilityFactory::new()->at(FinancialInstitution::findOrFail($this->bankId))->create(['limit' => 10000000])->id;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'category_name' => LetterOfGuaranteeIssuance::NEW_ISSUANCE,
            'transaction_name' => 'Through Routes',
            'partner_id' => $this->partnerId,
            'lg_type' => 'bid-bond',
            'lg_code' => 'LG-ROUTE-1',
            'lg_fees_and_commission_account_type' => 27,
            'lg_fees_and_commission_account_id' => $this->account->id,
            'issuance_date' => now()->subMonths(4)->format('Y-m-d'),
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

    private function inertia(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest', 'X-Inertia' => 'true'];
    }

    private function latestLg(): LetterOfGuaranteeIssuance
    {
        return LetterOfGuaranteeIssuance::where('company_id', $this->company->id)->latest('id')->firstOrFail();
    }

    private function commissionEntryIds(): array
    {
        return array_column(array_values(array_filter($this->odoo->created, fn (array $entry) => str_contains((string) $entry['ref'], 'Commission Fees'))), 'journal_entry_id');
    }

    public function test_issuing_links_the_commission_entry_to_the_first_quarter(): void
    {
        $this->post(route('store.letter.of.guarantee.issuance', ['company' => $this->company->id, 'source' => self::SOURCE]), $this->payload(), $this->inertia())
            ->assertSessionHasNoErrors()->assertSessionMissing('fail');

        $lg = $this->latestLg();
        $rows = $this->commissionRows($lg);
        $this->assertCount(1, $this->commissionEntryIds());
        $this->assertSame([1250.0], array_column(array_filter($this->odoo->created, fn (array $entry) => str_contains((string) $entry['ref'], 'Commission Fees')), 'amount'), 'Odoo gets the minimum, like the row');
        $this->assertSame($this->commissionEntryIds()[0], (int) $lg->commission_fees_journal_entry_id);
        $this->assertSame((int) $lg->commission_fees_journal_entry_id, (int) $rows[0]->lg_commission_fees_journal_entry_id);
        $this->assertTrue($rows->slice(1)->every(fn ($row) => is_null($row->lg_commission_fees_journal_entry_id)));
    }

    private function unlinkAttemptsOf(int $journalEntryId): int
    {
        // كل مسح بيبدأ بقراية القيد ، فعدد القرايات = عدد محاولات المسح
        return collect($this->odoo()->calls)->filter(fn (array $call) => ($call['args'][3] ?? null) === 'account.move'
            && ($call['args'][4] ?? null) === 'read'
            && (int) ($call['args'][5][0][0] ?? 0) === $journalEntryId)->count();
    }

    /**
     * * Confirm على أول ربع بيبدّل قيد الخطاب نفسه ، فالخطاب والصف بيشاوروا
     * * على القيد الجديد ، وحذف الخطاب بعدين بيمسحه مرة واحدة
     */
    public function test_deleting_after_confirming_the_first_quarter_unlinks_its_new_entry_once(): void
    {
        $this->post(route('store.letter.of.guarantee.issuance', ['company' => $this->company->id, 'source' => self::SOURCE]), $this->payload(), $this->inertia());
        $lg = $this->latestLg();
        $first = $this->commissionRows($lg)->first();
        $this->post(route('update.commission.fees', ['company' => $this->company->id]), [
            'statement_model_name' => 'CurrentAccountBankStatement',
            'statement_id' => $first->id,
            'credit' => '1400',
            'date' => $first->date,
        ], $this->inertia())->assertSessionMissing('fail');
        $newEntryId = $this->odoo->lastCreatedJournalEntryId();
        $this->assertSame($newEntryId, (int) $lg->fresh()->commission_fees_journal_entry_id);

        $this->delete(route('delete.letter.of.guarantee.issuance', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $lg->id, 'source' => self::SOURCE]), [], $this->inertia())
            ->assertSessionMissing('fail');

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
        $this->assertContains($newEntryId, $this->odoo->unlinked);
        $this->assertSame(1, $this->unlinkAttemptsOf($newEntryId));
    }

    public function test_editing_unlinks_the_old_entry_once_and_links_the_new_one(): void
    {
        $this->post(route('store.letter.of.guarantee.issuance', ['company' => $this->company->id, 'source' => self::SOURCE]), $this->payload(), $this->inertia());
        $old = $this->latestLg();
        $oldEntryId = (int) $old->commission_fees_journal_entry_id;
        $this->assertGreaterThan(0, $oldEntryId);

        $this->put(route('update.letter.of.guarantee.issuance', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $old->id, 'source' => self::SOURCE]), $this->payload(['transaction_name' => 'Edited']), $this->inertia())
            ->assertSessionHasNoErrors()->assertSessionMissing('fail');

        $new = $this->latestLg();
        $this->assertNotSame($old->id, $new->id, 'edit deletes and saves the LG again');
        $this->assertSame(1, $this->unlinkAttemptsOf($oldEntryId), 'the old entry is unlinked once, not once for the LG and once for the row');
        $this->assertContains($oldEntryId, $this->odoo->unlinked);
        $newEntryId = (int) $new->commission_fees_journal_entry_id;
        $this->assertNotSame($oldEntryId, $newEntryId);
        $this->assertSame($newEntryId, (int) $this->commissionRows($new)->first()->lg_commission_fees_journal_entry_id);
    }
}
