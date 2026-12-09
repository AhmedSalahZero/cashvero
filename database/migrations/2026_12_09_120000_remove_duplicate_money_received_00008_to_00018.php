<?php

use App\Models\MoneyReceived;
use App\Support\Activity\ActivityLogger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Company 148, 2026-12-09: on a slow connection Save was pressed 12 times on one Cash In Bank
 * receipt (1,500 EGP from employee 6337, dated 2026-11-26). The first one, MR/CIB/2026/11/00007,
 * is the real receipt; ids 2014..2024 (00008..00018) are copies of it. They added 16,500 EGP to
 * bank account 390 and to the employee's statement, and the requests that ran at the same time
 * left two bank rows with the same balance.
 *
 * Step 1 deletes the copies the way the screen's Delete does, so the bank and employee balances
 * after them are worked out again. Their audit rows go too: the copies were never meant to exist.
 *
 * Step 2 gives the copies' numbers back: every later MR/CIB 2026 receipt of the company moves
 * down to the first free number (00019 becomes 00008) and the counter follows, so the next
 * receipt is numbered as if the copies had never been saved. It also runs when the copies were
 * already deleted from the screen before the deploy.
 *
 * Each step changes nothing unless the data still looks exactly like the 2026-12-09 copy of
 * production. Every check runs before the first write: deploy.sh runs migrations with the site
 * down and stops on an error, so a failure here would keep the site down.
 */
return new class extends Migration
{
    public int $companyId = 148;

    public string $prefix = 'MR/CIB';

    public int $year = 2026;

    public string $originalSerial = 'MR/CIB/2026/11/00007';

    /** @var array<int, string> id => serial of each copy */
    public array $copies = [
        2014 => 'MR/CIB/2026/11/00008',
        2015 => 'MR/CIB/2026/11/00009',
        2016 => 'MR/CIB/2026/11/00010',
        2017 => 'MR/CIB/2026/11/00011',
        2018 => 'MR/CIB/2026/11/00012',
        2019 => 'MR/CIB/2026/11/00013',
        2020 => 'MR/CIB/2026/11/00014',
        2021 => 'MR/CIB/2026/11/00015',
        2022 => 'MR/CIB/2026/11/00016',
        2023 => 'MR/CIB/2026/11/00017',
        2024 => 'MR/CIB/2026/11/00018',
    ];

    /** What a copy must share with the original to be deleted. */
    private const SAME_AS_ORIGINAL = [
        'type', 'partner_id', 'partner_type', 'transaction_type', 'money_type', 'receiving_date',
        'received_amount', 'amount_in_invoice_currency', 'currency', 'receiving_currency', 'user_id', 'user_comment',
    ];

    private const ODOO_COLUMNS = ['odoo_id', 'odoo_move_id', 'odoo_reference', 'journal_entry_id', 'account_bank_statement_line_id'];

    public function up(): void
    {
        $this->deleteCopies();
        $this->giveTheNumbersBack();
    }

    /** Nothing to undo: the copies were saved by mistake. */
    public function down(): void {}

    private function deleteCopies(): void
    {
        $original = $this->original();
        $copies = MoneyReceived::query()->where('company_id', $this->companyId)->whereIn('id', array_keys($this->copies))->get();

        if (! $original || $copies->isEmpty() || $copies->contains(fn (MoneyReceived $copy) => ! $this->isCopyOf($copy, $original))) {
            return;
        }

        DB::transaction(function () use ($copies) {
            $this->lockCounter();

            ActivityLogger::withoutLogging(function () use ($copies) {
                foreach ($copies as $copy) {
                    $copy->deleteRelations();
                    $copy->delete();
                }
            });

            DB::table('record_activities')
                ->where('subject_type', MoneyReceived::class)
                ->whereIn('subject_id', $copies->modelKeys())
                ->delete();
        });
    }

    private function giveTheNumbersBack(): void
    {
        DB::transaction(function () {
            // Read under the lock, so a receipt saved meanwhile is either counted here or waits.
            $this->lockCounter();

            $copiesLeft = DB::table('money_received')->whereIn('id', array_keys($this->copies))->exists();
            $copyNumbers = array_map(fn (string $serial) => $this->number($serial), $this->copies);
            $numbersTaken = $this->receiptsOfTheYear()->contains(fn ($receipt) => in_array($this->number($receipt->serial), $copyNumbers, true));
            $later = $this->receiptsOfTheYear()
                ->filter(fn ($receipt) => $this->number($receipt->serial) > max($copyNumbers))
                ->sortBy(fn ($receipt) => $this->number($receipt->serial))
                ->values();

            if (! $this->original() || $copiesLeft || $numbersTaken || $later->contains('is_reviewed', 1)) {
                return;
            }

            $number = $this->number($this->originalSerial);
            foreach ($later as $receipt) {
                $serial = substr($receipt->serial, 0, -5).sprintf('%05d', ++$number);
                DB::table('money_received')->where('id', $receipt->id)->update(['serial' => $serial]);
                DB::table('record_activities')
                    ->where('subject_type', MoneyReceived::class)
                    ->where('subject_id', $receipt->id)
                    ->update(['subject_serial' => $serial]);
            }

            $highest = $this->receiptsOfTheYear()->map(fn ($receipt) => $this->number($receipt->serial))->max();

            DB::table('serial_sequences')
                ->where('company_id', $this->companyId)
                ->where('prefix', $this->prefix)
                ->where('year', $this->year)
                ->update(['last_number' => $highest, 'updated_at' => now()]);
        });
    }

    private function original(): ?MoneyReceived
    {
        return MoneyReceived::query()->where('company_id', $this->companyId)->where('serial', $this->originalSerial)->first();
    }

    private function isCopyOf(MoneyReceived $copy, MoneyReceived $original): bool
    {
        foreach (self::SAME_AS_ORIGINAL as $column) {
            if ((string) $copy->getRawOriginal($column) !== (string) $original->getRawOriginal($column)) {
                return false;
            }
        }

        foreach (self::ODOO_COLUMNS as $column) {
            if (! empty($copy->getRawOriginal($column))) {
                return false;
            }
        }

        $bank = fn (MoneyReceived $receipt) => $receipt->cashInBank?->only(['receiving_bank_id', 'account_type', 'account_number']);

        return $copy->serial === $this->copies[$copy->id]
            && ! $copy->is_reviewed
            && $copy->cashInBank !== null
            && $bank($copy) == $bank($original)
            && $copy->settlements()->doesntExist()
            && $copy->downPaymentSettlements()->doesntExist();
    }

    /** The company's receipts of this type and year: MR/CIB/2026/... */
    private function receiptsOfTheYear(): \Illuminate\Support\Collection
    {
        return DB::table('money_received')
            ->where('company_id', $this->companyId)
            ->where('serial', 'like', $this->prefix.'/'.$this->year.'/%')
            ->get(['id', 'serial', 'is_reviewed']);
    }

    /** The same row lock SerialAssigner::next() takes, so a receipt saved meanwhile waits. */
    private function lockCounter(): void
    {
        DB::table('serial_sequences')
            ->where('company_id', $this->companyId)
            ->where('prefix', $this->prefix)
            ->where('year', $this->year)
            ->lockForUpdate()
            ->first();
    }

    /** MR/CIB/2026/11/00019 → 19 */
    private function number(string $serial): int
    {
        return (int) substr($serial, -5);
    }
};
