<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class LicenseIssuer
{
    // The caller owns the transaction, including any sale/payment writes.
    public function issue(array $data, ?int $actor): array
    {
            $version=DB::table('catalog.plan_versions as v')->join('catalog.plans as p','p.id','=','v.plan_id')->join('catalog.products as pr','pr.id','=','p.product_id')->where('v.id',$data['plan_version_id'])->select('v.*','p.status as plan_status','pr.status as product_status')->first();
            $customer=DB::table('core.customers')->where('id',$data['customer_id'])->first();
            abort_unless($version && $customer,422,'Cliente o versión inexistente.'); abort_unless($customer->status==='active' && $version->plan_status==='active' && $version->product_status==='active',409,'Cliente, plan o producto inactivo.');
            $start=isset($data['starts_at'])?\Carbon\CarbonImmutable::parse($data['starts_at'])->utc():now();
            $end=isset($data['expires_at'])?\Carbon\CarbonImmutable::parse($data['expires_at'])->utc():null;
            if ($version->billing_cycle!=='once' && !$end) throw ValidationException::withMessages(['expires_at'=>'Requerido para suscripción o prueba.']);
            if ($end && $end->lte($start)) throw ValidationException::withMessages(['expires_at'=>'Debe ser posterior al inicio.']);
            $key=ActivationKey::forVersion($data['plan_version_id']); $id=(string)Str::uuid();
            DB::table('licensing.licenses')->insert(['id'=>$id,'customer_id'=>$data['customer_id'],'plan_version_id'=>$data['plan_version_id'],'key_hash'=>hash('sha256',$key),'key_hint'=>substr($key,-8),'activation_key_encrypted'=>Crypt::encryptString($key),'starts_at'=>$start,'expires_at'=>$end]);
            if (in_array($version->billing_cycle,['monthly','yearly'],true)) DB::table('billing.subscriptions')->insert(['id'=>(string)Str::uuid(),'license_id'=>$id,'next_due_at'=>$end]);
            Audit::record('license.issued',$id,[],$actor);
        $license=DB::table('licensing.license_summary')->where('id',$id)->first();
        $license->entitlements=json_decode($license->entitlements);
        return ['license'=>$license,'activation_key'=>$key];
    }
}
