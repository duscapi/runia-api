<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/** Deny public administrative access in production until a private network is configured. */
final class AdminNetwork
{
    public static function validCidrs(array $entries): bool
    {
        if ($entries===[]) return false;
        foreach ($entries as $entry) {
            if (!is_string($entry)) return false;
            $parts=explode('/',$entry);
            if (count($parts)>2 || !filter_var($parts[0],FILTER_VALIDATE_IP)) return false;
            if (isset($parts[1])) {
                $max=str_contains($parts[0],':')?128:32;
                if (!ctype_digit($parts[1]) || (int)$parts[1]<1 || (int)$parts[1]>$max) return false;
            }
        }
        return true;
    }
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/v1/admin','api/v1/admin/*','sanctum/csrf-cookie')) {
            $entries=config('runia.admin_cidrs',[]);
            if (app()->environment('production') || $entries!==[]) {
                abort_unless(is_array($entries) && self::validCidrs($entries) && $request->ip() && IpUtils::checkIp($request->ip(),$entries),403,'Acceso administrativo restringido.');
            }
        }
        return $next($request);
    }
}
