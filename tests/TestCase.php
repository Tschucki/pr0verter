<?php

declare(strict_types=1);

namespace Tests;

use App\Services\MediaGuard;
use App\Services\UrlGuard;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Most tests work with hollow fake files and example URLs. The guards
        // themselves are tested with real media files and real addresses in
        // tests/Feature/Security, which swap the real classes back in.
        $this->app->instance(MediaGuard::class, new class extends MediaGuard
        {
            public function isAllowedMedia(string $path): bool
            {
                return true;
            }
        });

        $this->app->instance(UrlGuard::class, new UrlGuard(
            static fn (string $host): array => ['93.184.215.14'],
        ));
    }
}
