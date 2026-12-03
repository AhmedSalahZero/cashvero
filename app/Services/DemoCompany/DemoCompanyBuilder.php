<?php

namespace App\Services\DemoCompany;

use App\Models\Company;
use App\Models\User;
use App\Services\DemoCompany\Steps\DemoStep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds "SQUAD Demo": a company for showing the system to clients, with data on every screen.
 *
 * - Belongs to one existing user, Mahmoud Youssef (found by email). No user is created.
 * - Every record is saved through its real screen form (InternalFormClient).
 * - Everything happens in one database transaction: a failure anywhere leaves no row behind,
 *   so a company with this name always means a finished build.
 * - Runs once: if the company exists it does nothing. `fresh` deletes it first and builds it
 *   again with today's dates, and refuses when two companies carry the name.
 * - One build at a time (a MySQL named lock): a deploy and a manual run cannot both build it.
 *
 * Run it with `php artisan demo:create-squad-company`.
 */
class DemoCompanyBuilder
{
    public const COMPANY_NAME = 'SQUAD Demo';

    public const OWNER_EMAIL = 'mahmoud.youssef@squadbcc.com';

    public const MAIN_CURRENCY = 'EGP';

    /** MySQL named lock held for the whole build, so a deploy and a manual run cannot build two demos. */
    public const LOCK_NAME = 'squad-demo-company-build';

    /** @var DemoStep[]|null */
    private ?array $onlySteps = null;

    public function __construct(
        private readonly InternalFormClient $client,
        private readonly DemoCompanyWiper $wiper,
    ) {}

    /**
     * Build only the company itself plus these steps (used by tests).
     *
     * @param  DemoStep[]  $steps
     */
    public function onlySteps(array $steps): static
    {
        $this->onlySteps = $steps;

        return $this;
    }

    /** @return DemoStep[] in the order they must run */
    public function steps(): array
    {
        return $this->onlySteps ?? array_map(fn (string $class) => app($class), DemoSteps::ORDER);
    }

    public static function existingCompany(): ?Company
    {
        return Company::query()->where('name->en', self::COMPANY_NAME)->orderBy('id')->first();
    }

    public static function owner(): ?User
    {
        return User::query()->where('email', self::OWNER_EMAIL)->first();
    }

    /**
     * @param  callable(string): void|null  $report  told the name of each step as it starts
     */
    public function build(DemoScale $scale, bool $fresh = false, bool $dryRun = false, ?callable $report = null): DemoBuildResult
    {
        $this->guardRoutes();

        $owner = self::owner();
        if (! $owner) {
            throw new DemoOwnerMissing('No user with the email '.self::OWNER_EMAIL.' exists, so the demo company was not created.');
        }

        $started = microtime(true);

        if (! DB::selectOne('select get_lock(?, 0) as taken', [self::LOCK_NAME])->taken) {
            throw new DemoStepFailed('Another demo build is running. Run it again when that one has finished.');
        }

        try {
            return $this->buildLocked($owner, $scale, $fresh, $dryRun, $report, $started);
        } finally {
            DB::select('select release_lock(?)', [self::LOCK_NAME]);
        }
    }

    private function buildLocked(User $owner, DemoScale $scale, bool $fresh, bool $dryRun, ?callable $report, float $started): DemoBuildResult
    {
        DB::beginTransaction();

        try {
            $existing = self::existingCompany();
            if ($existing && ! $fresh) {
                DB::rollBack();

                return new DemoBuildResult('skipped', $existing->id);
            }

            // A company made by hand with the same name: which one is the demo cannot be told.
            $named = Company::query()->where('name->en', self::COMPANY_NAME)->orderBy('id')->pluck('id');
            if ($named->count() > 1) {
                throw new DemoStepFailed('More than one company is named '.self::COMPANY_NAME.' (#'.$named->implode(', #').'). Rename or delete the one that is not the demo, then run it again.');
            }

            if ($existing) {
                $report && $report('Deleting the old demo company #'.$existing->id);
                $this->wiper->wipe($existing);
            }

            // Read once: a build that runs past midnight keeps one opening date and one "today".
            $today = CarbonImmutable::today();
            $this->client->actAs($owner);
            $company = $this->createCompany($owner, $scale, $today);
            $context = new DemoContext($company, $owner, $this->client, $scale, $today);

            foreach ($this->steps() as $step) {
                $report && $report($step->name());
                $step->run($context);
            }

            if ($dryRun) {
                DB::rollBack();

                return new DemoBuildResult('dry-run', null, $this->client->sentCount(), microtime(true) - $started, $this->client->sentRoutes());
            }

            DB::commit();
        } catch (\Throwable $e) {
            while (DB::transactionLevel() > $this->baseLevel) {
                DB::rollBack();
            }

            throw $e;
        }

        return new DemoBuildResult('created', $company->id, $this->client->sentCount(), microtime(true) - $started, $this->client->sentRoutes());
    }

    /**
     * The transaction level the build started from: 0 from the console, 1 inside a test's own
     * transaction. Rolling back past it would end the caller's transaction.
     */
    private int $baseLevel = 0;

    /**
     * Code across the app reads the company id from the second part of the address
     * (getCurrentCompanyId()). The routes get their /{locale} prefix only when ROUTING_LOCALE is
     * set before the app starts; without it every form would read the wrong company.
     */
    private function guardRoutes(): void
    {
        $this->baseLevel = DB::transactionLevel();

        if (! str_contains(route('companySection.store'), '/en/')) {
            throw new DemoStepFailed('The routes have no /en/ prefix. Run the demo build through `php artisan demo:create-squad-company`, which starts it with ROUTING_LOCALE=en.');
        }
    }

    /** Through the Super Admin "new company" screen, then the owner is added to it. */
    private function createCompany(User $owner, DemoScale $scale, CarbonImmutable $today): Company
    {
        $openingDate = DemoContext::openingDateFor($today, $scale);
        $lastIdBefore = (int) Company::query()->max('id');

        $this->client->post('companySection.store', [], [
            'name' => ['en' => self::COMPANY_NAME, 'ar' => self::COMPANY_NAME],
            'main_functional_currency' => self::MAIN_CURRENCY,
            'opening_balance_date' => $openingDate->format('Y-m-d'),
            'systems' => ['cash-vero'],
        ]);

        // The one just saved, not an older company that happens to carry the same name.
        $company = Company::query()->where('name->en', self::COMPANY_NAME)->where('id', '>', $lastIdBefore)->orderByDesc('id')->first();
        if (! $company) {
            throw new DemoStepFailed('The company screen answered, but no '.self::COMPANY_NAME.' company was saved.');
        }

        // The company screen's address has no company in it, so the "company created" activity is
        // filed under the first company of the database (resolveCompanyFromRequest falls back to
        // Company::first()). It belongs to the demo company, not to a client's log.
        DB::table('record_activities')->where('subject_type', Company::class)->where('subject_id', $company->id)
            ->where('company_id', '!=', $company->id)->update(['company_id' => $company->id]);

        // The user screen would also rewrite the owner's permissions; only the membership is wanted.
        DB::table('companies_users')->insert(['user_id' => $owner->id, 'company_id' => $company->id]);
        $owner->unsetRelation('companies');

        return $company;
    }
}
