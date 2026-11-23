<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\Contract;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\Partner;
use App\Services\Reports\CashFlowCompanyPeriodBatchLoader;
use App\Services\Reports\CashFlowContractDetailPeriodBatchLoader;
use App\Services\Reports\CashFlowContractPeriodSupplementBatchLoader;
use Illuminate\Support\Facades\DB;

/**
 * * م3 : تقرير التدفق النقدي كان بيحسب كل صفوف العمولة (active و inactive)
 * * من غير ما يبص على حالة الخطاب. بعد إصلاح الإلغاء ، الربع اللي بعد
 * * الإلغاء بيفضل inactive للأبد وكشف الحساب مابيخصمهوش ، فالتقرير لازم
 * * مايحسبهوش هو كمان. غير كده الاتنين بيختلفوا
 *
 * * الصف "الموقوف" = عمولة inactive ، لخطاب ملغي ، وتاريخها بعد الإلغاء
 */
class LgCommissionCashFlowTest extends LgCommissionTestCase
{
    use \Tests\Concerns\MakesInvoices;

    private const PERIOD_START = '2026-09-01';

    private const PERIOD_END = '2026-10-31';

    private const PERIODS = [
        '09-2026' => ['start_date' => '2026-09-01', 'end_date' => '2026-09-30'],
        '10-2026' => ['start_date' => '2026-10-01', 'end_date' => '2026-10-31'],
    ];

    private int $contractId;

    protected function setUp(): void
    {
        parent::setUp();
        // نفس helper بتاع باقي تستات cashvero (ContractFactory)
        $this->contractId = $this->contract(Partner::findOrFail($this->partnerId), [
            'status' => Contract::RUNNING,
            'name' => 'Guarantee Project',
            'code' => 'c-lgcf-'.$this->company->id,
            'start_date' => '2026-01-01',
            'end_date' => '2027-12-31',
            'amount' => 100000,
            'currency' => 'EGP',
            'exchange_rate' => 1,
        ])->id;
    }

    private function cashFlowLg(array $attributes = []): LetterOfGuaranteeIssuance
    {
        return $this->makeLg(array_merge(['issuance_date' => '2026-06-12', 'contract_id' => $this->contractId], $attributes));
    }

    private function commission(LetterOfGuaranteeIssuance $lg, string $date, float $amount, int $isActive, ?int $journalEntryId = null): void
    {
        DB::table('current_account_bank_statements')->insert([
            'company_id' => $this->company->id,
            'financial_institution_account_id' => $this->account->id,
            'letter_of_guarantee_issuance_id' => $lg->id,
            'money_received_id' => 0,
            'money_payment_id' => 0,
            'date' => $date,
            'debit' => 0,
            'credit' => $amount,
            'is_commission_fees' => 1,
            'is_active' => $isActive,
            'lg_commission_fees_journal_entry_id' => $journalEntryId,
        ]);
    }

    /**
     * * بصمة كل تقرير لوحده : لو الصف مالوش أثر ، البصمة زي ما هي من غيره
     *
     * @return array{company: string, contract_detail: string, contract_supplement: string}
     */
    private function fingerprint(): array
    {
        $companyResult = ['customers' => [__('Total Cash Inflow') => []], 'suppliers' => [], 'cash_expenses' => []];
        $companyModelData = [];
        $incoming = [];
        $notes = [];
        CashFlowCompanyPeriodBatchLoader::apply($companyResult, collect([]), 'EGP', $this->company->id, self::PERIOD_START, self::PERIOD_END, self::PERIODS, $companyModelData, 'EGP', $incoming, $notes);

        $detailResult = ['customers' => [__('Total Cash Inflow') => []], 'suppliers' => [], 'cash_expenses' => []];
        $detailModelData = [];
        CashFlowContractDetailPeriodBatchLoader::apply($detailResult, $detailModelData, collect([]), 'EGP', $this->company->id, 'c-lgcf-'.$this->company->id, $this->contractId, $this->partnerId, self::PERIOD_START, self::PERIOD_END, self::PERIODS);

        $supplementResult = [];
        CashFlowContractPeriodSupplementBatchLoader::apply($supplementResult, collect([(object) ['id' => $this->contractId]]), collect([]), 'EGP', $this->company->id, self::PERIOD_START, self::PERIOD_END, self::PERIODS);

        return [
            'company' => json_encode([$companyResult, $companyModelData]),
            'contract_detail' => json_encode([$detailResult, $detailModelData]),
            'contract_supplement' => json_encode($supplementResult),
        ];
    }

    /**
     * * كل تقرير من التلاتة لازم يحسب الصف ، مش واحد منهم بس
     */
    private function assertEveryReportCounts(array $empty, string $why = ''): void
    {
        $after = $this->fingerprint();
        foreach ($empty as $report => $fingerprint) {
            $this->assertNotSame($fingerprint, $after[$report], trim($report.' must count the row. '.$why));
        }
    }

    public function test_a_stopped_quarter_of_a_cancelled_lg_is_not_counted(): void
    {
        $lg = $this->cashFlowLg(['status' => LetterOfGuaranteeIssuance::CANCELLED, 'cancellation_date' => '2026-09-05']);
        $empty = $this->fingerprint();

        $this->commission($lg, '2026-09-12', 5000, 0);

        $this->assertSame($empty, $this->fingerprint());
    }

    public function test_a_quarter_still_active_after_the_cancellation_is_counted(): void
    {
        $lg = $this->cashFlowLg(['status' => LetterOfGuaranteeIssuance::CANCELLED, 'cancellation_date' => '2026-09-05']);
        $empty = $this->fingerprint();

        $this->commission($lg, '2026-09-12', 5000, 1, 123);

        $this->assertEveryReportCounts($empty, 'It is in the bank statement, so it is in the reports.');
    }

    public function test_a_quarter_on_or_before_the_cancellation_is_counted(): void
    {
        $lg = $this->cashFlowLg(['status' => LetterOfGuaranteeIssuance::CANCELLED, 'cancellation_date' => '2026-09-12']);
        $empty = $this->fingerprint();

        $this->commission($lg, '2026-09-12', 5000, 0);

        $this->assertEveryReportCounts($empty);
    }

    public function test_a_future_quarter_of_a_running_lg_is_still_forecast(): void
    {
        $lg = $this->cashFlowLg();
        $empty = $this->fingerprint();

        $this->commission($lg, '2026-10-12', 5000, 0);

        $this->assertEveryReportCounts($empty);
    }
}
