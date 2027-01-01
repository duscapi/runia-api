<?php
namespace App\Http\Controllers;
use App\Services\{AccountProof,Audit,InstallationAccess,InstallationProof,LeaseSigner,LicenseIssuer,PlanUpgrade};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
/** What a customer can do from the product: open a free account and ask for a plan. Never grants anything paid. */
class AccountController extends Controller
{
    public function __construct(private LeaseSigner $signer) {}
    public function signup(Request $request,LicenseIssuer $issuer)
    {
        $d=$request->validate(['product'=>'required|regex:/^[a-z][a-z0-9_-]*$/|max:60','deployment'=>'required|in:local,cloud','client_id'=>'required|uuid','public_key'=>'required|string|size:43','name'=>'required|string|max:150','tax_id'=>['required','string','regex:/^[A-Za-z0-9-]{8,20}$/D'],'email'=>'required|email|max:254','label'=>['nullable','string','regex:/^[A-Za-z0-9._-]{1,100}$/D'],'timestamp'=>'required|integer','nonce'=>'required|uuid','signature'=>'required|string|size:86']);
        abort_unless(InstallationProof::decode($d['public_key'],SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)!==null,422,'Clave pública inválida.');
        abort_if(abs(time()-(int)$d['timestamp'])>60,401,'Solicitud fuera de la ventana temporal.');
        abort_unless(InstallationProof::verify($d['public_key'],$d['signature'],AccountProof::signup($d)),401,'Firma de registro inválida.');
        $client=strtolower($d['client_id']);
        return DB::transaction(function () use ($d,$client,$issuer) {
            // One queue for every signup: the daily limit and the RUC are checked without races.
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('runia:signup',0))");
            $version=DB::table('catalog.plan_versions as v')->join('catalog.plans as p','p.id','=','v.plan_id')->join('catalog.products as pr','pr.id','=','p.product_id')
                ->where('pr.code',$d['product'])->where('pr.status','active')->where('p.self_service',true)->where('p.status','active')->where('p.deployment',$d['deployment'])
                ->orderByDesc('v.version')->select('v.*','p.product_id')->first();
            abort_unless($version && $version->billing_cycle==='once' && (int)$version->price_minor===0,403,'Las cuentas gratis no están disponibles ahora. Pide una clave a tu proveedor.');
            // A lost answer is repeated with the same installation key: return the same account.
            $mine=DB::table('licensing.installations as i')->join('licensing.license_summary as l','l.id','=','i.license_id')->join('core.customers as c','c.id','=','l.customer_id')
                ->where('i.client_id',$client)->where('i.public_key',$d['public_key'])->where('i.status','active')->where('c.tax_id',$d['tax_id'])->where('l.product_id',$version->product_id)->where('l.status','active')->where('l.customer_status','active')
                ->select('i.id as installation_id','l.*')->first();
            $credential='runia_ins_'.bin2hex(random_bytes(32));
            if ($mine && PlanUpgrade::isFree($mine)) {
                DB::table('licensing.installations')->where('id',$mine->installation_id)->update(['credential_hash'=>hash('sha256',$credential)]);
                return $this->answer($mine->id,$mine->installation_id,$credential);
            }
            // One account per product. A customer of another product may start here too, if the email is the one on file.
            $known=DB::table('core.customers')->where('tax_id',$d['tax_id'])->orderBy('created_at')->get();
            $taken=DB::table('licensing.license_summary')->whereIn('customer_id',$known->pluck('id'))->where('product_id',$version->product_id)->exists();
            $same=$known->first(fn($c)=>$c->status==='active' && strtolower((string)$c->email)===strtolower($d['email']));
            abort_if($taken || ($known->isNotEmpty() && !$same),409,'Este RUC ya tiene una cuenta. Pide tu clave a tu proveedor y elige «Ya pagué un plan y tengo una clave».');
            abort_if(DB::table('security.audit_logs')->where('action','account.opened')->where('created_at','>=',now()->subDay())->count()>=(int)config('runia.signup_daily'),403,'Hoy ya no se pueden crear más cuentas gratis. Inténtalo mañana o pide una clave a tu proveedor.');
            $customer=$same->id??(string)Str::uuid();
            if (!$same) DB::table('core.customers')->insert(['id'=>$customer,'name'=>$d['name'],'email'=>strtolower($d['email']),'tax_id'=>$d['tax_id']]);
            $license=$issuer->issue(['customer_id'=>$customer,'plan_version_id'=>$version->id],null)['license'];
            $id=(string)Str::uuid();
            DB::table('licensing.installations')->insert(['id'=>$id,'license_id'=>$license->id,'client_id'=>$client,'label'=>$d['label']??null,'credential_hash'=>hash('sha256',$credential),'public_key'=>$d['public_key'],'last_seen_at'=>now()]);
            Audit::record('account.opened',$license->id); Audit::record('installation.activated',$id,['license_id'=>$license->id]);
            return $this->answer($license->id,$id,$credential);
        });
    }
    private function answer(string $license,string $installation,string $credential)
    {
        $l=DB::table('licensing.license_summary')->where('id',$license)->first(); $i=DB::table('licensing.installations')->where('id',$installation)->first();
        return response()->json(['license_id'=>$license,'installation_id'=>$installation,'installation_credential'=>$credential,...app(LicensingController::class)->lease($l,$i)],201)->header('Cache-Control','no-store');
    }
    private function pending(string $license): ?object
    {
        return DB::table('billing.sales as s')->join('catalog.plan_versions as v','v.id','=','s.plan_version_id')->join('catalog.plans as p','p.id','=','v.plan_id')
            ->where('s.upgrade_license_id',$license)->where('s.status','pending')->select('s.id','s.plan_version_id','p.name as plan','s.total_minor','s.currency','v.billing_cycle','s.created_at')->first();
    }
    private function overview(object $l): array
    {
        $free=PlanUpgrade::isFree($l);
        $names=DB::table('catalog.features')->where('product_id',$l->product_id)->orderBy('created_at')->get(['code','name','kind']);
        $view=fn($v)=>['plan_version_id'=>$v->id,'name'=>$v->plan_name,'price_minor'=>(int)$v->price_minor,'currency'=>$v->currency,'billing_cycle'=>$v->billing_cycle,'entitlements'=>json_decode($v->entitlements)];
        $current=DB::table('catalog.plan_versions as v')->join('catalog.plans as p','p.id','=','v.plan_id')->where('v.id',$l->plan_version_id)->select('v.*','p.name as plan_name')->first();
        return ['current'=>$view($current)+['free'=>$free,'expires_at'=>$l->expires_at],'features'=>$names,'plans'=>$free?PlanUpgrade::offers($l->product_id,$l->deployment)->get()->map($view):[],'pending'=>$this->pending($l->id)];
    }
    public function plans(Request $request)
    {
        $d=$request->validate(InstallationAccess::rules());
        return DB::transaction(function () use ($d,$request) {
            [,$l]=InstallationAccess::authorize($d,$request->bearerToken(),AccountProof::message('plans',$d));
            return response()->json($this->overview($l))->header('Cache-Control','no-store');
        });
    }
    /** Leaves a pending sale for the owner. The licence changes only when the owner records the payment. */
    public function request(Request $request)
    {
        $d=$request->validate(InstallationAccess::rules()+['plan_version_id'=>'required|uuid']);
        return DB::transaction(function () use ($d,$request) {
            [,$l]=InstallationAccess::authorize($d,$request->bearerToken(),AccountProof::message('plan-request',$d));
            abort_unless(PlanUpgrade::isFree($l),409,'Pide el cambio de plan a tu proveedor.');
            $v=PlanUpgrade::offers($l->product_id,$l->deployment)->where('v.id',strtolower($d['plan_version_id']))->first();
            abort_unless($v,409,'Este plan ya no está disponible. Actualiza la página.');
            $old=$this->pending($l->id);
            if (!$old || $old->plan_version_id!==$v->id) {
                if ($old) { DB::table('billing.sales')->where('id',$old->id)->update(['status'=>'cancelled','updated_at'=>now()]); Audit::record('sale.cancelled',$old->id); }
                $id=(string)Str::uuid();
                DB::table('billing.sales')->insert(['id'=>$id,'customer_id'=>$l->customer_id,'plan_version_id'=>$v->id,'price_minor'=>$v->price_minor,'discount_minor'=>0,'currency'=>$v->currency,'upgrade_license_id'=>$l->id]);
                Audit::record('account.plan_requested',$id);
            }
            return response()->json($this->overview($l),201)->header('Cache-Control','no-store');
        });
    }
}
