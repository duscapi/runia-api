<?php

use App\Http\Middleware\AdminNetwork;
use App\Http\Middleware\AppCors;
use App\Http\Middleware\Housekeeping;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AppCors::class);
        // Behind Railway every request comes from its proxy: without this all phones would share one rate limit.
        if (filter_var(env('RUNIA_TRUST_PROXY', false), FILTER_VALIDATE_BOOLEAN)) $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->append([SecurityHeaders::class, AdminNetwork::class, Housekeeping::class]);
        // API only: there is no login page to redirect to.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['password', 'code', 'activation_key', 'signature']);
        // SQL text and bindings may contain hashes, keys or customer data.
        $exceptions->report(function (QueryException $e): void {
            Log::error('Database operation failed', ['sqlstate' => (string) $e->getCode()]);
        })->stop();
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => true);
        $exceptions->render(function (QueryException $e) {
            $code = (string) $e->getCode();
            if (in_array($code, ['23505', '23503', '23514', 'P0001'], true)) return response()->json(['message' => 'El registro ya existe o no es compatible con los datos actuales.'], 409);
            if (str_starts_with($code, '08') || in_array($code, ['55P03', '57014', '40001', '40P01'], true)) return response()->json(['message' => 'Base de datos ocupada o no disponible. Reintenta en unos segundos.'], 503, ['Retry-After' => '5']);
        });
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            if ($response->getStatusCode() === 500) $response = response()->json(['message' => 'Error interno del servidor. Revisa el registro de Laravel.'], 500);
            return SecurityHeaders::apply($request, $response);
        });
    })->create();
