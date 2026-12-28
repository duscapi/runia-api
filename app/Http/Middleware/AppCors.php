<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
/** The web version of an app lives on another domain. Only its public, signed and cookieless routes are opened. */
final class AppCors
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->is('api/v1/app/*')) return $next($request);
        $response = $request->isMethod('OPTIONS') ? response('', 204) : $next($request);
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Accept');
        $response->headers->set('Access-Control-Max-Age', '86400');
        return $response;
    }
}
