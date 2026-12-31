<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Set here and not in bootstrap/app.php, where neither .env nor the cached configuration can be read yet.
        if (config('runia.trust_proxy')) {
            TrustProxies::at('*');
            TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        }
        // Named and separate, so one kind of traffic never spends the quota of another.
        $ip = fn (Request $r, string $name, int $max) => Limit::perMinute($max)->by($name.':ip:'.$r->ip());
        $credential = fn (Request $r, string $name, int $max) => Limit::perMinute($max)->by($name.':credential:'.hash('sha256', (string) $r->bearerToken()));
        $owner = fn (Request $r, string $name, int $max) => Limit::perMinute($max)->by($name.':user:'.($r->user('web')?->id ?? $r->ip()));

        RateLimiter::for('runia-login', fn (Request $r) => [
            $ip($r, 'login', 20),
            Limit::perMinute(5)->by('login:account:'.hash('sha256', strtolower(is_string($r->input('email')) ? $r->input('email') : ''))),
        ]);
        RateLimiter::for('runia-admin', fn (Request $r) => $owner($r, 'admin', 300));
        RateLimiter::for('runia-refresh', fn (Request $r) => $owner($r, 'refresh', 10));
        // Password-confirmed actions: 5/min each (docs/VENTAS.md), so one does not block another.
        RateLimiter::for('runia-key', fn (Request $r) => $owner($r, 'key:'.($r->route()?->uri() ?? ''), 5));
        RateLimiter::for('runia-activate', fn (Request $r) => $ip($r, 'activate', 10));
        // Short keys: few guesses per address, on top of their 59 bits.
        RateLimiter::for('runia-app-start', fn (Request $r) => $ip($r, 'app-start', 10));
        // Each request asks the accounts service, and whole markets share one IP.
        RateLimiter::for('runia-app-account', fn (Request $r) => $ip($r, 'app-account', 40));
        RateLimiter::for('runia-app-check', fn (Request $r) => $ip($r, 'app-check', 120));
        // Free accounts opened from the product; config runia.signup_daily limits the total.
        RateLimiter::for('runia-signup', fn (Request $r) => [$ip($r, 'signup', 5), Limit::perDay(20)->by('signup-day:ip:'.$r->ip())]);
        RateLimiter::for('runia-account', fn (Request $r) => [$credential($r, 'account', 20), $ip($r, 'account', 600)]);
        RateLimiter::for('runia-download', fn (Request $r) => $ip($r, 'download', 10));
        // docs/INTEGRACION.md: 12/min per installation and 600/min per IP; devices 1200 and 3000.
        RateLimiter::for('runia-validate', fn (Request $r) => [$credential($r, 'validate', 12), $ip($r, 'validate', 600)]);
        RateLimiter::for('runia-device', fn (Request $r) => [$credential($r, 'device', 1200), $ip($r, 'device', 3000)]);
        RateLimiter::for('runia-health', fn (Request $r) => $ip($r, 'health', 60));
    }
}
