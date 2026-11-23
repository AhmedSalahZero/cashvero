<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Jobs\ReactiveCurrentAccountStatement;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LetterOfGuaranteeIssuanceAdvancedPaymentHistory;
use App\Models\LgRenewalDateHistory;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * * عمولة التجديد ومشاكل التجديد القديمة
 *
 * * م1 : تخفيض وبعده تجديد : أرباع التجديد كانت بتطلع على المبلغ الكامل
 * *      (خطاب 124 : 76,915.44 بدل 27,148.67)
 * * م2 : تجديد بيتضاف لخطاب ملغي : أرباعه اللي بعد الإلغاء كانت بتتخصم
 * *      (خطاب 134 : اتلغى 16:14 ، واتجدد 18:13 ، فاتخصم 1,838.91)
 * * (أ) : حذف خطاب اتجدد كان بيضرب 500
 * * (ب) : تعديل أو حذف تجديد من غير Odoo كان بيضرب 500
 */
class LgRenewalCommissionTest extends LgCommissionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // رسوم التجديد مش موضوع التستات دي (ليها LgRenewalFeesOdooTest) : بداية الربط في المستقبل بتمنعها
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_integration_start_date' => now()->addYears(5)->format('Y-m-d')]);
        $this->company->refresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** خطاب 124 : 12,819,240 بعمولة 76,915.44 ، اتصدر من 14 شهر وانتهى من شهرين */
    private function lg124(array $attributes = []): LetterOfGuaranteeIssuance
    {
        $lg = $this->makeLg(array_merge([
            'issuance_date' => now()->subMonths(14)->format('Y-m-d'),
            'renewal_date' => now()->subMonths(2)->format('Y-m-d'),
            'lg_duration_months' => 12,
            'lg_amount' => 12819240,
            'lg_commission_rate' => 0.6,
            'lg_commission_amount' => 76915.44,
        ], $attributes));
        $this->storeCommissionRows($lg);

        return $lg;
    }

    private function renew(LetterOfGuaranteeIssuance $lg, Carbon $renewalDate)
    {
        return $this->post(route('store.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
        ]), [
            'renewal_date' => $renewalDate->format('m/d/Y'),
            'fees_amount' => '0',
            'expiry_date' => $lg->fresh()->renewal_date,
        ]);
    }

    private function latestRenewal(LetterOfGuaranteeIssuance $lg): LgRenewalDateHistory
    {
        return LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->latest('id')->firstOrFail();
    }

    /** تخفيض متسجل في الداتا من غير ما يعيد حساب أي ربع */
    private function decreaseRecord(LetterOfGuaranteeIssuance $lg, string $date, float $amount): void
    {
        LetterOfGuaranteeIssuanceAdvancedPaymentHistory::create([
            'letter_of_guarantee_issuance_id' => $lg->id,
            'company_id' => $this->company->id,
            'date' => $date,
            'amount' => $amount,
        ]);
    }

    private function renewalRows(LetterOfGuaranteeIssuance $lg, int $renewalId)
    {
        return $this->commissionRows($lg)->where('lg_renewal_date_history_id', $renewalId)->values();
    }

    /* ───────────── م1 : تخفيض وبعده تجديد ───────────── */

    public function test_a_renewal_after_a_decrease_uses_the_remaining_amount(): void
    {
        $lg = $this->lg124();
        $this->decreaseRecord($lg, now()->subMonths(6)->format('Y-m-d'), 8294461.75);

        $this->renew($lg, now()->addMonths(10))->assertSessionHasNoErrors();

        $renewalRows = $this->renewalRows($lg, $this->latestRenewal($lg)->id);
        $this->assertNotEmpty($renewalRows);
        $this->assertSame(array_fill(0, $renewalRows->count(), 27148.67), $renewalRows->map(fn ($row) => round((float) $row->credit, 2))->all());
        $issuanceCredits = $this->commissionRows($lg)->whereNull('lg_renewal_date_history_id')->map(fn ($row) => round((float) $row->credit, 2))->unique()->values()->all();
        $this->assertSame([76915.44], $issuanceCredits, 'only the renewal rows are recalculated');
    }

    public function test_editing_a_renewal_after_a_decrease_keeps_the_remaining_amount(): void
    {
        $lg = $this->lg124();
        $this->renew($lg, now()->addMonths(10));
        $renewal = $this->latestRenewal($lg);
        $this->decreaseRecord($lg, now()->subMonths(6)->format('Y-m-d'), 8294461.75);

        $this->patch(route('update.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'LgRenewalDateHistory' => $renewal->id,
        ]), [
            'renewal_date' => now()->addMonths(13)->format('m/d/Y'),
            'fees_amount' => '0',
            'expiry_date' => now()->subMonths(2)->format('Y-m-d'),
        ])->assertSessionHasNoErrors();

        $renewalRows = $this->renewalRows($lg, $renewal->id);
        $this->assertNotEmpty($renewalRows);
        $this->assertSame([27148.67], $renewalRows->map(fn ($row) => round((float) $row->credit, 2))->unique()->values()->all());
    }

    public function test_a_renewal_without_decreases_uses_the_full_amount(): void
    {
        $lg = $this->lg124();

        $this->renew($lg, now()->addMonths(10))->assertSessionHasNoErrors();

        $renewalRows = $this->renewalRows($lg, $this->latestRenewal($lg)->id);
        $this->assertSame([76915.44], $renewalRows->map(fn ($row) => round((float) $row->credit, 2))->unique()->values()->all());
    }

    /* ───────────── م2 : تجديد لخطاب ملغي ───────────── */

    public function test_a_renewal_added_to_a_cancelled_lg_does_not_charge_after_the_cancellation(): void
    {
        $lg = $this->lg124([
            'status' => LetterOfGuaranteeIssuance::CANCELLED,
            'cancellation_date' => now()->subMonths(3)->format('Y-m-d'),
        ]);

        $this->renew($lg, now()->addMonths(10))->assertSessionHasNoErrors();

        $renewalRows = $this->renewalRows($lg, $this->latestRenewal($lg)->id);
        $this->assertNotEmpty($renewalRows);
        $this->assertSame(array_fill(0, $renewalRows->count(), 0), $renewalRows->map(fn ($row) => (int) $row->is_active)->all());

        Carbon::setTestNow(now()->addYear());
        (new ReactiveCurrentAccountStatement($this->company->id))->handle();
        $this->assertSame(0, $this->renewalRows($lg, $this->latestRenewal($lg)->id)->sum('is_active'), 'the job never activates them');
    }

    public function test_a_renewal_quarter_on_the_cancellation_date_is_kept(): void
    {
        $lg = $this->lg124([
            'status' => LetterOfGuaranteeIssuance::CANCELLED,
            'cancellation_date' => now()->subMonths(2)->format('Y-m-d'),
        ]);

        $this->renew($lg, now()->addMonths(10))->assertSessionHasNoErrors();

        $first = $this->renewalRows($lg, $this->latestRenewal($lg)->id)->first();
        $this->assertSame(now()->subMonths(2)->format('Y-m-d'), $first->date);
        $this->assertSame(1, (int) $first->is_active);
    }

    public function test_a_renewal_of_a_running_lg_keeps_past_quarters_active(): void
    {
        $lg = $this->lg124();

        $this->renew($lg, now()->addMonths(10))->assertSessionHasNoErrors();

        $this->assertSame(1, (int) $this->renewalRows($lg, $this->latestRenewal($lg)->id)->first()->is_active);
    }

    /* ───────────── (أ) حذف خطاب اتجدد ───────────── */

    public function test_a_renewed_lg_can_be_deleted_and_each_confirmed_entry_is_unlinked_once(): void
    {
        $lg = $this->lg124(['commission_fees_journal_entry_id' => 700, 'odoo_commission_fees_reference' => 'FAKE/700']);
        $this->renew($lg, now()->addMonths(10));
        $issuanceRow = $this->commissionRows($lg)->whereNull('lg_renewal_date_history_id')->first();
        $renewalRow = $this->renewalRows($lg, $this->latestRenewal($lg)->id)->first();
        DB::table('current_account_bank_statements')->where('id', $issuanceRow->id)->update(['lg_commission_fees_journal_entry_id' => 700]);
        DB::table('current_account_bank_statements')->where('id', $renewalRow->id)->update(['lg_commission_fees_journal_entry_id' => 801]);

        $this->delete(route('delete.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
        ]))->assertRedirect();

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
        $this->assertSame(0, LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->count());
        $this->assertSame(0, $this->commissionRows($lg)->count());
        $unlinked = $this->odoo->unlinked;
        sort($unlinked);
        $this->assertSame([700, 801], $unlinked);
    }

    /* ───────────── مستخدم مالوش Odoo (القاعدة الموحدة) ───────────── */

    private function editRenewal(LetterOfGuaranteeIssuance $lg, LgRenewalDateHistory $renewal)
    {
        return $this->patch(route('update.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'LgRenewalDateHistory' => $renewal->id,
        ]), [
            'renewal_date' => now()->addMonths(13)->format('m/d/Y'),
            'fees_amount' => '0',
            'expiry_date' => now()->subMonths(2)->format('Y-m-d'),
        ]);
    }

    private function deleteRenewal(LetterOfGuaranteeIssuance $lg, LgRenewalDateHistory $renewal)
    {
        return $this->delete(route('delete.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'LgRenewalDateHistory' => $renewal->id,
        ]));
    }

    /**
     * * القاعدة الموحدة : في شركة عندها Odoo المستخدم اللي مالوش بيانات Odoo
     * * بيتمنع برسالة ، بدل 500 (قبل كده) أو التعديل من غير Odoo
     */
    public function test_a_user_without_odoo_credentials_is_stopped_with_a_message_not_a_500(): void
    {
        $lg = $this->lg124();
        $this->renew($lg, now()->addMonths(10));
        $renewal = $this->latestRenewal($lg);
        $this->actingAs($this->makeLgUser(withOdooCredentials: false));

        $this->editRenewal($lg, $renewal)->assertRedirect()->assertSessionHas('fail');
        $this->assertSame(now()->addMonths(10)->format('Y-m-d'), $renewal->fresh()->renewal_date);

        $this->deleteRenewal($lg, $renewal)->assertRedirect()->assertSessionHas('fail');
        $this->assertNotNull(LgRenewalDateHistory::find($renewal->id));
    }
}
