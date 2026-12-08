<?php
namespace App\Traits;

use App\Models\AccountType;
use Carbon\Carbon;
use App\Models\Currency;
use App\Models\ForeignExchangeRate;
use App\Models\CurrentAccountBankStatement;
use App\Models\FinancialInstitutionAccount;
use App\Models\TimeOfDeposit;
use App\Services\Api\CashExpenseOdooService;
use App\Services\Api\TimeOrCertificateOfDepositOdooService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

trait HasDepositAccount
{
	/**
	 * * نوع الحساب اللي هيتخصم منه الوديعة وهنا احنا معتبرينه علطول حساب جاري ولو فاضي هنعتبرها 
	 * * opening balance
	 */
	// public function getDeductedFromAccountTypeId():?int 
	// {
	// 	return $this->deducted_from_account_type_id;
	// }
	public function getDeductedFromAccountId():?int 
	{
		return $this->deducted_from_account_id;
	}
	public function handleDeductedForBankStatement(int $financialInstitutionId,string $date , float $amount , int $companyId,int $deductedFromAccountId,$accountNumber)
	{
		$commentEn=$this instanceof TimeOfDeposit ? __('Time Of Deposit') . ' '. $accountNumber : __('Certificate Of Deposit')  . ' '. $accountNumber;
		$commentAr=$this instanceof TimeOfDeposit ? __('Time Of Deposit') . ' '. $accountNumber : __('Certificate Of Deposit')  . ' '. $accountNumber;
		
		/**
		 * * values() عشان صف الخصم ياخد key صفر فيتمسح بالـ model والأرصدة اللي بعده تتحسب .
		 * * من غيرها ، لو الوديعة عليها صفوف تانية (تجديد ، استحقاق) ، كان بيتمسح من غير
		 * * إعادة حساب ، ولما تاريخ البداية يتغير المبلغ كان بيفضل مخصوم مرتين
		 */
		CurrentAccountBankStatement::deleteButTriggerChangeOnLastElement($this->currentAccountBankStatements->where('type',CurrentAccountBankStatement::DEDUCTED_FOR_CURRENT_ACCOUNT)->values());
		if($deductedFromAccountId){
			$accountType = AccountType::onlyCurrentAccount()->first();
			$accountNumber = FinancialInstitutionAccount::find($deductedFromAccountId)->getAccountNumber();
			$amount = number_unformat($amount);
			$type = CurrentAccountBankStatement::DEDUCTED_FOR_CURRENT_ACCOUNT;
			$this->handleCreditStatement($companyId,$financialInstitutionId , $accountType , $accountNumber , null , $date,$amount,null,null,$commentEn,$commentAr,$type);
			
		}
	}
	/**
	 * * أي حركة بتتكتب في كشف الحساب الجاري بتاريخ قبل تاريخ رصيد أول
	 * * المدة بتاع الحساب بتخلي الكشف يبدأ برصيد مش الرصيد الافتتاحي
	 * * المعتمد ، و بتفضل ظاهرة في الكشف للأبد
	 *
	 * * الفوايد الدورية و الاستحقاق و الكسر كلهم بياخدوا التاريخ من
	 * * المستخدم و بيكتبوه في نفس الكشف ، و مكانش فيه أي فحص — عشان كده
	 * * وديعة الـ opening رقم 37 نزّلت فوايد بتواريخ 2025-03 و 2025-04
	 * * على حساب رصيده الافتتاحي 2025-07-31
	 *
	 * * بترجّع رسالة الخطأ لو التاريخ قبل رصيد أول المدة ، و null لو سليم
	 */
	public function getDateBeforeAccountOpeningError($date): ?string
	{
		$account = $this->maturityAmountAddedToAccount;

		/**
		 * * من غير حساب استحقاق مفيش تاريخ نقارن بيه — الحركة نفسها مش
		 * * هتتكتب في كشف ، فما بنمنعش حاجة
		 */
		if (! $account) {
			return null;
		}

		$openingDate = $account->getOpeningBalanceDate();

		if (! $openingDate || ! $date) {
			return null;
		}

		if (! Carbon::make($date)->startOfDay()->lessThan(Carbon::make($openingDate)->startOfDay())) {
			return null;
		}

		return __('Transaction Date Must Be Greater Than Or Equal Account Opening Balance Date')
			.' ('.Carbon::make($openingDate)->format('d-m-Y').')';
	}

	/**
	 * * صفوف الوديعة ممكن تبقى على حسابين : صف الخصم على الحساب اللي اتخصمت منه ،
	 * * والتجديد والاستحقاق على حساب الاستحقاق . الأرصدة بتتحسب من أقدم صف ممسوح في
	 * * المجموعة بس ، فكل حساب بيتمسح لوحده عشان أرصدة الحسابين تتحسب
	 */
	public function deleteStatementRowsOfEveryAccount(): void
	{
		$this->currentAccountBankStatements
			->groupBy('financial_institution_account_id')
			->each(fn ($accountStatements) => CurrentAccountBankStatement::deleteButTriggerChangeOnLastElement($accountStatements->values()));
		$this->unsetRelation('currentAccountBankStatements');
	}
	/**
	 * * صفوف الكشف اللي عملية الاستحقاق أو الكسر هي اللي عملتها — و دي
	 * * بس اللي المفروض تتحذف لما نتراجع عنها
	 *
	 * * قبل كده التراجع كان بيحذف **كل** صفوف الوديعة ما عدا الخصم
	 * * الأصلي ، يعني الفوايد الدورية اللي المستخدم نزّلها بإيده على مدار
	 * * شهور كانت بتروح معاها — و قيودها بتفضل في اودو ، فالداتا المحلية
	 * * و اودو يفضلوا مختلفين
	 *
	 * * اللي بيفضل:
	 * *   - الفوايد الدورية (is_period_cd_or_td_interest) : حدث مستقل
	 * *     نزل قبل الاستحقاق بشهور
	 * *   - التجديد (is_td_renewal) : حدث مستقل برضه
	 * *   - الخصم الأصلي (deducted-for-deposit) : الفلوس لسه برة الحساب
	 * *     لأن الوديعة رجعت running
	 *
	 * * اللي بيتحذف: أصل الوديعة (TD Amount) و فايدة الاستحقاق
	 * * (is_break_interest) — دول اللي applyDeposit / applyBreak عملوهم
	 *
	 * * بنستخدم reject مش where لأن where بتقارن بـ == السايبة و
	 * * null == 0 بترجع true في PHP ، فصف فايدة قديمة قيمتها null كان
	 * * ممكن يتحذف
	 *
	 * @return \Illuminate\Database\Eloquent\Collection
	 */
	public function statementRowsFromMaturityOrBreak()
	{
		return $this->currentAccountBankStatements
			->reject(fn ($statement) => $statement->type === CurrentAccountBankStatement::DEDUCTED_FOR_CURRENT_ACCOUNT)
			->reject(fn ($statement) => (bool) $statement->is_period_cd_or_td_interest)
			->reject(fn ($statement) => (bool) $statement->is_td_renewal)
			->values();
	}

	/**
	 * * المبلغ محوّل للعملة الأساسية بتاعة الشركة بسعر الصرف في تاريخ
	 * * الحركة
	 *
	 * * قيد أودو محتاج الرقمين : debit/credit **دايمًا** بعملة الشركة ،
	 * * و amount_currency بالعملة الأجنبية . قبل كده كان بيتبعت المبلغ
	 * * بالعملة الأجنبية في خانة debit مع currency_id أجنبي و من غير
	 * * amount_currency خالص — فأودو كان بيعيد حساب الخانتين من بعض و
	 * * يطلّعهم أصفار (نفس الباج اللي اتصلح في خطابات الضمان)
	 *
	 * * لو عملة الوديعة هي نفسها عملة الشركة بيرجّع المبلغ زي ما هو
	 */
	public function getAmountInMainFunctionalCurrency(float $amount, ?string $date = null): float
	{
		$company = $this->company;

		if (! $company) {
			return $amount;
		}

		$mainFunctionalCurrency = $company->getMainFunctionalCurrency();
		$currency = $this->getCurrency();

		if (! $currency || $currency === $mainFunctionalCurrency) {
			return $amount;
		}

		$rate = ForeignExchangeRate::getExchangeRateForCurrencyAndClosestDate(
			$currency,
			$mainFunctionalCurrency,
			$date ?: $this->getStartDate(),
			$company->id
		);

		return $amount * ($rate ?: 1);
	}

	public function isOpeningBalance():bool
	{
		return is_null($this->deducted_from_account_id) || $this->deducted_from_account_id ==0 ;
	}
	/**
	 * * حساب التسوية اللي اليوزر بيختاره من بوب اب الاستحقاق او الكسر
	 */
	public function getSettlementAccountId():?int
	{
		return $this->settlement_account_id ? (int)$this->settlement_account_id : null ;
	}
	public function settlementAccount():BelongsTo
	{
		return $this->belongsTo(FinancialInstitutionAccount::class,'settlement_account_id','id');
	}
	public function getSettlementAccountNumber()
	{
		return $this->settlementAccount ? $this->settlementAccount->getAccountNumber() : null ;
	}
	/**
	 * * الحساب الجاري اللي الوديعة بترجع عليه وقت الاستحقاق او الكسر
	 * * لو اليوزر اختار حساب تسوية بنستعمله ، وغير كده بنرجع لحساب الخصم الاصلي
	 * * واللي بيبقى فاضي لما الوديعة تكون
	 * * opening balance
	 */
	public function getSettlementOrDeductedFromAccountId():?int
	{
		return $this->getSettlementAccountId() ?: $this->getDeductedFromAccountId() ;
	}
	/**
	 * * الحسابات اللي ينفع تتختار كحساب تسوية : حسابات جارية في نفس البنك
	 * * وبنفس عملة الوديعة ، مع الحساب المختار حاليا حتى لو اتقفل
	 * * ( نفس القاعدة المستخدمة في فورمة الانشاء )
	 */
	public function getSettlementAccountOptions($accounts = null):Collection
	{
		$accounts = $accounts ?: $this->financialInstitution->accounts ;
		$currentAccountId = $this->getSettlementOrDeductedFromAccountId() ;
		return $accounts->filter(function(FinancialInstitutionAccount $account) use ($currentAccountId){
			$isSameCurrency = 0 === strcasecmp((string)$account->getCurrency() , (string)$this->getCurrency()) ;
			return $isSameCurrency && ((bool)$account->is_active || (int)$account->getId() === $currentAccountId) ;
		})->values();
	}
	public function isEligibleSettlementAccount($accountId,$accounts = null):bool
	{
		$accountId = (int)$accountId ;
		if(!$accountId){
			return false ;
		}
		return $this->getSettlementAccountOptions($accounts)->contains(function(FinancialInstitutionAccount $account) use ($accountId){
			return (int)$account->getId() === $accountId ;
		});
	}
	public function handleTdOrCdStoreDepositForOdoo(bool $isBreakOrApplyDeposit, ?string $odooDate = null)
	{
		
		$company = $this->company ; 
		$isOpeningBalance = $this->isOpeningBalance(); 
		$date = $odooDate?:$this->getStartDate();
		$this->deleteOdooRelations($isBreakOrApplyDeposit);
		if($company->hasOdooIntegrationCredentials() && $company->withinIntegrationDate($date) && (! $isOpeningBalance || $isBreakOrApplyDeposit) ){
			$this->handleTdOrCdStoreDepositWithoutJournalForOdoo($isBreakOrApplyDeposit);
		}
	}
	
	
	
	/**
	 * * الفحص اللي بيتعمل قبل الاستحقاق أو الكسر ، قبل ما الحالة تتغير :
	 * * - الوديعة لسه running : المرة التانية كانت بتكتب صف أصل تاني في الكشف
	 * * - قيد الفايدة يقدر يتعمل في أودو (لو فيه فايدة)
	 * * - قيد أصل الوديعة يقدر يتعمل في أودو
	 */
	public function maturityOrBreakError(string $date, float $interestAmount, $settlementAccountId): ?string
	{
		if($this->getStatus() !== self::RUNNING){
			return $this instanceof TimeOfDeposit ? __('This time deposit is no longer running.') : __('This certificate of deposit is no longer running.');
		}
		if($interestAmount > 0 && $error = $this->interestOdooLinkError($date)){
			return $error ;
		}
		return $this->depositOdooLinkError(true,$date,$settlementAccountId);
	}
	/**
	 * * نفس شرط handleTdOrCdStoreDepositForOdoo ونفس الحسابات اللي
	 * * handleTdOrCdStoreDepositWithoutJournalForOdoo بتبني عليها قيد أصل
	 * * الوديعة. بيرجّع رسالة لو حاجة منهم مش مربوطة بأودو ، عشان الاستحقاق
	 * * أو الكسر يترفض قبل ما الحالة تتغير
	 */
	public function depositOdooLinkError(bool $isBreakOrApplyDeposit, string $date, $fromAccountId): ?string
	{
		$company = $this->company ;
		if(!$company->hasOdooIntegrationCredentials() || !$company->withinIntegrationDate($date) || ($this->isOpeningBalance() && !$isBreakOrApplyDeposit)){
			return null ;
		}
		$fromAccount = $fromAccountId ? FinancialInstitutionAccount::find($fromAccountId) : null ;
		if(!$fromAccount){
			return null ;
		}
		$financialInstitution = $this->financialInstitution ;
		$bankName = $financialInstitution->getName();
		$fromAccountModel = $financialInstitution->getAccountFromTypeAndNumber(27,$fromAccount->getAccountNumber());
		if(!$fromAccountModel || !$fromAccountModel->getOdooId()){
			return __('Account :account at :bank is not linked to Odoo. Add its Odoo Code from the account edit page, then try again.', ['account' => $fromAccount->getAccountNumber(), 'bank' => $bankName]);
		}
		if(!$fromAccountModel->getJournalId()){
			return self::accountJournalMissingError($fromAccount->getAccountNumber(), $bankName);
		}
		$depositModel = $financialInstitution->getAccountFromTypeAndNumber($this->getAccountTypeId(),$this->getAccountNumber());
		if(!$depositModel || !$depositModel->odoo_id){
			return $this instanceof TimeOfDeposit
				? __('Time deposit :number is not linked to Odoo. Add its Odoo Code from the deposit edit page, then try again.', ['number' => $this->getAccountNumber()])
				: __('Certificate of deposit :number is not linked to Odoo. Add its Odoo Code from the certificate edit page, then try again.', ['number' => $this->getAccountNumber()]);
		}
		return self::currencyOdooLinkError((string) $this->getCurrency());
	}

	public function handleTdOrCdStoreDepositWithoutJournalForOdoo(bool $isBreakOrApplyDeposit)
	{
		
		$company = $this->company ; 
		// $isOpeningBalance = $this->isOpeningBalance();
		/**
		 * * وقت الاستحقاق او الكسر بنستعمل حساب التسوية اللي اليوزر اختاره
		 * * علشان الوديعة اللي اتسجلت
		 * * opening balance
		 * * مالهاش
		 * * deducted_from_account_id
		 */
		$fromAccountId = $isBreakOrApplyDeposit ? $this->getSettlementOrDeductedFromAccountId() : $this->getDeductedFromAccountId() ;
		$fromAccount = $fromAccountId ? FinancialInstitutionAccount::find($fromAccountId) : null ;
		if(!$fromAccount){
			return ;
		}
		$fromAccountNumber = $fromAccount->getAccountNumber();
		$this->deleteOdooRelations($isBreakOrApplyDeposit);
		// if($company->hasOdooIntegrationCredentials() && !$isOpeningBalance){
			$referenceColumnName = $isBreakOrApplyDeposit ? 'inbound_break_odoo_reference' : 'inbound_odoo_reference';
			$journalColumnName = $isBreakOrApplyDeposit ? 'store_break_journal_entry_id' : 'inbound_journal_entry_id';
  			$timeOfCertificateOdooService = new TimeOrCertificateOfDepositOdooService($company);
			$fromFinancialInstitution = $this->financialInstitution;
			$fromAccountTypeId = 27 ;
			$toAccountTypeId = $this->getAccountTypeId()  ;
			$toAccountNumber = $this->getAccountNumber() ;
			
			// $toAccountTypeId = $isBreakOrApplyDeposit ? $fromAccountTypeId : ($this instanceof TimeOfDeposit ? 28 : 29  );
			// $fromAccountTypeId = $isBreakOrApplyDeposit ? ($this instanceof TimeOfDeposit ? 28 : 29) :$fromAccountTypeId ; 
			
			
			$amount = $this->getAmount();
			$currencyName = $this->getCurrency();
			$date = $isBreakOrApplyDeposit ?  $this->getDepositDateOrBreakDate() : $this->getStartDate();
			$odooCurrencyId = Currency::getOdooId($currencyName);
			$fromJournalId = $fromFinancialInstitution->getJournalIdForAccount($fromAccountTypeId,$fromAccountNumber);
			 $fromOdooId = $fromFinancialInstitution->getOdooIdForAccount($fromAccountTypeId,$fromAccountNumber);
			$toOdooId = $fromFinancialInstitution->getOdooIdForAccount($toAccountTypeId,$toAccountNumber);
			$ref = $isBreakOrApplyDeposit ? $this->getBreakReference() : $this->getCreateReference();
			$message = $ref;
			$result = $timeOfCertificateOdooService->createAndPostJournalEntry($date,$amount*-1,$odooCurrencyId,$fromJournalId,$fromOdooId,$toOdooId,$ref,null,$message,$isBreakOrApplyDeposit,$this->getAmountInMainFunctionalCurrency($amount*-1,$date));
			// $this->{$storeAccountBankStatementLineColumnName} = $result['account_bank_statement_line_id'];
			$this->{$journalColumnName} = $result['journal_entry_id'];
			$this->{$referenceColumnName} = $result['reference'];
			$this->save();
				
		// }
	}

	/**
	 * * عكس الاستحقاق أو الكسر بيفك قيد الفايدة (لو فيه) وقيد أصل الوديعة.
	 * * قبل كده الاتنين كانوا بيتفكوا بس لو فيه صف فايدة ، فالاستحقاق اللي
	 * * فايدته صفر كان بيسيب قيد الأصل في أودو بعد العكس. العمود بيتفضى عشان
	 * * الاستحقاق الجاي مايحاولش يفك نفس القيد تاني
	 */
	public function reverseOdooDeposit(?CurrentAccountBankStatement $breakInterestStatement)
	{
		$company = $this->company;
		if($company->hasOdooIntegrationCredentials()){
			if($breakInterestStatement){
				$this->deletePeriodInterest($breakInterestStatement);
			}
			if($this->store_break_journal_entry_id){
				(new CashExpenseOdooService($company))->unlink($this->store_break_journal_entry_id);
				$this->store_break_journal_entry_id = null ;
				$this->save();
			}
		}
	}
	
}
