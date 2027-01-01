<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
final class InstallationCapacity {
    /** A program that validates once a day has been silent too long after three days; the others, after 15 minutes. */
    public const SILENT = "now() - CASE WHEN checks_daily THEN interval '3 days' ELSE interval '15 minutes' END";
    /** After being turned off, an installation holds its place only for a moment, even if its last lease lasts days. */
    public static function reserved(string $license) {
        return DB::table('licensing.installations as i')->leftJoin('licensing.installation_runtime as r','r.installation_id','=','i.id')->where('i.license_id',$license)->where(fn($q)=>$q->where('i.status','active')->orWhere(fn($q)=>$q->where('r.expires_at','>',now())->where('r.last_seen_at','>',now()->subMinutes(15))));
    }
}
