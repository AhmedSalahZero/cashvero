<?php

namespace Tests\Feature\DemoCompany;

use App\Models\Company;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use App\Services\DemoCompany\DemoCompanyBuilder;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The demo build sends real forms through the router. Routes carry the /{locale} prefix only
 * when ROUTING_LOCALE is set before the app starts (see DepositSettlementAccountTest), which is
 * also how the demo command runs.
 */
abstract class DemoCompanyTestCase extends TestCase
{
    public function createApplication()
    {
        putenv('ROUTING_LOCALE=en');
        $_ENV['ROUTING_LOCALE'] = 'en';
        $_SERVER['ROUTING_LOCALE'] = 'en';

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        putenv('ROUTING_LOCALE');
        unset($_ENV['ROUTING_LOCALE'], $_SERVER['ROUTING_LOCALE']);

        parent::tearDown();
    }

    /**
     * The banks the demo uses. Production has the full bank list (CashVeroGeneralSeeder); the
     * test databases have no banks.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Eloquent keeps each model's column list in a static for the whole PHP process. A test
        // that saved a model against a smaller scratch table (EndOfMonthResyncTest) leaves that list
        // behind, and create() then drops the other columns. Same reset as LgSchemaFixture.
        Closure::bind(static function () {
            static::$guardableColumns = [];
        }, null, Model::class)();

        foreach (\App\Services\DemoCompany\Steps\BanksStep::BANKS as [$name]) {
            if (! DB::table('banks')->where('name_en', $name)->exists()) {
                DB::table('banks')->insert(['name_en' => $name, 'name_ar' => $name, 'view_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    protected function makeOwner(): User
    {
        /** @var User $owner */
        $owner = UserFactory::new()->create([
            'name' => 'Mahmoud  Youssef',
            'email' => DemoCompanyBuilder::OWNER_EMAIL,
        ]);
        $owner->assignRole(User::SUPER_ADMIN);
        $this->forgetPermissions();

        return $owner;
    }

    protected function demoCompanies()
    {
        return Company::query()->where('name->en', DemoCompanyBuilder::COMPANY_NAME)->get();
    }

    /** Row count of every table, to prove a failed build leaves nothing behind. */
    protected function rowCountsOfAllTables(): array
    {
        $database = DB::getDatabaseName();
        $tables = collect(DB::select('SELECT table_name AS name FROM information_schema.tables WHERE table_schema = ? AND table_type = ?', [$database, 'BASE TABLE']))
            ->pluck('name')
            ->reject(fn ($name) => in_array($name, ['sessions', 'jobs', 'failed_jobs'], true));

        return $tables->mapWithKeys(fn ($name) => [$name => DB::table($name)->count()])->all();
    }
}
