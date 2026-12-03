<?php

namespace App\Services\DemoCompany\Steps;

use App\Enums\LcTypes;
use App\Models\AccountType;
use App\Models\LetterOfCreditFacility;
use App\Models\LetterOfCreditIssuance;
use App\Models\SupplierInvoice;
use App\Services\DemoCompany\DemoContext;
use Carbon\CarbonImmutable;

/**
 * Import letters of credit for the suppliers' foreign invoices:
 * - from the Banque Misr LC line (every LC type; financed by the bank, or paid by the company
 *   itself) and from the NBE line secured by the CD (a local supplier, in EGP);
 * - 100% cash cover LCs from CIB, every type;
 * - an opening balance LC from before the opening balance date;
 * - LCs paid against the supplier invoice (which settles it), one bank-financed LC partly settled
 *   with the bank afterwards with its interest, the bank's courier and SWIFT charges on another.
 *
 * Runs after the invoices: an LC is paid against a supplier invoice in its currency.
 */
class LcIssuancesStep implements DemoStep
{
    private int $sequence = 0;

    /** @var int[] supplier invoices already paid through an LC */
    private array $usedInvoices = [];

    public function name(): string
    {
        return 'Letters of credit';
    }

    public function covers(): array
    {
        return [
            'store.letter.of.credit.issuance', 'make.letter.of.credit.issuance.as.paid', 'apply.lc.issuance.expense',
            'lc-settlement-internal-money-transfers.settle',
        ];
    }

    public function run(DemoContext $context): void
    {
        $misr = $context->get('lc_facilities.'.LetterOfCreditFacility::UNSECURED)[0];
        $nbe = $context->get('lc_facilities.'.LetterOfCreditFacility::FULLY_SECURED)[0];

        // Banque Misr line: sight LC financed by the bank and paid, deferred one from before the opening date, CAD paid by the company itself.
        $sight = $this->issue($context, LetterOfCreditIssuance::LC_FACILITY, LcTypes::SIGHT_LC, 'misr', 'USD', 25, facility: $misr, financedBy: 'bank', paidAgainstInvoice: true);
        $this->issue($context, LetterOfCreditIssuance::LC_FACILITY, LcTypes::DEFERRED, 'misr', 'USD', 25, facility: $misr, financedBy: 'bank', openingBalance: true);
        $this->issue($context, LetterOfCreditIssuance::LC_FACILITY, LcTypes::CASH_AGAINST_DOCUMENT, 'misr', 'EURO', 25, facility: $misr, financedBy: 'self', paidAgainstInvoice: true);
        // NBE line secured by the CD: a local supplier, still running.
        $this->issue($context, LetterOfCreditIssuance::LC_FACILITY, LcTypes::SIGHT_LC, 'nbe', 'EGP', 0, facility: $nbe, financedBy: 'bank');

        foreach (array_keys(LcTypes::getAll()) as $index => $type) {
            $this->issue($context, LetterOfCreditIssuance::HUNDRED_PERCENTAGE_CASH_COVER, $type, 'cib', 'USD', 100, paidAgainstInvoice: $index === 1);
        }

        $this->chargeExpense($context, $sight);
        $this->settleWithTheBank($context, $sight);
    }

    private function issue(DemoContext $context, string $source, string $type, string $bank, string $currency, float $coverRate, ?array $facility = null, ?string $financedBy = null, bool $paidAgainstInvoice = false, bool $openingBalance = false): LetterOfCreditIssuance
    {
        $this->sequence++;
        $invoice = $paidAgainstInvoice ? $this->supplierInvoiceIn($context, $currency) : null;

        if ($invoice) {
            // The LC covers the whole invoice, opened a month before the goods were shipped.
            $amount = round((float) $invoice->net_balance, 2);
            $issuedOn = CarbonImmutable::parse($invoice->invoice_date)->subDays(30)->max($context->openingDate->addDays(2));
            $partnerId = (int) $invoice->supplier_id;
        } else {
            $isHundredPercent = $source === LetterOfCreditIssuance::HUNDRED_PERCENTAGE_CASH_COVER;
            $amount = $currency === 'EGP' ? $context->amount(800000, 3000000, 50000) : $context->amount(8000, $isHundredPercent ? 20000 : 60000, 1000);
            $issuedOn = $openingBalance ? $context->openingDate->subDays(40) : $context->dayIn($context->pick(array_slice($context->months(), 0, -1)));
            $suppliers = $context->get('partners.suppliers');
            $partnerId = $suppliers[$this->sequence % count($suppliers)];
        }
        $days = [90, 120, 180][$this->sequence % 3];
        $rate = $context->rate($currency, $issuedOn);
        $main = round($amount * $rate, 2);
        $currentAccountType = (int) AccountType::query()->where('slug', AccountType::CURRENT_ACCOUNT)->value('id');
        $coverAccount = collect($context->get('accounts.EGP'))->firstWhere('bank', $bank);
        $isHundred = $source === LetterOfCreditIssuance::HUNDRED_PERCENTAGE_CASH_COVER;
        // The 100% cash cover form has one account for the cover and the fees; the facility form takes the fees from an account in the LC currency.
        $feesAccount = $isHundred ? $coverAccount : collect($context->get("accounts.{$currency}"))->firstWhere('bank', $bank);

        $payload = [
            'category_name' => $openingBalance ? LetterOfCreditIssuance::OPENING_BALANCE : LetterOfCreditIssuance::NEW_ISSUANCE,
            'transaction_name' => ($invoice ? 'Import shipment '.$invoice->invoice_number : 'Import shipment '.$this->sequence),
            'financial_institution_id' => $context->get("banks.{$bank}"),
            'lc_type' => $type,
            // The LC forms do not send it and LetterOfCreditIssuanceController::store does not set it (unlike the LG store),
            // so without it a 100% cash cover LC is saved with no source and listed as an LC facility one.
            'source' => $source,
            'lc_code' => 'LC-'.strtoupper($bank).'-'.$issuedOn->format('y').'-'.str_pad((string) $this->sequence, 4, '0', STR_PAD_LEFT),
            'partner_id' => $partnerId,
            'transaction_reference' => '1',
            'contract_id' => -1,
            'new_purchase_order_number' => 'IMP-PO-'.$issuedOn->format('ym').'-'.str_pad((string) $this->sequence, 3, '0', STR_PAD_LEFT),
            'purchase_order_id' => '',
            'purchase_order_date' => $issuedOn->subDays(10)->format('Y-m-d'),
            'transaction_date' => $issuedOn->subDays(3)->format('Y-m-d'),
            'issuance_date' => $issuedOn->format('Y-m-d'),
            'lc_duration_days' => $days,
            'due_date' => $issuedOn->addDays($days)->format('Y-m-d'),
            'lc_amount' => $amount,
            'lc_currency' => $currency,
            'exchange_rate' => $rate,
            'amount_in_main_currency' => $main,
            'cash_cover_rate' => $coverRate,
            'cash_cover_amount' => round($main * $coverRate / 100, 2),
            'lc_cash_cover_currency' => 'EGP',
            'lc_commission_rate' => 0.5,
            'lc_commission_amount' => round($amount * 0.5 / 100, 2),
            'min_lc_commission_fees' => 600,
            'issuance_fees' => 350,
            'cash_cover_deducted_from_account_type' => $currentAccountType,
            'lc_fees_and_commission_account_id' => $feesAccount['id'],
            'user_comment' => '',
        ];
        if (! $isHundred) {
            $payload += [
                'lc_facility_id' => $facility['id'],
                'cash_cover_deducted_from_account_id' => $coverAccount['id'],
                'lc_fees_and_commission_account_type' => $currentAccountType,
                'financed_by_bank_or_self' => $financedBy,
                'financing_duration' => $financedBy === 'bank' ? 90 : 0,
            ];
        }

        $context->client->post('store.letter.of.credit.issuance', $context->companyRoute(['source' => $source]), $payload);
        $lc = LetterOfCreditIssuance::query()->where('company_id', $context->company->id)->where('lc_code', $payload['lc_code'])->firstOrFail();

        if ($invoice) {
            $this->markPaid($context, $lc, $source, $invoice, $bank, $coverRate);
        }

        return $lc;
    }

    /** A supplier invoice in the LC currency nothing was paid on yet and that no other LC paid. */
    private function supplierInvoiceIn(DemoContext $context, string $currency): SupplierInvoice
    {
        $ids = array_column(array_filter($context->get('invoices.Supplier'), fn ($entry) => $entry['currency'] === $currency && ! in_array($entry['id'], $this->usedInvoices, true)), 'id');
        // The smallest open one: an LC this size fits the cash the company keeps for cash covers.
        $invoice = SupplierInvoice::query()->whereIn('id', $ids)->where('net_balance', '>', 0)
            // net_balance is a string column: sorted as a number, not as text.
            ->orderByRaw('CAST(net_balance AS DECIMAL(20,2))')->get()
            ->first(fn (SupplierInvoice $invoice) => (float) $invoice->getCollectedOrPaidAmount() == 0.0);
        if ($invoice) {
            $this->usedInvoices[] = $invoice->id;

            return $invoice;
        }

        throw new \App\Services\DemoCompany\DemoStepFailed("No {$currency} supplier invoice left to pay through an LC.");
    }

    private function markPaid(DemoContext $context, LetterOfCreditIssuance $lc, string $source, SupplierInvoice $invoice, string $bank, float $coverRate): void
    {
        $paidOn = CarbonImmutable::parse($invoice->invoice_date)->addDays(5)->min($context->today);
        $payload = [
            'supplier_invoice_id' => $invoice->id,
            'payment_date' => $paidOn->format('Y-m-d'),
            'lc_remaining_amount' => round((float) $lc->amount_in_main_currency * (1 - $coverRate / 100), 2),
            'lc_type' => $lc->lc_type,
        ];
        if ($lc->financed_by_bank_or_self === 'self') {
            $account = collect($context->get('accounts.EGP'))->firstWhere('bank', $bank);
            $payload += [
                'payment_currency' => 'EGP',
                'payment_account_type_id' => (int) AccountType::query()->where('slug', AccountType::CURRENT_ACCOUNT)->value('id'),
                'payment_account_number_id' => $account['id'],
            ];
        }

        $context->client->post('make.letter.of.credit.issuance.as.paid', $context->companyRoute(['letterOfCreditIssuance' => $lc->id, 'source' => $source]), $payload);
    }

    /** The bank's courier and SWIFT charges for the shipping documents. */
    private function chargeExpense(DemoContext $context, LetterOfCreditIssuance $lc): void
    {
        $context->client->post('apply.lc.issuance.expense', $context->companyRoute(['letterOfCreditIssuance' => $lc->id]), [
            'expense_name' => ['create' => 'Courier & SWIFT Charges'],
            'date' => ['create' => CarbonImmutable::parse($lc->issuance_date)->addDays(2)->min($context->today)->format('Y-m-d')],
            'amount' => ['create' => 1850],
            'currency' => ['create' => 'EGP'],
            'exchange_rate' => ['create' => 1],
            'amount_in_main_currency' => ['create' => 1850],
        ]);
    }

    /** The company paid the bank back half of what it financed, with the interest for the days it used. */
    private function settleWithTheBank(DemoContext $context, LetterOfCreditIssuance $lc): void
    {
        $lc->refresh();
        $financed = (float) $lc->getRemainingBankSettlementAmount();
        $paidOn = CarbonImmutable::parse($lc->payment_date);
        $settledOn = $paidOn->addDays(30)->min($context->today)->max($paidOn);
        $account = collect($context->get('accounts.EGP'))->firstWhere('bank', 'misr');

        $context->client->post('lc-settlement-internal-money-transfers.settle', $context->companyRoute(['letterOfCreditIssuance' => $lc->id]), [
            'transfer_date' => $settledOn->format('Y-m-d'),
            'amount' => round($financed / 2, 2),
            'from_bank_id' => $context->get('banks.misr'),
            'from_account_type_id' => (int) AccountType::query()->where('slug', AccountType::CURRENT_ACCOUNT)->value('id'),
            'from_account_number' => $account['number'],
            'interest_amount' => round($financed / 2 * 0.23 / 360 * max(1, $paidOn->diffInDays($settledOn)), 2),
            'interest_destination' => 'current_account',
            'user_comment' => 'First settlement of the bank financing.',
        ]);
    }
}
