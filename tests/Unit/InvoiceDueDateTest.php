<?php

namespace Tests\Unit;

use App\Support\Invoices\InvoiceDueDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceDueDateTest extends TestCase
{
    public static function resolved(): array
    {
        return [
            'a given date wins' => ['2026-06-30', '2026-08-15', '30', '2026-08-15'],
            'missing uses the days' => ['2026-06-30', null, '30', '2026-07-30'],
            'empty string' => ['2026-06-30', '', 30, '2026-07-30'],
            'zero date' => ['2026-06-30', '0000-00-00', '30', '2026-07-30'],
            'a typo year is not a date' => ['2026-05-05', '0006-07-04', '60', '2026-07-04'],
            'impossible day' => ['2026-01-31', '2026-02-31', '0', '2026-01-31'],
            'no days' => ['2026-06-30', null, null, '2026-06-30'],
            'empty days' => ['2026-06-30', null, '', '2026-06-30'],
            'zero days' => ['2026-06-30', null, '0', '2026-06-30'],
            'days with a word' => ['2026-06-30', null, '10 days', '2026-07-10'],
            'an excel date typed as days counts as none' => ['2026-06-30', null, '46367', '2026-06-30'],
            'negative days count as none' => ['2026-06-30', null, '-5', '2026-06-30'],
            'year end' => ['2025-12-31', null, '1', '2026-01-01'],
            'leap day' => ['2028-02-28', null, '1', '2028-02-29'],
            'no invoice date' => [null, null, '30', null],
            'bad invoice date' => ['0000-00-00', null, '30', null],
        ];
    }

    #[DataProvider('resolved')]
    public function test_resolve($invoiceDate, $dueDate, $days, ?string $expected): void
    {
        $this->assertSame($expected, InvoiceDueDate::resolve($invoiceDate, $dueDate, $days));
    }

    public static function dates(): array
    {
        return [
            ['2000-01-01', true], ['2100-12-31', true], ['2026-07-04 00:00:00', true],
            ['1999-12-31', false], ['2101-01-01', false], ['0006-07-04', false], ['2026-02-31', false],
            ['0000-00-00', false], ['', false], [null, false], ['abc', false], ['12026-01-01', false],
        ];
    }

    #[DataProvider('dates')]
    public function test_is_valid_date($date, bool $expected): void
    {
        $this->assertSame($expected, InvoiceDueDate::isValidDate($date));
    }

    public static function days(): array
    {
        return [
            [null, 0], ['', 0], ['0', 0], [30, 30], ['30', 30], ['30.0', 30], ['10 days', 10], ['3650', 3650],
            ['3651', null], ['46367', null], ['-1', null], ['abc', null], ['2.5', null], ['2026-01-01', null],
        ];
    }

    #[DataProvider('days')]
    public function test_parse_days($days, ?int $expected): void
    {
        $this->assertSame($expected, InvoiceDueDate::parseDays($days));
    }
}
