<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An end-of-month interest row the treasurer corrected by hand is saved as
 * 'end_of_month_final', and the statement triggers leave its amount alone
 * (the current account statements have always worked this way).
 *
 * The four overdraft statement tables only allowed 'normal' and 'end_of_month',
 * so with strict mode off MySQL stored '' instead: the row dropped out of every
 * month-end rule, its pencil disappeared, and the next facility save added a
 * second interest row for the same month.
 *
 * The new value goes at the end of the list, so existing rows keep their values.
 * The column keeps its collation, NOT NULL, default and comment.
 */
return new class extends Migration
{
    private const TABLES = [
        'clean_overdraft_bank_statements',
        'fully_secured_overdraft_bank_statements',
        'overdraft_against_commercial_paper_bank_statements',
        'overdraft_against_assignment_of_contract_bank_statements',
    ];

    private const COMMENT = 'الفايدة اما بتنزل بعد كل سحبة او ايداع او بتنزل بشكل اوتوماتك اخر كل شهر';

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            $this->setValues($table, "'normal','end_of_month','end_of_month_final'");
        }
    }

    /**
     * Rolling back turns every hand-corrected row back into 'end_of_month', so the
     * triggers work its amount out again on its next save: the typed figures are lost.
     */
    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->where('interest_type', 'end_of_month_final')->update(['interest_type' => 'end_of_month']);
            $this->setValues($table, "'normal','end_of_month'");
        }
    }

    private function setValues(string $table, string $values): void
    {
        $comment = DB::getPdo()->quote(self::COMMENT);

        DB::statement(
            "ALTER TABLE `{$table}` MODIFY `interest_type` ENUM({$values}) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal' COMMENT {$comment}"
        );
    }
};
