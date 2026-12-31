<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
/** Turns a product into an app: automatic trial, short keys and days without Internet. Used by the panel and runia:app. */
final class AppSetup
{
    public const RULES = ['prefix' => 'required|regex:/^[A-Z]{3,8}$/D', 'trial_days' => 'required|integer|between:1,90', 'offline_days' => 'required|integer|between:1,60', 'devices' => 'required|integer|between:1,100'];

    public static function prefix(string $code): string
    {
        return str_pad(strtoupper(substr(preg_replace('/[^a-z]/', '', $code), 0, 4)), 3, 'X');
    }
    public static function find(string $product): ?object
    {
        return DB::table('catalog.app_settings as a')->join('catalog.plan_versions as v', 'v.id', '=', 'a.trial_version_id')->where('a.product_id', $product)
            ->first(['a.key_prefix as prefix', 'a.trial_days', 'a.offline_days', 'v.max_installations as devices']);
    }
    /** A trial shows the whole product: every feature on and one of each amount. The owner adjusts it in the panel. */
    private static function everything(string $product): array
    {
        return DB::table('catalog.features')->where('product_id', $product)->pluck('kind', 'code')->map(fn ($kind) => $kind === 'limit' ? 1 : true)->all();
    }
    /** Safe to repeat: it only updates what changed. The caller owns the transaction. */
    public static function save(string $product, array $d, ?int $actor = null): void
    {
        $code = DB::table('catalog.products')->where('id', $product)->lockForUpdate()->value('code');
        abort_unless($code, 404);
        $isApp = DB::table('catalog.app_settings')->where('product_id', $product)->exists();
        // Apps only accept short keys and servers only long ones: switching would leave sold keys useless.
        abort_if(!$isApp && DB::table('licensing.license_summary')->where('product_id', $product)->where('status', '<>', 'revoked')->exists(), 409, 'Este producto ya vendió licencias para servidores. Crea otro producto para la app.');
        abort_if(!$isApp && DB::table('catalog.plans')->where('product_id', $product)->where('self_service', true)->where('status', 'active')->exists(), 409, 'Este producto tiene una cuenta gratis, que es para programas en servidor. Ciérrala antes o crea otro producto para la app.');
        abort_if(DB::table('catalog.app_settings')->where('key_prefix', $d['prefix'])->where('product_id', '<>', $product)->exists(), 409, "Otro producto ya usa claves que empiezan con {$d['prefix']}. Elige otras letras.");
        DB::table('catalog.plans')->insertOrIgnore(['id' => (string) Str::uuid(), 'product_id' => $product, 'code' => 'prueba', 'name' => 'Prueba gratis', 'deployment' => 'local']);
        $plan = DB::table('catalog.plans')->where(['product_id' => $product, 'code' => 'prueba', 'deployment' => 'local'])->value('id');
        $last = DB::table('catalog.plan_versions')->where('plan_id', $plan)->orderByDesc('version')->first();
        $version = $last?->id;
        // Published versions are immutable, so another number of devices is another version.
        if (!$last || $last->billing_cycle !== 'trial' || (int) $last->max_installations !== (int) $d['devices']) DB::table('catalog.plan_versions')->insert(['id' => $version = (string) Str::uuid(), 'plan_id' => $plan,
            'version' => ($last->version ?? 0) + 1, 'price_minor' => 0, 'currency' => 'PEN', 'billing_cycle' => 'trial', 'max_installations' => $d['devices'], 'entitlements' => $last->entitlements ?? json_encode((object) self::everything($product))]);
        DB::table('catalog.app_settings')->upsert([['product_id' => $product, 'key_prefix' => $d['prefix'], 'offline_days' => $d['offline_days'], 'trial_days' => $d['trial_days'], 'trial_version_id' => $version, 'marks_key' => bin2hex(random_bytes(32)), 'updated_at' => now()]],
            ['product_id'], ['key_prefix', 'offline_days', 'trial_days', 'trial_version_id', 'updated_at']);
        Audit::record('app.configured', $product, array_intersect_key($d, self::RULES) + ['code' => $code], $actor);
    }
}
