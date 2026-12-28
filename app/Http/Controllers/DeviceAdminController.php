<?php
namespace App\Http\Controllers;
use App\Services\{AccessSeats,Audit};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class DeviceAdminController extends Controller
{
    private function rows(string $kind) {
        $devices=$kind==='devices'; $alias=$devices?'d':'s';
        $q=DB::table($devices?'licensing.devices as d':'licensing.active_sessions as s');
        if (!$devices) $q->join('licensing.devices as d','d.id','=','s.device_id')->leftJoin('licensing.installation_runtime as r','r.installation_id','=','s.installation_id');
        $q->join('licensing.installations as i','i.id','=',"$alias.installation_id")->join('licensing.license_summary as l','l.id','=',"$alias.license_id")->join('core.customers as c','c.id','=','l.customer_id');
        $q->select("$alias.id","$alias.license_id","$alias.installation_id","$alias.created_at","$alias.last_seen_at",'d.label','c.name as customer_name','l.product_code','i.label as installation_label','l.deployment');
        if ($devices) $q->addSelect('d.status','d.approved_at','d.revoked_at')->selectRaw('right(d.public_key,12) as key_hint');
        else $q->addSelect('s.device_id','s.user_ref','s.expires_at','s.closed_at','s.close_reason')->selectRaw("CASE WHEN s.closed_at IS NOT NULL THEN 'closed' WHEN s.expires_at<=now() OR i.status<>'active' OR d.status<>'active' OR r.runtime_id IS DISTINCT FROM s.runtime_id OR r.expires_at<=now() OR l.status<>'active' OR l.customer_status<>'active' OR l.product_status<>'active' OR l.starts_at>now() OR (l.expires_at IS NOT NULL AND l.expires_at<=now()) THEN 'expired' ELSE 'active' END AS status");
        return DB::query()->fromSub($q,'access_rows');
    }
    public function index(Request $request,string $kind) {
        $d=$request->validate(['license_id'=>'sometimes|uuid','installation_id'=>'sometimes|uuid','status'=>$kind==='devices'?'sometimes|in:pending,active,revoked':'sometimes|in:active,closed,expired','q'=>'sometimes|string|max:150','page'=>'sometimes|integer|min:1','per_page'=>'sometimes|integer|min:1|max:100']);
        $q=$this->rows($kind);
        foreach (['license_id','installation_id','status'] as $f) if (isset($d[$f])) $q->where($f,$d[$f]);
        if (!empty($d['q'])) { $pattern='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$d['q']).'%'; $q->where(function($w) use($pattern,$kind){ foreach (['label','customer_name','product_code','installation_label',...($kind==='sessions'?['user_ref']:[])] as $f) $w->orWhere($f,'ilike',$pattern); }); }
        return response()->json($q->orderByDesc('created_at')->orderByDesc('id')->paginate($d['per_page']??25))->header('Cache-Control','no-store');
    }
    public function summary(Request $request) {
        $d=$request->validate(['license_id'=>'sometimes|uuid']); $license=$d['license_id']??null;
        $devices=$this->rows('devices'); $sessions=$this->rows('sessions');
        if ($license) { $devices->where('license_id',$license);$sessions->where('license_id',$license); }
        $limits=$license?DB::table('licensing.license_summary')->where('id',$license)->first(['id','max_devices','max_sessions','max_sessions_per_user','max_installations','active_installations']):null;
        abort_if($license&&!$limits,404);
        $reserved=DB::table('licensing.active_sessions')->where('expires_at','>',now());if($license)$reserved->where('license_id',$license);
        return response()->json(['reserved'=>$reserved->count(),'devices'=>(clone $devices)->where('status','active')->count(),'pending'=>(clone $devices)->where('status','pending')->count(),'sessions'=>$sessions->where('status','active')->count(),'limits'=>$limits])->header('Cache-Control','no-store');
    }
    public function device(Request $request,string $id,string $action) {
        return DB::transaction(function () use ($request,$id,$action) {
            $d=DB::table('licensing.devices')->where('id',$id)->first(); abort_unless($d,404);
            DB::table('licensing.licenses')->where('id',$d->license_id)->lockForUpdate()->first();
            $d=DB::table('licensing.devices')->where('id',$id)->first();
            if ($action==='approve') {
                $l=DB::table('licensing.license_summary')->where('id',$d->license_id)->first();
                $i=DB::table('licensing.installations')->where('id',$d->installation_id)->first();
                abort_unless($d->status==='pending' && $i->status==='active' && $l->status==='active' && $l->customer_status==='active' && $l->product_status==='active' && now()->gte(\Carbon\CarbonImmutable::parse($l->starts_at)) && (!$l->expires_at||now()->lt(\Carbon\CarbonImmutable::parse($l->expires_at))),409,'Dispositivo o licencia no autorizable.');
                abort_if(AccessSeats::devices($l->id)->count()>=(int)$l->max_devices,409,'Límite de dispositivos alcanzado. Revoca uno antes de autorizar otro.');
                DB::table('licensing.devices')->where('id',$id)->update(['status'=>'active','approved_at'=>now()]);
            } else {
                DB::table('licensing.devices')->where('id',$id)->where('status','!=','revoked')->update(['status'=>'revoked','revoked_at'=>now()]);
                AccessSeats::close(['device_id'=>$id],'device_revoked');
            }
            Audit::record('device.'.$action,$id,['license_id'=>$d->license_id],$request->user()->id); return response()->noContent();
        });
    }
    public function close(Request $request,string $id) {
        return DB::transaction(function () use ($request,$id) {
            $s=DB::table('licensing.active_sessions')->where('id',$id)->first();abort_unless($s,404);
            DB::table('licensing.licenses')->where('id',$s->license_id)->lockForUpdate()->first();
            AccessSeats::close(['id'=>$id],'owner_closed'); Audit::record('device.session_closed',$id,['license_id'=>$s->license_id],$request->user()->id); return response()->noContent();
        });
    }
}
