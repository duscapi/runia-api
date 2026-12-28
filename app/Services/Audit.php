<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
class Audit
{
    public static function record(string $action, ?string $id = null, array $details = [], ?int $actor = null): void
    {
        DB::table('security.audit_logs')->insert([
            'actor_id' => $actor, 'action' => $action, 'target_id' => $id,
            'details' => json_encode((object) $details, JSON_THROW_ON_ERROR),
        ]);
    }
}
