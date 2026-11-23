<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LgRenewalDateHistory;
use App\Services\Api\OdooSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * * ر2 : قيد رسوم التجديد في أودو
 *
 * * قبل كده إضافة رسوم التجديد ومسحها كانوا بيروحوا أودو في نص العملية.
 * * مثال : خطاب عليه تجديدين رسومهم 500 و 700. الحذف مسح الـ 500 من أودو ،
 * * وبعدين حاجة فشلت فالحذف رجع عندنا ، والـ 500 اختفت من أودو بس
 *
 * * دلوقتي الحفظ عندنا بيخلص الأول ، وبعدين أودو. وتعديل الرسوم بيعمل
 * * القيد الجديد الأول وبعدين يمسح القديم ، زي Confirm
 */
class LgRenewalFeesOdooTest extends LgCommissionTestCase
{
    /** خطاب اتصدر من 14 شهر وانتهى من شهرين */
    private function expiredLg(): LetterOfGuaranteeIssuance
    {
        $lg = $this->makeLg([
            'issuance_date' => now()->subMonths(14)->format('Y-m-d'),
            'renewal_date' => now()->subMonths(2)->format('Y-m-d'),
        ]);
        $this->storeCommissionRows($lg);

        return $lg;
    }

    private function renew(LetterOfGuaranteeIssuance $lg, int $monthsFromNow, string $feesAmount)
    {
        return $this->post(route('store.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
        ]), [
            'renewal_date' => now()->addMonths($monthsFromNow)->format('m/d/Y'),
            'fees_amount' => $feesAmount,
            'expiry_date' => $lg->fresh()->renewal_date,
        ]);
    }

    /** أول تجديد : تاريخ الانتهاء القديم من شهرين ، والتجديد لبعد 10 شهور (أو $renewalMonthsFromNow) */
    private function editFirstRenewal(LetterOfGuaranteeIssuance $lg, LgRenewalDateHistory $renewal, string $feesAmount, int $renewalMonthsFromNow = 10)
    {
        return $this->patch(route('update.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'LgRenewalDateHistory' => $renewal->id,
        ]), [
            'renewal_date' => now()->addMonths($renewalMonthsFromNow)->format('m/d/Y'),
            'fees_amount' => $feesAmount,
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

    private function deleteLg(LetterOfGuaranteeIssuance $lg)
    {
        return $this->delete(route('delete.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
        ]));
    }

    private function latestRenewal(LetterOfGuaranteeIssuance $lg): LgRenewalDateHistory
    {
        return LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->latest('id')->firstOrFail();
    }

    /** خطاب اتجدد برسوم 500 ، وقيدها في أودو */
    private function renewedLgWithFee(): array
    {
        $lg = $this->expiredLg();
        $this->renew($lg, 10, '500')->assertSessionHasNoErrors();
        $renewal = $this->latestRenewal($lg);
        $feeEntryId = (int) $renewal->renewal_fees_journal_entry_id;
        $this->assertGreaterThan(0, $feeEntryId, 'the renewal fee went to Odoo');
        $this->odoo->calls = [];

        return [$lg, $renewal, $feeEntryId];
    }

    /**
     * * آخر خطوة في إضافة التجديد وتعديله وحذفه هي تحديث تاريخ الخطاب. لو
     * * فشلت ، كل اللي اتعمل قبلها لازم يرجع ، ومفيش حاجة تروح أودو
     */
    private function failTheLastStepOfTheRenewalAction(): void
    {
        LetterOfGuaranteeIssuance::updating(function () {
            throw new RuntimeException('a later step of the renewal failed');
        });
    }

    /**
     * * اللي اتبعت لأودو لحد آخر خطوة جوه العملية : تحديث تاريخ الخطاب
     * * ('updated') في التجديد ، ومسح الخطاب نفسه ('deleted') في حذفه. لازم
     * * يبقى فاضي ، لأن أودو بيتكلم بعد ما الحفظ يخلص
     */
    private function odooCallsAtTheLastStepOfTheAction(string $event): \Illuminate\Support\Collection
    {
        $seen = collect();
        $record = function () use ($seen) {
            $seen->push($this->odoo->calls);
        };
        match ($event) {
            'updated' => LetterOfGuaranteeIssuance::updated($record),
            'deleted' => LetterOfGuaranteeIssuance::deleted($record),
        };

        return $seen;
    }

    /* ───────────── الحفظ كله أو مفيش ───────────── */

    public function test_a_renewal_that_fails_midway_saves_nothing_and_sends_nothing(): void
    {
        $lg = $this->expiredLg();
        $commissionRowsBefore = $this->commissionRows($lg)->count();
        $this->failTheLastStepOfTheRenewalAction();

        $this->renew($lg, 10, '500')->assertStatus(500);

        $this->assertSame(0, LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->count(), 'no half-saved renewal');
        $this->assertSame($commissionRowsBefore, $this->commissionRows($lg)->count(), 'no renewal quarters');
        $this->assertSame([], $this->odoo->calls, 'no renewal fee in Odoo');
    }

    /** ربع في التجديد متأكد في أودو : قيده كمان لازم مايتمسحش لو العملية رجعت */
    private function confirmFirstRenewalQuarter(LetterOfGuaranteeIssuance $lg, LgRenewalDateHistory $renewal): int
    {
        $row = $this->commissionRows($lg)->where('lg_renewal_date_history_id', $renewal->id)->first();
        DB::table('current_account_bank_statements')->where('id', $row->id)->update(['lg_commission_fees_journal_entry_id' => 801]);

        return 801;
    }

    public function test_a_renewal_edit_that_fails_midway_changes_nothing_and_sends_nothing(): void
    {
        [$lg, $renewal] = $this->renewedLgWithFee();
        $confirmedQuarterEntryId = $this->confirmFirstRenewalQuarter($lg, $renewal);
        $renewalRowIds = $this->commissionRows($lg)->where('lg_renewal_date_history_id', $renewal->id)->pluck('id')->all();
        $this->failTheLastStepOfTheRenewalAction();

        // تاريخ تجديد جديد ، عشان تحديث تاريخ الخطاب (آخر خطوة) يتنفذ فعلًا
        $this->editFirstRenewal($lg, $renewal, '650', 13)->assertStatus(500);

        $this->assertSame(500.0, (float) $renewal->fresh()->fees_amount);
        $this->assertSame($renewalRowIds, $this->commissionRows($lg)->where('lg_renewal_date_history_id', $renewal->id)->pluck('id')->all(), 'the renewal quarters are untouched');
        $this->assertNotContains($confirmedQuarterEntryId, $this->odoo->unlinked, 'the confirmed quarter is still in Odoo');
        $this->assertSame([], $this->odoo->calls, 'the fee entry in Odoo is untouched');
    }

    public function test_a_renewal_delete_that_fails_midway_deletes_nothing_and_sends_nothing(): void
    {
        [$lg, $renewal] = $this->renewedLgWithFee();
        $confirmedQuarterEntryId = $this->confirmFirstRenewalQuarter($lg, $renewal);
        $this->failTheLastStepOfTheRenewalAction();

        $this->deleteRenewal($lg, $renewal)->assertStatus(500);

        $this->assertNotNull(LgRenewalDateHistory::find($renewal->id));
        $this->assertNotEmpty($this->commissionRows($lg)->where('lg_renewal_date_history_id', $renewal->id), 'the renewal quarters are still here');
        $this->assertNotContains($confirmedQuarterEntryId, $this->odoo->unlinked, 'the confirmed quarter is still in Odoo');
        $this->assertSame([], $this->odoo->calls, 'the fee entry is still in Odoo');
    }

    /* ───────────── إضافة تجديد ───────────── */

    public function test_renewing_sends_the_fee_to_odoo_after_the_renewal_is_saved(): void
    {
        $lg = $this->expiredLg();
        $callsAtTheLastStep = $this->odooCallsAtTheLastStepOfTheAction('updated');

        $this->renew($lg, 10, '500')->assertSessionHasNoErrors();

        $this->assertSame([[]], $callsAtTheLastStep->all(), 'nothing reaches Odoo while the renewal is being saved');
        $this->assertSame([500.0], $this->odoo->createdAmounts());
        $this->assertSame($this->odoo->lastCreatedJournalEntryId(), (int) $this->latestRenewal($lg)->renewal_fees_journal_entry_id);
    }

    public function test_a_renewal_dated_before_the_integration_start_sends_no_fee(): void
    {
        $lg = $this->expiredLg();
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_integration_start_date' => now()->subMonth()->format('Y-m-d')]);

        $this->renew($lg, 10, '500')->assertSessionHasNoErrors()->assertSessionMissing('fail');

        $this->assertSame([], $this->odoo->calls);
        $this->assertNull($this->latestRenewal($lg)->renewal_fees_journal_entry_id);
    }

    public function test_a_renewal_is_saved_in_full_when_odoo_refuses_the_fee(): void
    {
        $lg = $this->expiredLg();
        $this->odoo->failOnCreate = true;

        $this->renew($lg, 10, '500')->assertRedirect()->assertSessionHas('fail');

        $renewal = $this->latestRenewal($lg);
        $this->assertSame(now()->addMonths(10)->format('Y-m-d'), $lg->fresh()->renewal_date, 'the LG got its new expiry date');
        $this->assertNotEmpty($this->commissionRows($lg)->where('lg_renewal_date_history_id', $renewal->id), 'the renewal quarters were posted');
        $this->assertNull($renewal->renewal_fees_journal_entry_id);
    }

    /* ───────────── حذف الخطاب ───────────── */

    public function test_a_failed_lg_delete_leaves_the_renewal_fee_in_odoo(): void
    {
        [$lg, $renewal, $feeEntryId] = $this->renewedLgWithFee();
        // آخر خطوة في حذف الخطاب (بعد مسح تجديداته) هي اللي بتفشل
        LetterOfGuaranteeIssuance::deleting(function () {
            throw new RuntimeException('a later step of the delete failed');
        });

        $this->deleteLg($lg)->assertStatus(500);

        $this->assertNotNull(LetterOfGuaranteeIssuance::find($lg->id), 'the LG is still here');
        $this->assertNotNull(LgRenewalDateHistory::find($renewal->id), 'its renewal is still here');
        $this->assertNotContains($feeEntryId, $this->odoo->unlinked, 'so its renewal fee is still in Odoo too');
    }

    public function test_deleting_a_renewed_lg_unlinks_every_renewal_fee_after_the_delete(): void
    {
        $lg = $this->expiredLg();
        $this->renew($lg, 10, '500')->assertSessionHasNoErrors();
        $this->renew($lg, 22, '700')->assertSessionHasNoErrors();
        $feeEntryIds = LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)
            ->whereNotNull('renewal_fees_journal_entry_id')
            ->pluck('renewal_fees_journal_entry_id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();
        $this->assertCount(2, $feeEntryIds);
        $this->odoo->calls = [];
        $callsAtTheLastStep = $this->odooCallsAtTheLastStepOfTheAction('deleted');

        $this->deleteLg($lg)->assertRedirect();

        $this->assertSame([[]], $callsAtTheLastStep->all(), 'nothing is unlinked while the delete is still open');
        $unlinked = $this->odoo->unlinked;
        sort($unlinked);
        $this->assertSame($feeEntryIds, $unlinked);
        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
    }

    /** زي مسح قيود الخطاب نفسه : الحذف بيكمّل ، والرسالة بتظهر */
    public function test_deleting_a_renewed_lg_goes_on_when_odoo_refuses_the_fee_unlink(): void
    {
        [$lg, , $feeEntryId] = $this->renewedLgWithFee();
        $this->odoo->failUnlinkFor = [$feeEntryId];

        $this->deleteLg($lg)->assertRedirect()->assertSessionHas('fail');

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
        $this->assertSame(0, LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $lg->id)->count());
    }

    /* ───────────── تعديل التجديد ───────────── */

    public function test_editing_a_renewal_fee_creates_the_new_entry_before_it_unlinks_the_old_one(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();

        $this->editFirstRenewal($lg, $renewal, '650')->assertSessionHasNoErrors();

        $newEntryId = $this->odoo->lastCreatedJournalEntryId();
        $this->assertSame(['create:'.$newEntryId, 'unlink:'.$oldEntryId], $this->odoo->calls);
        $this->assertSame(650.0, end($this->odoo->created)['amount']);
        $this->assertSame($newEntryId, (int) $renewal->fresh()->renewal_fees_journal_entry_id);
    }

    public function test_when_odoo_refuses_to_unlink_the_old_fee_the_new_one_is_removed(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();
        $this->odoo->failUnlinkFor = [$oldEntryId];

        $this->editFirstRenewal($lg, $renewal, '650')->assertRedirect()->assertSessionHas('fail');

        $newEntryId = $this->odoo->lastCreatedJournalEntryId();
        $this->assertSame(['create:'.$newEntryId, 'unlink:'.$newEntryId], $this->odoo->calls, 'only one fee entry stays in Odoo');
        $this->assertSame($oldEntryId, (int) $renewal->fresh()->renewal_fees_journal_entry_id, 'the renewal still points to the entry that is in Odoo');
        $this->assertSame(650.0, (float) $renewal->fresh()->fees_amount, 'the edit is saved here');
    }

    public function test_when_odoo_refuses_the_new_fee_the_old_one_stays(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();
        $this->odoo->failOnCreate = true;

        $this->editFirstRenewal($lg, $renewal, '650')->assertRedirect()->assertSessionHas('fail');

        $this->assertSame([], $this->odoo->calls, 'the old fee is not unlinked');
        $this->assertSame($oldEntryId, (int) $renewal->fresh()->renewal_fees_journal_entry_id);
        $this->assertSame(650.0, (float) $renewal->fresh()->fees_amount, 'the edit is saved here');
    }

    public function test_a_fee_dated_before_the_integration_start_unlinks_the_old_entry_and_clears_the_link(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_integration_start_date' => now()->subMonth()->format('Y-m-d')]);

        $this->editFirstRenewal($lg, $renewal, '650')->assertSessionHasNoErrors();

        $this->assertSame(['unlink:'.$oldEntryId], $this->odoo->calls);
        $this->assertNull($renewal->fresh()->renewal_fees_journal_entry_id, 'a later delete must not try to unlink it again');
        $this->assertNull($renewal->fresh()->renewal_fees_account_bank_statement_odoo_id);
    }

    public function test_when_no_new_fee_is_due_and_the_old_unlink_fails_the_link_stays(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_integration_start_date' => now()->subMonth()->format('Y-m-d')]);
        $this->odoo->failUnlinkFor = [$oldEntryId];

        $this->editFirstRenewal($lg, $renewal, '650')->assertRedirect()->assertSessionHas('fail');

        $this->assertSame([], $this->odoo->calls);
        $this->assertSame($oldEntryId, (int) $renewal->fresh()->renewal_fees_journal_entry_id, 'the entry is still in Odoo, so a later delete must still find it');
    }

    /**
     * * تعديلين خطواتهم في أودو اتنفذت بعد التانيين : التاني لازم يقرا رقم
     * * القيد اللي الأول عمله ، مش الرقم اللي كان موجود وقت ما الطلب بدأ
     */
    public function test_two_edits_in_a_row_replace_the_entry_of_the_previous_edit(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();

        OdooSync::transaction(function () use ($lg, $renewal) {
            $this->editFirstRenewal($lg, $renewal, '600')->assertSessionHasNoErrors();
            $this->editFirstRenewal($lg, $renewal, '700')->assertSessionHasNoErrors();
        });

        [$firstEditEntryId, $secondEditEntryId] = array_slice(array_column($this->odoo->created, 'journal_entry_id'), -2);
        $this->assertSame([
            'create:'.$firstEditEntryId, 'unlink:'.$oldEntryId,
            'create:'.$secondEditEntryId, 'unlink:'.$firstEditEntryId,
        ], $this->odoo->calls);
        $this->assertSame($secondEditEntryId, (int) $renewal->fresh()->renewal_fees_journal_entry_id);
    }

    /** تجديد اتحفظ وأودو رفض رسومه : تعديله بعد كده هو اللي بيبعتها */
    public function test_editing_a_renewal_without_a_fee_entry_creates_one(): void
    {
        $lg = $this->expiredLg();
        $this->odoo->failOnCreate = true;
        $this->renew($lg, 10, '500')->assertSessionHas('fail');
        $renewal = $this->latestRenewal($lg);
        $this->assertNull($renewal->renewal_fees_journal_entry_id);
        $this->odoo->failOnCreate = false;
        $this->odoo->calls = [];

        $this->editFirstRenewal($lg, $renewal, '650')->assertSessionHasNoErrors();

        $newEntryId = $this->odoo->lastCreatedJournalEntryId();
        $this->assertSame(['create:'.$newEntryId], $this->odoo->calls, 'nothing to unlink');
        $this->assertSame($newEntryId, (int) $renewal->fresh()->renewal_fees_journal_entry_id);
    }

    public function test_when_both_unlinks_fail_both_entry_ids_are_logged(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();
        $this->odoo->failOnUnlink = true;
        Log::spy();

        $this->editFirstRenewal($lg, $renewal, '650')->assertRedirect()->assertSessionHas('fail');

        $newEntryId = $this->odoo->lastCreatedJournalEntryId();
        $this->assertSame(['create:'.$newEntryId], $this->odoo->calls);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => str_contains($message, 'a new Odoo entry was left behind')
            && $context['new_journal_entry_id'] === $newEntryId
            && $context['old_journal_entry_id'] === $oldEntryId
            && $context['lg_renewal_date_history_id'] === $renewal->id)->once();
        $this->assertSame($oldEntryId, (int) $renewal->fresh()->renewal_fees_journal_entry_id);
    }

    /** شركة عندها أودو من غير إعدادات أودو : الرسوم مابتتبعتش ، والقديم بيتمسح */
    public function test_without_odoo_settings_no_fee_is_sent_and_the_old_one_is_unlinked(): void
    {
        [$lg, $renewal, $oldEntryId] = $this->renewedLgWithFee();
        DB::table('odoo_settings')->where('company_id', $this->company->id)->delete();

        $this->renew($lg, 22, '700')->assertSessionHasNoErrors()->assertSessionMissing('fail');
        $this->assertSame([], $this->odoo->calls, 'a new renewal sends nothing');

        $this->editFirstRenewal($lg, $renewal, '650')->assertSessionHasNoErrors()->assertSessionMissing('fail');
        $this->assertSame(['unlink:'.$oldEntryId], $this->odoo->calls);
        $this->assertNull($renewal->fresh()->renewal_fees_journal_entry_id);
    }

    /* ───────────── حذف التجديد ───────────── */

    public function test_deleting_a_renewal_keeps_the_delete_when_odoo_refuses_the_unlink(): void
    {
        [$lg, $renewal, $feeEntryId] = $this->renewedLgWithFee();
        $this->odoo->failUnlinkFor = [$feeEntryId];

        $this->deleteRenewal($lg, $renewal)->assertRedirect()->assertSessionHas('fail');

        $this->assertNull(LgRenewalDateHistory::find($renewal->id));
        $this->assertSame(0, $this->commissionRows($lg)->where('lg_renewal_date_history_id', $renewal->id)->count());
        $this->assertSame(now()->subMonths(2)->format('Y-m-d'), $lg->fresh()->renewal_date, 'the LG is back on its old expiry date');
    }

    public function test_deleting_a_renewal_unlinks_its_fee_after_the_delete(): void
    {
        [$lg, $renewal, $feeEntryId] = $this->renewedLgWithFee();
        $callsAtTheLastStep = $this->odooCallsAtTheLastStepOfTheAction('updated');

        $this->deleteRenewal($lg, $renewal)->assertRedirect();

        $this->assertSame([[]], $callsAtTheLastStep->all(), 'nothing is unlinked while the delete is still open');
        $this->assertSame(['unlink:'.$feeEntryId], $this->odoo->calls);
    }

    /* ───────────── شركة مالهاش Odoo ───────────── */

    public function test_a_company_without_odoo_sends_nothing_for_renewal_fees(): void
    {
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $lg = $this->expiredLg();

        $this->renew($lg, 10, '500')->assertSessionHasNoErrors();
        $renewal = $this->latestRenewal($lg);
        $this->editFirstRenewal($lg, $renewal, '650')->assertSessionHasNoErrors();
        $this->deleteRenewal($lg, $renewal)->assertRedirect();

        $this->assertSame([], $this->odoo->calls);
        $this->assertNull(LgRenewalDateHistory::find($renewal->id));
    }
}
