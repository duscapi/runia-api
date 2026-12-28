<?php

use App\Http\Controllers\HealthController;
use App\Services\NotificationCenter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Schedule::call(fn () => Cache::put(HealthController::HEARTBEAT, time(), 600))->everyMinute()->name('runia-heartbeat');
Schedule::call(fn () => app(NotificationCenter::class)->sync())->everyMinute()->name('runia-notifications')->withoutOverlapping(5);
Schedule::call(function (): void {
    foreach (['licensing.request_nonces', 'licensing.activation_nonces'] as $table) DB::table($table)->where('expires_at', '<', now())->delete();
})->everyFiveMinutes()->name('runia-nonces')->withoutOverlapping(5);
Schedule::command('runia:backup')->dailyAt('03:00')->withoutOverlapping(120)
    ->when(fn (): bool => (string) config('runia.backup_dir') !== '' && (string) config('runia.backup_recipients') !== '');
