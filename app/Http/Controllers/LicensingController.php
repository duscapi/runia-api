<?php
namespace App\Http\Controllers;
use App\Services\Audit;
use App\Services\CloudTickets;
use App\Services\LeaseSigner;
use App\Services\InstallationProof;
use App\Services\InstallationAccess;
use App\Services\DeviceProof;
use App\Services\AccessSeats;
use App\Services\DistributionProof;
use App\Services\InstallationCapacity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
class LicensingController extends Controller
{
    /** Seconds without renewing after which a runtime is considered gone. */
    public const SILENCE=120;
    public function __construct(private LeaseSigner $signer) {}
    private function allowed($license, string $product, string $deployment): void
    {
        abort_unless($license && $license->product_code===$product && $license->deployment===$deployment,403,'Licencia no autorizada.');
        abort_unless($license->status==='active' && $license->customer_status==='active' && $license->product_status==='active' && now()->gte(\Carbon\CarbonImmutable::parse($license->starts_at)) && (!$license->expires_at || now()->lt(\Carbon\CarbonImmutable::parse($license->expires_at))),403,'Licencia no autorizada.');
    }
    public function lease($license,$installation,?string $runtime=null,?string $runtimeKey=null,?int $seconds=null): array
    {
        $now=time(); $exp=$now+($seconds??config('runia.lease_seconds'));
        if ($license->expires_at) $exp=min($exp,strtotime($license->expires_at));
        abort_if($exp<=$now,403,'Licencia vencida.');
        $claims=['iss'=>'runia-control','aud'=>$license->product_code,'sub'=>$license->id,'jti'=>(string)Str::uuid(),'iat'=>$now,'nbf'=>$now,'exp'=>$exp,'installation_id'=>$installation->id,'client_id'=>$installation->client_id,'installation_public_key'=>$installation->public_key,'deployment'=>$license->deployment,'plan'=>$license->plan_code,'plan_version'=>(int)$license->version,'status'=>'active','purpose'=>$runtime?'runtime':'activation','runtime_id'=>$runtime,'runtime_public_key'=>$runtimeKey,'hardware_digest'=>$installation->hardware_digest??null,'distribution_id'=>$installation->distribution_id??null,'max_devices'=>(int)$license->max_devices,'max_sessions'=>(int)$license->max_sessions,'max_sessions_per_user'=>(int)$license->max_sessions_per_user,'max_installations'=>(int)$license->max_installations,'entitlements'=>json_decode($license->entitlements)];
        return ['lease'=>$this->signer->sign($claims),'expires_at'=>gmdate(DATE_ATOM,$exp),'token_type'=>'EdDSA'];
    }
    public function activate(Request $request)
    {
        $data=$request->validate(['activation_key'=>['required','string','regex:/^runia_(lic|cloud)_[a-f0-9]{64}$/D'],'product'=>'required|regex:/^[a-z][a-z0-9_-]*$/|max:60','deployment'=>'required|in:local,cloud','client_id'=>'required|uuid','public_key'=>'required|string|size:43','label'=>'nullable|string|max:150','timestamp'=>'required|integer','nonce'=>'required|uuid','signature'=>'required|string|size:86','distribution_id'=>'sometimes|required|uuid']);
        abort_unless(InstallationProof::decode($data['public_key'], SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) !== null,422,'Clave pública inválida.');
        abort_if(abs(time()-(int)$data['timestamp'])>60,401,'Solicitud fuera de la ventana temporal.');
        $message=InstallationProof::activationMessage($data['activation_key'],$data['product'],$data['deployment'],$data['client_id'],$data['public_key'],(int)$data['timestamp'],$data['nonce']);
        $message=DistributionProof::activation($message,$data['distribution_id']??null);
        abort_unless(InstallationProof::verify($data['public_key'],$data['signature'],$message),401,'Firma de activación inválida.');
        abort_unless(str_starts_with($data['activation_key'],$data['deployment']==='cloud'?'runia_cloud_':'runia_lic_'),403,'Licencia no autorizada.');
        $data['client_id']=strtolower($data['client_id']);
        $rejectedLicense=null;
        try { return DB::transaction(function () use ($data, &$rejectedLicense) {
            $query=DB::table('licensing.licenses');
            if ($data['deployment']==='cloud') {
                $licenseId=CloudTickets::findLicenseId($data['activation_key']); abort_unless($licenseId,403,'Licencia no autorizada.');
                $query->where('id',$licenseId);
            } else { $query->where('key_hash',hash('sha256',$data['activation_key'])); }
            $row=$query->lockForUpdate()->first(); abort_unless($row,403,'Licencia no autorizada.');
            $ticket=$data['deployment']==='cloud'?CloudTickets::authorize($data['activation_key'],$row,$data['client_id'],$data['public_key']):null;
            $license=DB::table('licensing.license_summary')->where('id',$row->id)->first(); $this->allowed($license,$data['product'],$data['deployment']);
            abort_if(abs(time()-(int)$data['timestamp'])>60,401,'Solicitud fuera de la ventana temporal.');
            abort_if(DB::table('licensing.activation_nonces')->where('license_id',$row->id)->where('nonce',strtolower($data['nonce']))->exists(),409,'Solicitud de activación repetida.');
            $active=InstallationCapacity::reserved($row->id);
            DB::table('catalog.products')->where('id',$license->product_id)->lockForUpdate()->first();
            $license=DB::table('licensing.license_summary')->where('id',$row->id)->first(); $this->allowed($license,$data['product'],$data['deployment']);
            DistributionProof::validateLocal($license,$data['distribution_id']??null);
            // The answer to a first activation may be lost. The same installation, proved with its private key, gets a new credential.
            $mine=DB::table('licensing.installations')->where('license_id',$row->id)->where('client_id',$data['client_id'])->where('public_key',$data['public_key'])->where('status','active')->first();
            if ($mine) {
                DB::table('licensing.activation_nonces')->insert(['license_id'=>$row->id,'nonce'=>strtolower($data['nonce']),'expires_at'=>now()->addMinutes(3)]);
                $credential='runia_ins_'.bin2hex(random_bytes(32));
                DB::table('licensing.installations')->where('id',$mine->id)->update(['credential_hash'=>hash('sha256',$credential),'last_seen_at'=>now()]);
                Audit::record('installation.credential_renewed',$mine->id,['license_id'=>$row->id]);
                return response()->json(['license_id'=>$row->id,'installation_id'=>$mine->id,'installation_credential'=>$credential,...$this->lease($license,$mine)],201)->header('Cache-Control','no-store');
            }
            abort_if($ticket && $ticket->used_at,409,'Autorización Cloud ya utilizada.');
            if ((clone $active)->where('i.client_id',$data['client_id'])->exists()) { $rejectedLicense=$row->id; abort(409,'Instalación existente. Solicita una revocación si perdiste la credencial.'); }
            if ($active->count()>=$license->max_installations) { $rejectedLicense=$row->id; abort(409,'Límite de instalaciones alcanzado.'); }
            DB::table('licensing.activation_nonces')->insert(['license_id'=>$row->id,'nonce'=>strtolower($data['nonce']),'expires_at'=>now()->addMinutes(3)]);
            $credential='runia_ins_'.bin2hex(random_bytes(32)); $id=(string)Str::uuid();
            DB::table('licensing.installations')->insert(['id'=>$id,'license_id'=>$row->id,'client_id'=>$data['client_id'],'label'=>$data['label']??null,'credential_hash'=>hash('sha256',$credential),'public_key'=>$data['public_key'],'distribution_id'=>isset($data['distribution_id'])?strtolower($data['distribution_id']):null,'last_seen_at'=>now()]);
            $installation=DB::table('licensing.installations')->where('id',$id)->first();
            if ($ticket) CloudTickets::consume($ticket);
            Audit::record('installation.activated',$id,['license_id'=>$row->id]);
            return response()->json(['license_id'=>$row->id,'installation_id'=>$id,'installation_credential'=>$credential,...$this->lease($license,$installation)],201)->header('Cache-Control','no-store');
        }); } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // After rollback; never leak activation keys or alter licensing responses.
            if ($rejectedLicense && $e->getStatusCode()===409) {
                try { app(\App\Services\NotificationCenter::class)->rejectedActivation($rejectedLicense); } catch (\Throwable $failure) { report($failure); }
            }
            throw $e;
        }
    }
    public function validateLease(Request $request)
    {
        $d=$request->validate(InstallationAccess::rules()+['hardware_digest'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'max_lease_seconds'=>'sometimes|integer|min:60|max:31536000']); $conflict=null; $hardwareMismatch=false; $contested=null;
        try { return DB::transaction(function () use ($d,$request,&$conflict,&$hardwareMismatch,&$contested) {
            $copied=null;
            [$i,$l]=InstallationAccess::authorize($d,$request->bearerToken(),DeviceProof::runtime($d));
            $runtime=strtolower($d['runtime_id']);
            // Only programs that declare it accept a lease of days; the others keep the short one.
            $daily=($d['max_lease_seconds']??0)>=172800; $seconds=$daily?min((int)$d['max_lease_seconds'],config('runia.offline_days')*86400):null;
            if ($i->hardware_digest && !hash_equals($i->hardware_digest,$d['hardware_digest'])) { $conflict=$l->id; $hardwareMismatch=true; abort(409,'Identidad de equipo diferente. Solicita una transferencia autorizada.'); }
            $r=DB::table('licensing.installation_runtime')->where('installation_id',$i->id)->first();
            // A live server renews every minute. After two silent minutes it was a restart: the same machine takes its place back.
            $other=$r && ($r->runtime_id!==$runtime || $r->public_key!==$d['runtime_public_key']);
            if ($other && \Carbon\CarbonImmutable::parse($r->expires_at)->isFuture() && \Carbon\CarbonImmutable::parse($r->last_seen_at)->gt(now()->subSeconds(self::SILENCE))) { $contested=$i->id; abort(409,'Otra instancia de esta instalación mantiene una autorización vigente.'); }
            // With daily leases silence proves nothing. A restart never brings back an old identity, so two servers were running at once.
            // The first time the replaced one recovers its place and the owner is told: it may have been a maintenance command. Alternating again is a copy.
            $returns=$other && $daily && $r->replaced_id===$runtime;
            if ($returns && $r->returned_at && \Carbon\CarbonImmutable::parse($r->returned_at)->gt(now()->subDays(config('runia.offline_days')))) { $conflict=$l->id; abort(409,'Otra instancia de esta instalación mantiene una autorización vigente.'); }
            if ($returns) $copied=$l->id;
            // Both are alive: somebody asked for this place and its owner is still here. That is a copy, not a restart.
            if ($r && !$other && $r->contested_at) $copied=$l->id;
            if ($other) AccessSeats::close(['installation_id'=>$i->id],'runtime_replaced');
            $i->hardware_digest=$d['hardware_digest'];
            $lease=$this->lease($l,$i,$runtime,$d['runtime_public_key'],$seconds);
            DB::table('licensing.installation_runtime')->updateOrInsert(['installation_id'=>$i->id],['runtime_id'=>$runtime,'public_key'=>$d['runtime_public_key'],'expires_at'=>$lease['expires_at'],'last_seen_at'=>now(),'contested_at'=>null,'replaced_id'=>$other?$r->runtime_id:$r?->replaced_id,'returned_at'=>$returns?now():$r?->returned_at]);
            if ($copied) app(\App\Services\NotificationCenter::class)->runtimeConflict($copied);
            DB::table('licensing.installations')->where('id',$i->id)->update(['last_seen_at'=>now(),'hardware_digest'=>$i->hardware_digest,'checks_daily'=>$daily]);
            return response()->json($lease)->header('Cache-Control','no-store');
        }); } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($contested) DB::table('licensing.installation_runtime')->where('installation_id',$contested)->update(['contested_at'=>now()]);
            if ($conflict) { try { app(\App\Services\NotificationCenter::class)->runtimeConflict($conflict,$hardwareMismatch); } catch (\Throwable $failure) { report($failure); } }
            throw $e;
        }
    }
}
