<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Company 148, clean overdraft 61, 2026-11-01. Row 599 was saved on 2026-12-06, a month after
 * row 600, but took the id of a deleted row (temp_deleted_statements, dropped in
 * 2026_12_06_140000). The trigger works a day's rows out by id, so 599 came before 600, while the
 * statement page lists them by full_date and showed 599 one second after 600. Three rows in a row
 * then did not start where the row above them ended.
 *
 * Moving 599 one second before 600 puts the page in the order the balances were worked out in.
 * No balance or interest changes: both rows are on the same day. The row is changed only while it
 * still holds the values of the 2026-12-06 copy; anything else is left as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        $row600StillThere = DB::table('clean_overdraft_bank_statements')
            ->where('id', 600)
            ->where('company_id', 148)
            ->where('clean_overdraft_id', 61)
            ->where('full_date', '2026-11-01 20:12:45')
            ->where('debit', 278600)
            ->exists();

        if (! $row600StillThere) {
            return;
        }

        DB::table('clean_overdraft_bank_statements')
            ->where('id', 599)
            ->where('company_id', 148)
            ->where('clean_overdraft_id', 61)
            ->where('date', '2026-11-01')
            ->where('full_date', '2026-11-01 20:12:46')
            ->where('credit', 15000.70)
            ->update(['full_date' => '2026-11-01 20:12:44']);
    }

    /** Nothing to undo: the old order did not match the balances. */
    public function down(): void {}
};
