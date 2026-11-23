<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\CurrentAccountBankStatement;
use App\Models\LetterOfGuaranteeIssuance;
use App\Services\Api\OdooSync;
use Illuminate\Support\Facades\DB;

/**
 * * زرار Confirm على صف عمولة في كشف الحساب (update.commission.fees)
 *
 * * - أول ربع لخطاب جديد : قيد الإصدار يتمسح ويتعمل الجديد مكانه ، من غير تكرار
 * * - أي ربع : Confirm مرتين بيبدّل القيد ، مش بيكرره
 * * - أودو بيتعمل الأول ، ولو فشل الصف عندنا مايتغيرش
 * * - مستخدم مالوش Odoo credentials في شركة مربوطة : ممنوع برسالة
 * * - الصف لازم يكون صف عمولة تبع نفس الشركة (IDOR)
 * * - صف عمولة اعتماد (LC) : رسالة بدل 500
 */
class LgCommissionConfirmTest extends LgCommissionTestCase
{
    private function issue(LetterOfGuaranteeIssuance $lg): LetterOfGuaranteeIssuance
    {
        OdooSync::transaction(function () use ($lg) {
            $lg->handleIssuanceAndCommissionFeesForOdoo();
            $this->storeCommissionRows($lg);
        });

        return $lg->fresh();
    }

    private function confirm(CurrentAccountBankStatement $row, float $credit, ?string $date = null, array $overrides = [])
    {
        return $this->post(route('update.commission.fees', ['company' => $this->company->id]), array_merge([
            'statement_model_name' => 'CurrentAccountBankStatement',
            'statement_id' => $row->id,
            'credit' => (string) $credit,
            'date' => $date ?? $row->date,
        ], $overrides));
    }

    /** خطاب صفوفه في الماضي عشان تبقى active وتظهر في الكشف */
    private function pastLg(array $attributes = []): LetterOfGuaranteeIssuance
    {
        return $this->makeLg(array_merge(['issuance_date' => now()->subMonths(7)->format('Y-m-d')], $attributes));
    }

    /* ───────────── أول ربع ───────────── */

    public function test_confirming_the_first_quarter_of_a_new_lg_replaces_the_issuance_entry(): void
    {
        $lg = $this->issue($this->pastLg());
        $issuanceEntryId = (int) $lg->commission_fees_journal_entry_id;
        $first = $this->commissionRows($lg)->first();

        $this->confirm($first, 4800)->assertSessionMissing('fail');

        $this->assertSame([$issuanceEntryId], $this->odoo->unlinked, 'the issuance entry is replaced, not duplicated');
        $first->refresh();
        $this->assertSame(4800.0, (float) $first->credit);
        $this->assertSame($this->odoo->lastCreatedJournalEntryId(), (int) $first->lg_commission_fees_journal_entry_id);
        $lg->refresh();
        $this->assertSame($this->odoo->lastCreatedJournalEntryId(), (int) $lg->commission_fees_journal_entry_id, 'the LG points at the first quarter entry that is in Odoo now');
        $this->assertSame($first->odoo_lg_commission_fees_reference, $lg->odoo_commission_fees_reference);
    }

    /**
     * * قرار : الإصلاح للخطابات الجديدة بس. الخطاب القديم صفه الأول
     * * مالوش قيد ، فـ Confirm بيعمل قيد جديد زي النهارده
     */
    public function test_an_old_lg_first_quarter_keeps_todays_behaviour(): void
    {
        $lg = $this->pastLg(['commission_fees_journal_entry_id' => 555, 'odoo_commission_fees_reference' => 'OLD/555']);
        $this->storeCommissionRows($lg);
        $first = $this->commissionRows($lg)->first();

        $this->confirm($first, 5000)->assertSessionMissing('fail');

        $this->assertSame([], $this->odoo->unlinked);
        $this->assertCount(1, $this->odoo->created);
        $this->assertSame(555, (int) $lg->fresh()->commission_fees_journal_entry_id);
    }

    /** مسح القديم فشل ، فالجديد اتمسح : الخطاب والصف يفضلوا على القديم */
    public function test_a_failed_first_quarter_replace_keeps_the_lg_on_its_entry(): void
    {
        $lg = $this->issue($this->pastLg());
        $issuanceEntryId = (int) $lg->commission_fees_journal_entry_id;
        $first = $this->commissionRows($lg)->first();
        $this->odoo->failUnlinkFor = [$issuanceEntryId];

        $this->confirm($first, 4800)->assertSessionHas('fail');

        $this->assertSame($issuanceEntryId, (int) $lg->fresh()->commission_fees_journal_entry_id);
        $this->assertSame($issuanceEntryId, (int) $first->fresh()->lg_commission_fees_journal_entry_id);
    }

    /**
     * * تاب تاني خلّص Confirm على نفس الربع بعد ما الخطاب اتقري هنا وقبل
     * * القفل : الخطاب لازم ينتقل للقيد الجديد بتاع الطلب ده ، مش يفضل على
     * * قيد اتمسح
     */
    public function test_the_lg_follows_the_row_even_when_it_was_read_before_another_confirm(): void
    {
        $lg = $this->issue($this->pastLg());
        $first = $this->commissionRows($lg)->first();
        $otherTabEntryId = 777777;
        $done = false;
        LetterOfGuaranteeIssuance::retrieved(function (LetterOfGuaranteeIssuance $retrieved) use ($lg, $first, $otherTabEntryId, &$done) {
            if ($done || $retrieved->id !== $lg->id) {
                return;
            }
            $done = true;
            // التاب التاني بدّل القيد على الخطاب وعلى الصف
            DB::table('letter_of_guarantee_issuances')->where('id', $lg->id)->update(['commission_fees_journal_entry_id' => $otherTabEntryId]);
            DB::table('current_account_bank_statements')->where('id', $first->id)->update(['lg_commission_fees_journal_entry_id' => $otherTabEntryId]);
        });

        $this->confirm($first, 4900)->assertSessionMissing('fail');

        $newEntryId = $this->odoo->lastCreatedJournalEntryId();
        $this->assertContains($otherTabEntryId, $this->odoo->unlinked);
        $this->assertSame($newEntryId, (int) $first->fresh()->lg_commission_fees_journal_entry_id);
        $this->assertSame($newEntryId, (int) $lg->fresh()->commission_fees_journal_entry_id);
    }

    /* ───────────── أي ربع ───────────── */

    public function test_confirming_a_quarter_twice_replaces_the_previous_entry(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);

        $this->confirm($second, 5000)->assertSessionMissing('fail');
        $firstEntry = (int) $second->fresh()->lg_commission_fees_journal_entry_id;
        $this->confirm($second->fresh(), 5100)->assertSessionMissing('fail');

        $this->assertSame([$firstEntry], $this->odoo->unlinked);
        $this->assertSame($this->odoo->lastCreatedJournalEntryId(), (int) $second->fresh()->lg_commission_fees_journal_entry_id);
        $this->assertSame(5100.0, (float) $second->fresh()->credit);
    }

    /**
     * * الخطاب بيتنقل مع صف أول ربع بس. لو اتنقل مع ربع تاني ، صفحة تغيير
     * * تاريخ الرصيد الافتتاحي هتسيب قيد الربع التاني في أودو على إنه قيد
     * * الخطاب ، وحذف الخطاب مش هيمسح قيد الإصدار مرة واحدة زي ما هو متوقع
     */
    public function test_replacing_the_entry_of_another_quarter_leaves_the_lg_on_its_own_entry(): void
    {
        $lg = $this->issue($this->pastLg());
        $issuanceEntryId = (int) $lg->commission_fees_journal_entry_id;
        $issuanceReference = $lg->odoo_commission_fees_reference;
        $second = $this->commissionRows($lg)->get(1);

        $this->confirm($second, 5000)->assertSessionMissing('fail');
        $this->confirm($second->fresh(), 5100)->assertSessionMissing('fail');

        $this->assertCount(1, $this->odoo->unlinked, 'the second quarter entry was replaced');
        $this->assertNotSame($issuanceEntryId, $this->odoo->unlinked[0]);
        $lg->refresh();
        $this->assertSame($issuanceEntryId, (int) $lg->commission_fees_journal_entry_id);
        $this->assertSame($issuanceReference, $lg->odoo_commission_fees_reference);
    }

    /** خطاب قديم : صفه الأول بياخد قيد بأول Confirm ، والتاني بيبدله من غير ما يلمس قيد الخطاب */
    public function test_an_old_lg_first_quarter_confirmed_twice_leaves_the_lg_on_its_own_entry(): void
    {
        $lg = $this->pastLg(['commission_fees_journal_entry_id' => 555, 'odoo_commission_fees_reference' => 'OLD/555']);
        $this->storeCommissionRows($lg);
        $first = $this->commissionRows($lg)->first();

        $this->confirm($first, 5000)->assertSessionMissing('fail');
        $rowEntry = (int) $first->fresh()->lg_commission_fees_journal_entry_id;
        $this->confirm($first->fresh(), 5100)->assertSessionMissing('fail');

        $this->assertSame([$rowEntry], $this->odoo->unlinked);
        $lg->refresh();
        $this->assertSame(555, (int) $lg->commission_fees_journal_entry_id);
        $this->assertSame('OLD/555', $lg->odoo_commission_fees_reference);
    }

    public function test_the_entry_goes_to_odoo_with_the_new_amount_and_date(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $newDate = now()->subMonths(3)->format('Y-m-d');

        $this->confirm($second, 4321.5, $newDate)->assertSessionMissing('fail');

        $entry = end($this->odoo->created);
        $this->assertSame(4321.5, $entry['amount']);
        $this->assertSame($newDate, $entry['date']);
        $this->assertSame($newDate, $second->fresh()->date);
    }

    /**
     * * المستخدمين بيدوسوا Confirm على أول ربع بعد الإصدار على طول بنفس
     * * المبلغ والتاريخ (وده كان بيعمل قيد مكرر). لو مفيش حاجة اتغيرت
     * * والصف عليه قيد ، مفيش حاجة تتبعت لأودو خالص
     */
    public function test_confirming_without_any_change_sends_nothing_to_odoo(): void
    {
        $lg = $this->issue($this->pastLg());
        $first = $this->commissionRows($lg)->first();
        $createdBefore = count($this->odoo->created);

        $this->confirm($first, (float) $first->credit, $first->date)->assertSessionMissing('fail');

        $this->assertCount($createdBefore, $this->odoo->created);
        $this->assertSame([], $this->odoo->unlinked);
        $this->assertSame((int) $lg->commission_fees_journal_entry_id, (int) $first->fresh()->lg_commission_fees_journal_entry_id);
    }

    public function test_changing_only_the_date_still_replaces_the_entry(): void
    {
        $lg = $this->issue($this->pastLg());
        $first = $this->commissionRows($lg)->first();
        $newDate = \Carbon\Carbon::make($first->date)->addDays(3)->format('Y-m-d');

        $this->confirm($first, (float) $first->credit, $newDate)->assertSessionMissing('fail');

        $this->assertSame([(int) $lg->commission_fees_journal_entry_id], $this->odoo->unlinked);
        $this->assertSame($newDate, $first->fresh()->date);
    }

    /**
     * * ربع تاريخه قبل بداية الربط ومالوش قيد : يتحفظ عندنا بس ، زي
     * * الإصدار والتجديد والإلغاء
     */
    public function test_a_quarter_before_the_integration_start_is_saved_locally_only(): void
    {
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_integration_start_date' => now()->addYear()->format('Y-m-d')]);
        $lg = $this->pastLg();
        $this->storeCommissionRows($lg);
        $second = $this->commissionRows($lg)->get(1);

        $this->confirm($second, 4321)->assertSessionMissing('fail');

        $this->assertSame([], $this->odoo->created);
        $this->assertSame(4321.0, (float) $second->fresh()->credit);
        $this->assertNull($second->fresh()->lg_commission_fees_journal_entry_id);
    }

    /* ───────────── فشل أودو ───────────── */

    public function test_nothing_changes_locally_when_odoo_fails_to_create(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->odoo->failOnCreate = true;

        $this->confirm($second, 9999, now()->subMonths(2)->format('Y-m-d'))->assertSessionHas('fail');

        $fresh = $second->fresh();
        $this->assertSame((float) $second->credit, (float) $fresh->credit);
        $this->assertSame($second->date, $fresh->date);
    }

    /**
     * * أودو رفض القيد الجديد (فترة مقفولة مثلًا) : القيد القديم لازم يفضل ،
     * * لأن الجديد بيتعمل الأول. قبل كده القديم كان بيتمسح الأول فالربع
     * * بيضيع من أودو
     */
    public function test_a_rejected_new_entry_keeps_the_old_one(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->confirm($second, 5000);
        $oldEntry = (int) $second->fresh()->lg_commission_fees_journal_entry_id;
        $this->odoo->failOnCreate = true;

        $this->confirm($second->fresh(), 7000)->assertSessionHas('fail');

        $fresh = $second->fresh();
        $this->assertSame([], $this->odoo->unlinked, 'the old entry is not touched');
        $this->assertSame($oldEntry, (int) $fresh->lg_commission_fees_journal_entry_id);
        $this->assertSame(5000.0, (float) $fresh->credit);
    }

    /**
     * * الجديد اتعمل بس القديم ما اتمسحش : الجديد بيتمسح ، والنتيجة كأن
     * * مفيش حاجة حصلت
     */
    public function test_a_failed_unlink_of_the_old_entry_removes_the_new_one(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->confirm($second, 5000);
        $before = $second->fresh();
        $oldEntry = (int) $before->lg_commission_fees_journal_entry_id;
        $this->odoo->failUnlinkFor = [$oldEntry];

        $this->confirm($before, 7000)->assertSessionHas('fail');

        $after = $second->fresh();
        $this->assertSame([$this->odoo->lastCreatedJournalEntryId()], $this->odoo->unlinked, 'the new entry is rolled back');
        $this->assertSame($oldEntry, (int) $after->lg_commission_fees_journal_entry_id);
        $this->assertSame((float) $before->credit, (float) $after->credit);
    }

    /**
     * * الحالة النادرة : مسح القديم فشل ومسح الجديد فشل كمان. الصف بيفضل
     * * على القديم والمبلغ مايتغيرش ، والجديد بيفضل في أودو (بيتسجل في الـ log)
     */
    public function test_when_both_unlinks_fail_the_row_keeps_the_old_entry(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->confirm($second, 5000);
        $before = $second->fresh();
        $this->odoo->failOnUnlink = true;

        $this->confirm($before, 7000)->assertSessionHas('fail');

        $after = $second->fresh();
        $this->assertSame((int) $before->lg_commission_fees_journal_entry_id, (int) $after->lg_commission_fees_journal_entry_id);
        $this->assertSame((float) $before->credit, (float) $after->credit);
    }

    /**
     * * بيانات ناقصة (المستفيد مش مربوط بأودو ، أو الحساب مالوش journal) :
     * * نقف قبل أي عملية في أودو
     */
    public function test_a_beneficiary_without_an_odoo_link_stops_before_any_odoo_change(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->confirm($second, 5000);
        $before = $second->fresh();
        $createdBefore = count($this->odoo->created);
        DB::table('partners')->where('id', $this->partnerId)->update(['odoo_id' => null]);

        $this->confirm($before, 7000)->assertSessionHas('fail');

        $this->assertSame([], $this->odoo->unlinked);
        $this->assertCount($createdBefore, $this->odoo->created);
        $this->assertSame((int) $before->lg_commission_fees_journal_entry_id, (int) $second->fresh()->lg_commission_fees_journal_entry_id);
        $this->assertSame(5000.0, (float) $second->fresh()->credit);
    }

    public function test_an_account_without_a_journal_stops_before_any_odoo_change(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->confirm($second, 5000);
        $before = $second->fresh();
        $createdBefore = count($this->odoo->created);
        DB::table('financial_institution_accounts')->where('id', $this->account->id)->update(['journal_id' => null]);

        $this->confirm($before, 7000)->assertSessionHas('fail');

        $this->assertSame([], $this->odoo->unlinked);
        $this->assertCount($createdBefore, $this->odoo->created);
        $this->assertSame(5000.0, (float) $second->fresh()->credit);
    }

    /**
     * * تابين على نفس الصف : الطلب التاني بيترفض لحد ما الأول يخلص
     */
    public function test_a_row_being_confirmed_elsewhere_is_rejected(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $createdBefore = count($this->odoo->created);
        $lock = \Illuminate\Support\Facades\Cache::lock('lg-commission-fees-row-'.$second->id, 30);
        $this->assertTrue($lock->get());

        try {
            $this->confirm($second, 7000)->assertSessionHas('fail');
        } finally {
            $lock->release();
        }

        $this->assertCount($createdBefore, $this->odoo->created);
        $this->assertSame((float) $second->credit, (float) $second->fresh()->credit);

        $this->confirm($second->fresh(), 7000)->assertSessionMissing('fail');
        $this->assertSame(7000.0, (float) $second->fresh()->credit, 'works again once the lock is released');
    }

    /**
     * * إعدادات أودو ناقصة : لازم نقف قبل ما نمسح القيد القديم
     */
    public function test_missing_odoo_settings_stop_before_the_old_entry_is_deleted(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->confirm($second, 5000);
        $before = $second->fresh();
        DB::table('odoo_settings')->where('company_id', $this->company->id)->update(['letter_of_guarantee_commission_fees_id' => null]);

        $this->confirm($before, 7000)->assertSessionHas('fail');

        $this->assertSame([], $this->odoo->unlinked);
        $this->assertSame((int) $before->lg_commission_fees_journal_entry_id, (int) $second->fresh()->lg_commission_fees_journal_entry_id);
        $this->assertSame(5000.0, (float) $second->fresh()->credit);
    }

    /* ───────────── المستخدم والشركة ───────────── */

    public function test_a_user_without_odoo_credentials_is_blocked_in_an_odoo_company(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);
        $this->actingAs($this->makeLgUser(withOdooCredentials: false));

        $this->confirm($second, 1)->assertSessionHas('fail');

        $this->assertSame((float) $second->credit, (float) $second->fresh()->credit);
        $this->assertSame([], $this->odoo->unlinked);
        $this->assertCount(1, $this->odoo->created, 'only the issuance entry');
    }

    public function test_a_company_without_odoo_updates_the_row_locally_only(): void
    {
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $lg = $this->pastLg();
        $this->storeCommissionRows($lg);
        $second = $this->commissionRows($lg)->get(1);

        $this->confirm($second, 4500)->assertSessionMissing('fail');

        $this->assertSame(4500.0, (float) $second->fresh()->credit);
        $this->assertSame([], $this->odoo->created);
    }

    /**
     * * اليوزر على رابط شركته هو ، بس بيبعت id صف تبع شركة تانية
     */
    public function test_a_row_of_another_company_is_rejected(): void
    {
        $lg = $this->pastLg();
        $otherCompanyId = (int) DB::table('companies')->insertGetId(['name' => json_encode(['en' => 'Other', 'ar' => 'Other'])]);
        $otherRow = CurrentAccountBankStatement::create([
            'company_id' => $otherCompanyId,
            'financial_institution_account_id' => $this->account->id,
            'letter_of_guarantee_issuance_id' => $lg->id,
            'is_commission_fees' => 1,
            'is_active' => 1,
            'date' => now()->subMonth()->format('Y-m-d'),
            'credit' => 2500,
            'debit' => 0,
        ]);

        $this->confirm($otherRow, 1)->assertSessionHas('fail');

        $this->assertSame(2500.0, (float) $otherRow->fresh()->credit);
        $this->assertSame([], $this->odoo->created);
    }

    public function test_another_statement_model_is_rejected(): void
    {
        $lg = $this->issue($this->pastLg());
        $second = $this->commissionRows($lg)->get(1);

        $this->confirm($second, 1, null, ['statement_model_name' => 'CleanOverdraftBankStatement'])->assertSessionHas('fail');

        $this->assertSame((float) $second->credit, (float) $second->fresh()->credit);
    }

    public function test_a_row_that_is_not_a_commission_is_rejected(): void
    {
        $lg = $this->pastLg();
        $row = $lg->storeCurrentAccountCreditBankStatement(now()->subMonth()->format('Y-m-d'), 800, $this->account->id, 0, 1, 'Issuance Fees', 'Issuance Fees', false, false, null, 1);

        $this->confirm($row, 1)->assertSessionHas('fail');

        $this->assertSame(800.0, (float) $row->fresh()->credit);
        $this->assertSame([], $this->odoo->created);
    }

    /**
     * * صفحة كشف الحساب في cashvero Vue : القلم بيظهر لصف العمولة اللي عليه
     * * خطاب ضمان بس (Result.vue). التست ده بيتأكد إن الصفوف واصلة بالداتا
     * * اللي القرار ده مبني عليها ، والشكل نفسه في tests/js
     */
    public function test_the_bank_statement_rows_tell_the_page_which_commission_is_an_lg_one(): void
    {
        $lg = $this->pastLg();
        $this->storeCommissionRows($lg);
        $lgRow = $this->commissionRows($lg)->first();
        $lcRow = CurrentAccountBankStatement::create([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $this->account->id,
            'letter_of_credit_issuance_id' => 9,
            'is_commission_fees' => 1,
            'is_active' => 1,
            'date' => now()->subMonth()->format('Y-m-d'),
            'credit' => 3700,
            'debit' => 0,
        ]);
        $this->user->givePermissionTo('report_bank_statement.view');
        $this->forgetPermissions();

        $response = $this->get(route('result.bank.statement', [
            'company' => $this->company->id,
            'start_date' => now()->subYear()->format('Y-m-d'),
            'end_date' => now()->format('Y-m-d'),
            'financial_institution_id' => $this->bankId,
            'account_type' => 27,
            'account_number' => $this->account->account_number,
            'currency' => 'EGP',
        ]));

        $response->assertOk();
        $rows = collect($response->inertiaProps('paginator.data'))->keyBy('id');
        $this->assertTrue($rows[$lgRow->id]['isCommissionFees']);
        $this->assertSame($lg->id, (int) $rows[$lgRow->id]['letterOfGuaranteeIssuanceId']);
        $this->assertTrue($rows[$lcRow->id]['isCommissionFees']);
        $this->assertNull($rows[$lcRow->id]['letterOfGuaranteeIssuanceId']);
    }

    public function test_a_letter_of_credit_commission_row_returns_a_message_instead_of_an_error(): void
    {
        $row = CurrentAccountBankStatement::create([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $this->account->id,
            'letter_of_credit_issuance_id' => 9,
            'is_commission_fees' => 1,
            'is_active' => 1,
            'date' => now()->subMonth()->format('Y-m-d'),
            'credit' => 3700,
            'debit' => 0,
        ]);

        $this->confirm($row, 1)->assertStatus(302)->assertSessionHas('fail');

        $this->assertSame(3700.0, (float) $row->fresh()->credit);
    }
}
