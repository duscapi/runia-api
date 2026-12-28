<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
final class AccessSeats
{
    public static function active(string $license) {
        return DB::table('licensing.active_sessions as s')->join('licensing.devices as d','d.id','=','s.device_id')->join('licensing.installations as i','i.id','=','s.installation_id')->join('licensing.installation_runtime as r','r.installation_id','=','i.id')->where('s.license_id',$license)->whereNull('s.closed_at')->where('s.expires_at','>',now())->where('i.status','active')->where('d.status','active')->where('r.expires_at','>',now())->whereColumn('s.runtime_id','r.runtime_id');
    }
    // A closed/revoked lease may still be cached by a compliant product until its signed expiry.
    // Reserve the slot until then, so opening another session cannot overbook valid leases.
    public static function reserved(string $license) {
        return DB::table('licensing.active_sessions as s')->where('s.license_id',$license)->where('s.expires_at','>',now());
    }
    public static function devices(string $license) {
        return DB::table('licensing.devices')->where('license_id',$license)->where('status','active');
    }
    public static function close(array $scope,string $reason): void {
        DB::table('licensing.active_sessions')->where($scope)->whereNull('closed_at')->update(['closed_at'=>now(),'close_reason'=>$reason]);
    }
    public static function revoke(array $scope): void {
        self::close($scope,'revoked');
        DB::table('licensing.devices')->where($scope)->where('status','!=','revoked')->update(['status'=>'revoked','revoked_at'=>now()]);
    }
    public static function limits($version): array {
        $e=json_decode($version->entitlements,true); $fallback=(is_int($e['terminals']??null)||is_float($e['terminals']??null))?max(1,min(10000,(int)$e['terminals'])):1;
        return ['max_devices'=>(int)($version->max_devices??$fallback),'max_sessions'=>(int)($version->max_sessions??$fallback),'max_sessions_per_user'=>(int)($version->max_sessions_per_user??1)];
    }
}
