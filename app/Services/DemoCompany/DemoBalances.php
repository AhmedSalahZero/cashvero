<?php

namespace App\Services\DemoCompany;

use App\Models\AccountType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How much the demo can still take out of a current account, a safe or an overdraft on a date.
 *
 * The forms only check the balance on the payment date. The demo enters a whole year, not in
 * date order (each step covers the whole year), so an amount that fits on its date could still
 * push a later day below zero. Here the room is the smallest balance from that date on, so
 * whatever the demo takes out never leaves any day negative.
 */
final class DemoBalances
{
    /** @var array<string, int> */
    private static array $accountTypes = [];

    public static function accountTypeId(string $slug): int
    {
        return self::$accountTypes[$slug] ??= (int) AccountType::query()->where('slug', $slug)->value('id');
    }

    /**
     * A current account earns credit interest every month end, so taking X out on a date also
     * takes away the interest X would have earned up to each later row. A later row with balance B,
     * at annual rate r and d days after the date, can only give B / (1 + r × d / 365).
     */
    public static function currentAccountRoom(int $accountId, CarbonImmutable $date): float
    {
        $rows = DB::table('current_account_bank_statements')->where('financial_institution_account_id', $accountId);
        $day = $date->format('Y-m-d');
        $onTheDay = (float) ((clone $rows)->where('date', '<=', $day)->orderByDesc('date')->orderByDesc('id')->value('end_balance') ?? 0);

        $later = (clone $rows)->where('date', '>', $day)->get(['date', 'end_balance', 'interest_rate_annually'])
            ->map(fn ($row) => (float) $row->end_balance / (1 + (float) $row->interest_rate_annually * $date->diffInDays(CarbonImmutable::parse($row->date)) / 365));

        return min($onTheDay, $later->min() ?? INF);
    }

    public static function safeRoom(int $branchId, string $currency, CarbonImmutable $date): float
    {
        $rows = DB::table('cash_in_safe_statements')->where('branch_id', $branchId)->where('currency', $currency);

        return self::room($rows, $date);
    }

    /** What is still free on an overdraft (OverdraftsStep key: clean, fully_secured, commercial_paper, assignment). */
    public static function overdraftRoom(string $kind, int $overdraftId, CarbonImmutable $date): float
    {
        [$table, $key] = match ($kind) {
            'clean' => ['clean_overdraft_bank_statements', 'clean_overdraft_id'],
            'fully_secured' => ['fully_secured_overdraft_bank_statements', 'fully_secured_overdraft_id'],
            'commercial_paper' => ['overdraft_against_commercial_paper_bank_statements', 'overdraft_against_commercial_paper_id'],
            'assignment' => ['overdraft_against_assignment_of_contract_bank_statements', 'overdraft_against_assignment_of_contract_id'],
        };

        return self::room(DB::table($table)->where($key, $overdraftId), $date, 'room');
    }

    /**
     * A withholding close to the one asked (a piaster away at most) whose settlement fills the
     * invoice exactly and still passes SettlementPlusWithoutCanNotBeGreaterNetBalance: that rule
     * adds settlement + withholding in floats, and a sum like 590998.8 + 6423.9 lands a hair
     * above 597422.7, so an exact full settlement is refused.
     */
    public static function withholdingThatFits(float $netBalance, float $withhold): float
    {
        if ($withhold <= 0) {
            return 0.0;
        }
        foreach ([0, -0.01, 0.01, -0.02, 0.02, -0.03, 0.03] as $shift) {
            $candidate = round($withhold + $shift, 2);
            if (round($netBalance - $candidate, 2) + $candidate <= $netBalance) {
                return $candidate;
            }
        }

        return $withhold;
    }

    private static function room($rows, CarbonImmutable $date, string $column = 'end_balance'): float
    {
        $day = $date->format('Y-m-d');
        $onTheDay = (clone $rows)->where('date', '<=', $day)->orderByDesc('date')->orderByDesc('id')->value($column);
        $later = (clone $rows)->where('date', '>', $day)->min($column);

        return min((float) ($onTheDay ?? 0), $later === null ? INF : (float) $later);
    }
}
