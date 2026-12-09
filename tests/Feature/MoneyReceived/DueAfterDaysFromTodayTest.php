<?php

namespace Tests\Feature\MoneyReceived;

use App\Models\AccountType;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\FinancialInstitution;
use App\Models\FinancialInstitutionAccount;
use App\Models\MoneyPayment;
use App\Models\MoneyReceived;
use App\Models\PayableCheque;
use App\Models\User;
use Carbon\Carbon;
use Database\Factories\PartnerFactory;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\Concerns\MakesBanks;
use Tests\TestCase;

/**
 * "Due After Days" on the cheques in safe and the payable cheques lists counts from today
 * to the due date, so it goes down every day. A cheque past its due date shows how many
 * days late it is, and a paid payable cheque shows "-".
 */
class DueAfterDaysFromTodayTest extends TestCase
{
    use MakesBanks;

    private Company $company;

    private FinancialInstitution $bank;

    private FinancialInstitutionAccount $account;

    private User $user;

    /** The Arabic test opens the /ar/ screens: the locale prefix is fixed while the app boots. */
    public function createApplication()
    {
        $locale = str_contains($this->name(), 'arabic') ? 'ar' : 'en';
        putenv('ROUTING_LOCALE='.$locale);
        $_ENV['ROUTING_LOCALE'] = $locale;
        $_SERVER['ROUTING_LOCALE'] = $locale;

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([
            LocaleSessionRedirect::class,
            LaravelLocalizationRedirectFilter::class,
            LaravelLocalizationViewPath::class,
        ]);

        // Afternoon on purpose: the time of day must not change the count.
        Carbon::setTestNow('2026-12-09 15:30:00');

        $this->company = $this->makeCompany();
        $this->bank = $this->bank($this->company);
        $this->account = $this->currentAccount($this->bank, 'EGP', ['account_number' => 'DUE-DAYS-'.uniqid()]);
        $this->user = $this->makeUser(['money_received.view', 'money_payment.view'], $this->company);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        putenv('ROUTING_LOCALE');
        unset($_ENV['ROUTING_LOCALE'], $_SERVER['ROUTING_LOCALE']);
        parent::tearDown();
    }

    public function test_cheques_in_safe_count_the_days_from_today(): void
    {
        $notDue = $this->receivedCheque(receivedOn: '2026-12-07', dueOn: '2027-01-01');
        $dueToday = $this->receivedCheque(receivedOn: '2026-12-01', dueOn: '2026-12-09');
        $late = $this->receivedCheque(receivedOn: '2026-11-20', dueOn: '2026-12-02');
        $oneDayLate = $this->receivedCheque(receivedOn: '2026-11-20', dueOn: '2026-12-08');

        $rows = $this->rows('view.money.receive', MoneyReceived::CHEQUE);

        $this->assertSame(23, $rows[$notDue], 'from today, not from the receiving date (that gave 25)');
        $this->assertSame(0, $rows[$dueToday]);
        $this->assertSame('Overdue by 7 days', $rows[$late]);
        $this->assertSame('Overdue by 1 day', $rows[$oneDayLate]);
    }

    public function test_payable_cheques_count_the_days_from_today_and_a_paid_one_shows_a_dash(): void
    {
        $notDue = $this->payableCheque(deliveredOn: '2026-12-07', dueOn: '2027-01-01');
        $late = $this->payableCheque(deliveredOn: '2026-11-20', dueOn: '2026-12-02');
        $paid = $this->payableCheque(deliveredOn: '2026-10-20', dueOn: '2026-11-01', status: PayableCheque::PAID);

        $rows = $this->rows('view.money.payment', MoneyPayment::PAYABLE_CHEQUE);

        $this->assertSame(23, $rows[$notDue], 'from today, not from the delivery date (that gave 25)');
        $this->assertSame('Overdue by 7 days', $rows[$late]);
        $this->assertSame('-', $rows[$paid]);
    }

    public function test_the_late_text_is_in_arabic_on_the_arabic_screen(): void
    {
        // The noun follows the number, as in formal Arabic: 1, 2, 3-10, 11-99, 100.
        $expected = [
            '2026-12-08' => 'متأخر يومًا واحدًا',
            '2026-12-07' => 'متأخر يومين',
            '2026-12-02' => 'متأخر 7 أيام',
            '2026-11-24' => 'متأخر 15 يومًا',
            '2026-08-31' => 'متأخر 100 يوم',
            '2026-08-11' => 'متأخر 120 يومًا',
        ];
        $received = [];
        foreach (array_keys($expected) as $dueOn) {
            $received[$dueOn] = $this->receivedCheque(receivedOn: '2026-01-01', dueOn: $dueOn);
        }
        $latePayable = $this->payableCheque(deliveredOn: '2026-11-20', dueOn: '2026-12-02');

        $this->assertStringStartsWith('/ar/', parse_url(route('view.money.receive', ['company' => $this->company->id]), PHP_URL_PATH));
        $rows = $this->rows('view.money.receive', MoneyReceived::CHEQUE);
        foreach ($expected as $dueOn => $text) {
            $this->assertSame($text, $rows[$received[$dueOn]], 'due on '.$dueOn);
        }
        $this->assertSame('متأخر 7 أيام', $this->rows('view.money.payment', MoneyPayment::PAYABLE_CHEQUE)[$latePayable]);
    }

    public function test_the_print_page_shows_a_dash_for_a_collected_cheque_and_counts_the_others(): void
    {
        $inSafe = $this->receivedCheque(receivedOn: '2026-12-07', dueOn: '2027-01-01');
        $collected = $this->receivedCheque(receivedOn: '2026-10-20', dueOn: '2026-11-01', status: Cheque::COLLECTED);
        $underCollection = $this->receivedCheque(receivedOn: '2026-11-20', dueOn: '2026-12-02', status: Cheque::UNDER_COLLECTION);
        $rejected = $this->receivedCheque(receivedOn: '2026-11-20', dueOn: '2026-12-02', status: Cheque::REJECTED);

        $this->assertSame('23', $this->printed($inSafe));
        $this->assertSame('-', $this->printed($collected), 'the money is in: nothing is late');
        $this->assertSame('Overdue by 7 days', $this->printed($underCollection));
        $this->assertSame('Overdue by 7 days', $this->printed($rejected));
    }

    /** The "Due After Days" line of the receipt's print page. */
    private function printed(int $moneyReceivedId): string
    {
        $value = null;
        $this->actingAs($this->user)
            ->get(route('print.money.receive', ['company' => $this->company->id, 'moneyReceived' => $moneyReceivedId]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$value) {
                $value = collect($page->toArray()['props']['record']['details'])->pluck('value', 'label')->get('Due After Days');
            });

        return (string) $value;
    }

    /** @return array<int, int|string> money row id => due_after_days shown on the list */
    private function rows(string $route, string $tab): array
    {
        $rows = [];
        $this->actingAs($this->user)
            ->get(route($route, ['company' => $this->company->id, 'active' => $tab]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($tab, &$rows) {
                foreach ($page->toArray()['props']['tabs'][$tab]['paginator']['data'] as $row) {
                    $rows[$row['id']] = $row['due_after_days'];
                }
            });

        return $rows;
    }

    private function receivedCheque(string $receivedOn, string $dueOn, string $status = Cheque::IN_SAFE): int
    {
        $customer = PartnerFactory::new()->forCompany($this->company)->customer()->create(['name' => 'Due Days Customer '.uniqid()]);

        $moneyReceived = MoneyReceived::create([
            'type' => MoneyReceived::CHEQUE,
            'money_type' => 'money-received',
            'partner_id' => $customer->id,
            'received_amount' => 1000,
            'amount_in_invoice_currency' => 1000,
            'currency' => 'EGP',
            'receiving_currency' => 'EGP',
            'receiving_date' => $receivedOn,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'exchange_rate' => 1,
        ]);

        $moneyReceived->cheque()->create([
            'status' => $status,
            'cheque_number' => 'DUE-DAYS-'.uniqid(),
            'drawee_bank_id' => $this->bank->bank_id,
            'due_date' => $dueOn,
            'company_id' => $this->company->id,
        ]);

        return $moneyReceived->id;
    }

    private function payableCheque(string $deliveredOn, string $dueOn, string $status = PayableCheque::PENDING): int
    {
        $supplier = PartnerFactory::new()->forCompany($this->company)->supplier()->create(['name' => 'Due Days Supplier '.uniqid()]);

        $moneyPayment = MoneyPayment::create([
            'type' => MoneyPayment::PAYABLE_CHEQUE,
            'money_type' => 'money-payment',
            'partner_id' => $supplier->id,
            'paid_amount' => 1000,
            'amount_in_invoice_currency' => 1000,
            'currency' => 'EGP',
            'payment_currency' => 'EGP',
            'delivery_date' => $deliveredOn,
            'company_id' => $this->company->id,
            'user_id' => $this->user->id,
            'exchange_rate' => 1,
        ]);

        $moneyPayment->payableCheque()->create([
            'status' => $status,
            'cheque_number' => 'DUE-DAYS-'.uniqid(),
            'delivery_bank_id' => $this->bank->id,
            'due_date' => $dueOn,
            'actual_payment_date' => $dueOn,
            'delivery_date' => $deliveredOn,
            'company_id' => $this->company->id,
            'account_type' => $this->accountTypeId(AccountType::CURRENT_ACCOUNT),
            'account_number' => $this->account->account_number,
        ]);

        return $moneyPayment->id;
    }
}
