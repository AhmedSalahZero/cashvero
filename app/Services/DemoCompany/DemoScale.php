<?php

namespace App\Services\DemoCompany;

/**
 * How much data the demo company gets. Every count is a business count (customers, invoices a
 * month, ...); the variants every screen needs (each money type, each cheque status, each LG
 * source and type) are made whatever the scale, so `small` covers the same cases with fewer
 * rows and is what the tests build.
 *
 * `full` is what production gets. A list screen shows 20 rows a page
 * (GeneralFunctions::getPaginationLimit()), so every main list gets more than 20.
 */
final class DemoScale
{
    /** @param  array<string, int>  $counts */
    private function __construct(public readonly string $name, private readonly array $counts) {}

    public static function full(): self
    {
        return new self('full', [
            'months' => 12,
            'customers' => 40,
            'suppliers' => 30,
            'employees' => 12,
            'shareholders' => 3,
            'subsidiaries' => 4,
            'other_partners' => 5,
            'customer_contracts' => 15,
            'supplier_contracts' => 10,
            'customer_invoices_per_month' => 20,
            'supplier_invoices_per_month' => 16,
            'expenses_per_month' => 12,
            'multiple_expenses' => 15,
            'internal_transfers_per_month' => 2,
            'currency_deals' => 15,
            'partner_movements_per_month' => 4,
            'lgs_per_facility_type' => 2,
        ]);
    }

    public static function small(): self
    {
        return new self('small', [
            'months' => 3,
            'customers' => 6,
            'suppliers' => 5,
            'employees' => 2,
            'shareholders' => 1,
            'subsidiaries' => 1,
            'other_partners' => 1,
            'customer_contracts' => 3,
            'supplier_contracts' => 3,
            'customer_invoices_per_month' => 6,
            'supplier_invoices_per_month' => 5,
            // Salaries and rent, plus one of the other running costs.
            'expenses_per_month' => 3,
            'multiple_expenses' => 2,
            // Three a month gives two safe to safe transfers, one to each branch safe.
            'internal_transfers_per_month' => 3,
            'currency_deals' => 4,
            'partner_movements_per_month' => 1,
            'lgs_per_facility_type' => 1,
        ]);
    }

    public static function named(string $name): self
    {
        return match ($name) {
            'full' => self::full(),
            'small' => self::small(),
            default => throw new \InvalidArgumentException("Unknown demo scale [{$name}]: use full or small."),
        };
    }

    public function count(string $key): int
    {
        if (! array_key_exists($key, $this->counts)) {
            throw new \InvalidArgumentException("The demo scale has no count named [{$key}].");
        }

        return $this->counts[$key];
    }
}
