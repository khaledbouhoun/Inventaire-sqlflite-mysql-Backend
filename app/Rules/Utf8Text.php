<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A string that is valid UTF-8 and fits the column, measured in BYTES
 * (MySQL TEXT = 65,535 bytes; an "é" takes 2, an "œ" 2, an emoji 4).
 *
 * Invalid bytes are refused with 422 instead of being "repaired"
 * (no utf8_encode / iconv //IGNORE): repairing would silently change the
 * text. Too-long values are refused instead of being truncated.
 */
class Utf8Text implements ValidationRule
{
    public const TEXT_MAX_BYTES = 65535;

    public function __construct(private int $maxBytes = self::TEXT_MAX_BYTES)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }
        if (!is_string($value)) {
            $fail("The {$attribute} field must be a string.");
            return;
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            $fail("The {$attribute} field contains characters that are not valid UTF-8. Send the text encoded in UTF-8.");
            return;
        }
        if (strlen($value) > $this->maxBytes) {
            $fail("The {$attribute} field is too long (" . strlen($value) . " bytes, maximum {$this->maxBytes}). Nothing was saved.");
        }
    }
}
