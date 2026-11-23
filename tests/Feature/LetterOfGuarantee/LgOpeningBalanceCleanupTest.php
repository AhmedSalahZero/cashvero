<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Services\OpeningBalanceDateCleanupService;
use Illuminate\Support\Facades\DB;

/**
 * * نقل تاريخ الرصيد الافتتاحي لقدام بيمسح صفوف العمولة اللي قبله ، وبيمسح
 * * من أودو قيود الأرباع اللي اتأكدت بـ Confirm
 *
 * * صف أول ربع في الخطاب الجديد بقى شايل كمان قيد عمولة الإصدار (عشان
 * * Confirm يستبدله). ده قيد الخطاب نفسه ، زي قيد رسوم الإصدار والكاش
 * * كفر ، فالصفحة دي ماتمسحوش ، زي ما كان قبل كده
 */
class LgOpeningBalanceCleanupTest extends LgCommissionTestCase
{
    public function test_moving_the_opening_balance_date_keeps_the_lg_own_commission_entry(): void
    {
        $lg = $this->makeLg([
            'issuance_date' => '2026-01-10',
            'commission_fees_journal_entry_id' => 700,
            'odoo_commission_fees_reference' => 'FAKE/700',
        ]);
        $this->storeCommissionRows($lg);
        $rows = $this->commissionRows($lg);
        DB::table('current_account_bank_statements')->where('id', $rows[0]->id)->update(['lg_commission_fees_journal_entry_id' => 700]);
        DB::table('current_account_bank_statements')->where('id', $rows[1]->id)->update(['lg_commission_fees_journal_entry_id' => 701]);

        (new OpeningBalanceDateCleanupService($this->company, '2026-06-01'))->run();

        $this->assertSame([701], $this->odoo->unlinked, 'the confirmed quarter is unlinked as before, the LG entry stays');
        $this->assertSame(['2026-07-10', '2026-10-10'], $this->commissionRows($lg)->pluck('date')->all(), 'both rows before the new date are deleted');
        $this->assertSame(700, (int) $lg->fresh()->commission_fees_journal_entry_id);
    }

    /**
     * * شركة مالهاش بيانات أودو تقدر تستخدمها : الصفوف المربوطة بأودو بتفضل.
     * * صف أول ربع عليه قيد الخطاب نفسه ، ومفيش حاجة في أودو تتمسح له ،
     * * فبيتمسح زي ما كان قبل كده
     */
    public function test_without_usable_odoo_credentials_the_first_quarter_row_is_still_deleted(): void
    {
        $lg = $this->makeLg([
            'issuance_date' => '2026-01-10',
            'commission_fees_journal_entry_id' => 700,
            'odoo_commission_fees_reference' => 'FAKE/700',
        ]);
        $this->storeCommissionRows($lg);
        $rows = $this->commissionRows($lg);
        DB::table('current_account_bank_statements')->where('id', $rows[0]->id)->update(['lg_commission_fees_journal_entry_id' => 700]);
        DB::table('current_account_bank_statements')->where('id', $rows[1]->id)->update(['lg_commission_fees_journal_entry_id' => 701]);
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);

        (new OpeningBalanceDateCleanupService($this->company->fresh(), '2026-06-01'))->run();

        $this->assertSame([], $this->odoo->unlinked);
        $this->assertSame([$rows[1]->date, '2026-07-10', '2026-10-10'], $this->commissionRows($lg)->pluck('date')->all(), 'the confirmed quarter is kept, the first quarter row goes like before');
    }

    /**
     * * بعد Confirm على أول ربع ، قيده الجديد هو قيد عمولة الخطاب ، فبيفضل
     * * في أودو برضه
     */
    public function test_a_confirmed_first_quarter_keeps_its_new_entry(): void
    {
        $lg = $this->makeLg([
            'issuance_date' => '2026-01-10',
            'commission_fees_journal_entry_id' => 700,
            'odoo_commission_fees_reference' => 'FAKE/700',
        ]);
        $this->storeCommissionRows($lg);
        $first = $this->commissionRows($lg)->first();
        DB::table('current_account_bank_statements')->where('id', $first->id)->update(['lg_commission_fees_journal_entry_id' => 700]);
        $this->post(route('update.commission.fees', ['company' => $this->company->id]), [
            'statement_model_name' => 'CurrentAccountBankStatement',
            'statement_id' => $first->id,
            'credit' => '5200',
            'date' => $first->date,
        ])->assertSessionMissing('fail');
        $newEntryId = $this->odoo->lastCreatedJournalEntryId();

        (new OpeningBalanceDateCleanupService($this->company, '2026-06-01'))->run();

        $this->assertSame([700], $this->odoo->unlinked, 'only the replaced entry is gone, by Confirm');
        $this->assertNotContains($newEntryId, $this->odoo->unlinked);
    }
}
