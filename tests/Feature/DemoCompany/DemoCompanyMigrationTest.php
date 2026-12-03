<?php

namespace Tests\Feature\DemoCompany;

use App\Models\Company;
use Symfony\Component\Process\Process;

/**
 * The migration only starts the demo command when the owner exists. Its other path starts a
 * separate artisan process on the .env database, so it is never run from a test.
 */
class DemoCompanyMigrationTest extends DemoCompanyTestCase
{
    public function test_it_is_skipped_when_the_owner_does_not_exist(): void
    {
        $before = Company::count();
        $migration = require database_path('migrations/2026_12_02_120000_create_squad_demo_company.php');

        $migration->up();

        $this->assertSame($before, Company::count());
        $this->assertCount(0, $this->demoCompanies());
    }

    /**
     * deploy.sh stops at the first error with the site down, so a demo process that dies (for
     * example killed for memory, which Process reports as an exception, not an exit code) must not
     * fail the migration.
     */
    public function test_a_killed_or_failing_demo_process_does_not_fail_the_migration(): void
    {
        $migration = require database_path('migrations/2026_12_02_120000_create_squad_demo_company.php');

        $this->assertStringContainsString('SQUAD Demo was NOT created (The process has been signaled with signal "9".)', (string) $migration->build(new Process(['sh', '-c', 'kill -9 $$'])));
        $this->assertStringContainsString('SQUAD Demo was NOT created (exit code 3)', (string) $migration->build(new Process(['sh', '-c', 'exit 3'])));
        $this->assertStringContainsString('SQUAD Demo was NOT created', (string) $migration->build(new Process(['a-command-that-does-not-exist-'.uniqid()])));
        $this->assertNull($migration->build(new Process(['true'])), 'a build that worked prints no warning');

        $this->assertCount(0, $this->demoCompanies());
    }
}
