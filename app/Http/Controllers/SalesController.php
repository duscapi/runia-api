<?php
namespace App\Http\Controllers;
use App\Services\Audit;
use App\Services\ListQuery;
use App\Services\LicenseIssuer;
use App\Services\PlanUpgrade;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class SalesController extends Controller
{
    public function __construct(private LicenseIssuer $issuer) {}
    private function query() {
        return DB::table('billing.sales as s')->join('core.customers as c','c.id','=','s.customer_id')
            ->join('catalog.plan_versions as v','v.id','=','s.plan_version_id')->join('catalog.plans as p','p.id','=','v.plan_id')
            ->join('catalog.products as pr','pr.id','=','p.product_id')
            ->select('s.*','c.name as customer_name','pr.name as product_name','p.name as plan_name','p.deployment','v.version','v.billing_cycle');
    }
    public function index(Request $request) {
        $data=$request->validate(['status'=>'sometimes|in:pending,paid,cancelled','customer_id'=>'sometimes|uuid','product_id'=>'sometimes|uuid','deployment'=>'sometimes|in:local,cloud']);
        $q=$this->query();
        foreach (['status'=>'s.status','customer_id'=>'s.customer_id','product_id'=>'pr.id','deployment'=>'p.deployment'] as $key=>$column) if(isset($data[$key])) $q->where($column,$data[$key]);
        $size=ListQuery::apply($q,$request,['s.id','c.name','c.email','pr.name','p.name'],['created_at'=>'s.created_at','customer_name'=>'c.name','product_name'=>'pr.name','total_minor'=>'s.total_minor','discount_minor'=>'s.discount_minor'],'s.created_at','s.id');
        return $q->paginate($size);
    }
    public function show(string $id) { abort_unless(Str::isUuid($id),404); $row=$this->query()->where('s.id',$id)->first(); abort_unless($row,404); return response()->json($row); }
    public function store(Request $request) {
        $d=$request->validate(['id'=>'required|uuid','customer_id'=>'required|uuid','plan_version_id'=>'required|uuid','discount_minor'=>'required|integer|min:0|max:999999999999','discount_reason'=>'nullable|string|max:250','payment_reference'=>'nullable|string|max:150','upgrade_license_id'=>'nullable|uuid']);
        $d['upgrade_license_id']=isset($d['upgrade_license_id'])?strtolower($d['upgrade_license_id']):null;
        $d['discount_reason']=isset($d['discount_reason']) ? (trim($d['discount_reason']) ?: null) : null;
        $d['payment_reference']=isset($d['payment_reference']) ? trim($d['payment_reference']) : null;
        foreach (['id','customer_id','plan_version_id'] as $field) $d[$field]=strtolower($d[$field]);
        return DB::transaction(function () use ($d,$request) {
            // Serialize duplicate requests for the same client-generated sale UUID.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text), 0))',[$d['id']]);
            $old=DB::table('billing.sales')->where('id',$d['id'])->first();
            if($old) {
                abort_unless($old->customer_id===$d['customer_id'] && $old->plan_version_id===$d['plan_version_id'] && (int)$old->discount_minor===(int)$d['discount_minor'] && $old->discount_reason===($d['discount_reason']??null) && $old->upgrade_license_id===$d['upgrade_license_id'],409,'Identificador de venta ya utilizado con otros datos.');
                // An idempotent retry must not silently report a payment that never occurred.
                if ($d['payment_reference']!==null && $d['payment_reference']!=='') {
                    abort_unless($old->status==='paid',409,'La venta ya existe. Confirma el cobro desde su detalle.');
                    $previous=DB::table('billing.payments')->where('id',$old->payment_id)->value('reference');
                    abort_unless(is_string($previous) && trim($previous)===$d['payment_reference'],409,'La venta ya fue pagada con otra referencia.');
                }
                return response()->json(['sale'=>$this->query()->where('s.id',$old->id)->first()])->header('Cache-Control','no-store');
            }
            $v=DB::table('catalog.plan_versions as v')->join('catalog.plans as p','p.id','=','v.plan_id')->join('catalog.products as pr','pr.id','=','p.product_id')->where('v.id',$d['plan_version_id'])->select('v.*','p.status as plan_status','pr.status as product_status')->first();
            $c=DB::table('core.customers')->where('id',$d['customer_id'])->first();
            abort_unless($v&&$c,422,'Cliente o plan inexistente.');
            abort_unless($c->status==='active'&&$v->plan_status==='active'&&$v->product_status==='active',409,'Cliente, plan o producto inactivo.');
            abort_if($v->billing_cycle==='trial',422,'Las pruebas se emiten como licencia manual.');
            if($d['discount_minor']>(int)$v->price_minor || ($d['discount_minor']>0 && !trim($d['discount_reason']??''))) throw ValidationException::withMessages(['discount_minor'=>'El descuento no puede superar el precio y requiere motivo.']);
            if($d['upgrade_license_id']) {
                DB::table('licensing.licenses')->where('id',$d['upgrade_license_id'])->lockForUpdate()->first();
                $current=PlanUpgrade::check($d['upgrade_license_id'],$d['plan_version_id'],$d['customer_id']);
                abort_unless(PlanUpgrade::offers($current->product_id,$current->deployment)->where('v.id',$d['plan_version_id'])->exists(),409,'Elige un plan vigente del mismo producto.');
                abort_if(DB::table('billing.sales')->where('upgrade_license_id',$d['upgrade_license_id'])->where('status','pending')->exists(),409,'Este cliente ya pidió un plan. Regístrale el pago desde Ventas.');
            }
            DB::table('billing.sales')->insert(['id'=>$d['id'],'upgrade_license_id'=>$d['upgrade_license_id'],'customer_id'=>$d['customer_id'],'plan_version_id'=>$d['plan_version_id'],'price_minor'=>$v->price_minor,'discount_minor'=>$d['discount_minor'],'discount_reason'=>$d['discount_reason']??null,'currency'=>$v->currency]);
            Audit::record('sale.created',$d['id'],['discount_minor'=>$d['discount_minor']],$request->user()->id);
            $sale=DB::table('billing.sales')->where('id',$d['id'])->lockForUpdate()->first();
            if(isset($d['payment_reference']) && trim($d['payment_reference'])!=='') return $this->settle($sale,$d['payment_reference'],$request->user()->id,201);
            return response()->json(['sale'=>$this->query()->where('s.id',$sale->id)->first()],201)->header('Cache-Control','no-store');
        });
    }
    private function settle($sale,string $reference,int $actor,int $code=200) {
        $reference=trim($reference);
        abort_if($reference==='',422,'Referencia requerida.');
        abort_if($sale->status==='cancelled',409,'Venta cancelada.');
        if($sale->status==='paid') {
            $previous=DB::table('billing.payments')->where('id',$sale->payment_id)->value('reference');
            abort_unless(is_string($previous) && trim($previous)===$reference,409,'La venta ya fue pagada con otra referencia.');
            return response()->json(['sale'=>$this->query()->where('s.id',$sale->id)->first()])->header('Cache-Control','no-store');
        }
        $v=DB::table('catalog.plan_versions')->where('id',$sale->plan_version_id)->first();
        $start=CarbonImmutable::now('UTC');
        $end=match($v->billing_cycle){'monthly'=>$start->addMonthNoOverflow(),'yearly'=>$start->addYearNoOverflow(),default=>null};
        if($sale->upgrade_license_id) $issued=['license'=>PlanUpgrade::apply($sale->upgrade_license_id,$v,$sale->customer_id,$actor),'upgraded'=>true];
        else $issued=$this->issuer->issue(['customer_id'=>$sale->customer_id,'plan_version_id'=>$sale->plan_version_id,'starts_at'=>$start->toIso8601String(),'expires_at'=>$end?->toIso8601String()],$actor);
        $payment=(string)Str::uuid();
        DB::table('billing.payments')->insert(['id'=>$payment,'license_id'=>$issued['license']->id,'amount_minor'=>$sale->total_minor,'currency'=>$sale->currency,'reference'=>$reference,'paid_at'=>$start]);
        DB::table('billing.sales')->where('id',$sale->id)->update(['status'=>'paid','license_id'=>$issued['license']->id,'payment_id'=>$payment,'updated_at'=>now()]);
        Audit::record('sale.paid',$sale->id,['license_id'=>$issued['license']->id,'payment_id'=>$payment,'total_minor'=>(int)$sale->total_minor],$actor);
        return response()->json(['sale'=>$this->query()->where('s.id',$sale->id)->first(),...$issued],$code)->header('Cache-Control','no-store');
    }
    public function pay(Request $request,string $id) {
        abort_unless(Str::isUuid($id),404); $d=$request->validate(['reference'=>'required|string|max:150']);
        return DB::transaction(function () use ($id,$d,$request) { $sale=DB::table('billing.sales')->where('id',$id)->lockForUpdate()->first(); abort_unless($sale,404); return $this->settle($sale,$d['reference'],$request->user()->id); });
    }
    public function cancel(Request $request,string $id) {
        abort_unless(Str::isUuid($id),404);
        return DB::transaction(function () use ($id,$request) { $sale=DB::table('billing.sales')->where('id',$id)->lockForUpdate()->first(); abort_unless($sale,404); abort_unless($sale->status==='pending',409,'Solo se cancelan ventas pendientes.'); DB::table('billing.sales')->where('id',$id)->update(['status'=>'cancelled','updated_at'=>now()]); Audit::record('sale.cancelled',$id,[],$request->user()->id); return $this->show($id); });
    }
}
