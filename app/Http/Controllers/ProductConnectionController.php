<?php
namespace App\Http\Controllers;
use App\Services\{AppSetup, LeaseSigner};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;
/** What the programmer of any product needs in order to connect it. Nothing here is secret. */
final class ProductConnectionController extends Controller
{
    public function show(string $id, LeaseSigner $signer): JsonResponse
    {
        $p = DB::table('catalog.products')->where('id', $id)->first();
        abort_unless($p, 404);
        try { $key = $signer->publicKey(); } catch (\RuntimeException) { $key = null; }
        $app = AppSetup::find($id);
        return response()->json(['kind' => $app ? 'app' : 'server', 'product' => $p->code, 'api_url' => rtrim((string) config('app.url'), '/'), 'public_key' => $key,
            'app' => $app, 'suggested_prefix' => AppSetup::prefix($p->code), 'activation_help' => $p->activation_help, 'public_downloads' => $p->public_downloads]);
    }
    public function app(Request $request, string $id, LeaseSigner $signer): JsonResponse
    {
        $request->merge(['prefix' => strtoupper(trim((string) $request->string('prefix')))]);
        $d = $request->validate(AppSetup::RULES);
        DB::transaction(fn () => AppSetup::save($id, $d, $request->user()->id));
        return $this->show($id, $signer);
    }
}
