<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
final class DistributionProof {
    public static function activation(string $message, ?string $distribution): string {
        return $distribution===null ? $message : $message."\nrunia-distribution-v1\n".strtolower($distribution);
    }
    public static function validateLocal($license, ?string $distribution): void {
        if ($license->deployment!=='local') { abort_if($distribution!==null,422,'Distribución individual solo para Local.'); return; }
        // Called with the license locked. All artifact changes take the release lock; this check locks it too.
        $required=DB::table('distribution.artifacts as a')->join('distribution.releases as r','r.id','=','a.release_id')->where('r.product_id',$license->product_id)->exists();
        if (!$required && $distribution===null) return;
        abort_unless($distribution,403,'Se requiere un paquete individual de Runia.');
        $d=DB::table('distribution.downloads')->where('id',strtolower($distribution))->where('license_id',$license->id)->first();
        abort_unless($d && $d->used_at && !$d->revoked_at,403,'Distribución no autorizada para esta licencia.');
        $a=DB::table('distribution.artifacts')->where('release_id',$d->release_id)->lockForUpdate()->first();
        $r=DB::table('distribution.releases')->where('id',$d->release_id)->first();
        abort_unless($a && !$a->withdrawn_at && $r && $r->product_id===$license->product_id,403,'Versión de distribución no autorizada.');
    }
}
