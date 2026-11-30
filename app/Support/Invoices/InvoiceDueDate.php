<?php

namespace App\Support\Invoices;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * An invoice's due date is the one given, or invoice date + the agreed days.
 * Also the one place that says which dates are acceptable on an invoice.
 */
class InvoiceDueDate
{
    public const MIN_DATE = '2000-01-01';

    public const MAX_DATE = '2100-12-31';

    private const MAX_DAYS = 3650;

    /**
     * A real calendar day inside the allowed years. A mistyped year such as
     * 0006-07-04 is a real date to MySQL, so the range check is what stops it.
     */
    public static function isValidDate(mixed $date): bool
    {
        return self::normalize($date) !== null;
    }

    /** False when either date is missing or not acceptable: that is another error. */
    public static function isBeforeInvoiceDate(mixed $dueDate, mixed $invoiceDate): bool
    {
        $due = self::normalize($dueDate);
        $invoice = self::normalize($invoiceDate);

        return $due !== null && $invoice !== null && $due < $invoice;
    }

    /** The date as Y-m-d, or null when it is empty or not acceptable. */
    private static function normalize(mixed $date): ?string
    {
        if ($date instanceof DateTimeInterface) {
            $date = $date->format('Y-m-d');
        }

        if (! is_string($date) || ! preg_match('#^(\d{4})[-/](\d{1,2})[-/](\d{1,2})(?:[ T].*)?$#', trim($date), $parts)) {
            return null;
        }

        if (! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        $normalized = sprintf('%04d-%02d-%02d', $parts[1], $parts[2], $parts[3]);

        return $normalized >= self::MIN_DATE && $normalized <= self::MAX_DATE ? $normalized : null;
    }

    /**
     * The day count, 0 when none was given, null when it cannot be one.
     * The columns are free text: "10 days" and Excel date numbers (46367) are
     * both stored in them.
     */
    public static function parseDays(mixed $days): ?int
    {
        $days = trim((string) $days);

        if ($days === '') {
            return 0;
        }

        if (! preg_match('/^(\d+)(?:\.0+)?(?:\s+\p{L}.*)?$/u', $days, $parts)) {
            return null;
        }

        return (int) $parts[1] <= self::MAX_DAYS ? (int) $parts[1] : null;
    }

    /** Days that cannot be used count as 0. Null only when there is no usable invoice date either. */
    public static function resolve(mixed $invoiceDate, mixed $dueDate, mixed $days): ?string
    {
        $given = self::normalize($dueDate);

        if ($given !== null) {
            return $given;
        }

        $from = self::normalize($invoiceDate);

        return $from === null
            ? null
            : CarbonImmutable::parse($from)->addDays(self::parseDays($days) ?? 0)->format('Y-m-d');
    }

    /**
     * What is wrong with the dates of one invoice, as field => message.
     * The days are checked only when the due date has to be worked out from them.
     *
     * @return array<string, string>
     */
    public static function errors(mixed $invoiceDate, mixed $dueDate, mixed $days, string $daysField, bool $mayBeDueBeforeInvoiceDate = false): array
    {
        $errors = [];

        if (self::isBlank($invoiceDate)) {
            $errors['invoice_date'] = __('Invoice Date is required.');
        } elseif (! self::isValidDate($invoiceDate)) {
            $errors['invoice_date'] = __('Please enter a correct date.');
        }

        if (self::isBlank($dueDate)) {
            if (self::parseDays($days) === null) {
                $errors[$daysField] = __('Please enter the days as a whole number between 0 and 3650.');
            }
        } elseif (! self::isValidDate($dueDate)) {
            $errors['invoice_due_date'] = __('Please enter a correct date.');
        } elseif (! $mayBeDueBeforeInvoiceDate && self::isBeforeInvoiceDate($dueDate, $invoiceDate)) {
            $errors['invoice_due_date'] = __('The due date cannot be before the invoice date.');
        }

        return $errors;
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
