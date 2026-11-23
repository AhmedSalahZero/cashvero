<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use App\Services\Api\OdooSync;

/**
 * * قيد عمولة أول ربع اللي بيروح أودو وقت إصدار الخطاب
 *
 * * 1) المبلغ لازم يبقى نفس صف السيستم : الأكبر بين العمولة والحد الأدنى.
 * *    قبل كده كان بيبعت lg_commission_amount بس ، فخطاب عمولته 60 وحده
 * *    الأدنى 1,250 كان بيتسجل عندنا 1,250 وفي أودو 60
 * * 2) رقم القيد بيتسجل كمان على صف أول ربع ، عشان زرار Confirm يلاقيه
 * *    ويمسحه بدل ما يعمل قيد تاني لنفس الربع (خطابي 193 و 203)
 */
class LgCommissionIssuanceOdooTest extends LgCommissionTestCase
{
    private function commissionEntries(): array
    {
        return array_values(array_filter($this->odoo->created, fn (array $entry) => str_contains($entry['ref'], 'Commission Fees')));
    }

    /**
     * * نفس ترتيب store : قيد أودو بيتأجل لبعد الكوميت ، والصفوف بتتعمل
     * * جوه نفس الترانزاكشن
     */
    private function issue(LetterOfGuaranteeIssuance $lg): LetterOfGuaranteeIssuance
    {
        OdooSync::transaction(function () use ($lg) {
            $lg->handleIssuanceAndCommissionFeesForOdoo();
            $this->storeCommissionRows($lg);
        });

        return $lg->fresh();
    }

    /* ───────────── المبلغ ───────────── */

    public function test_odoo_gets_the_minimum_when_it_is_above_the_commission(): void
    {
        $this->issue($this->makeLg(['lg_commission_amount' => 60, 'min_lg_commission_fees' => 1250]));

        $this->assertSame([1250.0], array_column($this->commissionEntries(), 'amount'));
    }

    public function test_odoo_gets_the_minimum_when_the_commission_is_zero(): void
    {
        $this->issue($this->makeLg(['lg_commission_amount' => 0, 'min_lg_commission_fees' => 300]));

        $this->assertSame([300.0], array_column($this->commissionEntries(), 'amount'));
    }

    public function test_odoo_gets_the_commission_when_it_is_above_the_minimum(): void
    {
        $this->issue($this->makeLg(['lg_commission_amount' => 5000, 'min_lg_commission_fees' => 1000]));

        $this->assertSame([5000.0], array_column($this->commissionEntries(), 'amount'));
    }

    public function test_odoo_gets_the_commission_when_it_equals_the_minimum(): void
    {
        $this->issue($this->makeLg(['lg_commission_amount' => 700, 'min_lg_commission_fees' => 700]));

        $this->assertSame([700.0], array_column($this->commissionEntries(), 'amount'));
    }

    public function test_no_commission_entry_when_commission_and_minimum_are_zero(): void
    {
        $this->issue($this->makeLg(['lg_commission_amount' => 0, 'min_lg_commission_fees' => 0]));

        $this->assertSame([], $this->commissionEntries());
    }

    public function test_the_odoo_amount_matches_the_first_quarter_row(): void
    {
        $lg = $this->issue($this->makeLg(['lg_commission_amount' => 60, 'min_lg_commission_fees' => 1250]));

        $this->assertSame((float) $this->commissionRows($lg)->first()->credit, $this->commissionEntries()[0]['amount']);
    }

    /* ───────────── ربط القيد بصف أول ربع ───────────── */

    public function test_the_issuance_entry_is_linked_to_the_first_quarter_row_only(): void
    {
        $lg = $this->issue($this->makeLg());
        $rows = $this->commissionRows($lg);

        $this->assertCount(4, $rows);
        $this->assertNotNull($lg->commission_fees_journal_entry_id);
        $this->assertSame((int) $lg->commission_fees_journal_entry_id, (int) $rows[0]->lg_commission_fees_journal_entry_id);
        $this->assertSame($lg->odoo_commission_fees_reference, $rows[0]->odoo_lg_commission_fees_reference);
        foreach ($rows->slice(1) as $row) {
            $this->assertNull($row->lg_commission_fees_journal_entry_id, 'only the first quarter is in Odoo');
        }
    }

    /**
     * * خطاب الدفعة المقدمة بيتحسب من تاريخ التفعيل : قيد أول ربع بتاريخ
     * * التفعيل ، فبيتربط بصف تاريخ التفعيل مش تاريخ الإصدار
     * * (اتصدر 10 يناير واتفعّل 1 مارس : أول ربع 1 مارس)
     */
    public function test_an_advance_payment_lg_links_the_entry_to_the_activation_date_row(): void
    {
        $lg = $this->issue($this->makeLg([
            'lg_type' => 'advanced-payment-lgs',
            'issuance_date' => '2026-01-10',
            'activation_date' => '2026-03-01',
            'renewal_date' => '2027-01-10',
        ]));
        $rows = $this->commissionRows($lg);

        $this->assertSame('2026-03-01', $rows[0]->date);
        $this->assertSame('2026-03-01', $this->commissionEntries()[0]['date']);
        $this->assertSame((int) $lg->commission_fees_journal_entry_id, (int) $rows[0]->lg_commission_fees_journal_entry_id);
        $this->assertTrue($rows->slice(1)->every(fn ($row) => is_null($row->lg_commission_fees_journal_entry_id)));
    }

    /** الخطاب اللي لسه مش مفعّل مالوش أرباع أصلًا (store مابيعملهاش) */
    public function test_an_advance_payment_lg_that_is_not_activated_sends_nothing(): void
    {
        $lg = $this->makeLg([
            'lg_type' => 'advanced-payment-lgs',
            'issuance_date' => '2026-01-10',
            'activation_date' => null,
            'is_activated' => 0,
        ]);

        OdooSync::transaction(fn () => $lg->handleIssuanceAndCommissionFeesForOdoo());

        $this->assertSame([], $this->odoo->created);
        $this->assertNull($lg->fresh()->commission_fees_journal_entry_id);
    }

    public function test_a_future_dated_first_quarter_is_linked_too(): void
    {
        $lg = $this->issue($this->makeLg(['issuance_date' => now()->addMonth()->format('Y-m-d')]));
        $first = $this->commissionRows($lg)->first();

        $this->assertSame(0, (int) $first->is_active);
        $this->assertSame((int) $lg->commission_fees_journal_entry_id, (int) $first->lg_commission_fees_journal_entry_id);
    }

    public function test_linking_does_not_change_the_balance_columns(): void
    {
        $lg = $this->makeLg();
        $this->storeCommissionRows($lg);
        $before = $this->commissionRows($lg)->map->only(['credit', 'date', 'full_date', 'end_balance', 'is_active'])->all();

        $lg->handleIssuanceAndCommissionFeesForOdoo();

        $after = $this->commissionRows($lg)->map->only(['credit', 'date', 'full_date', 'end_balance', 'is_active'])->all();
        $this->assertSame($before, $after);
    }

    public function test_an_opening_balance_lg_sends_nothing_and_links_nothing(): void
    {
        $lg = $this->issue($this->makeLg(['category_name' => LetterOfGuaranteeIssuance::OPENING_BALANCE]));

        $this->assertSame([], $this->odoo->created);
        $this->assertNull($lg->commission_fees_journal_entry_id);
        $this->assertTrue($this->commissionRows($lg)->every(fn ($row) => is_null($row->lg_commission_fees_journal_entry_id)));
    }

    public function test_renewal_rows_dated_on_the_issuance_date_are_not_linked(): void
    {
        $lg = $this->makeLg();
        $renewalId = (int) \DB::table('lg_renewal_date_histories')->insertGetId([
            'company_id' => $this->company->id,
            'letter_of_guarantee_issuance_id' => $lg->id,
            'renewal_date' => '2027-01-10',
            'fees_amount' => 0,
        ]);
        // صف تجديد بنفس تاريخ الإصدار ، اتعمل قبل صفوف الإصدار
        $this->storeCommissionRows($lg, $renewalId, $lg->getIssuanceDate(), 3);
        $lg = $this->issue($lg);

        $renewalRow = $this->commissionRows($lg)->firstWhere('lg_renewal_date_history_id', $renewalId);
        $this->assertNull($renewalRow->lg_commission_fees_journal_entry_id);
        $issuanceRow = $this->commissionRows($lg)->whereNull('lg_renewal_date_history_id')->first();
        $this->assertSame((int) $lg->commission_fees_journal_entry_id, (int) $issuanceRow->lg_commission_fees_journal_entry_id);
    }
}
