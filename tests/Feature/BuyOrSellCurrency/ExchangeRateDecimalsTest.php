<?php

namespace Tests\Feature\BuyOrSellCurrency;

use App\Models\BuyOrSellCurrency;
use Database\Factories\BranchFactory;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * * سعر الصرف في شراء و بيع العملات بيتحفظ بالـ 10 أرقام العشرية
 * * اللي الفورم بيبعتها (زي =1/13) ، من غير ما يتقص في السكة
 */
class ExchangeRateDecimalsTest extends TestCase
{
    public function test_the_full_exchange_rate_is_saved(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeUser(['create buy or sell currency', 'view buy or sell currency'], $company);
        $fromBranch = BranchFactory::new()->forCompany($company)->create(['name' => 'ZZ From Safe', 'currency' => 'EGP']);
        $toBranch = BranchFactory::new()->forCompany($company)->create(['name' => 'ZZ To Safe', 'currency' => 'USD']);
        $date = now()->subDay()->format('Y-m-d');

        // رصيد في خزنة البيع يكفي العملية
        DB::table('cash_in_safe_statements')->insert([
            'company_id' => $company->id, 'branch_id' => $fromBranch->id, 'currency' => 'EGP', 'exchange_rate' => 1,
            'is_debit' => 1, 'is_credit' => 0, 'date' => $date, 'full_date' => $date.' 00:00:00',
            'beginning_balance' => 0, 'debit' => 20000, 'credit' => 0, 'end_balance' => 20000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($user)->post(route('buy-or-sell-currencies.store', ['company' => $company->id]), [
            'type' => BuyOrSellCurrency::SAFE_TO_SAFE,
            'transaction_date' => $date,
            'currency_to_sell' => 'EGP',
            'currency_to_buy' => 'USD',
            'currency_to_sell_amount' => 13000,
            'exchange_rate' => 0.0769230769,
            'currency_to_buy_amount' => 1000,
            'from_branch_id' => $fromBranch->id,
            'to_branch_id' => $toBranch->id,
            'company_id' => $company->id,
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect();
        $saved = BuyOrSellCurrency::where('company_id', $company->id)->sole();
        $this->assertSame('0.0769230769', (string) $saved->exchange_rate);
        $this->assertEquals(1000, $saved->currency_to_buy_amount);
    }
}
