<?php

namespace App\Providers;

use App\Services\Pr0verterYoutubeDl;
use App\Support\ClientNetwork;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('pr0verter-yt-dlp', function () {
            return (new Pr0verterYoutubeDl)
                ->setBinPath(config('converter.binaries.yt-dlp'))
                ->setTimeout(config('converter.download.timeout'))
                ->setConfigLocation(config('converter.download.yt_dlp_config'));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('viewPulse', function (User $user) {
            return $user->isAdmin();
        });

        Gate::define('admin', function (User $user) {
            return $user->isAdmin();
        });

        // Every conversion takes a worker for minutes and up to 2 GB of disk.
        RateLimiter::for('converter-start', function (Request $request) {
            return [
                Limit::perMinute(10)->by('minute|' . ClientNetwork::key($request)),
                Limit::perHour(60)->by('hour|' . ClientNetwork::key($request)),
            ];
        });

        RateLimiter::for('converter-preview', function (Request $request) {
            return [
                Limit::perMinute(6)->by('preview-minute|' . ClientNetwork::key($request)),
                Limit::perHour(40)->by('preview-hour|' . ClientNetwork::key($request)),
            ];
        });

        RateLimiter::for('login', function (Request $request) {
            return [
                Limit::perMinute(5)->by(mb_strtolower((string) $request->input('email')) . '|' . ClientNetwork::key($request)),
                Limit::perMinute(20)->by('ip|' . ClientNetwork::key($request)),
            ];
        });

        RateLimiter::for('weekly-report-render', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->user()?->id);
        });

        RateLimiter::for('monthly-report-render', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->user()?->id);
        });
    }
}
