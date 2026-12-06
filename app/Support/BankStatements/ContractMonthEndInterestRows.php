<?php

namespace App\Support\BankStatements;

use App\Models\CleanOverdraft;
use App\Models\CleanOverdraftBankStatement;
use App\Models\FullySecuredOverdraft;
use App\Models\FullySecuredOverdraftBankStatement;
use App\Models\OverdraftAgainstAssignmentOfContract;
use App\Models\OverdraftAgainstAssignmentOfContractBankStatement;
use App\Models\OverdraftAgainstCommercialPaper;
use App\Models\OverdraftAgainstCommercialPaperBankStatement;
use Carbon\Carbon;

/**
 * Keeps one month-end interest row per month of an overdraft facility's contract.
 *
 * The statement trigger sums the whole month's interest onto that row, so a month with two
 * rows is charged twice and a month with none is charged nothing. Used by the four overdraft
 * facilities (clean, fully secured, against commercial paper, against assignment of contract)
 * whenever their contract dates change: save, renewal, and deleting a renewal.
 *
 * - Every month of the contract gets its row on the month end; the month the contract ends in
 *   gets it on the end date. A contract that starts on the last day of a month has no days to
 *   charge in that month, so that month gets none. The first month used to be skipped always
 *   (a Carbon mutation in the old generator); the old system fixed it on 2026-08-11 and the
 *   LC facility generator never had it.
 * - A month that already has a row keeps it. A generated row ('end_of_month') on another day
 *   of the month is moved to that date, with the balances after it. A row the treasurer typed
 *   ('end_of_month_final') is never moved.
 * - Generated rows after the end date are deleted, and the balances after them worked out again.
 *   Typed rows stay.
 * - Empty, unposted generated rows before the start date are deleted. A row carrying interest is
 *   money and stays (see GeneratedMonthEndInterestRows).
 */
class ContractMonthEndInterestRows
{
    private const INTEREST_TYPE_TEXT = 'interest';

    /**
     * @param  class-string<CleanOverdraftBankStatement|FullySecuredOverdraftBankStatement|OverdraftAgainstCommercialPaperBankStatement|OverdraftAgainstAssignmentOfContractBankStatement>  $statementClass
     */
    public static function sync(
        CleanOverdraft|FullySecuredOverdraft|OverdraftAgainstCommercialPaper|OverdraftAgainstAssignmentOfContract $facility,
        string $statementClass,
        string $foreignKey,
        string $contractStartDate,
        string $contractEndDate,
        int $companyId,
    ): void {
        $start = Carbon::make($contractStartDate)->format('Y-m-d');
        $end = Carbon::make($contractEndDate)->format('Y-m-d');
        $table = (new $statementClass)->getTable();
        $interestRows = fn () => $statementClass::query()
            ->where('company_id', $companyId)
            ->where($foreignKey, $facility->id)
            ->where('type', self::INTEREST_TYPE_TEXT);

        GeneratedMonthEndInterestRows::onlyUntouchedIn($interestRows()->where('date', '<', $start), $table)->delete();

        foreach (self::monthTargets($start, $end) as [$monthStart, $monthEnd, $target]) {
            $existing = $interestRows()
                ->whereIn('interest_type', GeneratedMonthEndInterestRows::INTEREST_TYPES)
                ->whereBetween('date', [$monthStart, $monthEnd])
                ->orderBy('date')->orderBy('id')
                ->first();

            if (! $existing) {
                $statementClass::create([
                    'company_id' => $companyId,
                    $foreignKey => $facility->id,
                    'priority' => 1,
                    'type' => self::INTEREST_TYPE_TEXT,
                    'date' => $target,
                    'limit' => $facility->limit,
                    'credit' => 0,
                    'interest_type' => 'end_of_month',
                    'comment_en' => __('End Of Month Interest'),
                    'comment_ar' => __('End Of Month Interest'),
                ]);

                continue;
            }

            if ($existing->interest_type === 'end_of_month' && Carbon::make($existing->date)->format('Y-m-d') !== $target) {
                $existing->handleFullDateAfterDateEdit($target, $existing->debit, $existing->credit);
            }
        }

        // Newest first: deleteButTriggerChangeOnLastElement() deletes the last (oldest) one
        // through the model, which works out the balances after it once for all of them.
        $afterEnd = $interestRows()
            ->where('interest_type', 'end_of_month')
            ->where('date', '>', $end)
            ->orderByDesc('date')->orderByDesc('full_date')->orderByDesc('id')
            ->get();
        if ($afterEnd->isNotEmpty()) {
            $statementClass::deleteButTriggerChangeOnLastElement($afterEnd);
        }
    }

    /**
     * Every month from the start date's month up to the end date's month:
     * [first day, last day, date of its month-end row]. The start month is left out when the
     * contract starts on its last day.
     *
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function monthTargets(string $start, string $end): array
    {
        $targets = [];
        $endDate = Carbon::make($end)->startOfDay();
        $startDate = Carbon::make($start)->startOfDay();
        $month = $startDate->copy()->startOfMonth();
        if ($startDate->isSameDay($startDate->copy()->endOfMonth())) {
            $month->addMonthNoOverflow();
        }

        while ($month->lte($endDate)) {
            $monthEnd = $month->copy()->endOfMonth();
            $isEndMonth = $monthEnd->gte($endDate);
            $targets[] = [
                $month->format('Y-m-d'),
                $monthEnd->format('Y-m-d'),
                $isEndMonth ? $endDate->format('Y-m-d') : $monthEnd->format('Y-m-d'),
            ];
            $month->addMonthNoOverflow();
        }

        return $targets;
    }
}
