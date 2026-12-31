<?php

declare(strict_types=1);

use App\Models\SourceRedirect;
use Illuminate\Support\Str;

it('shows the real host and waits for a click', function (string $url, string $host): void {
    $id = (string) Str::uuid();
    SourceRedirect::create(['conversion_id' => $id, 'url' => $url]);

    visit(route('conversions.download', $id))
        ->assertSee('Du verlässt pr0verter')
        ->assertSeeIn('#source-host', $host)
        ->assertAttributeContains('#source-link', 'href', 'https://' . $host . '/')
        ->assertAttributeContains('#source-link', 'rel', 'noreferrer')
        ->assertPathIs('/conversions/download/' . $id);
})->with([
    'plain' => ['https://example.com/watch?v=abc', 'example.com'],
    // Cyrillic "а", looks like paypal.com.
    'lookalike' => ['https://pаypal.com/login', 'xn--pypal-4ve.com'],
]);
