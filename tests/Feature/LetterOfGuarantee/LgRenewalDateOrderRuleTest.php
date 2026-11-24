<?php

namespace Tests\Feature\LetterOfGuarantee;

use App\Enums\LgTypes;
use App\Rules\LgRenewalDateOrderRule;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Renewal Date of an LG has to be strictly after its Issuance Date, and for an Advance Payment LG
 * that has an Activation Date, strictly after that too. Same day is refused, the same as the renewal
 * screen (StoreLgRenewalDateRequest) which asks for a date greater than the expiry.
 *
 * Only an Advance Payment LG keeps an Activation Date (see LetterOfGuaranteeIssuance::requiresActivation),
 * so a stale value posted with any other type must not be compared.
 *
 * Dates with a slash are read month/day/year, the way the model stores them
 * (LetterOfGuaranteeIssuance::setRenewalDateAttribute) and the way Laravel's `date` rule reads them.
 *
 * @see \App\Rules\LgRenewalDateOrderRule
 */
class LgRenewalDateOrderRuleTest extends TestCase
{
    private const ISSUANCE = '2026-01-10';

    private const ACTIVATION = '2026-04-10';

    private const ADVANCE = LgTypes::ADVANCED_PAYMENT_LGS;

    private const OTHER = LgTypes::BID_BOND;

    private function rule(mixed $lgType, mixed $issuance = self::ISSUANCE, mixed $activation = null): LgRenewalDateOrderRule
    {
        return new LgRenewalDateOrderRule($lgType, $issuance, $activation);
    }

    private function passes(mixed $lgType, mixed $renewal, mixed $issuance = self::ISSUANCE, mixed $activation = null): bool
    {
        return $this->rule($lgType, $issuance, $activation)->passes('renewal_date', $renewal);
    }

    private function messageFor(mixed $lgType, mixed $renewal, mixed $issuance = self::ISSUANCE, mixed $activation = null): string
    {
        $rule = $this->rule($lgType, $issuance, $activation);
        $rule->passes('renewal_date', $renewal);

        return $rule->message();
    }

    // ---------------------------------------------------------------
    // against the Issuance Date
    // ---------------------------------------------------------------

    #[DataProvider('issuanceProvider')]
    public function test_the_renewal_date_must_be_after_the_issuance_date(string $issuance, string $renewal, bool $expected, string $why): void
    {
        $this->assertSame($expected, $this->passes(self::OTHER, $renewal, $issuance), $why);
    }

    public static function issuanceProvider(): array
    {
        return [
            'a year after' => ['2026-01-10', '2027-01-10', true, 'An ordinary one-year LG.'],
            'the day after' => ['2026-01-10', '2026-01-11', true, 'The first day that counts as after.'],
            'the same day' => ['2026-01-10', '2026-01-10', false, 'A zero-length LG: same day is refused.'],
            'the day before' => ['2026-01-10', '2026-01-09', false, 'Expires before it is issued.'],
            'a year before' => ['2026-01-10', '2025-01-10', false, 'Plainly wrong.'],
            'across a month end' => ['2026-01-31', '2026-02-01', true, 'Month boundary.'],
            'across a year end' => ['2025-12-31', '2026-01-01', true, 'Year boundary.'],
            'same day at a month end' => ['2026-01-31', '2026-01-31', false, 'Month-end boundary, same day.'],
        ];
    }

    public function test_the_failure_names_the_issuance_date(): void
    {
        $this->assertSame(
            __('Renewal Date Must Be Greater Than Issuance Date'),
            $this->messageFor(self::OTHER, self::ISSUANCE)
        );
    }

    // ---------------------------------------------------------------
    // against the Activation Date (Advance Payment only)
    // ---------------------------------------------------------------

    #[DataProvider('activationProvider')]
    public function test_an_advance_payment_renewal_date_must_be_after_its_activation_date(string $renewal, bool $expected, string $why): void
    {
        $this->assertSame($expected, $this->passes(self::ADVANCE, $renewal, self::ISSUANCE, self::ACTIVATION), $why);
    }

    public static function activationProvider(): array
    {
        return [
            'a year after' => ['2027-04-10', true, 'Well after the activation.'],
            'the day after the activation' => ['2026-04-11', true, 'The first day that counts as after.'],
            'the activation day itself' => ['2026-04-10', false, 'The activation day does not count as after it.'],
            'the day before the activation' => ['2026-04-09', false, 'Between issuance and activation.'],
            'between issuance and activation' => ['2026-02-15', false, 'After issuance, but the LG was not live yet.'],
            'the issuance day itself' => ['2026-01-10', false, 'Not after either date.'],
            'before the issuance' => ['2025-12-01', false, 'Not after either date.'],
        ];
    }

    public function test_the_failure_names_the_activation_date_when_that_is_what_blocks_it(): void
    {
        $this->assertSame(
            __('Renewal Date Must Be Greater Than Activation Date'),
            $this->messageFor(self::ADVANCE, self::ACTIVATION, self::ISSUANCE, self::ACTIVATION)
        );
        $this->assertSame(
            __('Renewal Date Must Be Greater Than Activation Date'),
            $this->messageFor(self::ADVANCE, '2026-02-15', self::ISSUANCE, self::ACTIVATION)
        );
    }

    public function test_an_advance_payment_activated_on_its_issuance_date_is_compared_with_that_day(): void
    {
        $this->assertTrue($this->passes(self::ADVANCE, '2026-01-11', self::ISSUANCE, self::ISSUANCE));
        $this->assertFalse($this->passes(self::ADVANCE, '2026-01-10', self::ISSUANCE, self::ISSUANCE));
    }

    #[DataProvider('emptyActivationProvider')]
    public function test_an_advance_payment_without_an_activation_date_is_compared_with_the_issuance_date_only(mixed $activation): void
    {
        $this->assertTrue($this->passes(self::ADVANCE, '2026-01-11', self::ISSUANCE, $activation));
        $this->assertFalse($this->passes(self::ADVANCE, '2026-01-10', self::ISSUANCE, $activation));
        $this->assertSame(
            __('Renewal Date Must Be Greater Than Issuance Date'),
            $this->messageFor(self::ADVANCE, '2026-01-10', self::ISSUANCE, $activation)
        );
    }

    public static function emptyActivationProvider(): array
    {
        return [
            'null' => [null],
            'an empty string' => [''],
            'the "null" the forms send for an empty field' => ['null'],
        ];
    }

    #[DataProvider('otherTypesProvider')]
    public function test_any_other_type_ignores_a_stale_activation_date(string $lgType): void
    {
        // Renewal is after the issuance but before a leftover activation date: only an Advance Payment LG cares.
        $this->assertTrue($this->passes($lgType, '2026-02-15', self::ISSUANCE, self::ACTIVATION));
        // ...and the issuance date still binds it.
        $this->assertFalse($this->passes($lgType, self::ISSUANCE, self::ISSUANCE, self::ACTIVATION));
    }

    /**
     * Read from the enum's constants, not LgTypes::getAll(): a data provider runs before the app boots,
     * and getAll() translates its labels. A type added later is covered without touching this test.
     */
    public static function otherTypesProvider(): array
    {
        $types = array_values((new \ReflectionClass(LgTypes::class))->getConstants());

        return collect($types)
            ->reject(fn (string $type) => $type === LgTypes::ADVANCED_PAYMENT_LGS)
            ->mapWithKeys(fn (string $type) => [$type => [$type]])
            ->all();
    }

    public function test_an_unknown_or_missing_type_is_treated_as_any_other_type(): void
    {
        $this->assertTrue($this->passes(null, '2026-02-15', self::ISSUANCE, self::ACTIVATION));
        $this->assertTrue($this->passes(['advanced-payment-lgs'], '2026-02-15', self::ISSUANCE, self::ACTIVATION));
    }

    public function test_both_failures_are_translated_into_arabic(): void
    {
        app()->setLocale('ar');

        $this->assertSame('يجب أن يكون تاريخ التجديد بعد تاريخ الإصدار', $this->messageFor(self::OTHER, self::ISSUANCE));
        $this->assertSame(
            'يجب أن يكون تاريخ التجديد بعد تاريخ التفعيل',
            $this->messageFor(self::ADVANCE, self::ACTIVATION, self::ISSUANCE, self::ACTIVATION)
        );
    }

    // ---------------------------------------------------------------
    // reading the dates
    // ---------------------------------------------------------------

    public function test_slash_dates_are_read_month_day_year_like_the_model_stores_them(): void
    {
        // Read month/day/year: renewal is 1 March, issuance is 10 January -> after. Read day/month/year it
        // would be 3 January against 1 October, which is before.
        $this->assertTrue($this->passes(self::OTHER, '03/01/2026', '01/10/2026'));
        $this->assertFalse($this->passes(self::OTHER, '01/10/2026', '03/01/2026'));
    }

    /**
     * 20250101 as a number (a JSON body, or an Excel cell typed as a number) is a date to Laravel's `date`
     * rule, which reads the digits. This rule has to read it the same way, not skip it.
     */
    public function test_a_number_that_the_date_rule_accepts_is_read_as_the_same_digits_as_text(): void
    {
        $this->assertFalse($this->passes(self::OTHER, 20250101, '2026-03-01'), 'numeric renewal date, before the issuance');
        $this->assertTrue($this->passes(self::OTHER, 20270101, '2026-03-01'), 'numeric renewal date, after the issuance');
        $this->assertFalse($this->passes(self::OTHER, 20250101.0, '2026-03-01'), 'the same number as a float');
        $this->assertFalse($this->passes(self::OTHER, '2026-03-02', 20260401), 'numeric issuance date');
        $this->assertFalse($this->passes(self::ADVANCE, '2026-05-01', '2026-01-10', 20260601), 'numeric activation date');
    }

    public function test_the_number_reaches_the_rule_through_the_validator_the_way_a_json_body_sends_it(): void
    {
        $validator = Validator::make(
            ['renewal_date' => 20250101],
            ['renewal_date' => ['bail', 'required', 'date', new LgRenewalDateOrderRule(self::OTHER, '2026-03-01', null)]]
        );

        $this->assertTrue($validator->fails());
        $this->assertSame([__('Renewal Date Must Be Greater Than Issuance Date')], $validator->errors()->get('renewal_date'));
    }

    public function test_the_two_date_formats_compare_with_each_other(): void
    {
        $this->assertTrue($this->passes(self::OTHER, '2026-03-01', '01/10/2026'));
        $this->assertFalse($this->passes(self::OTHER, '01/10/2026', '2026-01-10'));
    }

    public function test_a_date_with_a_time_part_is_compared_by_day(): void
    {
        $this->assertFalse($this->passes(self::OTHER, '2026-01-10 18:00:00', '2026-01-10'));
        $this->assertTrue($this->passes(self::OTHER, '2026-01-11 00:00:00', '2026-01-10'));
    }

    // ---------------------------------------------------------------
    // what is not this rule's job
    // ---------------------------------------------------------------

    #[DataProvider('unreadableProvider')]
    public function test_a_date_it_cannot_read_is_left_to_the_other_rules_and_never_throws(mixed $renewal, mixed $issuance, mixed $activation): void
    {
        $this->assertTrue($this->passes(self::ADVANCE, $renewal, $issuance, $activation));
    }

    public static function unreadableProvider(): array
    {
        return [
            'text as the renewal date' => ['not-a-date', self::ISSUANCE, null],
            'a day that does not exist as the renewal date' => ['31/12/2026', self::ISSUANCE, null],
            'an array as the renewal date' => [['2026-02-01'], self::ISSUANCE, null],
            'no issuance date' => ['2026-02-01', null, null],
            'an empty issuance date' => ['2026-02-01', '', null],
            'text as the issuance date' => ['2026-02-01', 'not-a-date', null],
            'an array as the issuance date' => ['2026-02-01', ['2026-01-01'], null],
            'text as the activation date' => ['2026-02-01', self::ISSUANCE, 'not-a-date'],
            'an array as the activation date' => ['2026-02-01', self::ISSUANCE, ['2026-01-01']],
        ];
    }

    public function test_it_works_inside_the_validator_the_way_the_request_uses_it(): void
    {
        $rules = fn (?string $type, ?string $activation) => [
            'renewal_date' => ['bail', 'required', 'date', new LgRenewalDateOrderRule($type, self::ISSUANCE, $activation)],
        ];

        $this->assertTrue(Validator::make(['renewal_date' => self::ISSUANCE], $rules(self::OTHER, null))->fails());
        $this->assertFalse(Validator::make(['renewal_date' => '2026-01-11'], $rules(self::OTHER, null))->fails());

        $missing = Validator::make([], $rules(self::OTHER, null));
        $this->assertTrue($missing->fails());
        $this->assertSame(['renewal_date'], array_keys($missing->errors()->toArray()));
        $this->assertSame(1, count($missing->errors()->get('renewal_date')), 'Only the "required" message, not a second one from this rule.');

        $notADate = Validator::make(['renewal_date' => 'not-a-date'], $rules(self::OTHER, null));
        $this->assertTrue($notADate->fails());
        $this->assertSame(1, count($notADate->errors()->get('renewal_date')), 'Only the "date" message.');
    }

    /**
     * 30 February fails Laravel's `date` rule, but Carbon rolls it over to 2 March, which is before the
     * issuance date below. Without `bail` the field would get two messages for one mistake.
     */
    public function test_an_impossible_day_gets_one_message_not_two(): void
    {
        $validator = Validator::make(
            ['renewal_date' => '2026-02-30'],
            ['renewal_date' => ['bail', 'required', 'date', new LgRenewalDateOrderRule(self::OTHER, '2026-03-10', null)]]
        );

        $this->assertTrue($validator->fails());
        $this->assertSame(1, count($validator->errors()->get('renewal_date')));
    }
}
