<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Crypt};
use Illuminate\Support\Str;
use Illuminate\Http\Request;
final class OwnerSecurity {
    public static function mfa(int $id): ?object {return DB::table('security.owner_mfa')->where('user_id',$id)->first();}
    // Caller holds the owner's row lock, including enrolment and recovery.
    public static function verify(int $id,string $code): bool {
        $m=self::mfa($id);if(!$m)return !app()->environment('production');
        $code=strtoupper(trim($code));
        if(preg_match('/^[A-F0-9]{32}$/D',$code)){
            $used=DB::table('security.owner_recovery_codes')->where('user_id',$id)->where('code_hash',hash('sha256',$code))->whereNull('used_at')->update(['used_at'=>now()]);
            if($used===1)Audit::record('owner.recovery_code_used',null,[],$id);
            return $used===1;
        }
        $secret=base64_decode(Crypt::decryptString($m->secret_encrypted),true);
        if($secret===false||strlen($secret)!==20)return false;
        $step=Totp::match($secret,$code,time(),(int)$m->last_step);
        if($step===null)return false;
        DB::table('security.owner_mfa')->where('user_id',$id)->update(['last_step'=>$step]);return true;
    }
    public static function register(int $id,Request $r): string {
        $uuid=(string)Str::uuid();
        DB::table('security.owner_sessions')->insert(['id'=>$uuid,'user_id'=>$id,'ip'=>$r->ip(),'agent'=>mb_substr((string)$r->userAgent(),0,250),'created_at'=>now(),'last_seen_at'=>now(),'expires_at'=>now()->addSeconds((int)config('runia.owner_session_seconds'))]);return $uuid;
    }
    public static function query(int $id){return DB::table('security.owner_sessions')->where('user_id',$id);}
    public static function active(int $id,string $uuid): bool {
        return Str::isUuid($uuid)&&self::query($id)->where('id',$uuid)->whereNull('revoked_at')->where('expires_at','>',now())->where('last_seen_at','>',now()->subMinutes((int)config('session.lifetime')))->exists();
    }
    public static function revokeAll(int $id): void {self::query($id)->whereNull('revoked_at')->update(['revoked_at'=>now()]);DB::table('sessions')->where('user_id',$id)->delete();}
}
