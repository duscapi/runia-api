<?php
namespace App\Http\Controllers;
use App\Services\AppLicenses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class AppLicensingController extends Controller
{
    private const PATH = '/api/v1/app/';
    public function __construct(private AppLicenses $licenses) {}
    private function data(Request $request, array $extra): array
    {
        return $request->validate(['product' => 'required|regex:/^[a-z][a-z0-9_-]*$/D|max:60', 'client_id' => 'required|uuid', 'public_key' => 'required|string|size:43',
            'device' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'], 'timestamp' => 'required|integer', 'signature' => 'required|string|size:86'] + $extra);
    }
    private function identity(): array { return ['email' => 'nullable|email|max:254', 'business' => 'nullable|uuid', 'label' => 'nullable|string|max:150']; }
    private function reply(array $lease): JsonResponse { return response()->json($lease)->header('Cache-Control', 'no-store'); }

    /** What is on sale, exactly as published in the panel. Public: it holds no customer data. */
    public function plans(Request $request): JsonResponse
    {
        $d = $request->validate(['product' => 'required|regex:/^[a-z][a-z0-9_-]*$/D|max:60']);
        return response()->json(['plans' => $this->licenses->plans($d['product'])])->header('Cache-Control', 'no-store');
    }

    public function trial(Request $request): JsonResponse
    {
        $d = $this->data($request, $this->identity() + ['name' => 'required|string|max:150', 'used_seconds' => 'nullable|integer|min:0']);
        AppLicenses::prove(self::PATH.'trial', $d, hash('sha256', implode("\n", [$d['email'] ?? '', $d['business'] ?? '', $d['name']])));
        return $this->reply(DB::transaction(fn () => $this->licenses->trial($d)));
    }
    public function activate(Request $request): JsonResponse
    {
        $d = $this->data($request, $this->identity() + ['key' => 'required|string|max:40']);
        AppLicenses::prove(self::PATH.'activate', $d, hash('sha256', implode("\n", [$d['email'] ?? '', $d['business'] ?? '', $d['key']])));
        return $this->reply(DB::transaction(fn () => $this->licenses->activate($d)));
    }
    public function check(Request $request): JsonResponse
    {
        $d = $this->data($request, ['installation_id' => 'required|uuid']);
        AppLicenses::prove(self::PATH.'check', $d, strtolower($d['installation_id']));
        return $this->reply($this->licenses->check($d));
    }
}
