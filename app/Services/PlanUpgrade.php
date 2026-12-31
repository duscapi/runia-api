<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
/** Sells another plan to a customer who already has a licence. Same licence, same installation, no new key. */
final class PlanUpgrade
{
    public static function isFree(object $license): bool {
        return $license->billing_cycle==='once' && (int)$license->price_minor===0 && !$license->expires_at;
    }
    /** Free accounts, trials and subscriptions. A licence paid once has nothing left to charge. */
    public static function canBuy(object $license): bool {
        return self::isFree($license) || in_array($license->billing_cycle,['trial','monthly','yearly'],true);
    }
    /** Days already paid are not lost: the new period starts when they end. */
    public static function start(object $license): \Carbon\CarbonImmutable {
        $now=\Carbon\CarbonImmutable::now('UTC');
        if (!$license->expires_at || $license->billing_cycle==='trial') return $now;
        $end=\Carbon\CarbonImmutable::parse($license->expires_at)->utc();
        return $end->gt($now)?$end:$now;
    }
    /** Latest version of every plan that can be sold over an existing licence. */
    public static function offers(string $product,string $deployment) {
        return DB::table('catalog.plan_versions as v')->join('catalog.plans as p','p.id','=','v.plan_id')
            ->where('p.product_id',$product)->where('p.deployment',$deployment)->where('p.status','active')->where('p.self_service',false)
            ->whereRaw('v.version=(SELECT max(x.version) FROM catalog.plan_versions x WHERE x.plan_id=v.plan_id)')
            ->whereIn('v.billing_cycle',['once','monthly','yearly'])->where('v.price_minor','>',0)
            ->select('v.*','p.name as plan_name')->orderBy('v.price_minor')->orderBy('v.id');
    }
    /** Caller MUST hold the licence row lock. */
    public static function check(string $licenseId,string $versionId,?string $customerId=null): object {
        $l=DB::table('licensing.license_summary')->where('id',$licenseId)->first(); abort_unless($l,422,'Licencia inexistente.');
        abort_if($customerId!==null && $l->customer_id!==$customerId,422,'La licencia es de otro cliente.');
        abort_unless($l->status==='active' && $l->customer_status==='active' && $l->product_status==='active',409,'La licencia no está activa.');
        abort_unless(self::canBuy($l),409,'Esta licencia se pagó una sola vez. Para cambiarla usa «Cambiar de plan».');
        return $l;
    }
    /** @return object Updated licence summary. The caller owns the transaction and has locked the sale. */
    public static function apply(string $licenseId,object $version,string $customerId,int $actor): object {
        abort_unless(DB::table('licensing.licenses')->where('id',$licenseId)->lockForUpdate()->first(),422,'Licencia inexistente.');
        $l=self::check($licenseId,$version->id,$customerId);
        $plan=DB::table('catalog.plans')->where('id',$version->plan_id)->first();
        abort_unless($plan && $plan->product_id===$l->product_id && $plan->deployment===$l->deployment,409,'El plan debe ser del mismo producto y modalidad.');
        abort_if(InstallationCapacity::reserved($licenseId)->count()>(int)$version->max_installations,409,'Desactiva los equipos excedentes antes de pasarlo a este plan.');
        $end=match($version->billing_cycle){'monthly'=>self::start($l)->addMonthNoOverflow(),'yearly'=>self::start($l)->addYearNoOverflow(),default=>null};
        $limits=AccessSeats::limits($version); $active=AccessSeats::reserved($licenseId);
        abort_if(AccessSeats::devices($licenseId)->count()>$limits['max_devices'] || (clone $active)->count()>$limits['max_sessions'],409,'Usa más dispositivos de los que permite este plan.');
        DB::table('licensing.licenses')->where('id',$licenseId)->update(['plan_version_id'=>$version->id,'expires_at'=>$end,'updated_at'=>now()]);
        if ($end) DB::table('billing.subscriptions')->upsert([['id'=>(string)Str::uuid(),'license_id'=>$licenseId,'status'=>'active','next_due_at'=>$end,'updated_at'=>now()]],['license_id'],['status','next_due_at','updated_at']);
        else DB::table('billing.subscriptions')->where('license_id',$licenseId)->update(['status'=>'cancelled','updated_at'=>now()]);
        Audit::record('license.plan_changed',$licenseId,['from'=>$l->plan_version_id,'to'=>$version->id],$actor);
        $l=DB::table('licensing.license_summary')->where('id',$licenseId)->first(); $l->entitlements=json_decode($l->entitlements);
        return $l;
    }
}
