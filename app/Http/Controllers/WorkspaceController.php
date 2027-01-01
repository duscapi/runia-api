<?php
namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Private owner-only read models. No licensing credentials or encrypted keys. */
class WorkspaceController extends Controller
{
    private function validLicenses($q) {
        return $q->where('status','active')->where('customer_status','active')->where('product_status','active')
            ->where('starts_at','<=',now())->where(fn($q)=>$q->whereNull('expires_at')->orWhere('expires_at','>',now()));
    }
    private function totals($q,string $column) {
        return $q->selectRaw("currency, sum($column) as total_minor")->groupBy('currency')->orderBy('currency')->get();
    }
    public function profile(string $kind,string $id) {
        abort_unless(in_array($kind,['customers','products'],true)&&Str::isUuid($id),404);
        $isCustomer=$kind==='customers';
        $entity=DB::table($isCustomer?'core.customers':'catalog.products')->where('id',$id)->first(); abort_unless($entity,404);
        $scope=$isCustomer?'customer_id':'product_id';
        $licenses=DB::table('licensing.license_summary')->where($scope,$id);
        $licenseIds=(clone $licenses)->select('id');
        $sales=DB::table('billing.sales');
        if($isCustomer) $sales->where('customer_id',$id);
        else $sales->whereIn('plan_version_id',DB::table('catalog.plan_versions as v')->join('catalog.plans as p','p.id','=','v.plan_id')->where('p.product_id',$id)->select('v.id'));
        $payments=DB::table('billing.payments')->whereIn('license_id',clone $licenseIds);
        $counts=['licenses'=>(clone $licenses)->count(),'valid_licenses'=>$this->validLicenses(clone $licenses)->count(),
            'installations'=>DB::table('licensing.installations')->whereIn('license_id',clone $licenseIds)->count(),
            'active_installations'=>DB::table('licensing.installations')->whereIn('license_id',clone $licenseIds)->where('status','active')->count(),
            'sales'=>(clone $sales)->count(),'pending_sales'=>(clone $sales)->where('status','pending')->count(),
            'payments'=>(clone $payments)->count(),'renewals'=>DB::table('billing.renewals')->whereIn('license_id',clone $licenseIds)->count(),'subscriptions'=>DB::table('billing.subscriptions')->whereIn('license_id',clone $licenseIds)->count()];
        if(!$isCustomer) foreach(['plans'=>'catalog.plans','features'=>'catalog.features','releases'=>'distribution.releases'] as $k=>$table) $counts[$k]=DB::table($table)->where('product_id',$id)->count();
        return response()->json(['entity'=>$entity,'counts'=>$counts,'paid'=>$this->totals($payments,'amount_minor'),
            'pending'=>$this->totals((clone $sales)->where('status','pending'),'total_minor')])->header('Cache-Control','no-store');
    }
    public function reports(Request $request) {
        $d=$request->validate(['months'=>'sometimes|integer|min:1|max:24']);
        $months=(int)($d['months']??12); $zone=config('runia.timezone'); $end=CarbonImmutable::now($zone)->startOfMonth()->addMonth(); $start=$end->subMonths($months);
        $payments=DB::table('billing.payments')->where('paid_at','>=',$start)->where('paid_at','<',$end);
        $sales=DB::table('billing.sales')->where('created_at','>=',$start)->where('created_at','<',$end);
        return response()->json(['from'=>$start->toIso8601String(),'until'=>$end->toIso8601String(),'first_month'=>$start->format('Y-m'),
            'paid'=>$this->totals(clone $payments,'amount_minor'),
            'monthly'=>(clone $payments)->selectRaw("to_char(paid_at AT TIME ZONE ?,'YYYY-MM') as month, currency, sum(amount_minor) as total_minor",[$zone])->groupBy('month','currency')->orderBy('month')->get(),
            'pending'=>$this->totals(DB::table('billing.sales')->where('status','pending'),'total_minor'),
            'discounts'=>$this->totals((clone $sales)->where('status','paid'),'discount_minor'),
            'sales_by_status'=>(clone $sales)->selectRaw('status, count(*) as count')->groupBy('status')->get(),
            'by_product'=>(clone $payments)->join('licensing.license_summary as l','l.id','=','billing.payments.license_id')->join('catalog.products as p','p.id','=','l.product_id')->selectRaw('p.id, p.name, billing.payments.currency, sum(billing.payments.amount_minor) as total_minor')->groupBy('p.id','p.name','billing.payments.currency')->orderBy('p.name')->get()]);
    }
    public function alerts() {
        $base=DB::table('licensing.license_summary')->where('status','active')->whereNotNull('expires_at');
        $expired=(clone $base)->where('expires_at','<=',now());
        $expiring=(clone $base)->where('expires_at','>',now())->where('expires_at','<=',now()->addDays(30));
        // Both sales and customers have a status column; qualify the filter before joining.
        $pending=DB::table('billing.sales')->where('billing.sales.status','pending');
        $offline=DB::table('licensing.installations')->where('status','active')->where(fn($q)=>$q->whereNull('last_seen_at')->orWhereRaw('last_seen_at < '.\App\Services\InstallationCapacity::SILENT));
        return response()->json(['counts'=>['expired'=>(clone $expired)->count(),'expiring'=>(clone $expiring)->count(),'pending'=>(clone $pending)->count(),'offline'=>(clone $offline)->count()],
            'expired'=>$expired->select('id','product_code','plan_code','expires_at')->orderBy('expires_at')->limit(10)->get(),
            'expiring'=>$expiring->select('id','product_code','plan_code','expires_at')->orderBy('expires_at')->limit(10)->get(),
            'pending'=>$pending->join('core.customers as c','c.id','=','billing.sales.customer_id')->select('billing.sales.id','c.name as customer_name','billing.sales.total_minor','billing.sales.currency','billing.sales.created_at')->orderBy('billing.sales.created_at')->limit(10)->get(),
            'offline'=>$offline->select('id','label','license_id','last_seen_at')->orderByRaw('last_seen_at ASC NULLS FIRST')->limit(10)->get()]);
    }
}
