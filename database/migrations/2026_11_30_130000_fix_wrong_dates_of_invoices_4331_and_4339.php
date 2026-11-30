<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two invoices of company 148 were typed with a wrong year, so they were due
 * before they were issued. Each one is corrected only while it still holds the
 * exact wrong dates, anything else is left as it is.
 *
 * The UPDATE fires the invoice triggers, which refresh the month and the year.
 */
return new class extends Migration
{
    private const FIXES = [
        // The invoice year: the same customer's invoices around it are of 2025-09-11.
        ['id' => 4331, 'number' => '5156-5157-5158-5235', 'invoice_date' => '2026-09-11', 'invoice_due_date' => '2025-11-11', 'set' => ['invoice_date' => '2025-09-11']],
        // The due year: 2026-05-05 + 60 days.
        ['id' => 4339, 'number' => '5475', 'invoice_date' => '2026-05-05', 'invoice_due_date' => '0006-07-04', 'set' => ['invoice_due_date' => '2026-07-04']],
    ];

    public function up(): void
    {
        foreach (self::FIXES as $fix) {
            DB::table('customer_invoices')
                ->where('id', $fix['id'])
                ->where('company_id', 148)
                ->where('invoice_number', $fix['number'])
                ->where('invoice_date', $fix['invoice_date'])
                ->where('invoice_due_date', $fix['invoice_due_date'])
                ->update($fix['set']);
        }
    }

    /** Nothing to undo: the old values were wrong. */
    public function down(): void {}
};
