<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/**
 * The password rules in one line, for the forms where a new password is made (#6759). Made
 * from the same rule that checks it (AppServiceProvider), so the two can't drift apart.
 */
class PasswordHint
{
    public static function text(?Password $rule = null): string
    {
        $rules = ($rule ?? Password::defaults())->appliedRules();

        $needs = array_values(array_filter([
            match (true) {
                $rules['mixedCase'] => 'upper and lower case letters',
                $rules['letters'] => 'a letter',
                default => null,
            },
            $rules['numbers'] ? 'a number' : null,
            $rules['symbols'] ? 'a symbol' : null,
        ]));
        $last = array_pop($needs);

        return 'At least '.$rules['min'].' characters'
            .match (true) {
                $last === null => '',
                $needs === [] => ", with {$last}",
                default => ', with '.implode(', ', $needs)." and {$last}",
            }
        .'.'
        .($rules['uncompromised'] ? ' Passwords known from a leak are refused.' : '');
    }
}
