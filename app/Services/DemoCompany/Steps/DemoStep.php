<?php

namespace App\Services\DemoCompany\Steps;

use App\Services\DemoCompany\DemoContext;

/**
 * One group of screens of the demo company. run() fills them through their real forms;
 * covers() names every route it sends, which DemoCompanyRouteCoverageTest checks against the
 * application's routes.
 */
interface DemoStep
{
    public function name(): string;

    /** @return string[] route names */
    public function covers(): array;

    public function run(DemoContext $context): void;
}
