<?php

use App\Models\CurrentAccountBankStatement;
use App\Models\LetterOfGuaranteeCashCoverStatement;
use App\Models\LetterOfGuaranteeIssuance;
use App\Models\LetterOfGuaranteeStatement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Company 148, 2026-11-27: Confirm on the cancellation of LG 109164 (id 837, NBE, 151,247.80
 * with a 30,249.56 cash cover, cancelled on 2026-11-24) was pressed twice, one second apart.
 * The second request wrote the cancellation again:
 *   - current account 390 (Attijariwafa 00010016652): refund 21117, a copy of 21116 (+30,249.56)
 *   - LG cash cover statement: 822, a copy of 821 (-30,249.56)
 *   - NBE LG facility statement: 915, a copy of 914 (+151,247.80 of room)
 *
 * The copies are deleted the way Back To Running deletes cancellation rows, so the balances
 * after them are worked out again. All three go together or none does: every check runs first.
 * If the data no longer looks like the 2026-12-09 copy of production, nothing changes and the
 * reason is logged as a warning and printed in the deploy output. deploy.sh runs migrations
 * with the site down and stops on an error, so this never throws on unexpected data.
 */
return new class extends Migration
{
    public int $companyId = 148;

    public int $lgId = 837;

    /** @var array<class-string<Model>, array{0: int, 1: int}> model => [original id, copy id] */
    public array $pairs = [
        CurrentAccountBankStatement::class => [21116, 21117],
        LetterOfGuaranteeCashCoverStatement::class => [821, 822],
        LetterOfGuaranteeStatement::class => [914, 915],
    ];

    /** Columns a copy may differ in: its own id, time, place in the chain and balances. */
    private const OWN_COLUMNS = ['id', 'full_date', 'created_at', 'updated_at', 'beginning_balance', 'end_balance'];

    public function up(): void
    {
        if ($reason = $this->whyNot()) {
            // Shown in the deploy output too: the copies stay and need a look by hand.
            $message = 'remove_duplicate_lg_837_cancellation skipped, nothing changed: '.$reason;
            Log::warning($message);
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                fwrite(STDERR, $message.PHP_EOL);
            }

            return;
        }

        DB::transaction(function () {
            foreach ($this->pairs as $model => [, $copyId]) {
                $model::deleteButTriggerChangeOnLastElement($model::withoutGlobalScopes()->whereKey($copyId)->get());
            }
        });
    }

    /** Nothing to undo: the copies were saved by mistake. */
    public function down(): void {}

    private function whyNot(): ?string
    {
        $lg = DB::table('letter_of_guarantee_issuances')->where('id', $this->lgId)->first();
        if (! $lg || (int) $lg->company_id !== $this->companyId || $lg->status !== LetterOfGuaranteeIssuance::CANCELLED) {
            return 'LG '.$this->lgId.' is missing or not a cancelled LG of company '.$this->companyId;
        }

        foreach ($this->pairs as $model => [$originalId, $copyId]) {
            $table = (new $model)->getTable();
            $original = DB::table($table)->where('id', $originalId)->first();
            $copy = DB::table($table)->where('id', $copyId)->first();
            if (! $original || ! $copy) {
                return "$table $originalId or $copyId is missing";
            }
            if ((int) $copy->company_id !== $this->companyId || (int) $copy->letter_of_guarantee_issuance_id !== $this->lgId) {
                return "$table $copyId is not a row of LG {$this->lgId}";
            }
            $differs = collect((array) $copy)->except(self::OWN_COLUMNS)
                ->filter(fn ($value, $column) => $value !== $original->{$column})
                ->keys();
            if ($differs->isNotEmpty()) {
                return "$table $copyId differs from $originalId in ".$differs->implode(', ');
            }
            // A third row of the same kind means the data moved on since the copy of production.
            $same = DB::table($table)->where('letter_of_guarantee_issuance_id', $this->lgId)
                ->where('date', $copy->date)->where('debit', $copy->debit)->where('credit', $copy->credit)->count();
            if ($same !== 2) {
                return "$table holds $same rows like $copyId";
            }
        }

        return null;
    }
};
