<?php

namespace App\Rules;

use App\Support\Invoices\InvoiceDueDate;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidInvoiceDateRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! InvoiceDueDate::isValidDate($value)) {
            $fail(__('Please enter a correct date.'));
        }
    }
}
