<?php

namespace App\Services\DemoCompany;

use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * What the demo steps share: the company, the client that sends the forms, the scale, the
 * dates, and the ids that earlier steps created (customers, accounts, facilities ...).
 *
 * The random numbers come from a fixed seed, so every build makes the same data.
 */
final class DemoContext
{
    public const SEED = 20261202;

    public readonly Randomizer $random;

    /** First day of the month, `months` months before today: the company's opening balance date. */
    public readonly CarbonImmutable $openingDate;

    /** @var array<string, mixed> */
    private array $bag = [];

    public function __construct(
        public readonly Company $company,
        public readonly User $owner,
        public readonly InternalFormClient $client,
        public readonly DemoScale $scale,
        public readonly CarbonImmutable $today,
    ) {
        $this->random = new Randomizer(new Mt19937(self::SEED));
        $this->openingDate = self::openingDateFor($today, $scale);
    }

    public static function openingDateFor(CarbonImmutable $today, DemoScale $scale): CarbonImmutable
    {
        return $today->startOfMonth()->subMonths($scale->count('months'));
    }

    /**
     * The rate to EGP on that day, from the monthly rates the settings step stored in the
     * company's rates table: the last one on or before the day, or the first one for a day
     * before the opening date.
     */
    public function rate(string $currency, \Carbon\CarbonInterface $on): float
    {
        if ($currency === 'EGP') {
            return 1.0;
        }

        $rates = $this->get("rates.{$currency}");
        $found = reset($rates);
        foreach ($rates as $date => $rate) {
            if ($date <= $on->format('Y-m-d')) {
                $found = $rate;
            }
        }

        return (float) $found;
    }

    public function count(string $key): int
    {
        return $this->scale->count($key);
    }

    /** @return array{company: int} */
    public function companyRoute(array $more = []): array
    {
        return ['company' => $this->company->id] + $more;
    }

    public function put(string $key, mixed $value): void
    {
        $this->bag[$key] = $value;
    }

    public function push(string $key, mixed $value): void
    {
        $this->bag[$key][] = $value;
    }

    public function get(string $key): mixed
    {
        if (! array_key_exists($key, $this->bag)) {
            throw new DemoStepFailed("No earlier demo step stored [{$key}].");
        }

        return $this->bag[$key];
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->bag);
    }

    public function int(int $min, int $max): int
    {
        return $this->random->getInt($min, $max);
    }

    /** A round amount between $min and $max, in steps of $step. */
    public function amount(int $min, int $max, int $step = 500): float
    {
        return (float) ($this->random->getInt(intdiv($min, $step), intdiv($max, $step)) * $step);
    }

    /**
     * @template T
     *
     * @param  array<int, T>  $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        $items = array_values($items);

        return $items[$this->random->getInt(0, count($items) - 1)];
    }

    /** A working day (Sunday to Thursday) in the given month, never after today. */
    public function dayIn(CarbonImmutable $month, int $fromDay = 1, int $toDay = 28): CarbonImmutable
    {
        $date = $month->startOfMonth()->addDays($this->int($fromDay, $toDay) - 1);
        while ($date->isFriday() || $date->isSaturday()) {
            $date = $date->addDay();
        }

        return $date->greaterThan($this->today) ? $this->today : $date;
    }

    /** @return CarbonImmutable[] the first day of every month from the opening date to this month */
    public function months(): array
    {
        $months = [];
        for ($month = $this->openingDate; $month->lessThanOrEqualTo($this->today); $month = $month->addMonth()) {
            $months[] = $month;
        }

        return $months;
    }
}
