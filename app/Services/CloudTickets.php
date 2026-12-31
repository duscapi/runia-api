<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
final class CloudTickets
{
    // All mutations require the caller to hold the license row lock.
    public static function revokePending(string $licenseId): int
    {
        return DB::table('licensing.cloud_tickets')->where('license_id',$licenseId)
            ->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at'=>now()]);
    }
    public static function issue(object $license, string $clientId, string $publicKey): array
    {
        self::revokePending($license->id);
        $token='runia_cloud_'.bin2hex(random_bytes(32)); $id=(string)Str::uuid(); $now=now(); $expiry=$now->copy()->addMinutes(15);
        DB::table('licensing.cloud_tickets')->insert(['id'=>$id,'license_id'=>$license->id,'token_hash'=>hash('sha256',$token),'license_key_hash'=>$license->key_hash,'client_id'=>strtolower($clientId),'public_key'=>$publicKey,'created_at'=>$now,'expires_at'=>$expiry]);
        return ['id'=>$id,'activation_key'=>$token,'expires_at'=>$expiry->toIso8601String()];
    }
    public static function findLicenseId(string $token): ?string
    {
        return DB::table('licensing.cloud_tickets')->where('token_hash',hash('sha256',$token))->value('license_id');
    }
    public static function authorize(string $token, object $license, string $clientId, string $publicKey): object
    {
        $ticket=DB::table('licensing.cloud_tickets')->where('license_id',$license->id)->where('token_hash',hash('sha256',$token))->lockForUpdate()->first();
        abort_unless($ticket && !$ticket->revoked_at && hash_equals($ticket->license_key_hash,$license->key_hash) && now()->lt(\Carbon\CarbonImmutable::parse($ticket->expires_at)) && strtolower($ticket->client_id)===strtolower($clientId) && hash_equals($ticket->public_key,$publicKey),403,'Autorización Cloud inválida o vencida.');
        // A used code only serves to repeat the same activation; the caller checks that.
        return $ticket;
    }
    public static function consume(object $ticket): void
    {
        $updated=DB::table('licensing.cloud_tickets')->where('id',$ticket->id)->whereNull('used_at')->whereNull('revoked_at')->update(['used_at'=>now()]);
        abort_unless($updated===1,409,'Autorización Cloud no disponible.');
    }
}
