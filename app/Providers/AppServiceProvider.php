<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Railway / Proxy deploy: บังคับ URL ที่ Laravel สร้างให้เป็น https เพื่อไม่ให้ Chrome ขึ้น Send anyway
        if (app()->environment('production') || str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // The customer's quotation link: per link and, against guessing, per address.
        foreach (['quote-view' => [30, 120], 'quote-answer' => [10, 30], 'quote-seen' => [10, 60]] as $name => [$link, $address]) {
            RateLimiter::for($name, fn ($request) => [
                Limit::perMinute($link)->by($name.hash('sha256', (string) $request->route('token'))),
                Limit::perMinute($address)->by($name.$request->ip()),
            ]);
        }

        if (class_exists(\SocialiteProviders\Manager\SocialiteWasCalled::class)
            && class_exists(\SocialiteProviders\Line\Provider::class)) {
            Event::listen(function (\SocialiteProviders\Manager\SocialiteWasCalled $event) {
                $event->extendSocialite('line', \SocialiteProviders\Line\Provider::class);
            });
        }
    }
}
