<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LetterOfGuaranteeIssuanceAdvancedPaymentHistory;
use App\Models\LgRenewalDateHistory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * * القاعدة الموحدة : الشركة اللي مالهاش Odoo بتشتغل عادي ، والمنع بس لو
 * * الشركة عندها Odoo والمستخدم مالوش بيانات Odoo
 *
 * * قبل كده عمليات خطاب الضمان كانت بتكمّل عندنا وبتتجاهل Odoo من غير
 * * رسالة. مثال : موظف مالوش Odoo يلغي خطاب ، فالإلغاء يتسجل عندنا وقيد
 * * رد الغطاء مايروحش Odoo. وزرار Confirm كان بيغيّر المبلغ عندنا بس
 */
class LgOdooUserRuleTest extends LgCommissionTestCase
{
    private const SOURCE = LetterOfGuaranteeIssuance::HUNDRED_PERCENTAGE_CASH_COVER;

    private LetterOfGuaranteeIssuance $lg;

    private LgRenewalDateHistory $renewal;

    private LetterOfGuaranteeIssuanceAdvancedPaymentHistory $decrease;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lg = $this->makeLg([
            'source' => self::SOURCE,
            'issuance_date' => now()->subMonths(7)->format('Y-m-d'),
            'renewal_date' => now()->addMonths(5)->format('Y-m-d'),
        ]);
        $this->storeCommissionRows($this->lg);
        LgRenewalDateHistory::create(['company_id' => $this->company->id, 'fees_amount' => 0, 'renewal_date' => now()->subMonths(1)->format('Y-m-d'), 'letter_of_guarantee_issuance_id' => $this->lg->id]);
        $this->renewal = LgRenewalDateHistory::create(['company_id' => $this->company->id, 'fees_amount' => 0, 'renewal_date' => now()->addMonths(5)->format('Y-m-d'), 'letter_of_guarantee_issuance_id' => $this->lg->id]);
        $this->decrease = LetterOfGuaranteeIssuanceAdvancedPaymentHistory::create(['letter_of_guarantee_issuance_id' => $this->lg->id, 'company_id' => $this->company->id, 'date' => now()->subMonths(2)->format('Y-m-d'), 'amount' => 1000]);

        $this->actingAs($this->makeLgUser(withOdooCredentials: false));
    }

    /** صورة من كل داتا الخطابات بتاعة الشركة : لازم ماتتغيرش لو العملية اتمنعت */
    private function snapshot(): string
    {
        $tables = ['letter_of_guarantee_issuances', 'current_account_bank_statements', 'lg_renewal_date_histories', 'lg_issuance_advanced_payment_histories', 'letter_of_guarantee_statements', 'letter_of_guarantee_cash_cover_statements'];

        return json_encode(array_map(fn (string $table) => DB::table($table)->where('company_id', $this->company->id)->orderBy('id')->get(), $tables));
    }

    private function message(): string
    {
        return __('Your account is not linked to Odoo, so this change can not be made. Please ask your admin to add your Odoo credentials');
    }

    /**
     * @param  'redirect'|'json'  $expects
     */
    private function assertBlocked(callable $request, string $expects = 'redirect'): void
    {
        $before = $this->snapshot();

        /** @var TestResponse $response */
        $response = $request();

        if ($expects === 'json') {
            $response->assertOk()->assertJson(['status' => false, 'message' => $this->message()]);
        } else {
            $response->assertRedirect()->assertSessionHas('fail', $this->message());
        }
        $this->assertSame($before, $this->snapshot(), 'nothing may change');
        $this->assertSame([], $this->odoo->calls, 'nothing reaches Odoo');
    }

    private function lgParams(): array
    {
        return ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $this->lg->id, 'source' => self::SOURCE];
    }

    /** طلب AJAX مش Inertia (زي رفع ملف الـ import) بيستنى JSON */
    private function ajaxHeaders(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest'];
    }

    /** صفحات Vue : Inertia مابيقراش JSON ، فلازم redirect و fail */
    private function inertiaHeaders(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest', 'X-Inertia' => 'true'];
    }

    /* ───────────── شركة عندها Odoo ومستخدم مالوش : كل عملية بتتمنع ───────────── */

    public function test_issuing_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->post(route('store.letter.of.guarantee.issuance', ['company' => $this->company->id, 'source' => self::SOURCE]), [], $this->ajaxHeaders()), 'json');
    }

    public function test_issuing_from_a_vue_page_is_blocked_with_a_flash_message(): void
    {
        $this->assertBlocked(fn () => $this->post(route('store.letter.of.guarantee.issuance', ['company' => $this->company->id, 'source' => LetterOfGuaranteeIssuance::LG_FACILITY]), [], $this->inertiaHeaders()));
    }

    public function test_editing_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->put(route('update.letter.of.guarantee.issuance', $this->lgParams()), [], $this->ajaxHeaders()), 'json');
    }

    public function test_deleting_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->delete(route('delete.letter.of.guarantee.issuance', $this->lgParams())));
    }

    public function test_cancelling_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->post(route('cancel.letter.of.guarantee.issuance', $this->lgParams()), ['cancellation_date' => now()->format('Y-m-d')], $this->inertiaHeaders()));
    }

    public function test_going_back_to_running_is_blocked(): void
    {
        DB::table('letter_of_guarantee_issuances')->where('id', $this->lg->id)->update(['status' => LetterOfGuaranteeIssuance::CANCELLED, 'cancellation_date' => now()->format('Y-m-d')]);

        $this->assertBlocked(fn () => $this->post(route('back.to.running.letter.of.guarantee.issuance', $this->lgParams())));
    }

    public function test_applying_a_decrease_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->post(route('advanced.lg.payment.apply.amount.to.be.decreased', $this->lgParams()), ['date' => now()->format('Y-m-d'), 'amount' => 500]));
    }

    public function test_editing_a_decrease_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->post(route('advanced.lg.payment.edit.amount.to.be.decreased', ['company' => $this->company->id, 'lgAdvancedPaymentHistory' => $this->decrease->id, 'source' => self::SOURCE]), ['decrease_date' => now()->format('Y-m-d'), 'amount_to_be_decreased' => 500], $this->ajaxHeaders()), 'json');
    }

    public function test_deleting_a_decrease_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->delete(route('delete.lg.advanced.payment', ['company' => $this->company->id, 'lgAdvancedPaymentHistory' => $this->decrease->id])));
    }

    public function test_adding_a_renewal_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->post(route('store.letter.of.issuance.renewal.date', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $this->lg->id]), ['renewal_date' => now()->addYear()->format('m/d/Y'), 'fees_amount' => '0', 'expiry_date' => now()->addMonths(5)->format('Y-m-d')]));
    }

    public function test_editing_a_renewal_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->patch(route('update.letter.of.issuance.renewal.date', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $this->lg->id, 'LgRenewalDateHistory' => $this->renewal->id]), ['renewal_date' => now()->addYear()->format('m/d/Y'), 'fees_amount' => '0', 'expiry_date' => now()->subMonth()->format('Y-m-d')]));
    }

    public function test_deleting_a_renewal_is_blocked(): void
    {
        $this->assertBlocked(fn () => $this->delete(route('delete.letter.of.issuance.renewal.date', ['company' => $this->company->id, 'letterOfGuaranteeIssuance' => $this->lg->id, 'LgRenewalDateHistory' => $this->renewal->id])));
    }

    /**
     * * الـ import بيعمل خطابات وبيبعتها لـ Odoo باسم اللي رفع الملف ، فنفس
     * * القاعدة. الصفحة بتستنى JSON
     */
    public function test_importing_lgs_is_blocked(): void
    {
        Storage::fake();
        $before = DB::table('lg_issuance_import_runs')->count();

        $this->assertBlocked(fn () => $this->post(route('import.letter.of.guarantee.issuance', ['company' => $this->company->id, 'source' => self::SOURCE]), [
            'file' => UploadedFile::fake()->create('lgs.xlsx', 10),
        ], $this->ajaxHeaders()), 'json');
        $this->assertSame($before, DB::table('lg_issuance_import_runs')->count(), 'no import was queued');
    }

    public function test_confirming_a_commission_is_blocked(): void
    {
        $row = $this->commissionRows($this->lg)->first();

        $this->assertBlocked(fn () => $this->post(route('update.commission.fees', ['company' => $this->company->id]), [
            'statement_model_name' => 'CurrentAccountBankStatement',
            'statement_id' => $row->id,
            'credit' => '1',
            'date' => $row->date,
        ], $this->inertiaHeaders()));
    }

    /* ───────────── شركة مالهاش Odoo : نفس المستخدم بيشتغل عادي ───────────── */

    public function test_a_company_without_odoo_is_not_blocked(): void
    {
        DB::table('companies')->where('id', $this->company->id)->update(['odoo_db_url' => null, 'odoo_db_name' => null]);
        $row = $this->commissionRows($this->lg)->first();

        $this->post(route('update.commission.fees', ['company' => $this->company->id]), [
            'statement_model_name' => 'CurrentAccountBankStatement',
            'statement_id' => $row->id,
            'credit' => '1234',
            'date' => $row->date,
        ])->assertSessionMissing('fail');
        $this->assertSame(1234.0, (float) $row->fresh()->credit);

        $this->post(route('cancel.letter.of.guarantee.issuance', $this->lgParams()), ['cancellation_date' => now()->format('Y-m-d')])->assertSessionMissing('fail');
        $this->assertSame(LetterOfGuaranteeIssuance::CANCELLED, $this->lg->fresh()->status);
    }

    /* ───────────── مستخدم عنده Odoo : مابيتمنعش ───────────── */

    public function test_a_user_with_odoo_credentials_is_not_blocked(): void
    {
        $this->actingAs($this->user);

        $this->post(route('cancel.letter.of.guarantee.issuance', $this->lgParams()), ['cancellation_date' => now()->format('Y-m-d')])->assertSessionMissing('fail');
        $this->assertSame(LetterOfGuaranteeIssuance::CANCELLED, $this->lg->fresh()->status);
    }
}
