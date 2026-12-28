<?php

namespace App\Http\Middleware;

use Closure;
use App\Services\OwnerSecurity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class OwnerOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $owner = $request->user('web');
        abort_unless($owner?->is_owner, 403, 'Acceso exclusivo del propietario.');

        $started = $request->session()->get('runia.authenticated_at');
        // Polling the notification badge must not extend human inactivity.
        $lastActivity = $request->session()->get('runia.last_activity_at', $started);
        $idleSeconds = max(1, (int) config('session.lifetime')) * 60;
        $fingerprint = $request->session()->get('runia.password_fingerprint');
        $sid=$request->session()->get('runia.owner_session');
        if (!is_string($sid)||!OwnerSecurity::active($owner->id,$sid)
            || ($request->session()->get('runia.mfa_verified')!==true && (app()->environment('production') || OwnerSecurity::mfa($owner->id)!==null))
            || !is_int($started) || $started > time()
            || time() - $started >= config('runia.owner_session_seconds')
            || !is_int($lastActivity) || $lastActivity > time() || time() - $lastActivity >= $idleSeconds
            || !is_string($fingerprint)
            || !hash_equals(hash('sha256', $owner->password), $fingerprint)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return response()->json(['message' => 'Sesión vencida. Inicia sesión nuevamente.'], 401)
                ->header('Cache-Control', 'no-store');
        }

        if (!$request->is('api/v1/admin/notifications/summary')) {
            $request->session()->put('runia.last_activity_at', time());
            OwnerSecurity::query($owner->id)->where('id',$sid)->whereNull('revoked_at')->update(['last_seen_at'=>now()]);
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
