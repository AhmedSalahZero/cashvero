<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fills every empty (or impossible, like 0006-07-04) invoice due date with
 * invoice date + days. Invoices with no invoice date either are only listed:
 * there is nothing to work the date out from.
 *
 * The UPDATE fires the invoice triggers, which refresh invoice_status.
 */
return new class extends Migration
{
    private const DAYS_COLUMNS = [
        'customer_invoices' => 'expected_collection_days',
        'supplier_invoices' => 'contracted_payment_days',
    ];

    public function up(): void
    {
        foreach (self::DAYS_COLUMNS as $table => $daysColumn) {
            $rows = DB::table($table)
                ->where(fn ($query) => $query->whereNull('invoice_due_date')
                    ->orWhereRaw('YEAR(invoice_due_date) NOT BETWEEN 2000 AND 2100'))
                ->orderBy('id')
                ->get(['id', 'company_id', 'invoice_number', 'invoice_date', 'invoice_due_date', $daysColumn]);

            foreach ($rows as $row) {
                $label = "{$table} #{$row->id} (company {$row->company_id}, invoice {$row->invoice_number})";

                if (! $this->isUsable($row->invoice_date)) {
                    $this->say("{$label}: no invoice date, left as it is");

                    continue;
                }

                $dueDate = CarbonImmutable::parse($row->invoice_date)->addDays($this->days($row->{$daysColumn}))->format('Y-m-d');
                DB::table($table)->where('id', $row->id)->update(['invoice_due_date' => $dueDate]);
                $this->say("{$label}: due date ".($row->invoice_due_date ?? 'empty')." -> {$dueDate}");
            }

            DB::table($table)->whereNull('invoice_date')->whereNotNull('invoice_due_date')->orderBy('id')
                ->get(['id', 'company_id', 'invoice_number'])
                ->each(fn ($row) => $this->say("{$table} #{$row->id} (company {$row->company_id}, invoice {$row->invoice_number}): invoice date is empty, please fix it by hand"));
        }
    }

    /** Nothing to undo: the old values were empty or impossible. */
    public function down(): void {}

    private function isUsable(?string $date): bool
    {
        return $date !== null && $date >= '2000-01-01' && $date <= '2100-12-31';
    }

    /** "30", "10 days" → the number. Anything that cannot be a day count → 0. */
    private function days(mixed $days): int
    {
        return preg_match('/^(\d+)(?:\.0+)?(?:\s+\p{L}.*)?$/u', trim((string) $days), $parts) && (int) $parts[1] <= 3650
            ? (int) $parts[1]
            : 0;
    }

    private function say(string $line): void
    {
        if (! app()->runningUnitTests()) {
            echo "  {$line}\n";
        }
    }
};
