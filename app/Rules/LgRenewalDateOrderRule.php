<?php

namespace App\Rules;

use App\Enums\LgTypes;
use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Validation\Rule;

/**
 * The Renewal Date (the LG's expiry) has to be strictly after the date the LG starts.
 *
 *   Issuance Date   — always. Same day is refused, like the renewal screen
 *                     (StoreLgRenewalDateRequest) which asks for a date greater than the expiry.
 *   Activation Date — only for an Advance Payment LG that has one. Its cash cover, fees and
 *                     commission run from the activation, so an LG cannot expire on or before
 *                     it. Any other type keeps no Activation Date (LetterOfGuaranteeIssuance::
 *                     requiresActivation), so a stale value posted with one must not be compared.
 *
 * The rule says nothing about a date it cannot read: the field's own rules ('required', 'date')
 * report that, and a second message on the same field would only repeat it. Its message is only
 * ever about the order.
 *
 * ⚠️ Dates with a slash are read month/day/year, the way the model stores them
 * (setIssuanceDateAttribute / setRenewalDateAttribute / setActivationDateAttribute) and the way
 * Laravel's `date` rule reads them. LgIssuanceDateMatchesCategoryRule reads the same text day/month/year
 * through HDate, so it would compare 10/01/2026 as 10 January while it is saved as 1 October. The
 * forms post Y-m-d, which both agree on.
 *
 * Not an ImplicitRule: an empty Renewal Date is refused by 'required', not by this rule.
 */
class LgRenewalDateOrderRule implements Rule
{
    private string $failure = '';

    public function __construct(
        private mixed $lgType,
        private mixed $issuanceDate,
        private mixed $activationDate,
    ) {}

    /**
     * @param  string  $attribute
     * @param  mixed  $value
     */
    public function passes($attribute, $value): bool
    {
        $renewalDate = $this->asDate($value);

        if ($renewalDate === null) {
            return true;
        }

        $activationDate = $this->lgType === LgTypes::ADVANCED_PAYMENT_LGS
            ? $this->asDate($this->activationDate)
            : null;

        if ($activationDate !== null && $renewalDate <= $activationDate) {
            $this->failure = __('Renewal Date Must Be Greater Than Activation Date');

            return false;
        }

        $issuanceDate = $this->asDate($this->issuanceDate);

        if ($issuanceDate !== null && $renewalDate <= $issuanceDate) {
            $this->failure = __('Renewal Date Must Be Greater Than Issuance Date');

            return false;
        }

        return true;
    }

    public function message(): string
    {
        return $this->failure;
    }

    /**
     * A day as Y-m-d, so two dates compare as plain strings. Null for anything that is not a
     * readable date: empty, the form's "null", an array posted in place of a value, or text.
     *
     * Carbon::make() already returns null for an empty string, an array or an object, and throws
     * InvalidFormatException for text it cannot read (the form's "null" included), so there is no
     * separate check for those here. Mutation-checked: each such guard could be removed with every
     * test still passing.
     *
     * A number is the exception. Laravel's `date` rule accepts 20250101 as a date (it reads the digits),
     * and a JSON body or an Excel cell typed as a number arrives as an int or float, which Carbon::make()
     * ignores. It is read as the text of its digits so the order is still checked.
     */
    private function asDate(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        try {
            return Carbon::make($value)?->format('Y-m-d');
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
