<?php
namespace App\Http\Controllers;

use App\Services\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RenewalController extends Controller
{
    private function eligible(string $id) {
        $l=DB::table('licensing.license_summary')->where('id',$id)->first(); abort_unless($l,404);
        abort_unless($l->status==='active'&&$l->customer_status==='active'&&$l->product_status==='active'&&$l->expires_at&&in_array($l->billing_cycle,['monthly','yearly'],true),409,'Solo se cobran renovaciones de licencias recurrentes activas.');
        abort_unless(DB::table('billing.subscriptions')->where('license_id',$id)->where('status','active')->exists(),409,'Suscripción no activa.');
        return $l;
    }
    private function nextExpiry($l,CarbonImmutable $now): CarbonImmutable {
        $old=CarbonImmutable::parse($l->expires_at)->utc(); $base=$old->gt($now)?$old:$now;
        return $l->billing_cycle==='monthly'?$base->addMonthNoOverflow():$base->addYearNoOverflow();
    }
    public function quote(string $id) {
        abort_unless(Str::isUuid($id),404); $l=$this->eligible($id);
        return response()->json(['license_id'=>$id,'product_code'=>$l->product_code,'plan_code'=>$l->plan_code,'plan_version_id'=>$l->plan_version_id,
            'price_minor'=>(int)$l->price_minor,'currency'=>$l->currency,'billing_cycle'=>$l->billing_cycle,
            'previous_expires_at'=>CarbonImmutable::parse($l->expires_at)->utc()->format('Y-m-d\\TH:i:s.uP'),
            'estimated_expires_at'=>$this->nextExpiry($l,CarbonImmutable::now('UTC'))->toIso8601String()])->header('Cache-Control','no-store');
    }
    public function pay(Request $request,string $id) {
        abort_unless(Str::isUuid($id),404); $id=strtolower($id);
        $d=$request->validate(['id'=>'required|uuid','plan_version_id'=>'required|uuid','previous_expires_at'=>'required|date','discount_minor'=>'required|integer|min:0|max:999999999999','discount_reason'=>'nullable|string|max:250','reference'=>'required|string|max:150']);
        $d['id']=strtolower($d['id']);$d['reference']=trim($d['reference']);$d['discount_reason']=trim($d['discount_reason']??'')?:null;
        return DB::transaction(function() use($id,$d,$request){
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text), 0))',['renewal:'.$d['id']]);
            abort_unless(DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first(),404);
            $old=DB::table('billing.renewals as r')->join('billing.payments as p','p.id','=','r.payment_id')->where('r.id',$d['id'])->select('r.*','p.reference')->first();
            if($old){
                abort_unless($old->license_id===$id&&$old->plan_version_id===strtolower($d['plan_version_id'])&&CarbonImmutable::parse($old->previous_expires_at)->eq(CarbonImmutable::parse($d['previous_expires_at']))&&(int)$old->discount_minor===(int)$d['discount_minor']&&$old->discount_reason===$d['discount_reason']&&$old->reference===$d['reference'],409,'Identificador de renovación ya utilizado.');
                return response()->json($old)->header('Cache-Control','no-store');
            }
            $l=$this->eligible($id);
            abort_unless($l->plan_version_id===strtolower($d['plan_version_id'])&&CarbonImmutable::parse($l->expires_at)->eq(CarbonImmutable::parse($d['previous_expires_at'])),409,'El plan o vencimiento cambió. Actualiza la cotización.');
            if($d['discount_minor']>(int)$l->price_minor||($d['discount_minor']>0&&!$d['discount_reason'])||!$d['reference']) throw ValidationException::withMessages(['discount_minor'=>'Descuento inválido o sin motivo, o referencia vacía.']);
            abort_if(DB::table('billing.payments')->where('license_id',$id)->whereRaw('btrim(reference) = ?',[$d['reference']])->exists(),409,'La referencia de pago ya fue registrada para esta licencia.');
            $now=CarbonImmutable::now('UTC');$end=$this->nextExpiry($l,$now);$payment=(string)Str::uuid();
            DB::table('billing.payments')->insert(['id'=>$payment,'license_id'=>$id,'amount_minor'=>(int)$l->price_minor-(int)$d['discount_minor'],'currency'=>$l->currency,'reference'=>$d['reference'],'paid_at'=>$now]);
            DB::table('billing.renewals')->insert(['id'=>$d['id'],'license_id'=>$id,'plan_version_id'=>$l->plan_version_id,'payment_id'=>$payment,'previous_expires_at'=>$l->expires_at,'expires_at'=>$end,'price_minor'=>$l->price_minor,'discount_minor'=>$d['discount_minor'],'discount_reason'=>$d['discount_reason'],'currency'=>$l->currency]);
            DB::table('licensing.licenses')->where('id',$id)->update(['expires_at'=>$end,'updated_at'=>$now]);
            DB::table('billing.subscriptions')->where('license_id',$id)->update(['next_due_at'=>$end,'updated_at'=>$now]);
            Audit::record('license.renewal_paid',$id,['renewal_id'=>$d['id'],'payment_id'=>$payment,'expires_at'=>$end->toIso8601String()],$request->user()->id);
            return response()->json(DB::table('billing.renewals')->where('id',$d['id'])->first(),201)->header('Cache-Control','no-store');
        });
    }
}
