<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\MediaGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Accepts only real video or audio files in an allowed container format. The
 * content decides, not the file name or the MIME type the browser sent.
 */
class VideoRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail('Die Datei konnte nicht hochgeladen werden.');

            return;
        }

        if (! app(MediaGuard::class)->isAllowedMedia($value->getRealPath() ?: $value->getPathname())) {
            $fail('Die Datei muss ein Video oder eine Audiodatei sein.');
        }
    }
}
