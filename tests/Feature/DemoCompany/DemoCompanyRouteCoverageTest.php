<?php

namespace Tests\Feature\DemoCompany;

use App\Services\DemoCompany\DemoSteps;
use Illuminate\Routing\Route;

/**
 * Every company route that writes data is either sent by a SQUAD Demo step or excluded with a
 * reason in tests/Fixtures/demo_company_exclusions.php. A form added later fails this test until
 * the demo gives it data, so the demo cannot quietly fall behind the app.
 */
class DemoCompanyRouteCoverageTest extends DemoCompanyTestCase
{
    public function test_every_company_write_route_is_covered_or_excluded_with_a_reason(): void
    {
        $exclusions = require base_path('tests/Fixtures/demo_company_exclusions.php');
        $covered = $this->coveredRoutes();

        $missing = [];
        foreach ($this->companyWriteRoutes($exclusions['get_writers']) as $name => $methods) {
            if (isset($covered[$name]) || $this->excludedReason($name, $exclusions) !== null) {
                continue;
            }
            $missing[] = "{$methods} {$name}";
        }

        $this->assertSame([], $missing, "These forms get no demo data and no reason in demo_company_exclusions.php:\n".implode("\n", $missing));
    }

    public function test_the_must_cover_routes_are_sent_by_a_step(): void
    {
        $exclusions = require base_path('tests/Fixtures/demo_company_exclusions.php');

        $this->assertSame([], array_values(array_diff($exclusions['must_cover'], array_keys($this->coveredRoutes()))));
    }

    public function test_steps_only_claim_routes_that_exist(): void
    {
        $unknown = array_values(array_filter(array_keys($this->coveredRoutes()), fn ($name) => ! app('router')->getRoutes()->hasNamedRoute($name)));

        $this->assertSame([], $unknown, 'A demo step claims routes that do not exist.');
    }

    public function test_every_exclusion_has_a_reason(): void
    {
        $exclusions = require base_path('tests/Fixtures/demo_company_exclusions.php');

        foreach (['patterns', 'routes', 'tables'] as $group) {
            foreach ($exclusions[$group] as $key => $reason) {
                $this->assertIsString($reason, "{$group}: {$key}");
                $this->assertNotSame('', trim($reason), "{$group}: {$key}");
            }
        }
    }

    /** @return array<string, true> */
    private function coveredRoutes(): array
    {
        $covered = [];
        foreach (DemoSteps::ORDER as $class) {
            foreach (app($class)->covers() as $name) {
                $covered[$name] = true;
            }
        }

        return $covered;
    }

    /** @return array<string, string> route name => methods */
    private function companyWriteRoutes(array $getWriters): array
    {
        $routes = [];
        /** @var Route $route */
        foreach (app('router')->getRoutes() as $route) {
            $name = $route->getName();
            if (! $name || ! str_contains($route->uri(), '{company}')) {
                continue;
            }
            $methods = $route->methods();
            if ($methods === ['DELETE']) {
                continue; // deleting is never demo data
            }
            $writes = array_intersect($methods, ['POST', 'PUT', 'PATCH']) !== [] || in_array($name, $getWriters, true);
            if ($writes) {
                $routes[$name] = implode('|', $methods);
            }
        }
        ksort($routes);

        return $routes;
    }

    private function excludedReason(string $name, array $exclusions): ?string
    {
        if (isset($exclusions['routes'][$name])) {
            return $exclusions['routes'][$name];
        }
        foreach ($exclusions['patterns'] as $pattern => $reason) {
            if (preg_match($pattern, $name)) {
                return $reason;
            }
        }

        return null;
    }
}
