<?php

use App\Console\Commands\CreateSquadDemoCompanyCommand;
use App\Services\DemoCompany\DemoCompanyBuilder;
use Illuminate\Database\Migrations\Migration;
use Symfony\Component\Process\Process;

/**
 * Builds the SQUAD Demo company (for showing the system to clients) on the first deploy.
 *
 * It runs the demo command in its own process, because that process must start with
 * ROUTING_LOCALE=en (see CreateSquadDemoCompanyCommand). A failure there is printed and does not
 * stop the deploy: deploy.sh stops at the first error with the site still in maintenance mode,
 * and the demo can be built afterwards with `php artisan demo:create-squad-company`.
 *
 * Skipped when the owner does not exist, which is also the case while the test databases are
 * built from these migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DemoCompanyBuilder::owner()) {
            $this->say('SQUAD Demo: no user '.DemoCompanyBuilder::OWNER_EMAIL.', skipped.');

            return;
        }

        $this->build(CreateSquadDemoCompanyCommand::process(['--no-interaction']));
    }

    /**
     * Public so a test can hand it a process that fails without touching the .env database.
     *
     * @return string|null the warning printed when the demo was not created
     */
    public function build(Process $process): ?string
    {
        try {
            $exitCode = $process->run(fn ($type, $output) => $this->say(rtrim($output)));
            $reason = 'exit code '.$exitCode;
        } catch (Throwable $e) {
            // A process killed by a signal (out of memory, a timeout) throws instead of returning.
            $exitCode = null;
            $reason = $e->getMessage();
        }

        if ($exitCode === 0) {
            return null;
        }

        $warning = 'SQUAD Demo was NOT created ('.$reason.'). Nothing of it was saved. Run `php artisan demo:create-squad-company` after the deploy.';
        $this->say($warning);

        return $warning;
    }

    /** The demo company is deleted from the Companies screen, or rebuilt with --fresh. */
    public function down(): void {}

    private function say(string $message): void
    {
        if ($message !== '' && ! app()->runningUnitTests()) {
            echo $message.PHP_EOL;
        }
    }
};
