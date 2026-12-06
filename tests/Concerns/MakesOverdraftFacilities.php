<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Support\BankStatements\GeneratedMonthEndInterestRows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The four overdraft facilities, built straight in cashvero_test so the real statement
 * triggers work out balances and interest. Every row is made by the test and rolled back
 * by DatabaseTransactions. Dates are in 1999 so nothing collides with real data.
 */
trait MakesOverdraftFacilities
{
    /**
     * facility model => [facility table, statements table, foreign key, rates table, statement model]
     */
    public const OVERDRAFTS = [
        \App\Models\CleanOverdraft::class => [
            'clean_overdrafts', 'clean_overdraft_bank_statements', 'clean_overdraft_id',
            'clean_overdraft_rates', 'CleanOverdraftBankStatement',
        ],
        \App\Models\FullySecuredOverdraft::class => [
            'fully_secured_overdrafts', 'fully_secured_overdraft_bank_statements', 'fully_secured_overdraft_id',
            'fully_secured_overdraft_rates', 'FullySecuredOverdraftBankStatement',
        ],
        \App\Models\OverdraftAgainstCommercialPaper::class => [
            'overdraft_against_commercial_papers', 'overdraft_against_commercial_paper_bank_statements', 'overdraft_against_commercial_paper_id',
            'overdraft_against_commercial_paper_rates', 'OverdraftAgainstCommercialPaperBankStatement',
        ],
        \App\Models\OverdraftAgainstAssignmentOfContract::class => [
            'overdraft_against_assignment_of_contracts', 'overdraft_against_assignment_of_contract_bank_statements', 'overdraft_against_assignment_of_contract_id',
            'overdraft_against_assignment_of_contract_rates', 'OverdraftAgainstAssignmentOfContractBankStatement',
        ],
    ];

    public static function overdraftProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::OVERDRAFTS) as $model) {
            $cases[class_basename($model)] = [$model];
        }

        return $cases;
    }

    /**
     * A facility with a 36% yearly rate, so a 100,000 drawing costs 100 a day
     * (100,000 × 36% / 360, worked out by hand).
     */
    protected function makeOverdraft(string $model, Company $company, int $bankId, string $start, string $end): int
    {
        [$facilityTable, , $foreignKey, $ratesTable] = self::OVERDRAFTS[$model];

        $row = [
            'company_id' => $company->id,
            'financial_institution_id' => $bankId,
            'account_number' => 'OD-MEI-'.uniqid(),
            'currency' => 'EGP',
            'limit' => 1000000,
            'contract_start_date' => $start,
            'contract_end_date' => $end,
        ];
        if ($model === \App\Models\FullySecuredOverdraft::class) {
            $row['cd_or_td_account_id'] = 0;
        }
        $facilityId = DB::table($facilityTable)->insertGetId($row);

        DB::table($ratesTable)->insert([
            'company_id' => $company->id,
            $foreignKey => $facilityId,
            'date' => $start,
            'interest_rate' => 36,
            'min_interest_rate' => 0,
        ]);

        return $facilityId;
    }

    /** A plain movement on the statement, inserted the way the triggers see any new row. */
    protected function movement(string $model, int $companyId, int $facilityId, string $date, float $debit, float $credit): int
    {
        [, $statementsTable, $foreignKey] = self::OVERDRAFTS[$model];

        return DB::table($statementsTable)->insertGetId([
            'company_id' => $companyId,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => $date,
            'full_date' => $date.' 10:00:00',
            'limit' => 1000000,
            'debit' => $debit,
            'credit' => $credit,
        ]);
    }

    /** A generated month-end interest row, as the facility generator leaves it before the trigger fills it. */
    protected function monthEndRow(string $model, int $companyId, int $facilityId, string $date): int
    {
        [, $statementsTable, $foreignKey] = self::OVERDRAFTS[$model];

        return DB::table($statementsTable)->insertGetId([
            'company_id' => $companyId,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'interest',
            'priority' => 1,
            'interest_type' => 'end_of_month',
            'date' => $date,
            'full_date' => $date.' 23:59:59',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 0,
        ]);
    }

    /**
     * Saves every row of the facility again, oldest first, the way the app's own cascade does
     * after a change. A raw insert only runs the insert trigger, which does not work out the
     * interest the way the update trigger does.
     */
    protected function recalculate(string $model, int $facilityId): void
    {
        [, $statementsTable, $foreignKey] = self::OVERDRAFTS[$model];

        DB::table($statementsTable)->where($foreignKey, $facilityId)
            ->orderByRaw(\App\Support\BankStatements\OverdraftStatementCascade::ORDER)
            ->pluck('id')
            ->each(fn ($id) => $this->touchRow($model, $id));
    }

    /**
     * What the update trigger charges on a month-end row: every overdraft adds the row's own
     * days to the interest of the month's other rows (the other three facilities dropped the
     * own days until 2026-12-06).
     */
    protected function chargesOwnDays(string $model): bool
    {
        return true;
    }

    /** Saves the row again, which is what makes the update trigger work it out. */
    protected function touchRow(string $model, int $rowId): void
    {
        DB::table(self::OVERDRAFTS[$model][1])->where('id', $rowId)->update(['updated_at' => now()]);
    }

    protected function statementRow(string $model, int $rowId): object
    {
        return DB::table(self::OVERDRAFTS[$model][1])->where('id', $rowId)->first();
    }

    /** @return Collection<int, object> month-end rows of the facility, oldest first */
    protected function monthEndRows(string $model, int $facilityId): Collection
    {
        [, $statementsTable, $foreignKey] = self::OVERDRAFTS[$model];

        return DB::table($statementsTable)
            ->where($foreignKey, $facilityId)
            ->whereIn('interest_type', GeneratedMonthEndInterestRows::INTEREST_TYPES)
            ->orderBy('date')->orderBy('id')
            ->get();
    }

    /** $final false is the old page with the "final" box unticked: the flag is not sent at all. */
    protected function editInterestRow(int $companyId, string $model, int $rowId, string $date, float $amount, $actor, bool $final = true)
    {
        return $this->actingAs($actor)->post(
            route('update.bank.statement.debit.or.credit', ['company' => $companyId]),
            array_merge([
                'statement_model_name' => self::OVERDRAFTS[$model][4],
                'statement_id' => $rowId,
                'credit' => (string) $amount,
                'debit' => '0',
                'date' => $date,
            ], $final ? ['is_end_of_month_final' => 1] : [])
        );
    }
}
