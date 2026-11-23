<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LgRenewalDateHistory;
use Illuminate\Support\Facades\DB;

/**
 * * لما الخطاب أو التجديد يتعدل أو يتمسح ، صفوف العمولة بتتمسح عندنا.
 * * قيود الأرباع اللي اتأكدت في أودو لازم تتمسح معاها ، بنفس طريقة قيود
 * * الخطاب نفسه ، بدل ما تفضل في أودو من غير صف
 * * (زي QNB1/2026/00295 بتاع خطاب 199)
 */
class LgCommissionOdooCleanupTest extends LgCommissionTestCase
{
    private LetterOfGuaranteeIssuance $lg;

    private LgRenewalDateHistory $renewal;

    protected function setUp(): void
    {
        parent::setUp();

        // رسوم التجديد مش موضوع التست ده (ليها LgRenewalFeesOdooTest) : بداية الربط في المستقبل بتمنعها
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_integration_start_date' => now()->addYear()->format('Y-m-d')]);
        $this->company->refresh();

        $issuance = now()->subMonths(7)->startOfDay();
        $expiry = $issuance->copy()->addMonths(6);
        $this->lg = $this->makeLg([
            'issuance_date' => $issuance->format('Y-m-d'),
            'renewal_date' => $expiry->copy()->addMonths(6)->format('Y-m-d'),
            'lg_duration_months' => 6,
            'commission_fees_journal_entry_id' => 700,
            'odoo_commission_fees_reference' => 'FAKE/700',
        ]);
        $this->storeCommissionRows($this->lg);

        LgRenewalDateHistory::create([
            'company_id' => $this->company->id,
            'fees_amount' => 0,
            'renewal_date' => $expiry->format('Y-m-d'),
            'letter_of_guarantee_issuance_id' => $this->lg->id,
        ]);
        $this->renewal = LgRenewalDateHistory::create([
            'company_id' => $this->company->id,
            'fees_amount' => 0,
            'renewal_date' => $expiry->copy()->addMonths(6)->format('Y-m-d'),
            'letter_of_guarantee_issuance_id' => $this->lg->id,
        ]);
        $this->storeCommissionRows($this->lg, $this->renewal->id, $expiry->format('Y-m-d'), 6);

        // أرباع متأكدة في أودو : أول ربع (نفس قيد الخطاب) ، تاني ربع ، وأول ربع في التجديد
        $issuanceRows = $this->commissionRows($this->lg)->whereNull('lg_renewal_date_history_id')->values();
        $renewalRows = $this->commissionRows($this->lg)->where('lg_renewal_date_history_id', $this->renewal->id)->values();
        DB::table('current_account_bank_statements')->where('id', $issuanceRows[0]->id)->update(['lg_commission_fees_journal_entry_id' => 700]);
        DB::table('current_account_bank_statements')->where('id', $issuanceRows[1]->id)->update(['lg_commission_fees_journal_entry_id' => 701]);
        DB::table('current_account_bank_statements')->where('id', $renewalRows[0]->id)->update(['lg_commission_fees_journal_entry_id' => 801]);
    }

    /** خطاب من غير تجديدات */
    private function lgWithoutRenewals(): LetterOfGuaranteeIssuance
    {
        $lg = $this->makeLg([
            'issuance_date' => now()->subMonths(7)->format('Y-m-d'),
            'lg_duration_months' => 12,
            'commission_fees_journal_entry_id' => 600,
            'odoo_commission_fees_reference' => 'FAKE/600',
        ]);
        $this->storeCommissionRows($lg);
        $rows = $this->commissionRows($lg);
        DB::table('current_account_bank_statements')->where('id', $rows[0]->id)->update(['lg_commission_fees_journal_entry_id' => 600]);
        DB::table('current_account_bank_statements')->where('id', $rows[1]->id)->update(['lg_commission_fees_journal_entry_id' => 601]);
        DB::table('current_account_bank_statements')->where('id', $rows[2]->id)->update(['lg_commission_fees_journal_entry_id' => 602]);

        return $lg;
    }

    private function deleteLg(LetterOfGuaranteeIssuance $lg)
    {
        return $this->delete(route('delete.letter.of.guarantee.issuance', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $lg->id,
            'source' => LetterOfGuaranteeIssuance::LG_FACILITY,
        ]));
    }

    public function test_deleting_the_lg_unlinks_every_confirmed_quarter_once(): void
    {
        $lg = $this->lgWithoutRenewals();

        $this->deleteLg($lg);

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
        $unlinked = $this->odoo->unlinked;
        sort($unlinked);
        $this->assertSame([600, 601, 602], $unlinked, '600 is on the LG and on the first row: unlinked once');
    }

    /**
     * * حذف الخطاب في cashvero بيمسح تجديداته مباشرة (deleteAllRelations) من
     * * غير ما يعدّي على destroy بتاع التجديد ، فقيود أرباع التجديد لازم
     * * تتمسح هناك كمان
     */
    public function test_deleting_a_renewed_lg_unlinks_the_confirmed_quarters_of_the_lg_and_of_its_renewal(): void
    {
        $this->deleteLg($this->lg)->assertRedirect();

        $this->assertNull(LetterOfGuaranteeIssuance::find($this->lg->id));
        $this->assertSame(0, LgRenewalDateHistory::where('letter_of_guarantee_issuance_id', $this->lg->id)->count());
        $unlinked = $this->odoo->unlinked;
        sort($unlinked);
        $this->assertSame([700, 701, 801], $unlinked, '700 is on the LG and on the first row: unlinked once');
    }

    public function test_an_inactive_confirmed_quarter_is_unlinked_too(): void
    {
        $lg = $this->lgWithoutRenewals();
        $future = $this->commissionRows($lg)->last();
        $this->assertSame(0, (int) $future->is_active);
        DB::table('current_account_bank_statements')->where('id', $future->id)->update(['lg_commission_fees_journal_entry_id' => 609]);

        $this->deleteLg($lg)->assertRedirect();

        $this->assertContains(609, $this->odoo->unlinked);
    }

    public function test_a_failed_unlink_does_not_block_deleting_the_lg(): void
    {
        $lg = $this->lgWithoutRenewals();
        $this->odoo->failOnUnlink = true;

        $this->deleteLg($lg);

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
        $this->assertSame(0, $this->commissionRows($lg)->count());
    }

    public function test_editing_a_renewal_unlinks_only_its_confirmed_quarters(): void
    {
        $expiry = $this->commissionRows($this->lg)->where('lg_renewal_date_history_id', $this->renewal->id)->first()->date;
        $newRenewalDate = now()->addMonths(8);

        $this->patch(route('update.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $this->lg->id,
            'LgRenewalDateHistory' => $this->renewal->id,
        ]), [
            'renewal_date' => $newRenewalDate->format('m/d/Y'),
            'fees_amount' => '0',
            'expiry_date' => $expiry,
        ])->assertSessionHasNoErrors();

        $this->assertSame([801], $this->odoo->unlinked);
        $renewalRows = $this->commissionRows($this->lg)->where('lg_renewal_date_history_id', $this->renewal->id);
        $this->assertNotEmpty($renewalRows);
        $this->assertTrue($renewalRows->every(fn ($row) => is_null($row->lg_commission_fees_journal_entry_id)));
    }

    public function test_deleting_a_renewal_unlinks_only_its_confirmed_quarters(): void
    {
        $this->delete(route('delete.letter.of.issuance.renewal.date', [
            'company' => $this->company->id,
            'letterOfGuaranteeIssuance' => $this->lg->id,
            'LgRenewalDateHistory' => $this->renewal->id,
        ]));

        $this->assertSame([801], $this->odoo->unlinked);
        $this->assertSame(0, $this->commissionRows($this->lg)->where('lg_renewal_date_history_id', $this->renewal->id)->count());
        $this->assertSame(2, $this->commissionRows($this->lg)->whereNull('lg_renewal_date_history_id')->count());
    }

    public function test_a_company_without_odoo_unlinks_nothing(): void
    {
        $lg = $this->lgWithoutRenewals();
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);

        $this->deleteLg($lg);

        $this->assertNull(LetterOfGuaranteeIssuance::find($lg->id));
        $this->assertSame([], $this->odoo->unlinked);
    }

    /**
     * * القاعدة الموحدة : المستخدم اللي مالوش بيانات Odoo في شركة عندها Odoo
     * * بيتمنع ، بدل ما الخطاب يتمسح عندنا وقيوده تفضل في Odoo
     */
    public function test_a_user_without_odoo_credentials_can_not_delete_in_an_odoo_company(): void
    {
        $lg = $this->lgWithoutRenewals();
        $this->actingAs($this->makeLgUser(withOdooCredentials: false));

        $this->deleteLg($lg)->assertSessionHas('fail');

        $this->assertNotNull(LetterOfGuaranteeIssuance::find($lg->id));
        $this->assertSame([], $this->odoo->unlinked);
    }
}
