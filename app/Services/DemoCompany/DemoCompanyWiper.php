<?php

namespace App\Services\DemoCompany;

use App\Models\Company;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes the demo company and everything in it, for `--fresh`.
 *
 * `delete:all` empties every table that has a company_id. A few child tables have none and are
 * found through their parent rows, so they are deleted first, while the parents still exist.
 */
class DemoCompanyWiper
{
    public function wipe(Company $company): void
    {
        if (! $this->isTheDemoCompany($company)) {
            throw new DemoStepFailed("Company #{$company->id} is not ".DemoCompanyBuilder::COMPANY_NAME.'; refusing to delete it.');
        }

        $id = $company->id;

        $moneyPayments = DB::table('money_payments')->where('company_id', $id)->pluck('id');
        $cashExpenses = DB::table('cash_expenses')->where('company_id', $id)->pluck('id');
        $contracts = DB::table('contracts')->where('company_id', $id)->pluck('id');
        $accounts = DB::table('financial_institution_accounts')->where('company_id', $id)->pluck('id');

        DB::table('outgoing_transfers')->whereIn('money_payment_id', $moneyPayments)->orWhereIn('cash_expense_id', $cashExpenses)->delete();
        DB::table('po_allocations')->whereIn('contract_id', $contracts)->delete();
        DB::table('cash_expense_contract')->whereIn('cash_expense_id', $cashExpenses)->orWhereIn('contract_id', $contracts)->delete();
        DB::table('settlement_allocations')->whereIn('money_payment_id', $moneyPayments)->orWhereIn('contract_id', $contracts)->delete();
        DB::table('account_interests')->whereIn('financial_institution_account_id', $accounts)->delete();
        DB::table('notifications')->where('notifiable_type', Company::class)->where('notifiable_id', $id)->delete();
        DB::table('media')->where('model_type', Company::class)->where('model_id', $id)->delete();

        Artisan::call('delete:all', ['company_id' => $id, '--force' => true]);

        $left = $this->tablesStillHolding($id);
        if ($left !== []) {
            throw new DemoStepFailed("Could not delete the old demo company #{$id}; rows are left in: ".implode(', ', $left));
        }

        DB::table('companies')->where('id', $id)->delete();
    }

    private function isTheDemoCompany(Company $company): bool
    {
        return ($company->name['en'] ?? null) === DemoCompanyBuilder::COMPANY_NAME;
    }

    /** delete:all keeps going after an error and still reports success: check it really did. */
    private function tablesStillHolding(int $companyId): array
    {
        $tables = collect(DB::select(
            'SELECT c.table_name AS name FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name WHERE c.table_schema = ? AND c.column_name = ? AND t.table_type = ?',
            [DB::getDatabaseName(), 'company_id', 'BASE TABLE']
        ))->pluck('name');

        return $tables->filter(fn ($table) => Schema::hasTable($table) && DB::table($table)->where('company_id', $companyId)->exists())->values()->all();
    }
}
