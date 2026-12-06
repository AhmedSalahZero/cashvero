<?php

namespace App\Console\Commands;

use App\Models\CleanOverdraft;
use App\Models\FullySecuredOverdraft;
use App\Models\LetterOfCreditFacility;
use App\Models\LetterOfCreditIssuance;
use App\Models\OverdraftAgainstAssignmentOfContract;
use App\Models\OverdraftAgainstCommercialPaper;
use App\Support\StatementCascade;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings the month-end interest rows of every overdraft facility in line with the statement
 * triggers and generators of 2026-12-06.
 *
 * What changed then:
 *   - fully secured, against commercial paper and against assignment of contract charged their
 *     interest as a negative credit and dropped the month-end row's own days;
 *   - every overdraft works on a 360-day year (the LC overdraft and those three used 365);
 *   - the first month of a contract gets its month-end row;
 *   - a renewal adds the month-end rows of the months it opens;
 *   - every overdraft works a month-end row's balance out after its credit (it used to keep the
 *     credit from the save before, clean included).
 *
 * The triggers only work a row out when it is saved, so the rows already on record keep the old
 * figures until something touches them. This command, per facility:
 *   1. runs the facility's own month-end generator (adds the missing months, moves the old
 *      end-date row of a renewed contract to its month end);
 *   2. works the facility's statement out again, oldest row first, until the month-end figures
 *      stop changing. One pass is enough with the 2026-12-06 triggers; the second one proves it
 *      (the old triggers worked a month-end row's balance out before its credit, so the balances
 *      on record lag behind and a single save of the old rows would not show the whole change).
 * Step 2 runs for every facility: the balance after a month-end row changed for all five types
 * (it now includes the row's own interest). Rows the treasurer typed (end_of_month_final) keep
 * their figure: the triggers leave them alone.
 *
 * Without --fix everything runs inside a transaction that is rolled back, and the report shows
 * what --fix would change.
 *
 *   php artisan overdrafts:resync-month-end-interest
 *   php artisan overdrafts:resync-month-end-interest --company=150
 *   php artisan overdrafts:resync-month-end-interest --fix
 */
class ResyncOverdraftMonthEndInterestCommand extends Command
{
    protected $signature = 'overdrafts:resync-month-end-interest
        {--fix : Save the changes instead of only reporting them}
        {--company= : Restrict to a single company id}';

    protected $description = 'Work the month-end interest of every overdraft facility out again with the current triggers';

    private const MAX_PASSES = 6;

    /**
     * facility model => [statement table, foreign key, whether the trigger formula changed]
     */
    private const OVERDRAFTS = [
        CleanOverdraft::class => ['clean_overdraft_bank_statements', 'clean_overdraft_id', true],
        FullySecuredOverdraft::class => ['fully_secured_overdraft_bank_statements', 'fully_secured_overdraft_id', true],
        OverdraftAgainstCommercialPaper::class => ['overdraft_against_commercial_paper_bank_statements', 'overdraft_against_commercial_paper_id', true],
        OverdraftAgainstAssignmentOfContract::class => ['overdraft_against_assignment_of_contract_bank_statements', 'overdraft_against_assignment_of_contract_id', true],
    ];

    private const LC_TABLE = 'lc_overdraft_bank_statements';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');
        $companyId = $this->option('company') !== null ? (int) $this->option('company') : null;

        $this->info($fix ? 'MODE: FIX (changes are saved)' : 'MODE: REPORT ONLY (every change is rolled back)');

        $report = [];
        DB::beginTransaction();
        try {
            foreach (self::OVERDRAFTS as $model => [$table, $foreignKey, $formulaChanged]) {
                $facilities = $model::query()
                    ->whereNotNull('contract_start_date')->whereNotNull('contract_end_date')
                    ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                    ->orderBy('id')->get();

                foreach ($facilities as $facility) {
                    $scope = fn () => DB::table($table)->where($foreignKey, $facility->id);
                    $before = $this->snapshot($scope());

                    $facility->handleEndOfMonthInterestForContractStatements(
                        (string) $facility->contract_start_date, (string) $facility->contract_end_date, (int) $facility->company_id
                    );
                    $rowsChanged = $this->snapshot($scope())['dates'] !== $before['dates'];

                    if ($formulaChanged || $rowsChanged) {
                        $this->settle($scope(), $table, \App\Support\BankStatements\OverdraftStatementCascade::ORDER);
                    }

                    $report[] = $this->reportRow(class_basename($model), $facility, $before, $this->snapshot($scope()));
                }
            }

            $lcFacilities = LetterOfCreditFacility::query()
                ->whereNotNull('contract_start_date')->whereNotNull('contract_end_date')
                ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
                ->orderBy('id')->get();

            foreach ($lcFacilities as $facility) {
                $scope = fn () => DB::table(self::LC_TABLE)
                    ->where('lc_facility_id', $facility->id)
                    ->where('source', LetterOfCreditIssuance::LC_FACILITY);
                $before = $this->snapshot($scope());

                $facility->handleEndOfMonthInterestForOverdraft(
                    (string) $facility->contract_start_date, (string) $facility->contract_end_date, (int) $facility->company_id
                );
                $this->settle($scope(), self::LC_TABLE, \App\Support\BankStatements\OverdraftStatementCascade::ORDER);

                $report[] = $this->reportRow('LcOverdraft', $facility, $before, $this->snapshot($scope()));
            }

            $fix ? DB::commit() : DB::rollBack();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error('Stopped, nothing was saved: '.$e->getMessage());

            return self::FAILURE;
        }

        $changed = array_values(array_filter($report, fn ($row) => $row['changed']));
        $this->table(
            ['Type', 'Company', 'Facility', 'Month-end rows', 'Month-end interest', 'Last balance'],
            array_map(fn ($row) => array_slice($row, 0, 6), $changed)
        );
        $this->info(count($report).' facilities checked, '.count($changed).' '.($fix ? 'changed.' : 'would change.'));

        return self::SUCCESS;
    }

    /** Works the rows out again until the month-end credits and the last balance stop changing. */
    private function settle($scope, string $table, string $orderBy): void
    {
        $previous = null;
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            StatementCascade::touchRows(clone $scope, $orderBy);
            $current = $this->snapshot(clone $scope);
            if ($current === $previous) {
                return;
            }
            $previous = $current;
        }
    }

    /** @return array{dates:list<string>, interest:float, last_balance:float} */
    private function snapshot($scope): array
    {
        $monthEnd = (clone $scope)->where('type', 'interest')
            ->whereIn('interest_type', ['end_of_month', 'end_of_month_final'])
            ->orderBy('date')->orderBy('id')->get(['date', 'credit']);
        $last = (clone $scope)->orderByRaw('date desc , id desc')->value('end_balance'); // the triggers' last row

        return [
            'dates' => $monthEnd->pluck('date')->map(fn ($d) => (string) $d)->all(),
            'interest' => round((float) $monthEnd->sum('credit'), 2),
            'last_balance' => round((float) $last, 2),
        ];
    }

    private function reportRow(string $type, $facility, array $before, array $after): array
    {
        $count = fn (array $s) => count($s['dates']);

        return [
            $type,
            $facility->company_id,
            $facility->id,
            $count($before).' → '.$count($after),
            number_format($before['interest'], 2).' → '.number_format($after['interest'], 2),
            number_format($before['last_balance'], 2).' → '.number_format($after['last_balance'], 2),
            'changed' => $before !== $after,
        ];
    }
}
