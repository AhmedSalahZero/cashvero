<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Works the month-end interest of every overdraft facility out again on deploy
 * (see ResyncOverdraftMonthEndInterestCommand for what changed on 2026-12-06).
 *
 * The new statement triggers go in first: rows worked out by the old ones would come back
 * with the old figures (negative interest, 365 days). Installing them here keeps the order
 * right whatever order the deploy runs `migrate` and `run:sql` in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('run:sql');

        // The command saves nothing when it stops midway; failing here keeps the migration
        // pending, so the next `migrate` runs it again once the cause is cleared.
        if (Artisan::call('overdrafts:resync-month-end-interest', ['--fix' => true]) !== 0) {
            throw new RuntimeException('overdrafts:resync-month-end-interest failed: '.Artisan::output());
        }
    }

    /** The old figures were wrong; rolling back leaves the rows as they are. */
    public function down(): void
    {
    }
};
