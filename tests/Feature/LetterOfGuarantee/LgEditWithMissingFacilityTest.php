<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;

/**
 * * (ج) تعديل خطاب من facility اتمسحت : التعديل بيمسح الخطاب جوه
 * * transaction وبعدين بيدوّر على الـ facility. لما مايلاقيهاش كان بيرجّع
 * * رد عادي (مش exception) ، فالـ transaction بتتحفظ والخطاب بيروح نهائي
 * * من غير ما يتعمل غيره. LetterOfGuaranteeFacilityRoomRule بيعدّي الـ
 * * facility اللي مش موجودة ، فالـ validation مابيوقفهوش
 */
class LgEditWithMissingFacilityTest extends LgCommissionTestCase
{
    private function update(LetterOfGuaranteeIssuance $lg, array $headers)
    {
        return $this->put(route('update.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
        ]), [
            'category_name' => LetterOfGuaranteeIssuance::NEW_ISSUANCE,
            'transaction_name' => 'Edited',
            'partner_id' => $this->partnerId,
            'lg_type' => 'bid-bond',
            'lg_code' => $lg->lg_code,
            'lg_fees_and_commission_account_type' => 27,
            'lg_fees_and_commission_account_id' => $this->account->id,
            'issuance_date' => $lg->issuance_date,
            'renewal_date' => $lg->renewal_date,
            'lg_amount' => 1000000,
            'lg_currency' => 'EGP',
            'lg_commission_amount' => 5000,
            'min_lg_commission_fees' => 0,
            'lg_commission_interval' => 'quarterly',
            'lg_duration_months' => 12,
            'financial_institution_id' => $this->bankId,
            'lg_facility_id' => 999999999,
        ], $headers);
    }

    private function lgWithCommission(): LetterOfGuaranteeIssuance
    {
        $lg = $this->makeLg([
            'lg_type' => 'bid-bond',
            'issuance_date' => now()->subMonth()->format('Y-m-d'),
            'renewal_date' => now()->addMonths(11)->format('Y-m-d'),
            'transaction_name' => 'Original',
            'commission_fees_journal_entry_id' => 600,
        ]);
        $this->storeCommissionRows($lg);

        return $lg;
    }

    private function assertTheLgIsKept(LetterOfGuaranteeIssuance $lg, int $rowsBefore): void
    {
        $this->assertNotNull(LetterOfGuaranteeIssuance::find($lg->id), 'the LG must not be deleted');
        $this->assertSame('Original', LetterOfGuaranteeIssuance::find($lg->id)->transaction_name);
        $this->assertSame($rowsBefore, $this->commissionRows($lg)->count());
        $this->assertSame([], $this->odoo->calls, 'nothing is removed from Odoo either');
    }

    /** فورم الـ lg-facility بقى Vue */
    public function test_editing_an_lg_whose_facility_is_missing_keeps_the_lg(): void
    {
        $lg = $this->lgWithCommission();
        $rowsBefore = $this->commissionRows($lg)->count();

        $this->update($lg, ['X-Requested-With' => 'XMLHttpRequest', 'X-Inertia' => 'true'])
            ->assertRedirect()
            ->assertSessionHas('error', __('No Available Letter Of Guarantee Facility Found !'));

        $this->assertTheLgIsKept($lg, $rowsBefore);
    }

    public function test_the_json_answer_is_kept_for_ajax_forms(): void
    {
        $lg = $this->lgWithCommission();
        $rowsBefore = $this->commissionRows($lg)->count();

        $this->update($lg, ['Accept' => 'application/json'])
            ->assertJsonFragment(['status' => false, 'message' => __('No Available Letter Of Guarantee Facility Found !')]);

        $this->assertTheLgIsKept($lg, $rowsBefore);
    }
}
