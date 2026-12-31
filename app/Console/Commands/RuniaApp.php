<?php
namespace App\Console\Commands;
use App\Services\AppSetup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
/** Registers a phone app and its free trial. Safe to repeat: it only updates what changed. */
final class RuniaApp extends Command
{
    protected $signature = 'runia:app {code} {name} {--prefix= : Start of its keys, such as CAJA} {--trial-days=15} {--offline-days=15} {--devices=2 : Phones allowed during the trial}';
    protected $description = 'Register a phone app with self-service trial and short keys';
    public function handle(): int
    {
        $d = ['code' => strtolower($this->argument('code')), 'name' => trim($this->argument('name')), 'trial_days' => $this->option('trial-days'), 'offline_days' => $this->option('offline-days'), 'devices' => $this->option('devices')];
        $d['prefix'] = strtoupper($this->option('prefix') ?: AppSetup::prefix($d['code']));
        $v = Validator::make($d, ['code' => 'required|regex:/^[a-z][a-z0-9_-]*$/D|max:60', 'name' => 'required|max:150'] + AppSetup::RULES);
        if ($v->fails()) { $this->error(implode(' ', $v->errors()->all())); return self::FAILURE; }
        try {
            DB::transaction(function () use ($d) {
                DB::table('catalog.products')->insertOrIgnore(['id' => (string) Str::uuid(), 'code' => $d['code'], 'name' => $d['name']]);
                AppSetup::save(DB::table('catalog.products')->where('code', $d['code'])->value('id'), $d);
            });
        } catch (HttpException $e) { $this->error($e->getMessage()); return self::FAILURE; }
        $this->info("{$d['name']}: prueba de {$d['trial_days']} días, {$d['devices']} equipos, {$d['offline_days']} días sin Internet. Claves {$d['prefix']}-XXXX-XXXX-XXXX.");
        $this->line('Falta crear sus planes de pago (mensual, anual) en el panel, modalidad Local.');
        return self::SUCCESS;
    }
}
