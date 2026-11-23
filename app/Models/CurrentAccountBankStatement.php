<?php

namespace App\Models;

use App\Support\StatementCascade;
use App\Support\BankStatements\GeneratedMonthEndInterestRows;

use App\Helpers\HDate;
use App\Interfaces\Models\Interfaces\IHaveStatement;
use App\Traits\IsBankStatement;
use App\Services\Api\LetterOfGuaranteeService;
use App\Services\Api\OdooSync;
use App\Traits\Models\HasDeleteButTriggerChangeOnLastElement;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int|null $is_break_interest
 * @property int $is_period_cd_or_td_interest
 * @property string|null $type
 * @property int $is_beginning_balance
 * @property int $is_renewal_fees
 * @property int $is_commission_fees
 * @property int $is_issuance_fees
 * @property int $is_td_renewal
 * @property int $is_active الكولوم دا انا ضفته علشان ال commission اللي بتنزل كل ثلاث شهور مثلا .. فا لو لسه ميعاد الكومشن ما جاش يبقي هنعتبر الرو دا اكنه مش موجود اصلا ولما يجي ميعادة هنعدل الكولوم دا وهنحط بواحد علشان يدخل معايا في الحسبة بتاعتي
 * @property int $financial_institution_account_id
 * @property int $company_id
 * @property int $money_received_id
 * @property int $money_payment_id
 * @property int|null $cash_expense_id
 * @property int|null $buy_or_sell_currency_id
 * @property int|null $internal_money_transfer_id
 * @property int|null $lc_settlement_internal_money_transfer_id
 * @property int|null $time_of_deposit_id
 * @property int|null $letter_of_guarantee_issuance_id
 * @property int|null $lg_renewal_date_history_id
 * @property int|null $letter_of_credit_issuance_id
 * @property int|null $lg_advanced_payment_history_id
 * @property int|null $lc_advanced_payment_history_id
 * @property int|null $lc_issuance_expense_id
 * @property int|null $certificate_of_deposit_id
 * @property int|null $loan_schedule_settlement_id
 * @property int $is_debit
 * @property int $is_credit
 * @property string|null $date
 * @property string|null $full_date
 * @property numeric $beginning_balance
 * @property numeric|null $debit
 * @property numeric|null $credit
 * @property numeric $end_balance
 * @property string|null $interest_type
 * @property numeric $interest_rate_annually
 * @property numeric $interest_rate_daily
 * @property int $days_count
 * @property numeric $interest_amount
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property string|null $comment_en
 * @property string|null $comment_ar
 * @property int|null $interest_account_bank_statement_odoo_id
 * @property int|null $interest_journal_entry_id
 * @property string|null $interest_odoo_reference
 * @property-read \App\Models\CashExpense|null $cashExpense
 * @property-read \App\Models\CertificatesOfDeposit|null $certificateOfDeposit
 * @property-read \App\Models\CurrentAccountBankStatement|null $financialInstitutionAccount
 * @property-read \App\Models\InternalMoneyTransfer|null $internalMoneyTransfer
 * @property-read \App\Models\LcIssuanceExpense|null $lcIssuanceExpense
 * @property-read \App\Models\LetterOfGuaranteeIssuanceAdvancedPaymentHistory|null $letterOfGuaranteeAdvancedPaymentHistory
 * @property-read \App\Models\LetterOfGuaranteeIssuance|null $letterOfGuaranteeIssuance
 * @property-read \App\Models\LoanScheduleSettlement|null $loanScheduleSettlement
 * @property-read \App\Models\MoneyPayment|null $moneyPayment
 * @property-read \App\Models\MoneyReceived|null $moneyReceived
 * @property-read \App\Models\TimeOfDeposit|null $timeOfDeposit
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereBeginningBalance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereBuyOrSellCurrencyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereCashExpenseId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereCertificateOfDepositId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereCommentAr($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereCommentEn($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereCompanyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereCredit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereDaysCount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereDebit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereEndBalance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereFinancialInstitutionAccountId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereFullDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInterestAccountBankStatementOdooId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInterestAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInterestJournalEntryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInterestOdooReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInterestRateAnnually($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInterestRateDaily($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInterestType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereInternalMoneyTransferId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsBeginningBalance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsBreakInterest($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsCommissionFees($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsCredit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsDebit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsIssuanceFees($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsPeriodCdOrTdInterest($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsRenewalFees($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereIsTdRenewal($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLcAdvancedPaymentHistoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLcIssuanceExpenseId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLcSettlementInternalMoneyTransferId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLetterOfCreditIssuanceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLetterOfGuaranteeIssuanceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLgAdvancedPaymentHistoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLgRenewalDateHistoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLoanScheduleSettlementId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereMoneyPaymentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereMoneyReceivedId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereTimeOfDepositId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereUpdatedAt($value)
 * @property int|null $lg_commission_fees_journal_entry_id
 * @property string|null $odoo_lg_commission_fees_reference
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereLgCommissionFeesJournalEntryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\CurrentAccountBankStatement whereOdooLgCommissionFeesReference($value)
 * @mixin \Eloquent
 */
class CurrentAccountBankStatement extends Model  implements IHaveStatement
{
	const DEDUCTED_FOR_CURRENT_ACCOUNT = 'deducted-for-deposit';
	
	use HasDeleteButTriggerChangeOnLastElement,IsBankStatement;
    protected $guarded = [
        'id'
    ];
	
	/**
	 * * ال 
	 * * global scope 
	 * * دا خاص بس بجزئيه ال
	 * * commission 
	 * * ما عدا ذالك ملهوش اي لزمة هو والكولوم اللي اسمة
	 * * is_active
	 */
	protected static function boot()
    {
        parent::boot();
        static::addGlobalScope('only_active',function(Builder $builder){
			$builder->where('current_account_bank_statements.is_active',1); 
		});

    }
	

	/**
	 * * قيود عمولة الأرباع اللي اتأكدت في أودو بزرار Confirm. لما صفوفها
	 * * بتتمسح (تعديل أو حذف الخطاب أو التجديد) قيودها لازم تتمسح من أودو
	 * * كمان ، بنفس طريقة قيود الخطاب نفسه ، بدل ما تفضل في أودو من غير صف
	 *
	 * * بنمرر الأرقام كقيم لأن الصفوف بتتمسح قبل ما الاستدعاء يتنفذ. الصفوف
	 * * اللي مالهاش قيد (زي صف فرق الكاش كفر بتاع التجديد) مابتتبعتش
	 *
	 * @param  iterable<CurrentAccountBankStatement>  $commissionRows
	 * @param  array<int>  $alreadyUnlinkedIds  قيود بتتمسح في نفس العملية من مكان تاني (زي قيد الخطاب)
	 */
	public static function unlinkCommissionEntriesFromOdoo(Company $company, iterable $commissionRows, array $alreadyUnlinkedIds = []): void
	{
		if (! $company->hasOdooIntegrationCredentials()) {
			return;
		}
		$journalEntryIds = collect($commissionRows)
			->pluck('lg_commission_fees_journal_entry_id')
			->filter()
			->map(fn ($id) => (int) $id)
			->unique()
			->diff(array_map('intval', $alreadyUnlinkedIds));

		foreach ($journalEntryIds as $journalEntryId) {
			OdooSync::defer(function () use ($company, $journalEntryId) {
				(new LetterOfGuaranteeService($company))->unlink($journalEntryId);
			}, null, 'Unlink Odoo journal entry #'.$journalEntryId);
		}
	}

	/**
	 * * عمولة خطاب "موقوفة" : صف عمولة inactive ، لخطاب ملغي ، وتاريخه بعد
	 * * الإلغاء. البنك مابيخصمهاش ، فمش هتتفعّل أبدًا ولا تتحسب في أي تقرير
	 *
	 * * مكان واحد للقاعدة : الـ job اللي بيفعّل الصفوف ، وتقارير التدفق
	 * * النقدي. لو الخطاب رجع Running الشرط بيقف لوحده
	 *
	 * * NOT EXISTS باسم بديل للجدول ، عشان التقارير عاملة join على
	 * * letter_of_guarantee_issuances أصلًا
	 *
	 * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query  على current_account_bank_statements من غير alias
	 */
	public static function excludeStoppedLgCommissions($query): void
	{
		$query->whereNotExists(function ($stopped) {
			$stopped->select(DB::raw(1))
				->from('letter_of_guarantee_issuances as stopped_lg')
				->whereColumn('stopped_lg.id', 'current_account_bank_statements.letter_of_guarantee_issuance_id')
				->where('current_account_bank_statements.is_commission_fees', 1)
				->where('current_account_bank_statements.is_active', 0)
				->where('stopped_lg.status', LetterOfGuaranteeIssuance::CANCELLED)
				->whereColumn('current_account_bank_statements.date', '>', 'stopped_lg.cancellation_date');
		});
	}

	public static function updateNextRows(CurrentAccountBankStatement $model):string 
	{
		$minDate = $model->full_date ;
		
		
		/**
		 * * ليه بنستخدم ال 
		 * * min date
		 * * علشان لو عدلنا العنصر الحالي وخلينا التاريخ بتاعه اكبر من التاريخ القديم وقتها العناصر اللي ما بين التاريخ مش هيتعدلوا
		 * * مع انهم كان مفروض يتعدلوا بس انت قولتله عدلي العناصر اللي التاريخ بتاعها اكبر من او يساوي التاريخ الجديد
		 * * ودا غلط مفروض التاريخ الاقل ما بين التاريخ الجديد و القديم للعنصر بحيث دايما يبدا يحدث من عنده
		 */

		/**
		 * * الفلاتر هنا لازم تطابق اللي التريجر بيدوّر بيه على الصف
		 * * السابق : company_id + financial_institution_account_id .
		 * * من غير company_id الـ cascade بيلمس صفوف من سلسلة تانية —
		 * * مش بيكسر حاجة لكنه شغل زيادة و مصدر مفاجآت
		 */
		 StatementCascade::touchRows(
			DB::table('current_account_bank_statements')
		->where('full_date','>=',$minDate)
		->where('company_id',$model->company_id)
		->where('financial_institution_account_id',$model->financial_institution_account_id),
			'full_date asc , id asc'
		);
		
		return $minDate;

	}
	
	/**
	 * * 0 = رصيد افتتاحي (اول اليوم) ، 1 = حركة عادية (بترتيب الانشاء) ، 2 = فوايد نهاية الشهر (آخر اليوم)
	 */
	public static function rankOf(object $row): int
	{
		if ((int) ($row->is_beginning_balance ?? 0) === 1) {
			return 0;
		}
		if (in_array($row->interest_type ?? null, GeneratedMonthEndInterestRows::INTEREST_TYPES, true)) {
			return 2;
		}

		return 1;
	}

	/**
	 * * full_date للحركة الجديدة (نفس الحساب ونفس التاريخ) :
	 * *  - رصيد افتتاحي  => 00:00:00
	 * *  - فوايد نهاية الشهر => 23:59:30 وما بعدها
	 * *  - اي حركة عادية => الوقت الحالي ، بس بعد آخر حركة عادية موجودة في نفس اليوم
	 */
	public static function nextFullDate(CurrentAccountBankStatement $model): string
	{
		$date = Carbon::make($model->date)->format('Y-m-d');
		$rank = self::rankOf($model);
		if ($rank === 0) {
			return $date.' 00:00:00';
		}
		$sameDay = DB::table('current_account_bank_statements')
			->where('company_id', $model->company_id)
			->where('financial_institution_account_id', $model->financial_institution_account_id)
			->where('date', $date);
		if ($rank === 2) {
			$existingMonthEndRows = (clone $sameDay)->whereIn('interest_type', GeneratedMonthEndInterestRows::INTEREST_TYPES)->count();

			return Carbon::make($date.' 23:59:30')->addSeconds($existingMonthEndRows)->format('Y-m-d H:i:s');
		}
		$proposed = date('Y-m-d H:i:s', strtotime($date.' '.now()->format('H:i:s')));
		$latestNormal = (clone $sameDay)
			->where(function ($q) {
				$q->whereNull('interest_type')->orWhereNotIn('interest_type', GeneratedMonthEndInterestRows::INTEREST_TYPES);
			})
			->max('full_date');
		if ($latestNormal && $proposed <= $latestNormal) {
			$proposed = Carbon::make($latestNormal)->addSecond()->format('Y-m-d H:i:s');
		}
		$cap = $date.' 23:59:29';
		if ($proposed > $cap) {
			$proposed = $cap;
		}

		return HDate::generateUniqueDateTimeForModel(self::class, 'full_date', $proposed, [
			['company_id', '=', $model->company_id],
		]);
	}

	/**
	 * * الترتيب المطلوب لحركات يوم واحد : (رصيد افتتاحي / عادي / فوايد نهاية الشهر) ثم لحظة الانشاء ثم id
	 */
	public static function sortRowsOfOneDay($rows)
	{
		return $rows->sortBy(fn ($row) => [
			self::rankOf($row),
			(string) ($row->created_at ?: $row->full_date),
			(int) $row->id,
		])->values();
	}

	/**
	 * * بيعيد ترتيب full_date لحركات يوم واحد لو الترتيب الحالي مش هو المطلوب
	 * * @return string|null اقدم full_date اتأثر او null لو مفيش تغيير
	 */
	public static function resequenceDay(int $companyId, int $accountId, string $date): ?string
	{
		$date = Carbon::make($date)->format('Y-m-d');
		$rows = DB::table('current_account_bank_statements')
			->where('company_id', $companyId)
			->where('financial_institution_account_id', $accountId)
			->where('date', $date)
			->get(['id', 'is_beginning_balance', 'interest_type', 'created_at', 'full_date', 'beginning_balance']);
		if ($rows->count() < 2) {
			return null;
		}
		$desired = self::sortRowsOfOneDay($rows);
		$current = $rows->sortBy(fn ($row) => [(string) $row->full_date, (int) $row->id])->values();
		if ($desired->pluck('id')->map(fn ($id) => (int) $id)->all() === $current->pluck('id')->map(fn ($id) => (int) $id)->all()) {
			return null;
		}
		// اول يوم في سلسلة الحساب : رصيد البداية بتاع اول صف هو الرصيد الحقيقي فنحافظ عليه لو اتغير اول صف
		$isFirstDayOfChain = ! DB::table('current_account_bank_statements')
			->where('company_id', $companyId)->where('financial_institution_account_id', $accountId)
			->where('date', '<', $date)->exists();
		$anchorBalance = $isFirstDayOfChain ? $current->first()->beginning_balance : null;
		$start = Carbon::make($date)->startOfDay();
		$counters = [0 => 0, 1 => 0, 2 => 0];
		$minTouched = null;
		foreach ($desired as $row) {
			$rank = self::rankOf($row);
			$newFullDate = match ($rank) {
				0 => $start->copy()->addSeconds($counters[0]++),
				1 => $start->copy()->addSeconds(60 + $counters[1]++),
				default => $start->copy()->setTime(23, 59, 30)->addSeconds($counters[2]++),
			};
			$newFullDate = $newFullDate->format('Y-m-d H:i:s');
			if ((string) $row->full_date !== $newFullDate) {
				DB::table('current_account_bank_statements')->where('id', $row->id)->update(['full_date' => $newFullDate]);
				$candidate = min((string) $row->full_date, $newFullDate);
				$minTouched = $minTouched === null ? $candidate : min($minTouched, $candidate);
			}
		}
		if ($isFirstDayOfChain && (int) $desired->first()->id !== (int) $current->first()->id) {
			DB::table('current_account_bank_statements')->where('id', $desired->first()->id)->update(['beginning_balance' => $anchorBalance]);
		}

		return $minTouched;
	}

	/**
	 * * اعادة حساب ارصدة الحساب من full_date معين لحد الآخر
	 */
	public static function cascadeFrom(int $companyId, int $accountId, string $minFullDate): void
	{
		StatementCascade::touchRows(
			DB::table('current_account_bank_statements')
				->where('full_date', '>=', $minFullDate)
				->where('company_id', $companyId)
				->where('financial_institution_account_id', $accountId),
			'full_date asc , id asc'
		);
	}

	/**
	 * * تعديل تاريخ حركة حساب جاري : الحركة بتحتفظ بلحظة انشائها الاصلية وبتترتب وسط حركات اليوم الجديد على اساسها
	 * * نفس توقيع الدالة المشتركة في IsBankStatement (وبنفس معالجة صفوف نهاية الشهر)
	 */
	public function handleFullDateAfterDateEdit(string $date, $debit, $credit, $additionUpdateData = [])
	{
		$date = Carbon::make($date)->format('Y-m-d');
		$oldFullDate = (string) $this->full_date;
		$time = Carbon::make($oldFullDate)->format('H:i:s');
		$updatedData = [
			'date' => $date,
			'full_date' => date('Y-m-d H:i:s', strtotime("$date $time")),
			'credit' => $credit,
			'debit' => $debit,
		];
		$updatedData = array_merge($updatedData, $additionUpdateData);
		if (in_array($this->interest_type ?? null, GeneratedMonthEndInterestRows::INTEREST_TYPES, true)) {
			$updatedData['interest_type'] = Request()->has('is_end_of_month_final') ? 'end_of_month_final' : 'end_of_month';
		}
		DB::transaction(function () use ($updatedData, $date, $oldFullDate) {
			$this->update($updatedData);
			$accountId = (int) $this->financial_institution_account_id;
			$minTouched = self::resequenceDay((int) $this->company_id, $accountId, $date);
			$from = min($oldFullDate, (string) $this->full_date);
			if ($minTouched) {
				$from = min($from, $minTouched);
			}
			self::cascadeFrom((int) $this->company_id, $accountId, $from);
		});
	}

		protected static function booted(): void
		{
			static::updating(function(CurrentAccountBankStatement $model){
				if($model->interest_type != 'end_of_month'){
					$model->handleEndOfMonthInterestForCurrentAccountStatement($model->date,$model->company_id);
				}
			});
			static::creating(function(CurrentAccountBankStatement $model){
				if($model->interest_type != 'end_of_month'){
					$model->handleEndOfMonthInterestForCurrentAccountStatement($model->date,$model->company_id);
				}
				$model->created_at = now();
				$date = $model->date ;
				$time  = now()->format('H:i:s');
				$row = DB::table('temp_deleted_statements')->where('company_id',$model->company_id)->where('table_name','current_account_bank_statements')->first();
				
				if($row){
					$model->id = $row->deleted_id;
					DB::table('temp_deleted_statements')->where('company_id',$model->company_id)->where('table_name','current_account_bank_statements')->delete();
				}
				/**
				 * * ترتيب نفس اليوم : الرصيد الافتتاحي اولا ، ثم الحركات بترتيب الانشاء الفعلي ، ثم فوايد نهاية الشهر في آخر اليوم
				 */
				$model->full_date = self::nextFullDate($model);
			});
			
			static::created(function(CurrentAccountBankStatement $model){
				#:Handle End Of Month Here 
				if($model->is_beginning_balance){
					$model->handleEndOfMonthInterestForCurrentAccountStatement($model->date,$model->company_id);
				}
				self::updateNextRows($model);
			});
			
			static::updated(function (CurrentAccountBankStatement $model) {
				if($model->is_beginning_balance){
					$model->handleEndOfMonthInterestForCurrentAccountStatement($model->date,$model->company_id);
				}
				$minDate = self::updateNextRows($model);
				
				
				$isChanged = $model->isDirty('financial_institution_account_id') ;
				/**
				 * * دي علشان لو غيرت ال
				 * * financial_institution_account_id
				 * * بمعني انه نقل السحبة مثلا من حساب الي حساب اخر .. يبقي هنحتاج نشغل الترجرز علشان الحساب القديم علشان يوزع تاني
				 */
				if($isChanged){
					$oldAccountIdId=$model->getRawOriginal('financial_institution_account_id');
					$oldBankStatementId=$model->getRawOriginal('id');
					// لو ما لقناش اول واحد فوقه هندور علي اول واحد بعدة					
					$firstBankStatementForOld = CurrentAccountBankStatement::where('financial_institution_account_id',$oldAccountIdId)->where('id','!=',$oldBankStatementId)->orderBy('id')->first()  ;
					// لو كانت القديمة دي قبل ما تتغير هي الاستيتم الوحيده بعد كدا انت غيرتها بالتالي الحساب القديم دا معتش ليه لزمة فا هنحذف كل السحبات و التسديدات بتاعته
					if(!$firstBankStatementForOld){
						// وتلقائي هيحذف السحوبات settlements
					}else{
						DB::table('current_account_bank_statements')
						->where('full_date','>=',$minDate)
						->orderByRaw('full_date asc , id asc')
						->where('financial_institution_account_id',$model->financial_institution_account_id)->update([
							'updated_at'=>now()
						]);
						
					}
					
				}
				
			});
			
			static::deleting(function(CurrentAccountBankStatement $currentAccountBankStatement){
				$oldDate = null ;
				if($currentAccountBankStatement->is_debit && Request('receiving_date')||$currentAccountBankStatement->is_credit && Request('delivery_date')){
						$oldDate = Carbon::make(Request('receiving_date',Request('delivery_date')))->format('Y-m-d');
						// $time  = now()->format('H:i:s');
						// $oldDate = date('Y-m-d H:i:s', strtotime("$oldDate $time")) ;
						$currentDate = $currentAccountBankStatement->date ;
						$currentAccountBankStatement->date = min($oldDate,$currentDate);
				}
			
				
				$currentAccountBankStatement->debit = 0;
				$currentAccountBankStatement->credit = 0;
				$currentAccountBankStatement->save();
				
			});
		}
		

    public function moneyReceived()
    {
        return $this->belongsTo(MoneyReceived::class, 'money_received_id', 'id');
    }
	public function certificateOfDeposit()
    {
        return $this->belongsTo(CertificatesOfDeposit::class, 'certificate_of_deposit_id', 'id');
    }
	public function timeOfDeposit()
    {
        return $this->belongsTo(TimeOfDeposit::class, 'time_of_deposit_id', 'id');
    }
	public function letterOfGuaranteeIssuance()
    {
        return $this->belongsTo(LetterOfGuaranteeIssuance::class, 'letter_of_guarantee_issuance_id', 'id');
    }
	public function moneyPayment()
    {
        return $this->belongsTo(MoneyPayment::class, 'money_payment_id', 'id');
    }
	public function cashExpense()
    {
        return $this->belongsTo(CashExpense::class, 'cash_expense_id', 'id');
    }
    public function getId()
    {
        return $this->id ;
    }
	
	public function getEndBalance()
	{
		return $this->end_balance ?: 0 ;
	}
	public function getEndBalanceFormatted()
	{
		return number_format($this->getEndBalance()) ;
	}

    public function setDateAttribute($value)
    {
        $date = explode('/', $value);
        if (count($date) != 3) {
            $this->attributes['date'] = $value ;

            return ;
        }
        $month = $date[0];
        $day = $date[1];
        $year = $date[2];

        $this->attributes['date'] = $year . '-' . $month . '-' . $day;
    }
	public function financialInstitutionAccount()
	{
		return $this->belongsTo(CurrentAccountBankStatement::class,'financial_institution_account_id','id');
	}
	public function internalMoneyTransfer()
	{
		return $this->belongsTo(InternalMoneyTransfer::class,'internal_money_transfer_id','id');
	}
	public function letterOfGuaranteeAdvancedPaymentHistory():BelongsTo
	{
		return $this->belongsTo(LetterOfGuaranteeIssuanceAdvancedPaymentHistory::class,'lg_advanced_payment_history_id','id');
	}	
	public function lcIssuanceExpense():BelongsTo
	{
		return $this->belongsTo(LcIssuanceExpense::class,'lc_issuance_expense_id','id');
	}	
	public function loanScheduleSettlement():BelongsTo
	{
		return $this->belongsTo(LoanScheduleSettlement::class,'loan_schedule_settlement_id','id');
	}	
	// public static function updateNonActiveDaily(Company $company)
	// {

	// 	DB::table('current_account_bank_statements')
	// 	->where('company_id',$company->id)
	// 	->where('is_active',0)
	// 	->where('full_date','<=',now())
	// 	->orderByRaw('full_date asc , id asc')
	// 	->each(function($currentAccountBankStatementRow){
	// 		$letterOfGuaranteeIssuanceId = $currentAccountBankStatementRow->letter_of_guarantee_issuance_id;
			
	// 		$letterOfGuaranteeIssuance = DB::table('letter_of_guarantee_issuances')
	// 		->where('id',$letterOfGuaranteeIssuanceId)
	// 		->first();
			
	// 		$commissionRate = $letterOfGuaranteeIssuance->lg_commission_rate; 
			
	// 		$totalPaid = DB::table('lg_issuance_advanced_payment_histories')
	// 		->where('letter_of_guarantee_issuance_id',$letterOfGuaranteeIssuanceId)
	// 		->where('date' ,'<=' , $currentAccountBankStatementRow->full_date)
	// 		->sum('amount');
			
	// 		DB::table('current_account_bank_statements')->where('id',$currentAccountBankStatementRow->id)
	// 		->update([
	// 			'is_active'=>1 ,
	// 			'credit'=> ($letterOfGuaranteeIssuance->lg_amount - $totalPaid) * $commissionRate
	// 		]);
	// 		/**
	// 	 * * هنبدا نعمل ابديت من اول الرو اللي تاريخه اصغر حاجه في اللي كانوا محتاجين يتعدلوا
	// 	 * * وبالتالي هيتعدل هو وكل اللي تحتة
	// 	 */
	// 		CurrentAccountBankStatement::updateNextRows(CurrentAccountBankStatement::find($currentAccountBankStatementRow->id));
			
	// 	});
	// }
	public static function generateRefundLgCashCoverComment($lang,string $customerName,?string $transactionName,?string $lgCode):string 
	{
		$transactionName = is_null($transactionName) ? '-' : $transactionName ;
		$lgCode = is_null($lgCode) ? '-' : $lgCode ;
		return __('Refund LG Cash Cover [ :customerName ] [ :transactionName ] [ :lgCode ]',['customerName'=>$customerName,'transactionName'=>$transactionName,'lgCode'=>$lgCode],$lang) ;
	}	
	/**
	 * * دول اسماء العواميد اللي بنفرق باستخدامهم بين كل رو والتاني في الحسابات في التريجر
	 * * يعني مثلا لما اجي اجيب العنصر اللي قبلي هجيبه بناء علي انهي شروط 
	 */
	public function getForeignKeyNamesThatUsedInFilter():array 
	{
		return [
			'financial_institution_account_id'
		];
	}
	
	
		/**
	 * * دا مش محدود بتواريخ بدايه ونهايه زي اللي فوق
	 */
	/**
	 * * بتولد صف فايدة اخر شهر لكل شهر في سنة $statementDate
	 *
	 * * $force = true معناها : اعمل الشهور الناقصة حتي لو السنة متسجلة
	 * * كـ synced .. بتتستخدم لما تاريخ الرصيد الافتتاحي يترجع لورا
	 *
	 * ⚠️ REAL BUG FIXED HERE: تحريك تاريخ الرصيد لورا كان بيسيب الشهور
	 * ما بين التاريخ الجديد و القديم من غير صفوف — للابد. السبب ان
	 * synced_end_of_month_years كان الحارس الوحيد ضد التكرار ، فكان لازم
	 * يمنع اي اعادة تشغيل .. و فحص الوجود المسبق كان متعلق عليه لان
	 * التاريخ لوحده مش بيقول الصف بتاع انهي شهر (المستخدم بيقدر يعدله ،
	 * و 7 صفوف في الداتا فعلا مش في اخر الشهر)
	 *
	 * * دلوقتي end_of_month_period بيثبت الشهر المقصود ، فالفحص بقي
	 * * موثوق و الدالة بقت idempotent — و اعادة التشغيل بقت امنة
	 *
	 * @see database/migrations/2026_08_23_140000_add_end_of_month_period_to_current_account_bank_statements.php
	 */
	public  function handleEndOfMonthInterestForCurrentAccountStatement(string $statementDate , int $companyId, bool $force = false)
	{
	
		$foreignKeyColumnName = 'financial_institution_account_id'; // clean_overdraft_id for clean_overdrafts for example
		$fullBankStatement = FinancialInstitutionAccount::getBankStatementTableClassName();
		
		$statementStartDateAsCarbon = Carbon::make($statementDate)->startOfYear();
		
		
		$statementEndDateAsCarbon= $statementStartDateAsCarbon->copy()->endOfYear();
		
		$dates = generateDatesBetweenTwoDatesWithoutOverflow($statementStartDateAsCarbon,$statementEndDateAsCarbon) ;
		$interestText = 'interest';
		$beginningBalanceRow = $fullBankStatement::where('company_id',$companyId)->where('is_beginning_balance',1)->where('financial_institution_account_id',$this->financial_institution_account_id)->first();
		$financialInstitutionAccount = FinancialInstitutionAccount::find($this->financial_institution_account_id);
		$balanceDate = $financialInstitutionAccount->balance_date;
		$syncedYears = $financialInstitutionAccount->synced_end_of_month_years;
		$syncedYears = (array)$syncedYears;
			
		$currentYear = Carbon::make($statementDate)->format('Y');
		if(!$beginningBalanceRow){
			return ;
		}
		/**
		 * * الحارس ده بقي مجرد مسار سريع : بيوفر لوب 12 شهر و 12 استعلام
		 * * علي كل انشاء/تعديل صف .. مش بقي حارس صحة بيانات ، لان فحص
		 * * الوجود تحت هو اللي بيمنع التكرار دلوقتي
		 */
		if(!$force && in_array($currentYear,$syncedYears)){
			return ;
		}

		/**
		 * * الشهور اللي ليها صف بالفعل في السنة دي — استعلام واحد بدل
		 * * استعلام لكل شهر
		 */
		$existingPeriods = $fullBankStatement::where('company_id',$companyId)
			->where($foreignKeyColumnName,$this->financial_institution_account_id)
			->whereIn('interest_type',['end_of_month','end_of_month_final'])
			->whereNotNull('end_of_month_period')
			->where('end_of_month_period','like',$currentYear.'-%')
			->pluck('end_of_month_period')
			->all();
		$existingPeriods = array_flip($existingPeriods);
		
		foreach($dates as $index => $dateAsString){
			$currentEndOfMonthDate =  Carbon::make($dateAsString)->endOfMonth()->format('Y-m-d');
			$currentPeriod = Carbon::make($dateAsString)->format('Y-m');
			if(Carbon::make($currentEndOfMonthDate)->lessThanOrEqualTo(Carbon::make($beginningBalanceRow->date))){
				continue ; 
			}
			if( Carbon::make($currentEndOfMonthDate)->equalTo(Carbon::make($balanceDate))){
				continue;
			}
			/**
			 * * الشهر ده ليه صف خلاص — حتي لو الصف اتعدل تاريخه و بقي في
			 * * نص الشهر ، لسه بيخص نفس الشهر
			 */
			if(isset($existingPeriods[$currentPeriod])){
				continue;
			}
			$data = [
				'company_id'=>$companyId,
				$foreignKeyColumnName=>$this->financial_institution_account_id ,
				'priority'=>1 ,
				'type'=>$interestText,
				'date'=>$currentEndOfMonthDate,
				'debit'=>0,
				'beginning_balance'=>0,
				'credit'=>0 ,
				'interest_type'=>'end_of_month',
				'end_of_month_period'=>$currentPeriod,
				'comment_en'=>__('End Of Month Interest'),
				'comment_ar'=>__('End Of Month Interest'),
			] ; 
	
			unset($data['priority']);
			
			$fullBankStatement::create($data);
			$existingPeriods[$currentPeriod] = true;
			
		}
		if(!in_array($currentYear,$syncedYears)){
			$syncedYears[] = $currentYear;
			$financialInstitutionAccount->update([
				'synced_end_of_month_years'=>$syncedYears
			]);
		}
		
		
	}

	/**
	 * * بتعيد توليد الشهور الناقصة لكل السنين اللي الحساب ده اشتغل فيها
	 *
	 * * بتتنادي لما تاريخ الرصيد الافتتاحي يتغير : الشهور اللي بقت قبل
	 * * التاريخ الجديد بتتحذف في الكونترولر ، و اللي بقت بعده بتتضاف هنا
	 *
	 * * امنة لانها بتعدي علي نفس فحص end_of_month_period
	 */
	public function resyncEndOfMonthInterestForAllYears(int $companyId): int
	{
		$financialInstitutionAccount = FinancialInstitutionAccount::find($this->financial_institution_account_id);

		if (! $financialInstitutionAccount) {
			return 0;
		}

		$years = (array) $financialInstitutionAccount->synced_end_of_month_years;
		$years[] = Carbon::make($financialInstitutionAccount->balance_date)->format('Y');
		$years = array_values(array_unique(array_filter($years)));
		sort($years);

		$before = (int) DB::table('current_account_bank_statements')
			->where('financial_institution_account_id', $this->financial_institution_account_id)
			->whereIn('interest_type', ['end_of_month', 'end_of_month_final'])
			->count();

		foreach ($years as $year) {
			$this->handleEndOfMonthInterestForCurrentAccountStatement($year.'-01-01', $companyId, true);
		}

		$after = (int) DB::table('current_account_bank_statements')
			->where('financial_institution_account_id', $this->financial_institution_account_id)
			->whereIn('interest_type', ['end_of_month', 'end_of_month_final'])
			->count();

		return $after - $before;
	}
		public function fullyIntegratedWithOdoo()
	{
		return count($this->getOdooReferenceNames());
	}
	public function getOdooReferenceNames():array 
	{
		$result = [];
		foreach([
			'interest_odoo_reference',
		] as $referenceColumnName){
			if($this->{$referenceColumnName}){
				$result[] = $this->{$referenceColumnName};
			}
		}
		return $result;
	}	
}
