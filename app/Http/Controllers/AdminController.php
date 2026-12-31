<?php
namespace App\Http\Controllers;
use App\Services\Audit;
use App\Services\AccessSeats;
use App\Services\ListQuery;
use App\Services\LicenseIssuer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class AdminController extends Controller
{
    public const RESOURCES = [
        'customers'=>['table'=>'core.customers','create'=>['name'=>'required|string|max:150','email'=>'nullable|email|max:254','tax_id'=>'nullable|string|max:30','status'=>'sometimes|in:active,suspended'],'update'=>['name'=>'sometimes|required|string|max:150','email'=>'sometimes|nullable|email|max:254','tax_id'=>'sometimes|nullable|string|max:30','status'=>'sometimes|in:active,suspended'],'select'=>['id','name','email','tax_id','status','created_at','updated_at']],
        'products'=>['table'=>'catalog.products','create'=>['code'=>'required|regex:/^[a-z][a-z0-9_-]*$/|max:60','name'=>'required|string|max:150','description'=>'nullable|string|max:10000','activation_help'=>'nullable|string|max:600','public_downloads'=>'sometimes|boolean','status'=>'sometimes|in:active,archived'],'update'=>['name'=>'sometimes|required|string|max:150','description'=>'sometimes|nullable|string|max:10000','activation_help'=>'sometimes|nullable|string|max:600','public_downloads'=>'sometimes|boolean','status'=>'sometimes|in:active,archived'],'select'=>['id','code','name','description','activation_help','public_downloads','status','created_at','updated_at']],
        'features'=>['table'=>'catalog.features','create'=>['product_id'=>'required|uuid','code'=>'required|regex:/^[a-z][a-z0-9_]*$/|max:60','name'=>'required|string|max:150','kind'=>'required|in:boolean,limit'],'update'=>[],'select'=>['id','product_id','code','name','kind','created_at']],
        'plans'=>['table'=>'catalog.plans','create'=>['product_id'=>'required|uuid','code'=>'required|regex:/^[a-z][a-z0-9_-]*$/|max:60','name'=>'required|string|max:150','deployment'=>'required|in:local,cloud','status'=>'sometimes|in:active,archived','self_service'=>'sometimes|boolean'],'update'=>['name'=>'sometimes|required|string|max:150','status'=>'sometimes|in:active,archived','self_service'=>'sometimes|boolean'],'select'=>['id','product_id','code','name','deployment','self_service','status','created_at','updated_at']],
        'plan-versions'=>['table'=>'catalog.plan_versions','create'=>[],'update'=>[],'select'=>['id','plan_id','version','price_minor','currency','billing_cycle','max_installations','entitlements','created_at','max_devices','max_sessions','max_sessions_per_user']],
        'licenses'=>['table'=>'licensing.license_summary','create'=>[],'update'=>[],'select'=>['id','customer_id','plan_version_id','key_hint','status','starts_at','expires_at','created_at','updated_at','product_id','deployment','plan_code','version','billing_cycle','price_minor','currency','max_installations','entitlements','product_code','product_status','customer_status','active_installations','max_devices','max_sessions','max_sessions_per_user']],
        'installations'=>['table'=>'licensing.installations','create'=>[],'update'=>[],'select'=>['id','license_id','client_id','label','status','last_seen_at','created_at','hardware_digest','distribution_id']],
        'subscriptions'=>['table'=>'billing.subscriptions','create'=>[],'update'=>[],'select'=>['id','license_id','status','next_due_at','created_at','updated_at']],
        'renewals'=>['table'=>'billing.renewals','create'=>[],'update'=>[],'select'=>['id','license_id','plan_version_id','payment_id','previous_expires_at','expires_at','price_minor','discount_minor','discount_reason','currency','created_at']],
        'payments'=>['table'=>'billing.payments','create'=>['license_id'=>'required|uuid','amount_minor'=>'required|integer|min:0|max:999999999999','currency'=>'required|regex:/^[A-Z]{3}$/','reference'=>'required|string|max:150','paid_at'=>'required|date'],'update'=>[],'select'=>['id','license_id','amount_minor','currency','reference','paid_at','created_at']],
        'releases'=>['table'=>'distribution.releases','create'=>['product_id'=>'required|uuid','version'=>'required|string|max:60','notes'=>'nullable|string|max:20000','sha256'=>'nullable|regex:/^[a-f0-9]{64}$/'],'update'=>[],'select'=>['id','product_id','version','notes','sha256','created_at']],
        'audit'=>['table'=>'security.audit_logs','create'=>[],'update'=>[],'select'=>['id','actor_id','action','target_id','details','created_at']],
    ];
    private const FILTERS = [
        'customers'=>['status'], 'products'=>['status'], 'features'=>['product_id'],
        'plans'=>['product_id','status','deployment'], 'plan-versions'=>['plan_id'],
        'licenses'=>['product_id','customer_id','status','deployment'],
        'installations'=>['license_id','status'], 'subscriptions'=>['license_id','status'],
        'payments'=>['license_id'], 'renewals'=>['license_id'], 'releases'=>['product_id'],
    ];
    private const SEARCH = [
        'customers'=>['id','name','email','tax_id'],
        'products'=>['id','name','code','description'],
        'features'=>['id','name','code','kind'],
        'plans'=>['id','name','code','deployment'],
        'plan-versions'=>['id','version','currency','billing_cycle'],
        'licenses'=>['id','product_code','plan_code','key_hint'],
        'installations'=>['id','label','client_id','license_id'],
        'subscriptions'=>['id','license_id'],
        'payments'=>['id','reference','license_id','currency'],
        'renewals'=>['id','license_id','currency','discount_reason'],
        'releases'=>['id','version','notes'],
        'audit'=>['id','action','target_id','actor_id'],
    ];
    private const SORTS = [
        'customers'=>['name'],
        'products'=>['name','code'],
        'features'=>['name','code'],
        'plans'=>['name','code'],
        'plan-versions'=>['version','price_minor'],
        'licenses'=>['expires_at','product_code','plan_code'],
        'installations'=>['label','last_seen_at'],
        'subscriptions'=>['next_due_at'],
        'payments'=>['paid_at','amount_minor'],
        'renewals'=>['expires_at','price_minor'],
        'releases'=>['version'],
        'audit'=>['action'],
    ];
    private function spec(string $resource): array { abort_unless(isset(self::RESOURCES[$resource]),404); return self::RESOURCES[$resource]; }
    private function query(array $spec) { return DB::table($spec['table'])->select($spec['select']); }
    private function clean($row) { if ($row && isset($row->entitlements)) $row->entitlements=json_decode($row->entitlements); if ($row && isset($row->details)) $row->details=json_decode($row->details); return $row; }
    public function index(Request $request, string $resource)
    {
        $query=$this->query($this->spec($resource));
        $rules=[];
        foreach (self::FILTERS[$resource]??[] as $field) {
            $rules[$field]=str_ends_with($field,'_id')?'sometimes|uuid':($field==='deployment'?'sometimes|in:local,cloud':'sometimes|in:active,archived,suspended,revoked,cancelled');
        }
        foreach ($request->validate($rules) as $field=>$value) $query->where($field,$value);
        // Scope related list views to a customer or product, without exposing credential columns.
        if (in_array($resource,['installations','payments','subscriptions','renewals'],true)) {
            $scope=$request->validate(['customer_id'=>'sometimes|uuid','product_id'=>'sometimes|uuid']);
            if ($scope) {
                $ids=DB::table('licensing.license_summary')->select('id');
                foreach ($scope as $field=>$value) $ids->where($field,$value);
                $query->whereIn('license_id',$ids);
            }
        }
        if ($resource==='customers' && ($request->validate(['unlicensed'=>'sometimes|in:1'])['unlicensed']??null)) $query->whereNotIn('id',DB::table('licensing.licenses')->select('customer_id'));
        if ($resource==='plan-versions') {
            $scope=$request->validate(['product_id'=>'sometimes|uuid']);
            if (isset($scope['product_id'])) $query->whereIn('plan_id',DB::table('catalog.plans')->select('id')->where('product_id',$scope['product_id']));
        }
        if ($resource==='installations') {
            $seen=$request->validate(['connectivity'=>'sometimes|in:stale,recent']);
            if (($seen['connectivity']??null)==='stale') $query->where('status','active')->where(fn($q)=>$q->whereNull('last_seen_at')->orWhere('last_seen_at','<',now()->subMinutes(15)));
            if (($seen['connectivity']??null)==='recent') $query->where('status','active')->where('last_seen_at','>=',now()->subMinutes(15));
        }
        $sorts = array_combine(['created_at',...self::SORTS[$resource]], ['created_at',...self::SORTS[$resource]]);
        $relatedSearch = function ($group, $pattern) use ($resource) {
            if (in_array($resource, ['features','plans','releases','licenses'], true)) {
                $group->orWhereIn('product_id', DB::table('catalog.products')->select('id')->whereRaw("name ILIKE ? ESCAPE '!'", [$pattern]));
            }
            if ($resource === 'plan-versions') {
                $group->orWhereIn('plan_id', DB::table('catalog.plans')->select('id')->whereRaw("name ILIKE ? ESCAPE '!'", [$pattern]));
            }
            if ($resource === 'licenses') {
                $group->orWhereIn('customer_id', DB::table('core.customers')->select('id')->where(function ($c) use ($pattern) {
                    $c->whereRaw("name ILIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email ILIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("tax_id ILIKE ? ESCAPE '!'", [$pattern]);
                }));
            }
            if (in_array($resource, ['installations','payments','subscriptions','renewals'], true)) {
                $group->orWhereIn('license_id', DB::table('licensing.license_summary as l')->join('core.customers as c','c.id','=','l.customer_id')->select('l.id')->where(function ($l) use ($pattern) {
                    $l->whereRaw("c.name ILIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("l.product_code ILIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("l.key_hint ILIKE ? ESCAPE '!'", [$pattern]);
                }));
            }
        };
        if ($resource === 'licenses') {
            $state=$request->validate(['validity'=>'sometimes|in:expired,expiring,permanent']);
            if (($state['validity']??null)==='expired') $query->where('status','active')->where('expires_at','<=',now());
            if (($state['validity']??null)==='expiring') $query->where('status','active')->where('expires_at','>',now())->where('expires_at','<=',now()->addDays(30));
            if (($state['validity']??null)==='permanent') $query->where('status','active')->whereNull('expires_at');
        }
        $size=ListQuery::apply($query,$request,self::SEARCH[$resource],$sorts,$resource==='payments'?'paid_at':'created_at','id',$relatedSearch);
        $result=$query->paginate($size);
        $result->setCollection($result->getCollection()->map(fn($row)=>$this->clean($row)));
        return $result;
    }
    public function show(Request $request,string $resource,string $id)
    {
        abort_unless($resource==='audit'?(ctype_digit($id) && strlen($id)<=19 && (strlen($id)<19 || strcmp($id,'9223372036854775807')<=0)):Str::isUuid($id),404);
        $row=$this->query($this->spec($resource))->where('id',$id)->first(); abort_unless($row,404); return response()->json($this->clean($row));
    }
    public function store(Request $request,string $resource)
    {
        $spec=$this->spec($resource); abort_if(!$spec['create'],405);
        $data=$request->validate($spec['create']); $id=(string)Str::uuid();
        return DB::transaction(function () use ($data,$id,$resource,$spec,$request) {
            if ($resource==='payments') {
                $data['reference']=trim($data['reference']);
                abort_if($data['reference']==='',422,'Referencia requerida.');
                abort_unless(DB::table('licensing.licenses')->where('id',$data['license_id'])->lockForUpdate()->first(),422,'Licencia inexistente.');
                $license=DB::table('licensing.license_summary')->where('id',$data['license_id'])->first();
                abort_unless($license && $license->currency===$data['currency'],422,'La moneda debe coincidir con la licencia.');
                abort_if(DB::table('billing.payments')->where('license_id',$data['license_id'])->whereRaw('btrim(reference) = ?',[$data['reference']])->exists(),409,'Referencia de cobro ya registrada.');
            }
            if ($resource==='plans') $this->selfService($id,(object)[...$data]);
            DB::table($spec['table'])->insert(['id'=>$id,...$data]);
            Audit::record($resource.'.created',$id,[], $request->user()->id);
            return response()->json($this->clean($this->query($spec)->where('id',$id)->first()),201);
        });
    }
    public function update(Request $request,string $resource,string $id)
    {
        abort_unless(Str::isUuid($id),404); $spec=$this->spec($resource); abort_if(!$spec['update'],405);
        $data=$request->validate($spec['update']);
        return DB::transaction(function () use ($data,$id,$resource,$spec,$request) {
            $row=DB::table($spec['table'])->where('id',$id)->lockForUpdate()->first(); abort_unless($row,404);
            if ($resource==='plans') $this->selfService($id,(object)[...(array)$row,...$data]);
            if ($data) { DB::table($spec['table'])->where('id',$id)->update([...$data,'updated_at'=>now()]); Audit::record($resource.'.updated',$id,['fields'=>array_keys($data)],$request->user()->id); }
            return response()->json($this->clean($this->query($spec)->where('id',$id)->first()));
        });
    }
    /** One free plan per product; its price must stay at zero because customers take it without the owner. */
    private function selfService(string $id,object $plan): void
    {
        if (!($plan->self_service??false) || ($plan->status??'active')!=='active') return;
        abort_if(DB::table('catalog.app_settings')->where('product_id',$plan->product_id)->exists(),409,'Las apps ya empiezan solas con su prueba gratis; no necesitan este plan.');
        abort_unless($plan->deployment==='local',422,'La cuenta gratis solo existe para programas instalados en el equipo del cliente.');
        DB::table('catalog.products')->where('id',$plan->product_id)->lockForUpdate()->first();
        abort_if(DB::table('catalog.plans')->where('product_id',$plan->product_id)->where('self_service',true)->where('status','active')->where('id','<>',$id)->exists(),409,'Este producto ya tiene un plan gratis. Edita ese plan.');
        $v=DB::table('catalog.plan_versions')->where('plan_id',$id)->orderByDesc('version')->first();
        abort_if($v && ($v->billing_cycle!=='once' || (int)$v->price_minor!==0),409,'Un plan con precio no puede ser la cuenta gratis.');
    }
    public function publishPlan(Request $request,string $plan)
    {
        abort_unless(Str::isUuid($plan),404);
        $data=$request->validate(['price_minor'=>'required|integer|min:0|max:999999999999','currency'=>'required|regex:/^[A-Z]{3}$/','billing_cycle'=>'required|in:once,monthly,yearly,trial','max_installations'=>'required|integer|min:1|max:10000','max_devices'=>'sometimes|integer|min:1|max:10000','max_sessions'=>'sometimes|integer|min:1|max:10000','max_sessions_per_user'=>'sometimes|integer|min:1|max:10000','entitlements'=>'present|array|max:200']);
        return DB::transaction(function () use ($data,$request,$plan) {
            $parent=DB::table('catalog.plans')->where('id',$plan)->lockForUpdate()->first(); abort_unless($parent,404); abort_unless($parent->status==='active',409,'Plan archivado.');
            abort_if($parent->self_service && ($data['billing_cycle']!=='once' || (int)$data['price_minor']!==0),422,'La cuenta gratis no puede tener precio ni vencimiento.');
            $features=DB::table('catalog.features')->where('product_id',$parent->product_id)->pluck('kind','code');
            foreach ($data['entitlements'] as $key=>$value) {
                $kind=$features[$key]??null;
                if (!$kind || ($kind==='boolean'&&!is_bool($value)) || ($kind==='limit'&&(!is_int($value)||$value<0||$value>1000000))) throw ValidationException::withMessages(['entitlements'=>"Valor o funcionalidad inválida: $key"]);
            }
            $limits=AccessSeats::limits((object)[...$data,'entitlements'=>json_encode($data['entitlements'])]);
            if ($limits['max_sessions']>$limits['max_devices']||$limits['max_sessions_per_user']>$limits['max_sessions']) throw ValidationException::withMessages(['max_sessions'=>'Las sesiones por usuario no pueden superar las sesiones simultáneas, ni estas los dispositivos.']);
            $data=array_merge($data,$limits);
            $id=(string)Str::uuid(); $version=(int)DB::table('catalog.plan_versions')->where('plan_id',$plan)->max('version')+1;
            DB::table('catalog.plan_versions')->insert(['id'=>$id,'plan_id'=>$plan,'version'=>$version,...$data,'entitlements'=>json_encode((object)$data['entitlements'],JSON_THROW_ON_ERROR)]);
            // The trial of an app always gives the latest conditions the owner published.
            if ($data['billing_cycle']==='trial') DB::table('catalog.app_settings')->whereIn('trial_version_id',DB::table('catalog.plan_versions')->select('id')->where('plan_id',$plan))->update(['trial_version_id'=>$id,'updated_at'=>now()]);
            Audit::record('plan-version.published',$id,['plan_id'=>$plan,'version'=>$version],$request->user()->id);
            return response()->json($this->clean(DB::table('catalog.plan_versions')->where('id',$id)->first()),201);
        });
    }
    public function issue(Request $request)
    {
        $data=$request->validate(['customer_id'=>'required|uuid','plan_version_id'=>'required|uuid','starts_at'=>'sometimes|date','expires_at'=>'nullable|date']);
        return DB::transaction(fn()=>response()->json(app(LicenseIssuer::class)->issue($data,$request->user()->id),201)->header('Cache-Control','no-store'));
    }
    public function revealKey(Request $request,string $id)
    {
        abort_unless(Str::isUuid($id),404);
        $data=$request->validate(['password'=>'required|string|max:72']);
        $owner=$request->user();
        if (strlen($data['password'])>72 || !Hash::check($data['password'],$owner->password)) {
            Audit::record('license.key_reveal_denied',$id,[],$owner->id);
            throw ValidationException::withMessages(['password'=>'Contraseña incorrecta.']);
        }
        return DB::transaction(function () use ($id,$owner) {
            $row=DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404); abort_if($row->status==='revoked',409,'Licencia revocada.');
            abort_unless($row->activation_key_encrypted,409,'Esta licencia antigua solo tiene un hash. Rota su clave para poder recuperarla.');
            try { $key=Crypt::decryptString($row->activation_key_encrypted); }
            catch (\Illuminate\Contracts\Encryption\DecryptException $e) { abort(409,'No se puede descifrar con la clave actual de la aplicación. Rota la clave.'); }
            abort_unless(hash_equals($row->key_hash,hash('sha256',$key)),409,'Clave inconsistente. Rota la clave.');
            Audit::record('license.key_revealed',$id,[],$owner->id);
            return response()->json(['activation_key'=>$key])->header('Cache-Control','no-store');
        });
    }
    public function licenseStatus(Request $request,string $id)
    {
        abort_unless(Str::isUuid($id),404); $data=$request->validate(['status'=>'required|in:active,suspended,revoked']);
        return DB::transaction(function () use ($id,$data,$request) {
            $row=DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first(); abort_unless($row,404);
            abort_if($row->status==='revoked' && $data['status']!=='revoked',409,'La revocación es irreversible.');
            DB::table('licensing.licenses')->where('id',$id)->update(['status'=>$data['status'],'updated_at'=>now()]);
            if ($data['status']!=='active') { DB::table('distribution.downloads')->where('license_id',$id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at'=>now()]); \App\Services\CloudTickets::revokePending($id); AccessSeats::close(['license_id'=>$id],'license_inactive'); }
            if ($data['status']==='revoked') AccessSeats::revoke(['license_id'=>$id]);
            if ($data['status']==='revoked') { DB::table('licensing.installations')->where('license_id',$id)->update(['status'=>'revoked']); DB::table('billing.subscriptions')->where('license_id',$id)->update(['status'=>'cancelled','updated_at'=>now()]); }
            Audit::record('license.status',$id,$data,$request->user()->id); return response()->json($this->clean(DB::table('licensing.license_summary')->where('id',$id)->first()));
        });
    }
    public function renew(Request $request,string $id)
    {
        abort_unless(Str::isUuid($id),404); $data=$request->validate(['expires_at'=>'required|date|after:now']);
        return DB::transaction(function () use ($id,$data,$request) {
            $row=DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first(); abort_unless($row,404);
            $end=\Carbon\CarbonImmutable::parse($data['expires_at'])->utc();
            abort_if($row->status==='revoked'||!$row->expires_at||$end->lte(\Carbon\CarbonImmutable::parse($row->expires_at)),409,'No se puede renovar esta licencia con esa fecha.');
            DB::table('licensing.licenses')->where('id',$id)->update(['expires_at'=>$end,'updated_at'=>now()]);
            DB::table('billing.subscriptions')->where('license_id',$id)->update(['next_due_at'=>$end,'updated_at'=>now()]);
            Audit::record('license.renewed',$id,['expires_at'=>$end->toIso8601String()],$request->user()->id); return response()->json($this->clean(DB::table('licensing.license_summary')->where('id',$id)->first()));
        });
    }
    public function changePlan(Request $request,string $id)
    {
        abort_unless(Str::isUuid($id),404);
        $data=$request->validate(['plan_version_id'=>'required|uuid']);
        return DB::transaction(function () use ($id,$data,$request) {
            $row=DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first(); abort_unless($row,404);
            abort_if($row->status==='revoked',409,'Licencia revocada.');
            $old=DB::table('licensing.license_summary')->where('id',$id)->first();
            $new=DB::table('catalog.plan_versions as v')->join('catalog.plans as p','p.id','=','v.plan_id')->join('catalog.products as pr','pr.id','=','p.product_id')->where('v.id',$data['plan_version_id'])->select('v.*','p.product_id','p.deployment','p.status as plan_status','pr.status as product_status')->first();
            abort_unless($new,422,'Versión inexistente.');
            abort_unless($new->product_id===$old->product_id && $new->deployment===$old->deployment && $new->billing_cycle===$old->billing_cycle && $new->currency===$old->currency && $new->plan_status==='active' && $new->product_status==='active',409,'El nuevo plan debe ser del mismo producto, modalidad, moneda y ciclo; debe estar activo.');
            abort_if(\App\Services\InstallationCapacity::reserved($id)->count()>(int)$new->max_installations,409,'Revoca las instalaciones excedentes antes de cambiar de plan.');
            $limits=AccessSeats::limits($new);
            abort_if(AccessSeats::devices($id)->count()>$limits['max_devices'],409,'Revoca los dispositivos excedentes antes de cambiar de plan.');
            $active=AccessSeats::reserved($id);
            abort_if((clone $active)->count()>$limits['max_sessions'] || (clone $active)->select('s.user_ref')->groupBy('s.user_ref')->havingRaw('count(*) > ?',[$limits['max_sessions_per_user']])->exists(),409,'Cierra las sesiones excedentes antes de cambiar de plan.');
            DB::table('licensing.licenses')->where('id',$id)->update(['plan_version_id'=>$new->id,'updated_at'=>now()]);
            Audit::record('license.plan_changed',$id,['from'=>$row->plan_version_id,'to'=>$new->id],$request->user()->id);
            return response()->json($this->clean(DB::table('licensing.license_summary')->where('id',$id)->first()));
        });
    }
    public function rotateKey(Request $request,string $id)
    {
        abort_unless(Str::isUuid($id),404);
        $data=$request->validate(['password'=>'required|string|max:72']);
        $owner=$request->user();
        if (strlen($data['password'])>72 || !Hash::check($data['password'],$owner->password)) {
            Audit::record('license.key_rotation_denied',$id,[],$owner->id);
            throw ValidationException::withMessages(['password'=>'Contraseña incorrecta.']);
        }
        return DB::transaction(function () use ($id,$request) {
            $row=DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first(); abort_unless($row,404); abort_if($row->status==='revoked',409,'Licencia revocada.');
            $key=\App\Services\ActivationKey::forVersion($row->plan_version_id);
            DB::table('licensing.licenses')->where('id',$id)->update(['key_hash'=>hash('sha256',$key),'key_hint'=>substr($key,-8),'activation_key_encrypted'=>Crypt::encryptString($key),'updated_at'=>now()]);
            DB::table('licensing.app_marks')->where('kind','account')->where('license_id',$id)->delete(); // Joined with the old key.
            \App\Services\CloudTickets::revokePending($id);
            DB::table('distribution.downloads')->where('license_id',$id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at'=>now()]);
            Audit::record('license.key_rotated',$id,[],$request->user()->id); return response()->json(['activation_key'=>$key])->header('Cache-Control','no-store');
        });
    }
    public function revokeInstallation(Request $request,string $id)
    {
        abort_unless(Str::isUuid($id),404);
        return DB::transaction(function () use ($id,$request) {
            $installation=DB::table('licensing.installations')->where('id',$id)->first(); abort_unless($installation,404);
            DB::table('licensing.licenses')->where('id',$installation->license_id)->lockForUpdate()->first();
            DB::table('licensing.installations')->where('id',$id)->update(['status'=>'revoked']); AccessSeats::revoke(['installation_id'=>$id]); Audit::record('installation.revoked',$id,[],$request->user()->id); return response()->noContent();
        });
    }
    public function dashboard()
    {
        return response()->json(['customers'=>DB::table('core.customers')->count(),'products'=>DB::table('catalog.products')->count(),'plans'=>DB::table('catalog.plans')->count(),'active_licenses'=>DB::table('licensing.license_summary')->where('status','active')->where('customer_status','active')->where('product_status','active')->where('starts_at','<=',now())->where(fn($q)=>$q->whereNull('expires_at')->orWhere('expires_at','>',now()))->count(),'active_installations'=>DB::table('licensing.installations')->where('status','active')->count(),'pending_sales'=>DB::table('billing.sales')->where('status','pending')->count(),'payments_by_currency'=>DB::table('billing.payments')->selectRaw('currency, sum(amount_minor) as total_minor')->groupBy('currency')->get()]);
    }
}
