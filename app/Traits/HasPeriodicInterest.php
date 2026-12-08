<?php
namespace App\Traits;

use App\Models\AccountType;
use App\Models\CertificatesOfDeposit;
use App\Models\Company;
use App\Models\Currency;
use App\Models\CurrentAccountBankStatement;
use App\Models\FinancialInstitution;
use App\Models\FinancialInstitutionAccount;
use App\Models\ForeignExchangeRate;
use App\Models\TimeOfDeposit;
use App\Services\Api\CashExpenseOdooService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

trait HasPeriodicInterest
{
    /**
     * * يعني الفايدة بتنزل كاملة اخر المدة
     */
    public function isAtMaturity()
    {
        return $this->is_at_maturity;
    }
    /**
     * * يعني الفائدة هتنزل خلال فترة معينه
     */
    public function isPeriodically()
    {
        return !$this->isAtMaturity();
    }
    public function applyPeriodicInterestInStatement(FinancialInstitution $financialInstitution, float $periodInterestAmount, string $periodInterestDate)
    {
       
        $accountType = AccountType::where('slug', AccountType::CURRENT_ACCOUNT)->first() ;
        $periodInterestDate = Carbon::make($periodInterestDate)->format('Y-m-d');
        
        if ($periodInterestAmount > 0) {
            $accountNumber = $this->getMaturityAmountAddedToAccountNumber();
            $isPeriodInterest = true ;
            $commentEn=$this instanceof TimeOfDeposit ? __('Time Of Deposit') . ' '. $accountNumber : __('Certificate Of Deposit')  . ' '. $accountNumber;
            $commentAr=$this instanceof TimeOfDeposit ? __('Time Of Deposit') . ' '. $accountNumber : __('Certificate Of Deposit')  . ' '. $accountNumber;
            /**
             * * الصف وقيده في transaction واحدة : لو أودو وقع الصف مابيتكتبش ،
             * * فإعادة المحاولة مابتترفضش كفايدة متكررة
             */
            DB::transaction(function () use ($financialInstitution, $accountType, $periodInterestDate, $periodInterestAmount, $commentEn, $commentAr, $isPeriodInterest) {
                $accountStatement = $this->handleDebitStatement($financialInstitution->id, $accountType, $this->getMaturityAmountAddedToAccountNumber(), null, $periodInterestDate, $periodInterestAmount, null, null, 1, $commentEn, $commentAr, $isPeriodInterest);
                $this->storePeriodInterestOdooRelations($accountStatement,$periodInterestDate,$periodInterestAmount);
            });
        }
    }
    public function deletePeriodInterestAmounts()
    {
		$this->unlinkThenDeleteStatementRows($this->currentAccountBankStatements()->where(function($q){
			$q->where('is_period_cd_or_td_interest', 1)->orWhere('is_break_interest',1);
		})->get());
    }
	/**
	 * * تعديل الوديعة بيشيل الفوايد الدورية بس. فايدة الاستحقاق أو الكسر
	 * * (is_break_interest) بتفضل ، لأن الوديعة لسه مستحقة أو مكسورة
	 */
	public function deletePeriodicInterestRows(): void
	{
		$this->unlinkThenDeleteStatementRows($this->currentAccountBankStatements()->where('is_period_cd_or_td_interest', 1)->get());
	}
	/**
	 * * صفوف التجديد : قيد فايدة التجديد متخزن على الصف نفسه (interest_journal_entry_id)
	 */
	public function deleteRenewalRows(): void
	{
		$this->unlinkThenDeleteStatementRows($this->currentAccountBankStatements()->where('is_td_renewal', 1)->get());
	}
	/**
	 * * بيفك قيد أودو بتاع كل صف وبعدين بيمسح الصفوف مرة واحدة : الأرصدة اللي بعدها
	 * * بتتحسب مرة واحدة من أقدم صف (مسح كل صف لوحده كان بيعيد حساب نفس الصفوف مرة لكل صف) .
	 * * لو أودو رفض قيد في النص ، الصفوف اللي قيودها اتفكت قبله بتتمسح برضه (finally) ،
	 * * عشان مايفضلش في الكشف صف قيده مش موجود في أودو .
	 * * و unsetRelation عشان اللي بينادي الدالة يقرا باقي الصفوف من جديد ، مش النسخة
	 * * القديمة اللي فيها الصفوف اللي اتمسحت
	 */
	private function unlinkThenDeleteStatementRows(Collection $currentAccountBankStatements): void
	{
		$unlinkedStatements = new Collection();
		try {
			foreach($currentAccountBankStatements as $currentAccountBankStatement){
				$this->unlinkPeriodInterestOdooEntry($currentAccountBankStatement);
				$unlinkedStatements->push($currentAccountBankStatement);
			}
		} finally {
			/**
			 * * الصفوف ممكن تبقى على أكتر من حساب (تجديد قبل وبعد تغيير حساب
			 * * الاستحقاق) ، والأرصدة بتتحسب لحساب أقدم صف بس ، فكل حساب لوحده
			 */
			$unlinkedStatements
				->groupBy('financial_institution_account_id')
				->each(fn ($accountStatements) => CurrentAccountBankStatement::deleteButTriggerChangeOnLastElement($accountStatements->values()));
			$this->unsetRelation('currentAccountBankStatements');
		}
	}
    public function storePeriodInterestOdooRelations($accountStatement , string $periodInterestDate, float $amount , $financialInstitutionId = null , $financialInstitutionAccountId = null,$company = null)
    {
		/**
		 * @var  Company $company
		 */
		 $company = is_null($company) ?  $this->company : $company;
		$hasOdooIntegration = $company->hasOdooIntegrationCredentials();
		$canBeIntegratedWithOdoo  = $hasOdooIntegration && $company->withinIntegrationDate($periodInterestDate) ;
		if(!$canBeIntegratedWithOdoo){
			return ;
		}
		$date = $periodInterestDate;
        $financialInstitutionId = is_null($financialInstitutionId) ?  $this->financial_institution_id : $financialInstitutionId;
		$financialInstitutionAccountId = is_null($financialInstitutionAccountId) ? $this->maturity_amount_added_to_account_id : $financialInstitutionAccountId;
        $financialInstitutionAccount = FinancialInstitutionAccount::find($financialInstitutionAccountId);
        /**
         * * من غير حساب مفيش journal ولا حساب أودو نبني عليهم القيد ،
         * * فبنسيب الصف من غير قيد بدل ما نقع
         */
        if (is_null($financialInstitutionAccount)) {
            Log::info('Skipped the Odoo interest entry: financial institution account not found', [
                'company_id' => $company->id,
                'financial_institution_account_id' => $financialInstitutionAccountId,
            ]);

            return ;
        }
        $journalId = $financialInstitutionAccount->journal_id ;
        $currencyName = $financialInstitutionAccount->getCurrency();
        $amountInCurrency = $amount;
    
        $mainFunctionalCurrency = $company->getMainFunctionalCurrency();
        $amountInMainFunctionalCurrency  = $currencyName != $mainFunctionalCurrency  ? $amountInCurrency * ForeignExchangeRate::getExchangeRateForCurrencyAndClosestDate($currencyName, $mainFunctionalCurrency, $date, $company->id) : $amountInCurrency ;
        /**
         * * الـ actions بتنادي interestOdooLinkError قبل أي كتابة ، فالحالة دي
         * * مفروض ماتحصلش. لو حصلت بنقع برسالة مفهومة بدل "odoo_id on null"
         */
        if ($error = $this->interestOdooLinkError($date, $financialInstitutionId, $financialInstitutionAccountId, $company)) {
            throw new \RuntimeException($error);
        }
        $creditOdooAccountId = self::interestRevenueOdooIdFor($company, $financialInstitutionId);
        $cashExpenseOdooService = new CashExpenseOdooService($company);
        $odooCurrencyId = Currency::getOdooId($currencyName);
        $debitOdooAccountId = $financialInstitutionAccount->odoo_id;
        $paymentRef = __('Interest Revenue');
        $result = $cashExpenseOdooService->createCashExpense(null, $date, $amountInCurrency, $amountInMainFunctionalCurrency, $journalId, $odooCurrencyId, $debitOdooAccountId, $creditOdooAccountId,[],$paymentRef,null,true);
        // $accountStatement->interest_account_bank_statement_odoo_id=$result['account_bank_statement_line_id'];
        $accountStatement->interest_journal_entry_id=$result['journal_entry_id'];
        $accountStatement->interest_odoo_reference=$result['reference'];
        $accountStatement->save();
    }
    /**
     * * بيرجّع رسالة لو قيد الفايدة مش هينفع يتعمل في أودو ، و null لو ينفع
     * * أو لو القيد أصلاً مش هيتبعت. بيختار البنك والحساب بنفس طريقة
     * * storePeriodInterestOdooRelations ، عشان الفحص يطابق اللي هيتبعت فعلاً.
     * * الـ actions بتناديه قبل أول كتابة ، فالحفظ بيترفض من غير ما حاجة تتغير
     */
    public function interestOdooLinkError(string $date, $financialInstitutionId = null, $financialInstitutionAccountId = null, ?Company $company = null): ?string
    {
        $company = is_null($company) ? $this->company : $company;
        if (! $company->hasOdooIntegrationCredentials() || ! $company->withinIntegrationDate($date)) {
            return null;
        }
        $financialInstitutionId = is_null($financialInstitutionId) ? $this->financial_institution_id : $financialInstitutionId;
        $financialInstitutionAccountId = is_null($financialInstitutionAccountId) ? $this->maturity_amount_added_to_account_id : $financialInstitutionAccountId;
        $financialInstitutionAccount = FinancialInstitutionAccount::find($financialInstitutionAccountId);
        /**
         * * من غير حساب storePeriodInterestOdooRelations بتسيب الصف من غير قيد
         */
        if (is_null($financialInstitutionAccount)) {
            return null;
        }
        $financialInstitution = FinancialInstitution::find($financialInstitutionId);
        $bankName = $financialInstitution ? $financialInstitution->getName() : (string) $financialInstitutionId;
        if (is_null(self::interestRevenueOdooIdFor($company, $financialInstitutionId))) {
            return __('Bank :bank is not linked to an interest revenue account. Link it in the Interest Revenues Accounts section of the Other Odoo Integration Settings page, then try again.', ['bank' => $bankName]);
        }
        if (! $financialInstitutionAccount->odoo_id) {
            return __('Account :account at :bank is not linked to Odoo. Add its Odoo Code from the account edit page, then try again.', ['account' => $financialInstitutionAccount->getAccountNumber(), 'bank' => $bankName]);
        }
        if (! $financialInstitutionAccount->journal_id) {
            return self::accountJournalMissingError($financialInstitutionAccount->getAccountNumber(), $bankName);
        }

        return self::currencyOdooLinkError((string) $financialInstitutionAccount->getCurrency());
    }

    /**
     * * حساب الإيراد بتاع البنك ده بالظبط. صف من غير بنك (اختيار «All» القديم)
     * * مايتحسبش ، لأن القيد عمره ما استخدمه
     */
    public static function interestRevenueOdooIdFor(Company $company, $financialInstitutionId): ?int
    {
        $odooId = $company->interestRevenuesAccounts->where('financial_institution_id', $financialInstitutionId)->first()?->odoo_id;

        return $odooId ? (int) $odooId : null;
    }

    /**
     * * الفحص اللي بيتعمل قبل تنزيل فايدة دورية : نفس التاريخ مايتكررش ، و
     * * القيد يقدر يتعمل في أودو
     */
    public function periodInterestError(string $periodInterestDate): ?string
    {
        $periodInterestDate = Carbon::make($periodInterestDate)->format('Y-m-d');
        if ($this->hasPeriodInterestOn($periodInterestDate)) {
            return __('Interest dated :date is already entered. To enter it again, delete it first from View Periodic Interests.', ['date' => Carbon::make($periodInterestDate)->format('d-m-Y')]);
        }

        return $this->interestOdooLinkError($periodInterestDate);
    }

    /**
     * * فايدة دورية بنفس التاريخ لنفس الوديعة: الحفظ التاني كان بيعمل صف و
     * * قيد أودو تانيين بنفس المبلغ
     */
    public function hasPeriodInterestOn(string $date): bool
    {
        return $this->currentAccountBankStatements()
            ->where('is_period_cd_or_td_interest', 1)
            ->where('date', Carbon::make($date)->format('Y-m-d'))
            ->exists();
    }

    /**
     * * الكود موجود بس أودو مارجعش دفتر يومية ليه ، فإضافة الكود تاني مش الحل
     */
    public static function accountJournalMissingError(string $accountNumber, string $bankName): string
    {
        return __('Account :account at :bank has no Odoo journal. In Odoo, make its Odoo Code the default account of a bank journal, then save the account again from the account edit page.', ['account' => $accountNumber, 'bank' => $bankName]);
    }

    public static function currencyOdooLinkError(string $currencyName): ?string
    {
        $odooId = \Illuminate\Support\Facades\DB::table('currencies')->where('name', $currencyName)->value('odoo_id');

        return $odooId ? null : __('Currency :currency is not linked to Odoo. Please contact support.', ['currency' => $currencyName]);
    }

	/**
	 * * بيفك قيد الفايدة القديم قبل ما الصف يتعدل ويتعمله قيد جديد. من غير
	 * * بيانات أودو مابيفكش (نفس حارس deletePeriodInterest) ، والصف بيفضل
	 * * شايل رقم القيد عشان يتفك بعدين
	 */
	public function unlinkInterestOdooEntry(CurrentAccountBankStatement $currentAccountBankStatement): void
	{
		if(!$currentAccountBankStatement->interest_journal_entry_id || !$this->company->hasOdooIntegrationCredentials()){
			return ;
		}
		(new CashExpenseOdooService($this->company))->unlink($currentAccountBankStatement->interest_journal_entry_id);
		$currentAccountBankStatement->interest_journal_entry_id = null ;
		$currentAccountBankStatement->interest_odoo_reference = null ;
		$currentAccountBankStatement->save();
	}
	public function deletePeriodInterest(CurrentAccountBankStatement $currentAccountBankStatement)
	{
		/**
		 * * values() عشان الصف ياخد key صفر : deleteButTriggerChangeOnLastElement
		 * * بيمسح آخر عنصر بالـ model (فالأرصدة اللي بعده تتحسب تاني) بس لو
		 * * الـ key بتاعه = العدد - 1. من غيرها الصف كان بيتمسح من غير ما
		 * * الأرصدة اللي بعده تتحسب
		 */
		$currentAccountBankStatements = $this->currentAccountBankStatements->where('id',$currentAccountBankStatement->id)->values() ;
		$currentAccountBankStatement = $currentAccountBankStatements->first();
		/**
		 * * الشركة من غير تكامل أودو ما عندهاش odoo_db_url ، و
		 * * AuthTrait::$url نوعه string مش nullable — فمجرد إنشاء
		 * * السيرفس كان بيرمي TypeError و يمنع حذف صف الفايدة من أصله .
		 * * نفس الباج اللي كان في BankStatementController@updateBankStatementRow ،
		 * * و نفس الحارس المستخدم في storePeriodInterestOdooRelations() فوق
		 */
		if($currentAccountBankStatement){
			$this->unlinkPeriodInterestOdooEntry($currentAccountBankStatement);
		}
		CurrentAccountBankStatement::deleteButTriggerChangeOnLastElement($currentAccountBankStatements);
	}
	private function unlinkPeriodInterestOdooEntry(CurrentAccountBankStatement $currentAccountBankStatement): void
	{
		if($currentAccountBankStatement->interest_journal_entry_id && $this->company->hasOdooIntegrationCredentials()){
			(new CashExpenseOdooService($this->company))->unlink($currentAccountBankStatement->interest_journal_entry_id);
		}elseif($currentAccountBankStatement->interest_journal_entry_id){
			Log::info('Period interest row deleted without unlinking its Odoo entry: no Odoo integration credentials', [
				'company_id' => $this->company->id,
				'statement_id' => $currentAccountBankStatement->id,
				'interest_journal_entry_id' => $currentAccountBankStatement->interest_journal_entry_id,
			]);
		}
	}
}
