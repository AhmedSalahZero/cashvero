<?php

namespace Tests\Feature\DemoCompany;

use App\Services\DemoCompany\DemoCompanyBuilder;
use App\Services\DemoCompany\DemoScale;
use Illuminate\Support\Facades\DB;

/**
 * Every table that belongs to a company (it has a company_id column) has rows for the demo
 * company, unless the exclusions file says why it stays empty. A table added later fails here
 * until the demo fills it or it is excluded with a reason.
 */
class DemoCompanyTableCoverageTest extends DemoCompanyTestCase
{
    public function test_every_company_table_has_rows_or_is_excluded_with_a_reason(): void
    {
        $this->makeOwner();
        $companyId = app(DemoCompanyBuilder::class)->build(DemoScale::small())->companyId;
        $excluded = (require base_path('tests/Fixtures/demo_company_exclusions.php'))['tables'];

        $tables = collect(DB::select(
            'SELECT c.table_name AS name FROM information_schema.columns c JOIN information_schema.tables t
               ON t.table_schema = c.table_schema AND t.table_name = c.table_name
             WHERE c.table_schema = ? AND c.column_name = ? AND t.table_type = ?',
            [DB::getDatabaseName(), 'company_id', 'BASE TABLE']
        ))->pluck('name')->sort()->values();

        $empty = $tables
            ->reject(fn ($table) => isset($excluded[$table]))
            ->filter(fn ($table) => ! DB::table($table)->where('company_id', $companyId)->exists())
            ->values()->all();

        $this->assertSame([], $empty, 'Company tables the demo leaves empty (fill them or exclude them with a reason): '.implode(', ', $empty));
    }

    public function test_every_excluded_table_exists_and_has_a_reason(): void
    {
        foreach ((require base_path('tests/Fixtures/demo_company_exclusions.php'))['tables'] as $table => $reason) {
            $this->assertTrue(DB::getSchemaBuilder()->hasTable($table), "Excluded table [{$table}] does not exist.");
            $this->assertNotSame('', trim($reason), "Excluded table [{$table}] has no reason.");
        }
    }
}
