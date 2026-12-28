<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
final class InstallationCapacity {
    public static function reserved(string $license) {
        return DB::table('licensing.installations as i')->leftJoin('licensing.installation_runtime as r','r.installation_id','=','i.id')->where('i.license_id',$license)->where(fn($q)=>$q->where('i.status','active')->orWhere('r.expires_at','>',now()));
    }
}
