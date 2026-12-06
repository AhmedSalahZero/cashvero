<?php

namespace App\Support\BankStatements;

use App\Support\StatementCascade;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saves the rows of an overdraft statement again after a change, so the triggers work every
 * balance and every month-end interest row out again.
 *
 * - Rows are saved in the order the triggers chain them: date, then id. Saving by priority first
 *   (month-end rows have priority 1, movements 3) made a month-end row saved after a movement of
 *   the same day read that movement's balance and interest from before the save.
 * - The save starts on the first day of the changed date's month. The trigger puts the whole
 *   month's interest on the month-end row, and that row may sit before the changed date when the
 *   treasurer moved it inside its month.
 * - A month-end row with movements after it in its own month takes their interest, and their
 *   interest depends on its balance, so the rows are saved again until the month-end rows stop
 *   changing. Each save brings the figure closer, but two were not enough after a change of
 *   millions (20.54 short on a 5,000,000 change, reviewer round 2).
 */
class OverdraftStatementCascade
{
    public const ORDER = 'date asc , id asc';

    /** The five overdraft statements: their month-end row holds its calendar month's interest. */
    public const TABLES = [
        'clean_overdraft_bank_statements',
        'fully_secured_overdraft_bank_statements',
        'overdraft_against_commercial_paper_bank_statements',
        'overdraft_against_assignment_of_contract_bank_statements',
        'lc_overdraft_bank_statements',
    ];

    /** The resync command stops at the same number of saves. */
    private const MAX_SAVES = 6;

    public static function fromDate(string $table, string $foreignKey, int $facilityId, string $changedDate): void
    {
        $from = Carbon::make($changedDate)->startOfMonth()->format('Y-m-d');
        $rows = fn () => DB::table($table)->where($foreignKey, $facilityId)->where('date', '>=', $from);

        StatementCascade::touchRows($rows(), self::ORDER);

        if (! self::hasMonthEndRowBeforeOtherRowsOfItsMonth($table, $foreignKey, $facilityId, $from)) {
            return;
        }

        $monthEndCredits = fn () => $rows()->whereIn('interest_type', GeneratedMonthEndInterestRows::INTEREST_TYPES)
            ->orderBy('id')->pluck('credit', 'id')->map(fn ($credit) => (string) $credit)->all();

        for ($save = 2; $save <= self::MAX_SAVES; $save++) {
            $before = $monthEndCredits();
            StatementCascade::touchRows($rows(), self::ORDER);
            if ($monthEndCredits() === $before) {
                return;
            }
        }
    }

    private static function hasMonthEndRowBeforeOtherRowsOfItsMonth(string $table, string $foreignKey, int $facilityId, string $from): bool
    {
        return DB::table($table.' as month_end')
            ->join($table.' as later', function ($join) use ($foreignKey) {
                $join->on('later.'.$foreignKey, '=', 'month_end.'.$foreignKey)
                    ->whereColumn('later.date', '>', 'month_end.date')
                    ->whereRaw("date_format(later.date, '%Y-%m') = date_format(month_end.date, '%Y-%m')");
            })
            ->where('month_end.'.$foreignKey, $facilityId)
            ->where('month_end.date', '>=', $from)
            ->whereIn('month_end.interest_type', GeneratedMonthEndInterestRows::INTEREST_TYPES)
            ->exists();
    }
}
