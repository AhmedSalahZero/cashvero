<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Jobs\ReactiveCurrentAccountStatement;
use App\Models\CurrentAccountBankStatement;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LetterOfGuaranteeIssuanceAdvancedPaymentHistory;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * * الإلغاء : الأرباع اللي تاريخها بعد تاريخ الإلغاء ماتتخصمش (مثال : خطاب
 * *           اتلغى 6 أكتوبر واتخصم منه ربع 14 أكتوبر)
 * * التخفيض : الأرباع اللي بعد التخفيض تتحسب على المتبقي (مثال :
 * *           27,148.67 بدل 76,915.44)
 * * الربع المتأكد في أودو مايتغيرش تلقائي في الحالتين
 */
class LgCommissionCancelAndDecreaseTest extends LgCommissionTestCase
{
    private const SOURCE = LetterOfGuaranteeIssuance::HUNDRED_PERCENTAGE_CASH_COVER;

    protected function setUp(): void
    {
        parent::setUp();
        // الموضوع هنا الأرباع في كشف الحساب ، مالوش علاقة بأودو
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $this->company->refresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function quarterlyLg(int $monthsAgo, int $durationMonths, array $attributes = []): LetterOfGuaranteeIssuance
    {
        $lg = $this->makeLg(array_merge([
            'source' => self::SOURCE,
            'issuance_date' => now()->subMonths($monthsAgo)->format('Y-m-d'),
            'lg_duration_months' => $durationMonths,
        ], $attributes));
        $this->storeCommissionRows($lg);

        return $lg;
    }

    private function runActivationJob(): void
    {
        (new ReactiveCurrentAccountStatement($this->company->id))->handle();
    }

    private function cancel(LetterOfGuaranteeIssuance $lg, string $date): void
    {
        $this->post(route('cancel.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => self::SOURCE,
        ]), ['cancellation_date' => $date])->assertSessionHasNoErrors();
        $this->assertSame(LetterOfGuaranteeIssuance::CANCELLED, $lg->fresh()->status);
    }

    private function activity(LetterOfGuaranteeIssuance $lg): array
    {
        return $this->commissionRows($lg)->pluck('is_active')->map(fn ($v) => (int) $v)->all();
    }

    /* ───────────── الإلغاء ───────────── */

    public function test_quarters_after_the_cancellation_never_get_activated(): void
    {
        $lg = $this->quarterlyLg(4, 12); // -4 ، -1 ، +2 ، +5 شهور
        $this->assertSame([1, 1, 0, 0], $this->activity($lg));

        $this->cancel($lg, now()->format('Y-m-d'));
        Carbon::setTestNow(now()->addMonths(6));
        $this->runActivationJob();

        $this->assertSame([1, 1, 0, 0], $this->activity($lg));
    }

    public function test_a_backdated_cancellation_stops_an_already_active_quarter_and_fixes_the_balance(): void
    {
        $lg = $this->quarterlyLg(4, 12);
        $quarterAfterCancellation = $this->commissionRows($lg)->get(1);
        $later = CurrentAccountBankStatement::create([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $this->account->id,
            'date' => now()->subDays(3)->format('Y-m-d'),
            'debit' => 100,
            'credit' => 0,
        ]);
        $balanceBefore = (float) $later->fresh()->end_balance;

        $this->cancel($lg, now()->subMonths(2)->format('Y-m-d'));

        $this->assertSame([1, 0, 0, 0], $this->activity($lg));
        $this->assertEqualsWithDelta((float) $quarterAfterCancellation->credit, abs((float) $later->fresh()->end_balance - $balanceBefore), 0.01);
    }

    public function test_a_quarter_confirmed_in_odoo_after_the_cancellation_is_kept(): void
    {
        $lg = $this->quarterlyLg(4, 12);
        DB::table('current_account_bank_statements')->where('id', $this->commissionRows($lg)->get(1)->id)->update(['lg_commission_fees_journal_entry_id' => 123]);

        $this->cancel($lg, now()->subMonths(2)->format('Y-m-d'));

        $this->assertSame([1, 1, 0, 0], $this->activity($lg));
    }

    public function test_a_quarter_on_the_cancellation_date_is_kept(): void
    {
        $lg = $this->quarterlyLg(4, 12);

        $this->cancel($lg, $this->commissionRows($lg)->get(1)->date);

        $this->assertSame([1, 1, 0, 0], $this->activity($lg));
    }

    public function test_back_to_running_lets_the_quarters_activate_again(): void
    {
        $lg = $this->quarterlyLg(4, 12);
        $this->cancel($lg, now()->format('Y-m-d'));

        $this->post(route('back.to.running.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => self::SOURCE,
        ]));
        Carbon::setTestNow(now()->addMonths(3));
        $this->runActivationJob();

        $this->assertSame(LetterOfGuaranteeIssuance::RUNNING, $lg->fresh()->status);
        $this->assertSame([1, 1, 1, 0], $this->activity($lg));
    }

    /**
     * * إلغاء بتاريخ قديم وقّف ربع فات ميعاده ، وبعدين الخطاب رجع
     * * Running : الربع يرجع يتحسب على طول ، من غير ما نستنى حد يفتح
     * * الصفحة الرئيسية
     */
    public function test_back_to_running_brings_due_quarters_back_at_once(): void
    {
        $lg = $this->quarterlyLg(4, 12);
        $this->cancel($lg, now()->subMonths(2)->format('Y-m-d'));
        $this->assertSame([1, 0, 0, 0], $this->activity($lg));

        $this->post(route('back.to.running.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => self::SOURCE,
        ]));

        $this->assertSame([1, 1, 0, 0], $this->activity($lg), 'due quarter is back, future ones wait for their date');
    }

    public function test_other_inactive_rows_of_a_cancelled_lg_still_activate(): void
    {
        $lg = $this->quarterlyLg(4, 12);
        $other = $lg->storeCurrentAccountCreditBankStatement(now()->addMonth()->format('Y-m-d'), 50, $this->account->id, 0, 0, 'Other', 'Other');
        $this->cancel($lg, now()->format('Y-m-d'));

        Carbon::setTestNow(now()->addMonths(2));
        $this->runActivationJob();

        $this->assertSame(1, (int) CurrentAccountBankStatement::withoutGlobalScope('only_active')->find($other->id)->is_active);
    }

    public function test_quarters_of_a_running_lg_still_activate(): void
    {
        $lg = $this->quarterlyLg(4, 12);

        Carbon::setTestNow(now()->addMonths(3));
        $this->runActivationJob();

        $this->assertSame([1, 1, 1, 0], $this->activity($lg));
    }

    /* ───────────── التخفيض ───────────── */

    /** خطاب مبلغه 12,819,240 بعمولة 76,915.44 (0.6%) */
    private function bigLg(array $attributes = []): LetterOfGuaranteeIssuance
    {
        return $this->quarterlyLg(10, 15, array_merge([
            'lg_amount' => 12819240,
            'lg_commission_rate' => 0.6,
            'lg_commission_amount' => 76915.44,
        ], $attributes)); // -10 ، -7 ، -4 ، -1 ، +2 شهور
    }

    private function decrease(LetterOfGuaranteeIssuance $lg, string $date, float $amount): LetterOfGuaranteeIssuanceAdvancedPaymentHistory
    {
        $this->post(route('advanced.lg.payment.apply.amount.to.be.decreased', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => self::SOURCE,
        ]), ['date' => $date, 'amount' => $amount])->assertSessionHasNoErrors();

        return $lg->advancedPaymentHistories()->latest('id')->firstOrFail();
    }

    private function credits(LetterOfGuaranteeIssuance $lg): array
    {
        return $this->commissionRows($lg)->pluck('credit')->map(fn ($v) => round((float) $v, 2))->all();
    }

    public function test_quarters_after_a_decrease_use_the_remaining_amount(): void
    {
        $lg = $this->bigLg();

        $this->decrease($lg, now()->subMonths(5)->format('Y-m-d'), 8294461.75);

        $this->assertSame([76915.44, 76915.44, 27148.67, 27148.67, 27148.67], $this->credits($lg));
    }

    public function test_a_decrease_on_the_quarter_date_counts_for_that_quarter(): void
    {
        $lg = $this->bigLg();

        $this->decrease($lg, $this->commissionRows($lg)->get(2)->date, 8294461.75);

        $this->assertSame([76915.44, 76915.44, 27148.67, 27148.67, 27148.67], $this->credits($lg));
    }

    public function test_each_quarter_uses_the_amount_remaining_on_its_date(): void
    {
        $lg = $this->bigLg();

        $this->decrease($lg, now()->subMonths(8)->format('Y-m-d'), 2819240);   // يتبقى 10,000,000
        $this->decrease($lg, now()->subMonths(2)->format('Y-m-d'), 5000000);   // يتبقى 5,000,000

        $this->assertSame([76915.44, 60000.0, 60000.0, 30000.0, 30000.0], $this->credits($lg));
    }

    public function test_the_minimum_still_applies_after_a_decrease(): void
    {
        $lg = $this->bigLg(['min_lg_commission_fees' => 30000]);

        $this->decrease($lg, now()->subMonths(5)->format('Y-m-d'), 8294461.75);

        $this->assertSame([76915.44, 76915.44, 30000.0, 30000.0, 30000.0], $this->credits($lg));
    }

    public function test_a_quarter_confirmed_in_odoo_is_not_recalculated(): void
    {
        $lg = $this->bigLg();
        DB::table('current_account_bank_statements')->where('id', $this->commissionRows($lg)->get(3)->id)->update(['lg_commission_fees_journal_entry_id' => 321]);

        $this->decrease($lg, now()->subMonths(5)->format('Y-m-d'), 8294461.75);

        $this->assertSame([76915.44, 76915.44, 27148.67, 76915.44, 27148.67], $this->credits($lg));
    }

    public function test_a_future_quarter_stays_inactive_after_recalculation(): void
    {
        $lg = $this->bigLg();

        $this->decrease($lg, now()->subMonths(5)->format('Y-m-d'), 8294461.75);

        $this->assertSame([1, 1, 1, 1, 0], $this->activity($lg));
    }

    public function test_a_renewal_quarter_after_the_decrease_is_recalculated(): void
    {
        $lg = $this->bigLg();
        $renewalId = (int) DB::table('lg_renewal_date_histories')->insertGetId([
            'company_id' => $this->company->id,
            'letter_of_guarantee_issuance_id' => $lg->id,
            'renewal_date' => now()->addYear()->format('Y-m-d'),
            'fees_amount' => 0,
        ]);
        $this->storeCommissionRows($lg, $renewalId, now()->addMonths(5)->format('Y-m-d'), 3);

        $this->decrease($lg, now()->subMonths(5)->format('Y-m-d'), 8294461.75);

        $renewalRow = $this->commissionRows($lg)->firstWhere('lg_renewal_date_history_id', $renewalId);
        $this->assertSame(27148.67, round((float) $renewalRow->credit, 2));
    }

    /**
     * * cashvero : التجديد ممكن يغيّر العمولة (LgRenewalTerms) ، فكل ربع
     * * بيتحسب بعمولة المدة بتاعته. عمولة 1,000 ، اتجدد بـ 1,500 ، وبعدين
     * * تخفيض للنص : أرباع المدة الأولى 500 وأرباع التجديد 750
     */
    public function test_each_term_uses_its_own_commission_after_a_decrease(): void
    {
        $lg = $this->quarterlyLg(10, 12, ['lg_amount' => 1000000, 'lg_commission_amount' => 1000]); // -10 ، -7 ، -4 ، -1 شهور
        $renewalId = (int) DB::table('lg_renewal_date_histories')->insertGetId([
            'company_id' => $this->company->id,
            'letter_of_guarantee_issuance_id' => $lg->id,
            'renewal_date' => now()->addMonths(14)->format('Y-m-d'),
            'fees_amount' => 0,
            'lg_commission_amount' => 1500,
            'previous_lg_commission_amount' => 1000,
        ]);
        DB::table('letter_of_guarantee_issuances')->where('id', $lg->id)->update(['lg_commission_amount' => 1500]);
        $this->storeCommissionRows($lg->fresh(), $renewalId, now()->addMonths(2)->format('Y-m-d'), 12);

        $this->decrease($lg, now()->subMonths(9)->format('Y-m-d'), 500000);

        $this->assertSame([1000.0, 500.0, 500.0, 500.0, 750.0, 750.0, 750.0, 750.0], $this->credits($lg));
    }

    /** نفس الكلام للحد الأدنى : تجديد غيّره من 0 لـ 900 */
    public function test_each_term_uses_its_own_minimum_after_a_decrease(): void
    {
        $lg = $this->quarterlyLg(10, 12, ['lg_amount' => 1000000, 'lg_commission_amount' => 1000]);
        $renewalId = (int) DB::table('lg_renewal_date_histories')->insertGetId([
            'company_id' => $this->company->id,
            'letter_of_guarantee_issuance_id' => $lg->id,
            'renewal_date' => now()->addMonths(14)->format('Y-m-d'),
            'fees_amount' => 0,
            'min_lg_commission_fees' => 900,
            'previous_min_lg_commission_fees' => 0,
        ]);
        DB::table('letter_of_guarantee_issuances')->where('id', $lg->id)->update(['min_lg_commission_fees' => 900]);
        $this->storeCommissionRows($lg->fresh(), $renewalId, now()->addMonths(2)->format('Y-m-d'), 12);

        $this->decrease($lg, now()->subMonths(9)->format('Y-m-d'), 500000);

        $this->assertSame([1000.0, 500.0, 500.0, 500.0, 900.0, 900.0, 900.0, 900.0], $this->credits($lg));
    }

    /**
     * * تعديل تخفيض لخطاب الـ facility بتاعته اتمسحت : التعديل بيرجع برسالة
     * * فشل ، فالأرباع ماتتغيرش
     */
    public function test_a_decrease_edit_that_fails_on_a_missing_facility_leaves_the_quarters(): void
    {
        $lg = $this->bigLg(['source' => LetterOfGuaranteeIssuance::LG_FACILITY, 'lg_facility_id' => null]);
        $history = LetterOfGuaranteeIssuanceAdvancedPaymentHistory::create([
            'letter_of_guarantee_issuance_id' => $lg->id,
            'company_id' => $this->company->id,
            'date' => now()->subMonths(2)->format('Y-m-d'),
            'amount' => 8294461.75,
        ]);
        $creditsBefore = $this->credits($lg);

        $this->post(route('advanced.lg.payment.edit.amount.to.be.decreased', [
            'company' => $this->company->id,
            'lgAdvancedPaymentHistory' => $history->id,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
        ]), ['decrease_date' => now()->subMonths(8)->format('Y-m-d'), 'amount_to_be_decreased' => 8294461.75])->assertSessionHas('fail');

        $this->assertSame($creditsBefore, $this->credits($lg));
    }

    public function test_moving_a_decrease_earlier_recalculates_from_the_new_date(): void
    {
        $lg = $this->bigLg();
        $history = $this->decrease($lg, now()->subMonths(2)->format('Y-m-d'), 8294461.75);

        $this->post(route('advanced.lg.payment.edit.amount.to.be.decreased', [
            'company' => $this->company->id,
            'lgAdvancedPaymentHistory' => $history->id,
            'source' => self::SOURCE,
        ]), ['decrease_date' => now()->subMonths(8)->format('Y-m-d'), 'amount_to_be_decreased' => 8294461.75]);

        $this->assertSame([76915.44, 27148.67, 27148.67, 27148.67, 27148.67], $this->credits($lg));
    }

    public function test_moving_a_decrease_later_restores_the_quarters_before_it(): void
    {
        $lg = $this->bigLg();
        $history = $this->decrease($lg, now()->subMonths(8)->format('Y-m-d'), 8294461.75);

        $this->post(route('advanced.lg.payment.edit.amount.to.be.decreased', [
            'company' => $this->company->id,
            'lgAdvancedPaymentHistory' => $history->id,
            'source' => self::SOURCE,
        ]), ['decrease_date' => now()->subMonths(2)->format('Y-m-d'), 'amount_to_be_decreased' => 8294461.75]);

        $this->assertSame([76915.44, 76915.44, 76915.44, 27148.67, 27148.67], $this->credits($lg));
    }

    public function test_deleting_a_decrease_restores_the_original_commission(): void
    {
        $lg = $this->bigLg();
        $history = $this->decrease($lg, now()->subMonths(5)->format('Y-m-d'), 8294461.75);

        $this->delete(route('delete.lg.advanced.payment', [
            'company' => $this->company->id,
            'lgAdvancedPaymentHistory' => $history->id,
        ]));

        $this->assertNull(LetterOfGuaranteeIssuanceAdvancedPaymentHistory::find($history->id));
        $this->assertSame([76915.44, 76915.44, 76915.44, 76915.44, 76915.44], $this->credits($lg));
    }
}
