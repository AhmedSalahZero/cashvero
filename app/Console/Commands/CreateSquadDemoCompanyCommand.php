<?php

namespace App\Console\Commands;

use App\Services\DemoCompany\DemoCompanyBuilder;
use App\Services\DemoCompany\DemoOwnerMissing;
use App\Services\DemoCompany\DemoScale;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Builds "SQUAD Demo", the company used to show the system to clients, owned by Mahmoud Youssef.
 *
 *   php artisan demo:create-squad-company            once: does nothing if it already exists
 *   php artisan demo:create-squad-company --fresh    delete it and build it again with today's dates
 *   php artisan demo:create-squad-company --dry-run  build everything, then roll it all back
 *
 * The forms read the company from the address (/en/{company}/...), and the routes only get the
 * /en prefix when ROUTING_LOCALE is set before the app starts. So when it is missing, the
 * command starts itself again with it.
 */
class CreateSquadDemoCompanyCommand extends Command
{
    public const ROUTING_LOCALE = 'en';

    protected $signature = 'demo:create-squad-company
        {--fresh : Delete the existing SQUAD Demo company and build it again}
        {--dry-run : Build everything, then roll it all back}
        {--scale=full : full, or small (fewer rows, same cases)}';

    protected $description = 'Create the SQUAD Demo company with data on every screen, for showing the system to clients';

    public function handle(DemoCompanyBuilder $builder): int
    {
        if (getenv('ROUTING_LOCALE') !== self::ROUTING_LOCALE) {
            return $this->runAgainWithLocalePrefix();
        }

        try {
            $result = $builder->build(
                DemoScale::named((string) $this->option('scale')),
                fresh: (bool) $this->option('fresh'),
                dryRun: (bool) $this->option('dry-run'),
                report: fn (string $step) => $this->line("  - {$step}"),
            );
        } catch (DemoOwnerMissing $e) {
            $this->warn($e->getMessage());

            return self::SUCCESS;
        }

        match ($result->status) {
            'skipped' => $this->info(DemoCompanyBuilder::COMPANY_NAME." already exists (#{$result->companyId}). Nothing changed. Use --fresh to build it again."),
            'dry-run' => $this->info(sprintf('Dry run finished: %d forms sent in %.1f s, all rolled back.', $result->requests, $result->seconds)),
            default => $this->info(sprintf('%s created: company #%d, %d forms sent in %.1f s.', DemoCompanyBuilder::COMPANY_NAME, $result->companyId, $result->requests, $result->seconds)),
        };

        return self::SUCCESS;
    }

    public static function process(array $arguments = []): Process
    {
        return new Process(
            array_merge([PHP_BINARY, base_path('artisan'), 'demo:create-squad-company'], $arguments),
            base_path(),
            ['ROUTING_LOCALE' => self::ROUTING_LOCALE],
            null,
            null,
        );
    }

    private function runAgainWithLocalePrefix(): int
    {
        $arguments = ['--scale='.$this->option('scale')];
        foreach (['fresh', 'dry-run'] as $flag) {
            if ($this->option($flag)) {
                $arguments[] = "--{$flag}";
            }
        }
        if (! $this->input->isInteractive()) {
            $arguments[] = '--no-interaction';
        }

        return self::process($arguments)->run(fn ($type, $output) => $this->output->write($output));
    }
}
