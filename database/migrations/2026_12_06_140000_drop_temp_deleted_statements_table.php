<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The statement tables no longer hand a deleted row's id to the next new row.
 *
 * A before-delete trigger parked the deleted id here and the model's creating hook gave it to the
 * next row of the same company and table. Ids are shared by all companies, so a parked id could
 * already be taken (duplicate key on the next save), and the overdraft triggers order a day's rows
 * by id, so a recreated row could land in the wrong place among that day's rows.
 *
 * The triggers that still write here are replaced first (run:sql), or every delete would fail
 * once the table is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->triggersStillWriting()) {
            Artisan::call('run:sql');
        }

        // A trigger the files do not drop would make every delete on its statement table fail once
        // the table is gone; stop here instead and keep the migration pending.
        if ($this->triggersStillWriting()) {
            throw new RuntimeException('A trigger still writes to temp_deleted_statements; the table was not dropped.');
        }

        Schema::dropIfExists('temp_deleted_statements');
    }

    private function triggersStillWriting(): bool
    {
        return DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->where('ACTION_STATEMENT', 'like', '%temp_deleted_statements%')
            ->exists();
    }

    public function down(): void
    {
        Schema::create('temp_deleted_statements', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->string('table_name');
            $table->unsignedBigInteger('deleted_id');
            $table->timestamps();
        });
    }
};
