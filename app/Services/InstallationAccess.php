<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;
final class InstallationAccess
{
    public static function rules(): array {
        return ['product'=>'required|regex:/^[a-z][a-z0-9_-]*$/|max:60','deployment'=>'required|in:local,cloud','client_id'=>'required|uuid','installation_id'=>'required|uuid','runtime_id'=>'required|uuid','runtime_public_key'=>'required|string|size:43','runtime_signature'=>'required|string|size:86','timestamp'=>'required|integer','nonce'=>'required|uuid','signature'=>'required|string|size:86'];
    }
    /** Caller MUST be inside a transaction. The license row serializes every quota mutation. */
    public static function authorize(array $d,?string $token,string $message): array {
        abort_unless($token && preg_match('/^runia_ins_[a-f0-9]{64}$/D',$token),401,'Credencial requerida.');
        abort_if(abs(time()-(int)$d['timestamp'])>60,401,'Solicitud fuera de la ventana temporal.');
        $i=DB::table('licensing.installations')->where('credential_hash',hash('sha256',$token))->first(); abort_unless($i,401,'Credencial inválida.');
        DB::table('licensing.licenses')->where('id',$i->license_id)->lockForUpdate()->first();
        $i=DB::table('licensing.installations')->where('id',$i->id)->first();
        abort_unless($i && $i->status==='active' && $i->client_id===strtolower($d['client_id']) && $i->id===strtolower($d['installation_id']) && $i->public_key && hash_equals($i->credential_hash,hash('sha256',$token)),403,'Instalación no autorizada.');
        abort_if(abs(time()-(int)$d['timestamp'])>60,401,'Solicitud fuera de la ventana temporal.');
        abort_unless(InstallationProof::verify($i->public_key,$d['signature'],$message),401,'Firma de instalación inválida.');
        abort_if($d['runtime_public_key']===$i->public_key,422,'El runtime debe usar un par de claves independiente.');
        abort_unless(InstallationProof::verify($d['runtime_public_key'],$d['runtime_signature'],$message),401,'Firma de runtime inválida.');
        abort_if(DB::table('licensing.request_nonces')->where('installation_id',$i->id)->where('nonce',strtolower($d['nonce']))->exists(),409,'Solicitud repetida.');
        $l=DB::table('licensing.license_summary')->where('id',$i->license_id)->first();
        abort_unless($l && $l->product_code===$d['product'] && $l->deployment===$d['deployment'] && $l->status==='active' && $l->customer_status==='active' && $l->product_status==='active' && now()->gte(CarbonImmutable::parse($l->starts_at)) && (!$l->expires_at || now()->lt(CarbonImmutable::parse($l->expires_at))),403,'Licencia no autorizada.');
        DB::table('licensing.request_nonces')->insert(['installation_id'=>$i->id,'nonce'=>strtolower($d['nonce']),'expires_at'=>now()->addMinutes(3)]);
        return [$i,$l];
    }
    public static function runtime($i,array $d) {
        $r=DB::table('licensing.installation_runtime')->where('installation_id',$i->id)->first();
        abort_unless($r && $r->runtime_id===strtolower($d['runtime_id']) && $r->public_key===$d['runtime_public_key'] && CarbonImmutable::parse($r->expires_at)->isFuture(),409,'Runtime no autorizado. Valida la instalación primero.');
        return $r;
    }
}
