<?php

namespace Tests\Unit\Reports;

use App\Traits\Reports\PrintsReport;
use PHPUnit\Framework\TestCase;

/**
 * * تقرير أعمدته فترات (Cash Flow أسبوعي لسنة = 52 عمود) بيتقسم لجداول ،
 * * كل جدول 12 فترة بالكتير ، علشان الأرقام تفضل مقروءة على A4 .
 */
class ChunkPeriodColumnsTest extends TestCase
{
    private function chunk(...$arguments): array
    {
        $printer = new class {
            use PrintsReport;

            public function run(...$arguments): array
            {
                return $this->chunkPeriodColumns(...$arguments);
            }
        };

        return $printer->run(...$arguments);
    }

    public function test_a_year_of_weeks_becomes_five_tables_and_the_total_prints_once(): void
    {
        $weeks = array_map(fn ($n) => "Week {$n}", range(1, 52));
        $row = ['#' => 1, 'Item' => 'Customers Collection', 'Total' => 520, '_type' => 'total']
            + array_fill_keys($weeks, 10);

        $sections = $this->chunk(['#', 'Item'], $weeks, ['Total'], [$row], ['#' => '', 'Item' => 'Net', 'Total' => '520.00']);

        $this->assertCount(5, $sections);
        $this->assertSame(['#', 'Item', ...array_slice($weeks, 0, 12)], $sections[0]['headings']);
        $this->assertSame(['#', 'Item', ...array_slice($weeks, 48, 4), 'Total'], $sections[4]['headings']);
        $this->assertSame('Week 1 → Week 12', $sections[0]['title']);

        // كل الفترات طالعة ، مرة واحدة بس
        $printed = array_merge(...array_map(fn ($s) => array_slice($s['headings'], 2), $sections));
        $this->assertSame([...$weeks, 'Total'], $printed);

        // الصف بياخد أعمدة جدوله بس ، و نوعه بيفضل معاه
        $this->assertSame('Customers Collection', $sections[1]['rows'][0]['Item']);
        $this->assertArrayNotHasKey('Total', $sections[1]['rows'][0]);
        $this->assertSame(520, $sections[4]['rows'][0]['Total']);
        $this->assertSame('total', $sections[2]['rows'][0]['_type']);
        $this->assertSame('520.00', $sections[4]['totals']['Total']);
        $this->assertArrayNotHasKey('Total', $sections[0]['totals']);

        // الفترات و الـ Total أرقام ، و # و Item لأ
        $this->assertSame([...array_slice($weeks, 48, 4), 'Total'], $sections[4]['numericHeadings']);
    }

    public function test_twelve_periods_or_fewer_stay_one_untitled_table(): void
    {
        $months = ['01-2026', '02-2026', '03-2026'];

        $sections = $this->chunk(['#', 'Item'], $months, ['Total'], []);

        $this->assertCount(1, $sections);
        $this->assertSame('', $sections[0]['title']);
        $this->assertSame(['#', 'Item', ...$months, 'Total'], $sections[0]['headings']);
        $this->assertNull($sections[0]['totals']);
    }

    public function test_no_periods_still_prints_the_leading_and_trailing_columns(): void
    {
        $sections = $this->chunk(['#', 'Item'], [], ['Total'], []);

        $this->assertCount(1, $sections);
        $this->assertSame(['#', 'Item', 'Total'], $sections[0]['headings']);
    }
}
