<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects U+FFFD (the Unicode replacement character).
 *
 * A Windows-1252 file read as UTF-8 turns every Ñ into U+FFFD. The result
 * looks like a name in a list but silently breaks the Previous Payment
 * importer, which matches applicant and agent names by exact string.
 * (Card 404, 2026-12-02.)
 */
class NoBrokenCharacter implements ValidationRule
{
    public function __construct(private string $fieldLabel = 'Name') {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match('/\x{FFFD}/u', $value)) {
            $fail("{$this->fieldLabel} '{$value}' contains a broken character (U+FFFD). "
                . 'Re-save it as UTF-8; a lost Ñ should be typed as Ñ.');
        }
    }
}
