<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
final class SecurityHeaders
{
    public static function apply(Request $request, Response $response): Response
    {
        $response->headers->set('X-Content-Type-Options','nosniff');
        $response->headers->set('X-Frame-Options','DENY');
        $response->headers->set('Referrer-Policy','no-referrer');
        $response->headers->set('Permissions-Policy','camera=(), microphone=(), geolocation=()');
        if ($request->is('api','api/*','sanctum/csrf-cookie')) {
            $response->headers->set('Cache-Control','no-store, private');
        }
        if (app()->environment('production') && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security','max-age=31536000');
        }
        return $response;
    }
    public function handle(Request $request, Closure $next): Response { return self::apply($request,$next($request)); }
}
