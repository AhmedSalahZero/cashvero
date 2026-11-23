<?php

namespace App\Models;

use App\Services\Api\LetterOfGuaranteeService;
use App\Services\Api\OdooSync;
use App\Traits\Models\HasDeleteButTriggerChangeOnLastElement;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @property int $id
 * @property string|null $renewal_fees_account_bank_statement_odoo_id
 * @property int|null $renewal_fees_journal_entry_id
 * @property int $letter_of_guarantee_issuance_id
 * @property string $renewal_date تاريخ التجديد
 * @property numeric $fees_amount هي عبارة عن المبلغ اللي هيدفعه للبنك علشان يجدد
 * @property int $company_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\CurrentAccountBankStatement> $commissionCurrentBankStatements
 * @property-read int|null $commission_current_bank_statements_count
 * @property-read bool|null $commission_current_bank_statements_exists
 * @property-read \App\Models\Company|null $company
 * @property-read \App\Models\LetterOfGuaranteeIssuance $letterOfGuaranteeIssuance
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereCompanyId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereFeesAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereLetterOfGuaranteeIssuanceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereRenewalDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereRenewalFeesAccountBankStatementOdooId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereRenewalFeesJournalEntryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|\App\Models\LgRenewalDateHistory whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class LgRenewalDateHistory extends Model
{
    use HasDeleteButTriggerChangeOnLastElement;

    protected $guarded = [
        'id'
    ];
    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id', 'id');
    }
    public function letterOfGuaranteeIssuance()
    {
        return $this->belongsTo(LetterOfGuaranteeIssuance::class, 'letter_of_guarantee_issuance_id', 'id');
    }
    public function getRenewalDate()
    {
        return $this->renewal_date ;
    }
    public function getRenewalDateFormatted()
    {
        $renewalDate = $this->getRenewalDate() ;
        return $renewalDate ? Carbon::make($renewalDate)->format('d-m-Y') : null   ;
    }
    public function setRenewalDateAttribute($value)
    {
        $date = explode('/', $value);
        if (count($date) != 3) {
            $this->attributes['renewal_date'] =  $value ;
            return ;
        }
        $month = $date[0];
        $day = $date[1];
        $year = $date[2];
        
        $this->attributes['renewal_date'] = $year.'-'.$month.'-'.$day;
    }
    public function getRenewalDateFormattedForDatePicker()
    {
        $date = $this->getRenewalDate();
        return $date ? Carbon::make($date)->format('m/d/Y') : null;
    }
    public function getFeesAmount()
    {
        return $this->fees_amount ;
    }
    public function getFeesAmountFormatted()
    {
        $amount = $this->getFeesAmount();
        return number_format($amount) ;
    }
    /**
     * * الشروط اللي البنك غيرها عند التجديد ده
     * * NULL معناها ان التجديد ما غيرش الشرط ده — مش انه بصفر
     *
     * @see \App\Support\LetterOfGuarantee\LgRenewalTerms
     */
    public function getCashCoverAmount()
    {
        return $this->cash_cover_amount;
    }
    public function getCashCoverAmountFormatted()
    {
        return is_null($this->getCashCoverAmount()) ? null : number_format($this->getCashCoverAmount());
    }
    public function getLgCommissionAmount()
    {
        return $this->lg_commission_amount;
    }
    public function getLgCommissionAmountFormatted()
    {
        return is_null($this->getLgCommissionAmount()) ? null : number_format($this->getLgCommissionAmount());
    }
    public function getMinLgCommissionFees()
    {
        return $this->min_lg_commission_fees;
    }
    /**
     * * الـ cash cover اللي كان ساري قبل التجديد ده .. لو التجديد ما
     * * غيرش الـ cash cover يبقى مفيش قيمة سابقة اصلا
     */
    public function getPreviousCashCoverAmount()
    {
        return $this->previous_cash_cover_amount;
    }
    /**
     * * الفرق اللي اتخصم (او اترد) عند التجديد ده
     */
    public function getCashCoverDifference(): float
    {
        if (is_null($this->getCashCoverAmount())) {
            return 0.0;
        }

        return round((float) $this->getCashCoverAmount() - (float) $this->getPreviousCashCoverAmount(), 2);
    }
    public function getCashCoverDifferenceFormatted(): ?string
    {
        $difference = $this->getCashCoverDifference();

        return $difference == 0.0 ? null : number_format($difference);
    }
    public function cashCoverStatements():HasMany
    {
        return $this->hasMany(LetterOfGuaranteeCashCoverStatement::class, 'lg_renewal_date_history_id', 'id');
    }
    public function commissionCurrentBankStatements():HasMany
    {
        return $this->hasMany(CurrentAccountBankStatement::class, 'lg_renewal_date_history_id', 'id');
    }
    /**
     * * مسح قيد رسوم التجديد من أودو بيتأجل لبعد ما الحفظ عندنا يخلص
     * * (OdooSync::transaction). قبل كده كان بيتنفذ في نص العملية ، فلو حذف
     * * الخطاب فشل بعده والحذف رجع عندنا ، الرسوم كانت بتختفي من أودو بس
     *
     * * رقم القيد بيتاخد كقيمة لأن صف التجديد بيتمسح قبل ما الاستدعاء يتنفذ
     */
    public function unlinkRenewalFeesForOddo()
    {
        $company = $this->company;
        if (! $company->hasOdooIntegrationCredentials()) {
            return;
        }
        $journalEntryId = (int) $this->renewal_fees_journal_entry_id;
        if (! $journalEntryId) {
            return;
        }
        OdooSync::defer(function () use ($company, $journalEntryId) {
            (new LetterOfGuaranteeService($company))->unlink($journalEntryId);
        }, null, 'Unlink Odoo journal entry #'.$journalEntryId);
    }

    /**
     * * قيد رسوم التجديد الجديد بيتعمل في أودو بعد ما التجديد يتحفظ عندنا.
     * * لو أودو رفض ، التجديد بيفضل متحفظ كامل وبتظهر رسالة ، زي إصدار الخطاب
     */
    public function handleRenewalFeesForOdoo($renewalFeesAmount, $renewalDate)
    {
        if (! $this->canSendRenewalFeesToOdoo($renewalDate)) {
            return;
        }
        OdooSync::defer(function () use ($renewalFeesAmount, $renewalDate) {
            $this->saveRenewalFeesEntry($this->createRenewalFeesEntryInOdoo($renewalFeesAmount, $renewalDate));
        }, null, 'Create Odoo LG renewal fees');
    }

    /**
     * * تعديل التجديد : القيد الجديد بيتعمل الأول وبعدين القديم يتمسح ، زي
     * * Confirm. قبل كده القديم كان بيتمسح الأول ، فلو الجديد فشل الرسوم
     * * كانت بتضيع من أودو
     *
     * * - لو مسح القديم فشل ، الجديد بيتمسح ، فبيفضل قيد واحد
     * * - لو تاريخ الرسوم قبل بداية الربط ، القديم بيتمسح بس وأرقامه بتتفضّى
     * *   من الصف. قبل كده الرقم كان بيفضل ، فالحذف بعدين بيحاول يمسح قيد
     * *   مش موجود
     * * - رقم القيد القديم بيتقري من الداتابيز وقت التنفيذ ، مش وقت ما الطلب
     * *   بدأ. ده بيصغّر فرصة إن تعديلين في نفس اللحظة يسيبوا قيدين ، بس
     * *   مابيقفلهاش (مهمة لوحدها)
     */
    public function replaceRenewalFeesInOdoo($renewalFeesAmount, $renewalDate): void
    {
        $company = $this->company;
        if (! $company->hasOdooIntegrationCredentials()) {
            return;
        }
        $createsNewEntry = $this->canSendRenewalFeesToOdoo($renewalDate);
        OdooSync::defer(function () use ($company, $createsNewEntry, $renewalFeesAmount, $renewalDate) {
            $oldJournalEntryId = (int) DB::table($this->getTable())->where('id', $this->id)->value('renewal_fees_journal_entry_id');
            if (! $oldJournalEntryId && ! $createsNewEntry) {
                return;
            }
            $result = $createsNewEntry ? $this->createRenewalFeesEntryInOdoo($renewalFeesAmount, $renewalDate) : null;
            if ($oldJournalEntryId) {
                $odooLetterOfGuaranteeIssuance = new LetterOfGuaranteeService($company);
                try {
                    $odooLetterOfGuaranteeIssuance->unlink($oldJournalEntryId);
                } catch (Throwable $e) {
                    if ($result) {
                        $this->removeNewRenewalFeesEntryAfterFailedReplace($odooLetterOfGuaranteeIssuance, (int) $result['journal_entry_id'], $oldJournalEntryId);
                    }

                    throw $e;
                }
            }
            $this->saveRenewalFeesEntry($result);
        }, null, 'Replace Odoo LG renewal fees');
    }

    protected function canSendRenewalFeesToOdoo($renewalDate): bool
    {
        $company = $this->letterOfGuaranteeIssuance->company;

        return $company->hasOdooIntegrationCredentials()
            && $company->withinIntegrationDate($renewalDate)
            && ! is_null($company->odooSetting);
    }

    /**
     * @return array{account_bank_statement_line_id: mixed, journal_entry_id: mixed, reference: mixed}
     */
    protected function createRenewalFeesEntryInOdoo($renewalFeesAmount, $renewalDate): array
    {
        $letterOfGuaranteeIssuance = $this->letterOfGuaranteeIssuance;
        $company=  $letterOfGuaranteeIssuance->company;
        $odooSetting = $company->odooSetting;
        $financialInstitutionAccountForCommissionAndFees = FinancialInstitutionAccount::find($letterOfGuaranteeIssuance->getCommissionFeesAccountId());
        $odooLetterOfGuaranteeIssuance = new LetterOfGuaranteeService($company);
        $fromAccountNumber = $financialInstitutionAccountForCommissionAndFees->getAccountNumber();
        $journalId = $financialInstitutionAccountForCommissionAndFees->financialInstitution->getJournalIdForAccount(27, $fromAccountNumber);
        $accountOdooId = $financialInstitutionAccountForCommissionAndFees->financialInstitution->getOdooIdForAccount(27, $fromAccountNumber);
        $currency = $letterOfGuaranteeIssuance->getLgCurrency();
        $odooCurrencyId = Currency::getOdooId($currency);
        $debitOdooAccountId = $odooSetting->getLetterOfGuaranteeIssuanceFeesId();
        $lgType =$letterOfGuaranteeIssuance->getLgTypeFormatted();
        $ref = $lgType . ' Renewal Fees';
        $message = $ref;
        $analytic_distribution = $letterOfGuaranteeIssuance->formatAnalysisDistribution() ;
        $debitOdooAccountId = $odooSetting->getLetterOfGuaranteeCommissionFeesId();

        return $odooLetterOfGuaranteeIssuance->createLgIssuanceCashCover($renewalDate, $renewalFeesAmount, $journalId, $odooCurrencyId, $debitOdooAccountId, $accountOdooId, $letterOfGuaranteeIssuance->getBeneficiaryOdooId(), $ref, $message, $analytic_distribution, $letterOfGuaranteeIssuance->getAmountInMainFunctionalCurrency($renewalFeesAmount, $renewalDate));
    }

    /**
     * * null : مفيش قيد في أودو ، فالأرقام بتتفضّى
     *
     * * DB::table عمدًا : save() بيكتب بس لو القيمة اختلفت عن اللي اتقرت وقت
     * * الطلب ، والداتابيز ممكن تكون اتغيرت من تعديل تاني من ساعتها
     */
    protected function saveRenewalFeesEntry(?array $result): void
    {
        $values = [
            'renewal_fees_account_bank_statement_odoo_id' => $result['account_bank_statement_line_id'] ?? null,
            'renewal_fees_journal_entry_id' => $result['journal_entry_id'] ?? null,
        ];
        DB::table($this->getTable())->where('id', $this->id)->update($values + ['updated_at' => now()]);
        $this->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }

    /**
     * * القديم مااتمسحش ، فبنمسح الجديد عشان مايبقاش فيه قيدين لنفس الرسوم.
     * * لو ده كمان فشل ، بنسجل الرقمين في الـ log عشان المحاسب يلاقيه
     */
    protected function removeNewRenewalFeesEntryAfterFailedReplace(LetterOfGuaranteeService $odooLetterOfGuaranteeIssuance, int $newJournalEntryId, int $oldJournalEntryId): void
    {
        try {
            $odooLetterOfGuaranteeIssuance->unlink($newJournalEntryId);
        } catch (Throwable $rollbackFailure) {
            Log::error('LG renewal fees: a new Odoo entry was left behind after a failed replace', [
                'lg_renewal_date_history_id' => $this->id,
                'new_journal_entry_id' => $newJournalEntryId,
                'old_journal_entry_id' => $oldJournalEntryId,
                'error' => $rollbackFailure->getMessage(),
            ]);
        }
    }
}
