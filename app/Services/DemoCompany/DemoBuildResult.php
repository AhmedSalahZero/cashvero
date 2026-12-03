<?php

namespace App\Services\DemoCompany;

final class DemoBuildResult
{
    /**
     * @param  'created'|'skipped'|'dry-run'  $status
     */
    public function __construct(
        public readonly string $status,
        public readonly ?int $companyId,
        public readonly int $requests = 0,
        public readonly float $seconds = 0.0,
        /** @var array<string, int> route name => times sent */
        public readonly array $sentRoutes = [],
    ) {}
}
