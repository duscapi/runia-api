<?php

namespace App\Http\Controllers;

use App\Services\LeaseSigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Database, signing key and scheduler. Never says which one failed: the reason is in the server log. */
final class HealthController extends Controller
{
    public const HEARTBEAT = 'runia:scheduler:heartbeat';

    public function __invoke(LeaseSigner $signer): JsonResponse
    {
        try {
            DB::selectOne('select 1');
            $signer->publicKey();
            $ok = config('runia.on_demand') || time() - (int) Cache::get(self::HEARTBEAT, 0) <= 180;
        } catch (\Throwable) {
            $ok = false;
        }
        return response()->json(['status' => $ok ? 'ok' : 'unavailable'], $ok ? 200 : 503);
    }
}
