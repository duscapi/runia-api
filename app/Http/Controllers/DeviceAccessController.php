<?php
namespace App\Http\Controllers;
use App\Services\{AccessSeats,Audit,DeviceProof,InstallationAccess,InstallationProof,LeaseSigner};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
class DeviceAccessController extends Controller
{
    public function __construct(private LeaseSigner $signer) {}
    public function handle(Request $request,string $group,string $operation) {
        $action=$group.'/'.$operation; abort_unless(in_array($action,['devices/register','sessions/open','sessions/heartbeat','sessions/close'],true),404);
        $register=$action==='devices/register';
        $rules=InstallationAccess::rules()+['device_id'=>'required|uuid','device_public_key'=>'required|string|size:43','device_signature'=>'required|string|size:86'];
        $rules+=$register?['label'=>'required|string|max:150']:['session_id'=>'required|uuid','user_ref'=>['required','string','max:128','regex:/^[A-Za-z0-9_.:-]+$/D']];
        $d=$request->validate($rules); $message=DeviceProof::message($action,$d);
        abort_unless(InstallationProof::verify($d['device_public_key'],$d['device_signature'],$message),401,'Firma de dispositivo inválida.');
        return DB::transaction(function () use ($request,$action,$d,$message,$register) {
            [$i,$l]=InstallationAccess::authorize($d,$request->bearerToken(),$message); $r=InstallationAccess::runtime($i,$d);
            abort_if(in_array($d['device_public_key'],[$i->public_key,$r->public_key],true),422,'El dispositivo debe usar un par de claves independiente.');
            $id=strtolower($d['device_id']); $device=DB::table('licensing.devices')->where('id',$id)->first();
            if ($register) {
                if ($device) { abort_unless($device->installation_id===$i->id && $device->license_id===$l->id && $device->public_key===$d['device_public_key'],409,'Identidad de dispositivo no disponible.'); return $this->reply(['device_id'=>$id,'status'=>$device->status]); }
                abort_if(DB::table('licensing.devices')->where('license_id',$l->id)->where('public_key',$d['device_public_key'])->exists(),409,'Identidad de dispositivo ya registrada.');
                abort_if(DB::table('licensing.devices')->where('license_id',$l->id)->where('status','pending')->count()>=max(10,(int)$l->max_devices),409,'Demasiados dispositivos pendientes.');
                abort_unless(DB::table('licensing.devices')->insertOrIgnore(['id'=>$id,'license_id'=>$l->id,'installation_id'=>$i->id,'public_key'=>$d['device_public_key'],'label'=>$d['label']])===1,409,'Identidad de dispositivo no disponible.');
                Audit::record('device.requested',$id,['license_id'=>$l->id]); return $this->reply(['device_id'=>$id,'status'=>'pending'],201);
            }
            abort_unless($device && $device->installation_id===$i->id && $device->license_id===$l->id && $device->public_key===$d['device_public_key'] && $device->status==='active',403,'Dispositivo no autorizado.');
            $sid=strtolower($d['session_id']); $session=DB::table('licensing.active_sessions')->where('id',$sid)->first();
            if ($session) abort_unless($session->license_id===$l->id && $session->installation_id===$i->id && $session->runtime_id===$r->runtime_id && $session->device_id===$id && $session->user_ref===$d['user_ref'],403,'Sesión no autorizada.');
            if ($action==='sessions/close') { abort_unless($session,404,'Sesión inexistente.'); AccessSeats::close(['id'=>$sid],'logout'); return response()->noContent(); }
            if ($action==='sessions/open' && !$session) {
                $active=AccessSeats::reserved($l->id);
                abort_if((clone $active)->where('s.device_id',$id)->exists(),409,'Este dispositivo ya tiene una sesión activa.');
                abort_if((clone $active)->count()>=(int)$l->max_sessions,409,'Límite de sesiones simultáneas alcanzado.');
                abort_if((clone $active)->where('s.user_ref',$d['user_ref'])->count()>=(int)$l->max_sessions_per_user,409,'El usuario alcanzó su límite de sesiones simultáneas.');
            } else {
                abort_unless($session && AccessSeats::active($l->id)->where('s.id',$sid)->exists(),409,'Sesión cerrada o vencida. Inicia una nueva.');
            }
            $now=time(); $exp=min($now+120,strtotime($r->expires_at),$l->expires_at?strtotime($l->expires_at):PHP_INT_MAX);
            abort_if($exp<=$now,409,'La autorización de la instalación ha vencido.');
            $expires=gmdate(DATE_ATOM,$exp);
            if (!$session) {
                abort_unless(DB::table('licensing.active_sessions')->insertOrIgnore(['id'=>$sid,'license_id'=>$l->id,'installation_id'=>$i->id,'device_id'=>$id,'runtime_id'=>$r->runtime_id,'user_ref'=>$d['user_ref'],'expires_at'=>$expires])===1,409,'Identidad de sesión no disponible.');
                Audit::record('device.session_opened',$sid,['license_id'=>$l->id,'device_id'=>$id]);
            } else DB::table('licensing.active_sessions')->where('id',$sid)->update(['last_seen_at'=>now(),'expires_at'=>$expires]);
            DB::table('licensing.devices')->where('id',$id)->update(['last_seen_at'=>now()]);
            $claims=['iss'=>'runia-control','aud'=>$l->product_code,'sub'=>$l->id,'jti'=>(string)Str::uuid(),'iat'=>$now,'nbf'=>$now,'exp'=>$exp,'purpose'=>'device_session','deployment'=>$l->deployment,'installation_id'=>$i->id,'runtime_id'=>$r->runtime_id,'runtime_public_key'=>$r->public_key,'device_id'=>$id,'device_public_key'=>$device->public_key,'session_id'=>$sid,'user_ref'=>$d['user_ref']];
            return $this->reply(['session_id'=>$sid,'lease'=>$this->signer->sign($claims),'expires_at'=>$expires],$session?200:201);
        });
    }
    private function reply(array $data,int $status=200) { return response()->json($data,$status)->header('Cache-Control','no-store'); }
}
