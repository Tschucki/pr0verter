<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\UrlGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An address the server may download from.
 */
final class PublicUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $reason = app(UrlGuard::class)->check((string) $value);

        if ($reason !== null) {
            $fail($reason);
        }
    }
}
