<?php
namespace App\Http\Controllers;
use App\Services\AppReleases;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
/** Public downloads of the apps published in the panel (docs/INTEGRACION-APPS.md). */
class AppReleaseController extends Controller
{
    private const PRODUCT = 'required|regex:/^[a-z][a-z0-9_-]*$/D|max:60';
    public function __construct(private AppReleases $releases) {}

    public function index(Request $request): JsonResponse
    {
        $d = $request->validate(['product' => self::PRODUCT]);
        $latest = $history = [];
        foreach ($this->releases->all($d['product']) as $row) {
            $item = ['version' => $row->version, 'platform' => $row->platform, 'notes' => (string) $row->notes, 'published_at' => \Carbon\CarbonImmutable::parse($row->created_at)->toIso8601String()];
            $latest[$row->platform] ??= $item + ['size_bytes' => (int) $row->size_bytes, 'sha256' => $row->sha256,
                'url' => rtrim((string) config('app.url'), '/').'/api/v1/app/download?'.http_build_query(['product' => $d['product'], 'platform' => $row->platform])];
            if (count($history) < 12) $history[] = $item;
        }
        return response()->json(['latest' => (object) $latest, 'history' => $history])->header('Cache-Control', 'no-store');
    }

    public function download(Request $request): BinaryFileResponse
    {
        $d = $request->validate(['product' => self::PRODUCT, 'platform' => 'required|in:'.implode(',', array_keys(AppReleases::TYPES))]);
        $row = $this->releases->latest($d['product'], $d['platform']);
        abort_unless($row, 404, 'Todavía no hay una versión para descargar.');
        [$extension, $type] = AppReleases::TYPES[$row->platform];
        $name = Str::slug($row->name).'-'.preg_replace('/[^A-Za-z0-9.]+/', '-', $row->version).'.'.$extension;
        return response()->download($row->path, $name, ['Content-Type' => $type, 'X-Accel-Buffering' => 'no']);
    }
}
