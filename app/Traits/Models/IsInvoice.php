<?php
namespace App\Traits\Models;

use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\Deduction;
use App\Models\DueDateHistory;
use App\Models\SupplierInvoice;
use App\Support\Invoices\InvoiceDueDate;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
/**
 * * للميسود المشترك بين
 * * CustomerInvoice , SupplierInvoice
 */

trait IsInvoice 
{
	/**
	 * * تاريخ الاستحقاق مينفعش يتسجل فاضي او غلط : لو مش موجود بيتحسب من
	 * * تاريخ الفاتورة + الايام
	 */
	public static function bootIsInvoice(): void
	{
		static::saving(function ($invoice) {
			$loaded = $invoice->getAttributes();
			$needed = ['invoice_date', 'invoice_due_date', self::DUE_DAYS_COLUMN];
			// موديل متحمل بـ select ناقص : العمود مش معانا ، فمش هنكتب فوقه
			if ($invoice->exists && count(array_intersect_key(array_flip($needed), $loaded)) < count($needed)) {
				return;
			}
			$dueDate = $loaded['invoice_due_date'] ?? null;
			if (InvoiceDueDate::isValidDate($dueDate)) {
				return;
			}
			$resolved = InvoiceDueDate::resolve($loaded['invoice_date'] ?? null, $dueDate, $loaded[self::DUE_DAYS_COLUMN] ?? null);
			if ($resolved === null) {
				Log::warning('Invoice saved without a due date: it has no invoice date to work it out from', [
					'model' => static::class,
					'id' => $invoice->getKey(),
					'company_id' => $loaded['company_id'] ?? null,
				]);
				return;
			}
			$invoice->invoice_due_date = $resolved;
		});
	}

	
	/**
	 * * فواتير ارصدة اول المدة تاريخها هو يوم الرصيد مش تاريخ الفاتورة الاصلي ،
	 * * و فواتير اودو تواريخها بتيجي منه — فالاستحقاق فيهم ممكن يكون قبلها
	 */
	public function mayBeDueBeforeInvoiceDate(): bool
	{
		return $this->opening_balance_id !== null || $this->odoo_id !== null;
	}

	public function getId(){
		return $this->id ;
	}
	
	public function getOdooId():int
	{
		if(is_null($this->odoo_id)){
			throw new \Exception('Invoice Odoo Id Not Found Please Sync Your Invoices');
		}
		return $this->odoo_id;
	}
	public function scopeOnlyCompany(Builder $query,$companyId){
		return $query->where('company_id',$companyId);
	}
	public function scopeOnlyCurrency(Builder $query , string $currency){
		return $query->where('currency',$currency);
	}
	public function scopeOnlyForPartner(Builder $query,$partnerId){
		return $query->where(self::CLIENT_ID_COLUMN_NAME,$partnerId);
	}
	
    public function scopeCompany($query)
    {
        return $query->where('company_id', request()->company->id?? Request('company_id'));
    }
 
    public function getNetBalance()
    {
        /**
         * * net_balance عمود double و بيتحسب بالجمع و الطرح مرة ورا مرة ،
         * * فبيتراكم عليه انحراف الفاصلة العائمة : أرصدة زي
         * * 110579.89000000013 أو -0.00000000011641532182693481 موجودة
         * * فعلا في الداتا
         *
         * * التقريب لخانتين هنا مش تجميل : الرقم ده بيتقارن بـ > 0 (عشان
         * * نعرف الفاتورة لسه عليها رصيد ولا لأ) و بيتبني عليه التحقق من
         * * الخصومات — فرصيد زي 0.0000001 كان بيخلي فاتورة مسدّدة تبان
         * * كإن عليها باقي
         */
        return round((float) ($this->net_balance ?: 0), 2);
    }
	public function getNetBalanceFormatted()
	{
		/**
		 * * بخانتين عشرية زي باقي المبالغ في النظام — الصفر خانات كان
		 * * بيخفي كسور حقيقية في الرصيد
		 */
		return number_format($this->getNetBalance(),2);
	}
	public function getExchangeRate()
	{
		return $this->exchange_rate ?:1  ;
	}
	public function getNetBalanceInMainCurrency()
	{
		return $this->net_balance_in_main_currency ;
	}
    
	// public function getName()
    // {
	// 	if($this instanceof CustomerInvoice){
	// 		return $this->customer_name ; 
	// 	}
	// 	elseif($this instanceof SupplierInvoice){
	// 		return $this->supplier_name ; 
	// 	}
    // }
	// public function getRemainingChequeAmount():float
    // {
    //     $customerName =	$this->getName();
    //     $invoices = $this->getInvoicesFor($customerName);
    //     $totalInvoiceAmount = 0;
    //     foreach($invoices as $customerInvoice) {
    //         $totalInvoiceAmount += $customerInvoice->getNetInvoiceAmount();
    //     }
    //     return $totalInvoiceAmount;
    // }
	/**
	 * * ال name 
	 * * هنا اما يكون اسم عميل او اسم مورد
	 */
    // public function getInvoicesFor(string $name)
    // {
    //     return self::where($this->clientNameColumnName, $name)->get() ;
    // }
	public function getVatAmount()
	{
		return $this->vat_amount ?: 0 ;
	}
	public function getVatAmountFormatted()
	{
		return number_format($this->getVatAmount(), 2) ;
	}
	public function getStatus()
	{
		return $this->invoice_status;
	}
	public function getStatusFormatted()
	{
		return snakeToCamel($this->getStatus());
	}
	public static function getOnlyNotClosedPeriods()
	{
		return self::where('company_id',getCurrentCompanyId())->where('is_period_closed',0)->get()->unique(function($item){return $item['invoice_month'] .'-'.$item['invoice_year'];})->values()->toArray();
	}
	public function getAging()
	{
		if ($this->getStatus() == self::COLLETED_OR_PAID) {
			return '-';
		}
		$dueDate = $this->getInvoiceDueDate();
		if (! $dueDate) {
			return '-';
		}
		// Carbon 3 diffInDays() is signed and fractional; aging is a whole
		// day count from the due date (not invoice_date), and 0 while the
		// invoice is not due yet. Matches InvoiceAgingService, which also
		// ages from invoice_due_date.
		$days = (int) Carbon::make($dueDate)->startOfDay()->diffInDays(now()->startOfDay());

		return max($days, 0);
	}
	public function getCurrency()
	{
		return $this->currency;
	}
	public function getWithholdAmount()
	{
		return (float)$this->withhold_amount ; 
	}
	public function getWithholdAmountFormatted()
	{
		return number_format($this->getWithholdAmount(), 2);
	}
	public function getTotalWithholdAmount()
	{
		return (float)$this->total_withhold_amount ; 
	}
	public function getTotalWithholdAmountFormatted()
	{
		return number_format($this->getTotalWithholdAmount(), 2);
	}
	public function getTotalDeduction()
	{
		return (float)$this->total_deductions ; 
	}
	public function getTotalDeductionFormatted()
	{
		return number_format($this->getTotalDeduction(), 2);
	}
	// public function getTotalCollected()
	// {
	// 	return (float)$this->collected_amount ; 
	// }
	// public function getTotalCollectedFormatted()
	// {
	// 	return number_format($this->getTotalCollected());
	// }
	// public function getTotalCollectedOrPaid()
	// {
	// 	if($this instanceof CustomerInvoice){
	// 		return (float)$this->total_collected_amount ; 
	// 	}
	// 	elseif($this instanceof SupplierInvoice){
	// 		return (float)$this->total_paid_amount ; 
	// 	}
	// 	throw new \Exception('Custom Exception .. Only Instance Customer Invoice Or Supplier Invoice Allowed');
		
	// }
	public function getTotalCollectedOrPaidFormatted()
	{
		return number_format($this->getTotalCollectedOrPaid(), 2);
	}

	public function getNetInvoiceAmount()
    {
		$netInvoiceAmount = $this->net_invoice_amount ?:0 ; 
		return (float)$netInvoiceAmount;
    }
	public function getNetInvoiceInMainCurrencyAmount()
    {
		$netInvoiceAmount = $this->net_invoice_amount_in_main_currency ?:0 ; 
		return $netInvoiceAmount;
    }
	public function getNetInvoiceAmountFormatted()
	{
		return number_format($this->getNetInvoiceAmount(), 2);
	}

    
    protected function generateInvoiceStatus($totalCollectedOrPaid, $netInvoiceAmount)
    {
        $invoiceDueDate = Carbon::make($this->getInvoiceDueDate());
        $nowAsDate = Carbon::make(now()->setTime(0, 0)->format('d-m-Y'));
		$totalCollectedOrPaid += $this->withhold_amount;
        if($totalCollectedOrPaid == $netInvoiceAmount) {
            return self::COLLETED_OR_PAID;
        }
        if($totalCollectedOrPaid > 0 &&  $invoiceDueDate->lessThan($nowAsDate)) {
            return self::PARTIALLY_COLLECTED_OR_PAID_AND_PAST_DUE;
        }
        if($invoiceDueDate->greaterThan($nowAsDate)) {
            return 'not_due_yet';
        }
        if($invoiceDueDate->equalTo($nowAsDate)) {
            return 'due_to_day';
        }
        if($invoiceDueDate->lessThan($nowAsDate) && $totalCollectedOrPaid == 0) {
            return 'past_due';
        }
    }
    public function getInvoiceDueDate()
    {
        return $this->invoice_due_date ;
    }
	public function getInvoiceDueDateFormatted()
    {
		$invoiceDueDate = $this->getInvoiceDueDate();
        return  $invoiceDueDate ? Carbon::make($invoiceDueDate)->format('d-m-Y') : __('N/A') ;
    }
	public function getDueDateFormatted()
    {
		$invoiceDueDate = $this->getInvoiceDueDate() ;
        return $invoiceDueDate ? Carbon::make($invoiceDueDate)->format('d-m-Y') : null   ;
    }
    public function getInvoiceDate()
	{
		return $this->invoice_date ? Carbon::make($this->invoice_date)->format('Y-m-d') : null;
	}
	public function getInvoiceDateFormatted()
	{
		return $this->invoice_date ? Carbon::make($this->invoice_date)->format('d-m-Y') : null ; 
	}
    public function getInvoiceNumber()
    {
        return $this->invoice_number ;
    }
	public static function getAllUniquePartnerIds(int $companyId , $currencyName)
	{
		return self::where('company_id',$companyId)
		->where('currency',$currencyName)
		->get()->pluck(self::CLIENT_ID_COLUMN_NAME,self::CLIENT_ID_COLUMN_NAME)->toArray();
	}
	
	public static function getTotalInvoicesPlusVatAmountUntilDate( string $currencyName, int $partnerId,string $startDate , string $endDate):float
	{
		
		return DB::table(self::TABLE_NAME)
		->where('company_id',getCurrentCompanyId())
		->where(self::CLIENT_ID_COLUMN_NAME,$partnerId)
		->where('currency',$currencyName)
		->whereBetween('invoice_date',[$startDate,$endDate])
		->sum(DB::raw( 'invoice_amount + vat_amount - total_deductions'));

	}
	public static function getForPartner(int $partnerId,string $currencyName,$isMainCurrency):array 
	{
		return self::where(self::CLIENT_ID_COLUMN_NAME,$partnerId)
		
		->when(!$isMainCurrency,function($q) use ($currencyName){
			$q->where('currency',$currencyName)
		;})
		->pluck('id','id')->toArray();
	}
	public function dueDateHistories()
	{
		return $this->hasMany(DueDateHistory::class,'model_id','id')->where('model_type',getModelNameWithoutNamespace($this));
	}

	public static function getBeginningBalanceUntil( string $currencyName, int $partnerId,string $startDate ,string $endDate)
	{
		$totalInvoicesPlusVatAmount  = self::getTotalInvoicesPlusVatAmountUntilDate($currencyName,$partnerId,$startDate,$endDate);
		$totalMoneyReceivedAmountPlusWithhold = self::getTotalMoneyAmountPlusWithhold($currencyName,$partnerId,$startDate  , $endDate);

		return $totalInvoicesPlusVatAmount - $totalMoneyReceivedAmountPlusWithhold;
	}
	public static function getTotalMoneyAmountPlusWithhold( string $currencyName, int $partnerId,string $startDate , string $endDate)
	{

		$fullMoneyModelName = '\App\Models\\'.self::MONEY_MODEL_NAME;
		$moneyReceivedOrPayments = $fullMoneyModelName::where('company_id',getCurrentCompanyId())
		->where('partner_id',$partnerId)
		->where('currency',$currencyName)
		->where('opening_balance_id',null)
		->with(['settlements.invoice'])
		->whereBetween(self::RECEIVING_OR_PAYMENT_DATE_COLUMN_NAME,[$startDate,$endDate])->get() ;
		$totalSettlementAmounts = 0 ;
		$totalSettlementWithholdAmounts = 0 ;
		foreach($moneyReceivedOrPayments as $moneyReceivedOrPayment){
			foreach($moneyReceivedOrPayment->settlements as $settlement){
				$totalSettlementAmounts += $settlement->settlement_amount ;
				$totalSettlementWithholdAmounts += $settlement->withhold_amount ;
			}
		}
		return $totalSettlementAmounts + $totalSettlementWithholdAmounts ;
		
		
		// return DB::table(self::MONEY_RECEIVED_OR_PAYMENT_TABLE_NAME)
		// ->where('company_id',getCurrentCompanyId())
		// ->where('partner_id',$partnerId)
		// ->where('currency',$currencyName)
		// ->where('opening_balance_id',null)
		// ->whereBetween(self::RECEIVING_OR_PAYMENT_DATE_COLUMN_NAME,[$startDate,$endDate]);
	}
	
	public function deductions()
	{
		return $this->belongsToMany(Deduction::class,'invoice_deductions','invoice_id','deduction_id')->wherePivot('invoice_type',getModelNameWithoutNamespace($this))
		->withPivot([
			'invoice_id',
			'invoice_type',
			'amount',
			'date'
		])
		;
	}
	public function calculateCollectedOrPaidAmountInEditMode(bool $inEditMode,$collectedOrPaidAmount , $settlementAmount )
	{
		if(!$inEditMode){
			return $collectedOrPaidAmount;
		}
		return $collectedOrPaidAmount - $settlementAmount ;
	}
	public function getCollectedOrPaidInEditModeForDownPayment($inEditMode,$totalSettlementAmount)
	{
		$collectedOrPaidAmount= $this->getCollectedOrPaidAmount();
		return $this->calculateCollectedOrPaidAmountInEditMode($inEditMode,$collectedOrPaidAmount,$totalSettlementAmount);
	}
	public function calculateNetBalanceInEditMode(bool $inEditMode , $totalSettlementAmount,$totalWithholdAmount )
	{
		$netBalance = $this->getNetBalance();
		if(!$inEditMode){
			return $netBalance;
		}
		return $netBalance + $totalSettlementAmount +  $totalWithholdAmount ;
	}
	// public function getCollectedOrPaidAmount()
	// {
	// 	if($this instanceof CustomerInvoice){
	// 		return $this->collected_amount ;
	// 	}
	// 	elseif($this instanceof SupplierInvoice){
	// 		return $this->paid_amount ;
	// 	}
	// 	throw new \Exception('Custom Exception .. Not Allowed Money Type');
	// }
	public static function getInvoicesForInvoiceStartAndEndDate(string $clientIdColumnName,int $partnerId,Company $company , string $currency , string $startDate , string $endDate)
	{
		return self::where('company_id', $company->id)
		->when($currency != 'main_currency',function($query)use($currency){
			$query->where('currency', $currency);
		})
        ->whereBetween('invoice_date', [$startDate, $endDate])
        ->where($clientIdColumnName, '=', $partnerId)->get();
	}
	public static function createForOdoo(int $invoiceId,int $partnerId,string $partnerName,string $invoiceDate,string $invoiceDueDate,string $invoiceNumber,string $invoiceCurrency,$invoiceAmount,$vatAmount,$withholdAmount,$withholdAmountInMainCurrency,$collectedAmount,$collectedAmountInMainCurrency,$exchangeRate,$soOrPoNumber,int $companyId):int{
		$currentInvoice = self::where('odoo_id',$invoiceId)->where('company_id',$companyId)->first();
		$contract = null;
		$soOrPoNumber = $soOrPoNumber ? $soOrPoNumber : null ;
		if($soOrPoNumber){
			$salesOrder = DB::table('sales_orders')->where('company_id',$companyId)->where('so_number',$soOrPoNumber)->first() ;
			$contract = $salesOrder ? DB::table('contracts')->where('id',$salesOrder->contract_id)->first() : null ;
		}
		
		$invoiceData = [
			'odoo_id'=>$invoiceId,
			'company_id'=>$companyId , 
			'exchange_rate'=>$exchangeRate,
			self::ODOO_COLLETED_OR_PAID_AMOUNT=>$collectedAmount,
			self::ODOO_COLLETED_OR_PAID_AMOUNT_IN_MAIN_CURRENCY=>$collectedAmountInMainCurrency,
			self::CLIENT_ID_COLUMN_NAME=>$partnerId,
			self::CLIENT_NAME_COLUMN_NAME=>$partnerName ,
			self::SO_OR_PO_NUMBER => $soOrPoNumber,
			'invoice_date'=>$invoiceDate,
			'invoice_number'=>$invoiceNumber ,
			'invoice_amount'=>$invoiceAmount ,
			'currency'=>$invoiceCurrency,
			'vat_amount'=>$vatAmount,
		//	'withhold_amount'=>$withholdAmount,
		
		
			'odoo_withhold_amount'=>$withholdAmount,
			'odoo_withhold_amount_in_main_currency'=>$withholdAmountInMainCurrency,
			'invoice_due_date'=>$invoiceDueDate,
			'contract_code'=>$contract ? $contract->code : null,
			'contract_name'=>$contract ? $contract->name : null,
			'project_name'=>$contract ? $contract->name : null,
			
		] ;
		if($currentInvoice){
			
			$invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT] = $collectedAmount - $currentInvoice->{self::COLLETED_OR_PAID_AMOUNT} ;
			$invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT]  = $invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT]  < 0 ? 0 : $invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT] ;

			$invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT_IN_MAIN_CURRENCY] = $collectedAmountInMainCurrency - $currentInvoice->{self::COLLETED_OR_PAID_AMOUNT_IN_MAIN_CURRENCY} ;
			$invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT_IN_MAIN_CURRENCY]  = $invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT_IN_MAIN_CURRENCY]  < 0 ? 0 : $invoiceData[self::ODOO_COLLETED_OR_PAID_AMOUNT_IN_MAIN_CURRENCY] ;
			
			// 'contract_code'=>$contract ? $contract->code : null,
			// 'contract_name'=>$contract ? $contract->name : null,
			// 'project_name'=>$contract ? $contract->name : null,
			$invoiceData['contract_code'] = is_null($invoiceData['contract_code'])  ? $currentInvoice->contract_code : $invoiceData['contract_code'];
			$invoiceData['contract_name'] = is_null($invoiceData['contract_name'])  ? $currentInvoice->contract_name : $invoiceData['contract_name'];
			$invoiceData['project_name'] = is_null($invoiceData['project_name'])  ? $currentInvoice->project_name : $invoiceData['project_name'];
			// اودو ممكن يبعت التاريخ فاضي ، فمنمسحش تاريخ صحيح موجود عندنا
			foreach (['invoice_date', 'invoice_due_date'] as $dateField) {
				if (! InvoiceDueDate::isValidDate($invoiceData[$dateField]) && InvoiceDueDate::isValidDate($currentInvoice->{$dateField})) {
					unset($invoiceData[$dateField]);
				}
			}
			$currentInvoice->update($invoiceData);
			
			return  $currentInvoice->id ;
		}
		$currentInvoice = self::create($invoiceData);
		return $currentInvoice->id ;
	}
	public function getInvoiceAmount():float
	{
		return $this->invoice_amount?:0 ; 
	}
	public function getInvoiceAmountFormatted():string 
	{
		return  number_format($this->getInvoiceAmount(), 2); 
	}
	public function getContractName()
	{
		return $this->contract_name;
	}public function getContractCode()
	{
		return $this->contract_code;
	}public function getContractDate()
	{
		return $this->contract_date;
	}
	
}
