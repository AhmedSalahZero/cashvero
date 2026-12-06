<?php

namespace Tests\Feature\BankStatements;

use App\Models\Company;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesBanks;
use Tests\Concerns\MakesOverdraftFacilities;
use Tests\TestCase;

/**
 * A new statement row gets a new id, never the id of a row deleted before it.
 *
 * A before-delete trigger parked the deleted id in temp_deleted_statements and the model gave it
 * to the next new row of the same company. The overdraft triggers order a day's rows by id while
 * the statement page orders them by time, so the new row was worked out before rows saved earlier
 * that day. Seen on the 2026-12-06 copy of the production data: company 148, clean overdraft 61,
 * rows 599 and 600 on 2026-11-01.
 */
class DeletedStatementIdTest extends TestCase
{
    use DatabaseTransactions;
    use MakesBanks;
    use MakesOverdraftFacilities;

    #[DataProvider('overdraftProvider')]
    public function test_a_row_saved_after_a_delete_gets_a_new_id(string $model): void
    {
        [, $statementsTable, $foreignKey, , $statementModel] = self::OVERDRAFTS[$model];
        $statementClass = 'App\\Models\\'.$statementModel;
        $company = $this->makeCompany();
        $facilityId = $this->makeOverdraft($model, $company, $this->bank($company)->id, '1999-01-01', '1999-12-31');
        $this->movement($model, $company->id, $facilityId, '1999-01-01', 0, 100000);
        $deleted = $this->movement($model, $company->id, $facilityId, '1999-01-05', 0, 1000);
        $later = $this->movement($model, $company->id, $facilityId, '1999-01-05', 0, 2000);

        $statementClass::find($deleted)->delete();
        $new = $statementClass::create([
            'company_id' => $company->id,
            $foreignKey => $facilityId,
            'money_received_id' => 0,
            'type' => 'payment',
            'date' => '1999-01-05',
            'limit' => 1000000,
            'debit' => 0,
            'credit' => 3000,
        ]);

        $this->assertNotSame($deleted, $new->id);
        $this->assertGreaterThan($later, $new->id, 'the new row comes after the rows already saved that day');
        $this->assertSame(0, DB::table($statementsTable)->where('id', $deleted)->count());
        $this->assertFalse(Schema::hasTable('temp_deleted_statements'));
    }
}
