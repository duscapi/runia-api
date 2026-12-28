<?php

namespace App\Http\Middleware;

use App\Services\NotificationCenter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Without a scheduler (RUNIA_ON_DEMAND) the periodic work rides on real requests,
 * at most once a minute and after the answer is sent. An idle server then sends
 * nothing to the database and the host may put it to sleep.
 */
final class Housekeeping
{
    public function handle(Request $request, Closure $next)
    {
        // The owner must see alerts that became due while the server slept.
        if ($request->is('api/v1/admin/notifications/summary')) $this->run();
        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        // Health checks and rejected scans must not cost database work.
        if ($response->getStatusCode() < 400 && $request->is('api/v1/admin/*', 'api/v1/app/*', 'api/v1/licensing/*')) $this->run();
    }

    private function run(): void
    {
        if (!config('runia.on_demand')) return;
        try {
            if (!Cache::add('runia:housekeeping', 1, 60)) return;
            app(NotificationCenter::class)->sync();
            self::pruneNonces();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function pruneNonces(): void
    {
        foreach (['licensing.request_nonces', 'licensing.activation_nonces'] as $table) DB::table($table)->where('expires_at', '<', now())->delete();
    }
}
