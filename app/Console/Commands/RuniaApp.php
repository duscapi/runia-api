<?php
namespace App\Console\Commands;
use App\Services\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
/** Registers a phone app and its free trial. Safe to repeat: it only updates what changed. */
final class RuniaApp extends Command
{
    protected $signature = 'runia:app {code} {name} {--prefix= : Start of its keys, such as CAJA} {--trial-days=15} {--offline-days=15} {--devices=2 : Phones allowed during the trial}';
    protected $description = 'Register a phone app with self-service trial and short keys';
    public function handle(): int
    {
        $d = ['code' => strtolower($this->argument('code')), 'name' => trim($this->argument('name')), 'trial_days' => $this->option('trial-days'), 'offline_days' => $this->option('offline-days'), 'devices' => $this->option('devices')];
        $d['prefix'] = strtoupper($this->option('prefix') ?: substr(preg_replace('/[^a-z]/', '', $d['code']), 0, 4));
        $v = Validator::make($d, ['code' => 'required|regex:/^[a-z][a-z0-9_-]*$/D|max:60', 'name' => 'required|max:150', 'prefix' => 'required|regex:/^[A-Z]{3,8}$/D',
            'trial_days' => 'required|integer|between:1,90', 'offline_days' => 'required|integer|between:1,60', 'devices' => 'required|integer|between:1,100']);
        if ($v->fails()) { $this->error(implode(' ', $v->errors()->all())); return self::FAILURE; }
        DB::transaction(function () use ($d) {
            DB::table('catalog.products')->insertOrIgnore(['id' => (string) Str::uuid(), 'code' => $d['code'], 'name' => $d['name']]);
            $product = DB::table('catalog.products')->where('code', $d['code'])->lockForUpdate()->value('id');
            DB::table('catalog.plans')->insertOrIgnore(['id' => (string) Str::uuid(), 'product_id' => $product, 'code' => 'prueba', 'name' => 'Prueba gratis', 'deployment' => 'local']);
            $plan = DB::table('catalog.plans')->where(['product_id' => $product, 'code' => 'prueba', 'deployment' => 'local'])->value('id');
            $last = DB::table('catalog.plan_versions')->where('plan_id', $plan)->orderByDesc('version')->first();
            $version = $last?->id;
            // Published versions are immutable, so another number of phones is another version.
            if (!$last || (int) $last->max_installations !== (int) $d['devices']) DB::table('catalog.plan_versions')->insert(['id' => $version = (string) Str::uuid(), 'plan_id' => $plan,
                'version' => ($last->version ?? 0) + 1, 'price_minor' => 0, 'currency' => 'PEN', 'billing_cycle' => 'trial', 'max_installations' => $d['devices']]);
            DB::table('catalog.app_settings')->upsert([['product_id' => $product, 'key_prefix' => $d['prefix'], 'offline_days' => $d['offline_days'], 'trial_days' => $d['trial_days'], 'trial_version_id' => $version, 'marks_key' => bin2hex(random_bytes(32)), 'updated_at' => now()]],
                ['product_id'], ['key_prefix', 'offline_days', 'trial_days', 'trial_version_id', 'updated_at']);
            Audit::record('app.configured', $product, array_diff_key($d, ['name' => 1]));
        });
        $this->info("{$d['name']}: prueba de {$d['trial_days']} días, {$d['devices']} equipos, {$d['offline_days']} días sin Internet. Claves {$d['prefix']}-XXXX-XXXX-XXXX.");
        $this->line('Falta crear sus planes de pago (mensual, anual) en el panel, modalidad Local.');
        return self::SUCCESS;
    }
}
