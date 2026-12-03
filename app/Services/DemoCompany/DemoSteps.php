<?php

namespace App\Services\DemoCompany;

/**
 * The demo steps, in the order they run. A step only uses what earlier steps made
 * (partners before invoices, accounts before money, facilities before LGs).
 */
final class DemoSteps
{
    public const ORDER = [
        Steps\SettingsStep::class,
        Steps\BanksStep::class,
        Steps\DepositsStep::class,
        Steps\OverdraftsStep::class,
        Steps\ContractsStep::class,
        Steps\LoansStep::class,
        Steps\TradeFacilitiesStep::class,
        Steps\OpeningBalancesStep::class,
        Steps\InvoicesStep::class,
        Steps\FactoringStep::class,
        Steps\LgIssuancesStep::class,
        Steps\LcIssuancesStep::class,
        Steps\CollectionsStep::class,
        Steps\PaymentsStep::class,
        Steps\ExpensesStep::class,
        Steps\TransfersStep::class,
        Steps\SettlementsStep::class,
        Steps\CashFlowStep::class,
    ];
}
