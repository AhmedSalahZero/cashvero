<?php

namespace Tests\Feature\DemoCompany;

use App\Models\Company;
use App\Models\Partner;
use App\Services\DemoCompany\DemoCompanyBuilder;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoOwnerMissing;
use App\Services\DemoCompany\DemoScale;
use App\Services\DemoCompany\DemoStepFailed;
use App\Services\DemoCompany\Steps\DemoStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * How the demo build behaves around its data: who gets it, what happens on a re-run, a failure
 * midway, or with no owner. Each one runs only the company step, so it stays fast; the full
 * build is covered by DemoCompanyBuildTest.
 */
class DemoCompanyGuardsTest extends DemoCompanyTestCase
{
    private function builder(array $extraSteps = []): DemoCompanyBuilder
    {
        return app(DemoCompanyBuilder::class)->onlySteps($extraSteps);
    }

    public function test_it_creates_the_company_for_the_owner_only_and_without_odoo(): void
    {
        $owner = $this->makeOwner();
        $someoneElse = $this->makeUser();

        $result = $this->builder()->build(DemoScale::small());

        $this->assertSame('created', $result->status);
        $companies = $this->demoCompanies();
        $this->assertCount(1, $companies);
        $company = $companies->first();

        $this->assertSame([$owner->id], DB::table('companies_users')->where('company_id', $company->id)->pluck('user_id')->all());
        $this->assertNotContains($company->id, $someoneElse->fresh()->companies->pluck('id')->all());
        $this->assertFalse($company->hasOdooCredentials());
        $this->assertSame(['cash-vero'], $company->systems()->pluck('system_name')->all());
        $this->assertSame('EGP', $company->main_functional_currency);
        $this->assertGreaterThan(0, Partner::query()->where('company_id', $company->id)->where('is_tax', 1)->count(), 'the tax partners the Company screen makes');
    }

    public function test_a_second_run_does_nothing(): void
    {
        $this->makeOwner();
        $this->builder()->build(DemoScale::small());

        $result = $this->builder()->build(DemoScale::small());

        $this->assertSame('skipped', $result->status);
        $this->assertCount(1, $this->demoCompanies());
    }

    public function test_fresh_rebuilds_only_the_demo_company(): void
    {
        $this->makeOwner();
        $other = $this->makeCompany(['name' => ['en' => 'Other Co', 'ar' => 'Other Co']]);
        $this->builder()->build(DemoScale::small());
        $oldId = $this->demoCompanies()->first()->id;

        $result = $this->builder()->build(DemoScale::small(), fresh: true);

        $this->assertSame('created', $result->status);
        $this->assertCount(1, $this->demoCompanies());
        $this->assertNotSame($oldId, $this->demoCompanies()->first()->id);
        $this->assertNull(Company::find($oldId));
        $this->assertSame(0, DB::table('partners')->where('company_id', $oldId)->count());
        $this->assertSame(0, DB::table('companies_users')->where('company_id', $oldId)->count());
        $this->assertNotNull(Company::find($other->id));
    }

    /** Two companies already carry the demo name (one made by hand): the build must fill the one it just made. */
    /** Two companies carry the demo's name (one made by hand): --fresh cannot tell which to delete, so it deletes none. */
    public function test_fresh_with_two_demo_named_companies_deletes_nothing(): void
    {
        $this->makeOwner();
        $first = $this->makeCompany(['name' => ['en' => DemoCompanyBuilder::COMPANY_NAME, 'ar' => DemoCompanyBuilder::COMPANY_NAME]]);
        $second = $this->makeCompany(['name' => ['en' => DemoCompanyBuilder::COMPANY_NAME, 'ar' => DemoCompanyBuilder::COMPANY_NAME]]);
        $before = Company::count();

        try {
            $this->builder()->build(DemoScale::small(), fresh: true);
            $this->fail('A fresh build with two companies named '.DemoCompanyBuilder::COMPANY_NAME.' went on.');
        } catch (DemoStepFailed $e) {
            $this->assertStringContainsString("#{$first->id}", $e->getMessage());
            $this->assertStringContainsString("#{$second->id}", $e->getMessage());
        }

        $this->assertNotNull(Company::find($first->id));
        $this->assertNotNull(Company::find($second->id));
        $this->assertSame($before, Company::count());
    }

    /** A second build that starts while one is running (a deploy and a manual run) stops at once. */
    public function test_a_build_while_another_runs_is_refused(): void
    {
        $this->makeOwner();
        config(['database.connections.demo_lock_holder' => config('database.connections.'.config('database.default'))]);
        $holder = DB::connection('demo_lock_holder');
        $holder->select('select get_lock(?, 0)', [DemoCompanyBuilder::LOCK_NAME]);
        $before = Company::count();

        try {
            $this->builder()->build(DemoScale::small());
            $this->fail('A build went on while another one held the lock.');
        } catch (DemoStepFailed $e) {
            $this->assertStringContainsString('Another demo build is running', $e->getMessage());
        } finally {
            $holder->select('select release_lock(?)', [DemoCompanyBuilder::LOCK_NAME]);
            DB::purge('demo_lock_holder');
        }

        $this->assertSame($before, Company::count());
    }

    public function test_without_the_owner_nothing_is_created(): void
    {
        $before = Company::count();

        $this->expectException(DemoOwnerMissing::class);

        try {
            $this->builder()->build(DemoScale::small());
        } finally {
            $this->assertSame($before, Company::count());
        }
    }

    public function test_a_failure_midway_leaves_no_row_anywhere(): void
    {
        $this->makeOwner();
        $before = $this->rowCountsOfAllTables();

        $failing = new class implements DemoStep
        {
            public function name(): string
            {
                return 'fails on purpose';
            }

            public function covers(): array
            {
                return [];
            }

            public function run(DemoContext $context): void
            {
                // A real form first, so there is something to roll back.
                $context->client->post('partners.store', ['company' => $context->company->id], [
                    'name' => 'Rolled Back Customer',
                    'is_customer' => 1,
                ]);

                throw new DemoStepFailed('stopped on purpose');
            }
        };

        try {
            $this->builder([$failing])->build(DemoScale::small());
            $this->fail('The build should have failed.');
        } catch (DemoStepFailed $e) {
            $this->assertStringContainsString('stopped on purpose', $e->getMessage());
        }

        $this->assertSame([], array_diff_assoc($this->rowCountsOfAllTables(), $before));
        $this->assertCount(0, $this->demoCompanies());
    }

    public function test_a_refused_form_stops_the_build(): void
    {
        $this->makeOwner();

        $refused = new class implements DemoStep
        {
            public function name(): string
            {
                return 'refused form';
            }

            public function covers(): array
            {
                return [];
            }

            public function run(DemoContext $context): void
            {
                $context->client->post('partners.store', ['company' => $context->company->id], []);
            }
        };

        $this->expectException(DemoStepFailed::class);
        $this->builder([$refused])->build(DemoScale::small());
    }

    public function test_dry_run_leaves_nothing(): void
    {
        $this->makeOwner();
        $before = $this->rowCountsOfAllTables();

        $result = $this->builder()->build(DemoScale::small(), dryRun: true);

        $this->assertSame('dry-run', $result->status);
        $this->assertSame([], array_diff_assoc($this->rowCountsOfAllTables(), $before));
    }

    public function test_other_companies_are_untouched(): void
    {
        $this->makeOwner();
        $other = $this->makeCompany();
        $before = DB::table('partners')->where('company_id', $other->id)->count();

        $this->builder()->build(DemoScale::small());

        $this->assertSame($before, DB::table('partners')->where('company_id', $other->id)->count());
    }

    /** deploy.sh runs the migrations with the site down (`artisan down`). */
    public function test_it_builds_while_the_site_is_in_maintenance_mode(): void
    {
        config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
        $this->app->forgetInstance(\Illuminate\Foundation\MaintenanceModeManager::class);
        $this->app->forgetInstance(\Illuminate\Contracts\Foundation\MaintenanceMode::class);
        $this->app->maintenanceMode()->activate([]);
        $this->assertTrue($this->app->isDownForMaintenance());
        $this->makeOwner();

        try {
            $result = $this->builder()->build(DemoScale::small());
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        $this->assertSame('created', $result->status);
    }

    public function test_no_mail_is_sent(): void
    {
        Mail::fake();
        $this->makeOwner();

        $this->builder()->build(DemoScale::small());

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }
}
