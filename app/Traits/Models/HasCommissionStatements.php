<?php
namespace App\Traits\Models;

use Carbon\Carbon;



trait HasCommissionStatements
{
	public function storeCommissionAmountCreditBankStatement(string $lgCommissionInterval , int $numberOfIterationsForQuarter , string $issuanceDate,string $openingBalanceDateOfCurrentAccount,$maxLgCommissionAmount,int $financialInstitutionAccountIdForFeesAndCommission,string $transactionName,string $lgType,bool $isOpeningBalance , ?int $lgRenewalDateHistoryId = null ):void
	{
		$customerName =  $this->getBeneficiaryName();
		$periods = $this->commissionPeriods($lgCommissionInterval, $numberOfIterationsForQuarter);
		if($periods){
			[$numberOfPeriods, $monthsPerPeriod] = $periods;
			for($i = 0 ; $i< $numberOfPeriods ; $i++ ){
				$currentDate = Carbon::make($issuanceDate)->addMonths($i * $monthsPerPeriod)->format('Y-m-d');
				$isActive = now()->greaterThanOrEqualTo($currentDate);
				if(!$isOpeningBalance ||  Carbon::make($currentDate)->greaterThanOrEqualTo($openingBalanceDateOfCurrentAccount) ){
					$this->storeCurrentAccountCreditBankStatement($currentDate,$maxLgCommissionAmount , $financialInstitutionAccountIdForFeesAndCommission,0,$isActive,__('Commission Fees [ :customerName ] [ :lgType ] Transaction Name [ :transactionName ]'  ,['lgType'=>__($lgType,[],'en'),'customerName'=>$customerName,'transactionName'=>$transactionName],'en'),__('Commission Fees [ :customerName ] [ :lgType ] Transaction Name [ :transactionName ]'  ,['lgType'=>__($lgType,[],'ar'),'customerName'=>$customerName,'transactionName'=>$transactionName],'ar'),false,true,$lgRenewalDateHistoryId,1);
				}
			}
		}else{
			$currentDate = Carbon::make($issuanceDate)->format('Y-m-d');
			if(!$isOpeningBalance ||  Carbon::make($currentDate)->greaterThanOrEqualTo($openingBalanceDateOfCurrentAccount) ){
				$this->storeCurrentAccountCreditBankStatement($issuanceDate,$maxLgCommissionAmount , $financialInstitutionAccountIdForFeesAndCommission,0,1, __('Commission Fees [ :customerName ] [ :lgType ] Transaction Name [ :transactionName ]'  ,['lgType'=>__($lgType,[],'en'),'customerName'=>$customerName,'transactionName'=>$transactionName],'en'),__('Commission Fees [ :customerName ] [ :lgType ] Transaction Name [ :transactionName ]'  ,['lgType'=>__($lgType,[],'ar'),'customerName'=>$customerName,'transactionName'=>$transactionName],'ar'),false,true,$lgRenewalDateHistoryId,1);
			}
		}
	}

	/**
	 * * عدد الفترات وطول الفترة بالشهور
	 *
	 * * quarterly : ربع كل 3 شهور
	 * * annually  : سنة كل 12 شهر ، زي الربع بالظبط : الأولى بتاريخ البداية
	 * *             والباقي inactive لحد ميعاده. عدد السنين = ceil(أرباع / 4)
	 * *             = ceil(شهور / 12) ، وأقلها سنة واحدة زي ما كانت (لو
	 * *             عدد الأرباع وصل صفر ، زي تجديد بنفس تاريخ الانتهاء)
	 * * غير كده (زي 'once' بتاع الاعتماد) : null ، صف واحد زي ما هو
	 *
	 * @return array{0: int, 1: int}|null
	 */
	protected function commissionPeriods(string $commissionInterval, int $numberOfQuarters): ?array
	{
		if ($commissionInterval === 'quarterly') {
			return [$numberOfQuarters, 3];
		}
		if ($commissionInterval === 'annually') {
			return [max(1, (int) ceil($numberOfQuarters / 4)), 12];
		}

		return null;
	}

}
