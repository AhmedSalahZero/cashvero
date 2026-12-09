<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use App\Http\Controllers\LetterOfGuaranteeIssuanceController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * * 3S ، 27-11-2026 : المستخدم داس تأكيد الالغاء مرتين في ثانية ، فاتعمل رد
 * * الغطاء النقدي (30,249.56) و رجوع قيمة الخطاب لحد التسهيل (151,247.80)
 * * مرتين . الطلب التاني لازم يترفض من غير ما يكتب حاجة ، و نفس الكلام
 * * لـ Back To Running
 */
class LgCancelTwiceTest extends LgCommissionTestCase
{
    private const SOURCE = LetterOfGuaranteeIssuance::LG_FACILITY;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $this->company->refresh();
    }

    private function cashCoveredLg(array $attributes = []): LetterOfGuaranteeIssuance
    {
        return $this->makeLg(array_merge([
            'source' => self::SOURCE,
            'issuance_date' => '2025-11-13',
            'renewal_date' => '2027-11-13',
            'lg_amount' => 151247.80,
            'cash_cover_rate' => 20,
            'cash_cover_amount' => 30249.56,
            'lg_commission_rate' => 0,
            'lg_commission_amount' => 0,
            'cash_cover_deducted_from_account_id' => $this->account->id,
        ], $attributes));
    }

    private function postCancel(LetterOfGuaranteeIssuance $lg, string $date = '2026-11-24')
    {
        return $this->post(route('cancel.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => self::SOURCE,
        ]), ['cancellation_date' => $date]);
    }

    private function postBackToRunning(LetterOfGuaranteeIssuance $lg)
    {
        return $this->post(route('back.to.running.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => self::SOURCE,
        ]));
    }

    private function refundRows(LetterOfGuaranteeIssuance $lg)
    {
        return DB::table('current_account_bank_statements')
            ->where('letter_of_guarantee_issuance_id', $lg->id)
            ->where('lg_advanced_payment_history_id', 0)
            ->where('is_debit', 1)
            ->get();
    }

    private function rowsOfType(string $table, LetterOfGuaranteeIssuance $lg, string $type): int
    {
        return DB::table($table)->where('letter_of_guarantee_issuance_id', $lg->id)->where('type', $type)->count();
    }

    public function test_a_second_cancel_is_refused_and_writes_nothing(): void
    {
        $lg = $this->cashCoveredLg();

        $this->postCancel($lg)->assertSessionHas('success');
        $second = $this->postCancel($lg);

        $this->assertSame(LetterOfGuaranteeIssuance::CANCELLED, $lg->fresh()->status);
        $this->assertSame(1, $this->rowsOfType('letter_of_guarantee_statements', $lg, LetterOfGuaranteeIssuance::FOR_CANCELLATION));
        $this->assertSame(1, $this->rowsOfType('letter_of_guarantee_cash_cover_statements', $lg, LetterOfGuaranteeIssuance::FOR_CANCELLATION));
        $refunds = $this->refundRows($lg);
        $this->assertCount(1, $refunds);
        $this->assertEqualsWithDelta(30249.56, (float) $refunds->first()->debit, 0.001);
        $second->assertSessionHas('fail');
    }

    public function test_an_expired_lg_still_cancels(): void
    {
        $lg = $this->cashCoveredLg(['renewal_date' => '2026-11-13']);
        $this->assertTrue($lg->isExpired(), 'setup: the LG is past its renewal date');

        $this->postCancel($lg)->assertSessionHas('success');

        $this->assertSame(LetterOfGuaranteeIssuance::CANCELLED, $lg->fresh()->status);
        $this->assertCount(1, $this->refundRows($lg));
    }

    public function test_a_second_back_to_running_is_refused_and_keeps_the_cash_cover(): void
    {
        $lg = $this->cashCoveredLg();
        $this->postCancel($lg)->assertSessionHas('success');

        $this->postBackToRunning($lg)->assertSessionHas('success');
        $second = $this->postBackToRunning($lg);

        $this->assertSame(LetterOfGuaranteeIssuance::RUNNING, $lg->fresh()->status);
        $cover = DB::table('letter_of_guarantee_cash_cover_statements')
            ->where('letter_of_guarantee_issuance_id', $lg->id)->where('type', 'debit-lg-amount')->get();
        $this->assertCount(1, $cover);
        $this->assertEqualsWithDelta(30249.56, (float) $cover->first()->debit, 0.001);
        $this->assertSame(0, $this->rowsOfType('letter_of_guarantee_statements', $lg, LetterOfGuaranteeIssuance::FOR_CANCELLATION));
        $this->assertCount(0, $this->refundRows($lg));
        $second->assertSessionHas('fail');
    }

    /**
     * * 3S : الطلب التاني قرا الخطاب قبل ما الاول يخلص ، فكان شايفه لسه ساري . هنا
     * * الطلب التاني بيتنادى بنسخة من الخطاب اتقرت قبل الالغاء الاول ، و الـ lock
     * * هو اللي لازم يقرا الحالة الحقيقية
     */
    public function test_a_second_cancel_that_read_the_lg_before_the_first_one_finished_is_refused(): void
    {
        $lg = $this->cashCoveredLg();
        $readBeforeTheFirstCancel = LetterOfGuaranteeIssuance::findOrFail($lg->id);

        $this->postCancel($lg)->assertSessionHas('success');
        $second = app(LetterOfGuaranteeIssuanceController::class)->cancel(
            $this->company, Request::create('/', 'POST', ['cancellation_date' => '2026-11-24']), $readBeforeTheFirstCancel, self::SOURCE
        );

        $this->assertCount(1, $this->refundRows($lg));
        $this->assertSame(1, $this->rowsOfType('letter_of_guarantee_statements', $lg, LetterOfGuaranteeIssuance::FOR_CANCELLATION));
        $this->assertSame(1, $this->rowsOfType('letter_of_guarantee_cash_cover_statements', $lg, LetterOfGuaranteeIssuance::FOR_CANCELLATION));
        $this->assertSame(__('This letter of guarantee is already cancelled.'), $second->getSession()->get('fail'));
    }

    public function test_a_second_back_to_running_that_read_the_lg_before_the_first_one_finished_is_refused(): void
    {
        $lg = $this->cashCoveredLg();
        $this->postCancel($lg)->assertSessionHas('success');
        $readBeforeTheFirstBack = LetterOfGuaranteeIssuance::findOrFail($lg->id);

        $this->postBackToRunning($lg)->assertSessionHas('success');
        app(LetterOfGuaranteeIssuanceController::class)->backToRunningStatus(
            $this->company, Request::create('/', 'POST'), $readBeforeTheFirstBack, self::SOURCE
        );

        $cover = DB::table('letter_of_guarantee_cash_cover_statements')
            ->where('letter_of_guarantee_issuance_id', $lg->id)->where('type', 'debit-lg-amount')->get();
        $this->assertCount(1, $cover);
        $this->assertEqualsWithDelta(30249.56, (float) $cover->first()->debit, 0.001);
    }
}
