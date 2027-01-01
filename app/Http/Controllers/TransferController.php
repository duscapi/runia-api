<?php
namespace App\Http\Controllers;
use App\Services\{AccessSeats,Audit,CloudTickets};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Hash,Crypt};
use Illuminate\Validation\ValidationException;
/** Owner-authorized replacement. No copying of old installation secrets. */
final class TransferController extends Controller {
    public function transfer(Request $r,string $id) {
        $d=$r->validate(['password'=>'required|string|max:72','reason'=>'required|string|max:300']);
        if(strlen($d['password'])>72||!Hash::check($d['password'],$r->user()->password))throw ValidationException::withMessages(['password'=>'Contraseña incorrecta.']);
        return DB::transaction(function()use($r,$id,$d){
            $i=DB::table('licensing.installations')->where('id',$id)->first();abort_unless($i,404);
            $row=DB::table('licensing.licenses')->where('id',$i->license_id)->lockForUpdate()->first();
            $i=DB::table('licensing.installations')->where('id',$id)->first();
            $l=DB::table('licensing.license_summary')->where('id',$row->id)->first();
            abort_unless($i->status==='active'&&$l->status==='active'&&$l->customer_status==='active'&&$l->product_status==='active'&&now()->gte(\Carbon\CarbonImmutable::parse($l->starts_at))&&(!$l->expires_at||now()->lt(\Carbon\CarbonImmutable::parse($l->expires_at))),409,'Instalación o licencia no disponible.');
            $runtime=DB::table('licensing.installation_runtime')->where('installation_id',$id)->first();
            $free=$runtime?\Carbon\CarbonImmutable::parse($runtime->expires_at)->min(\Carbon\CarbonImmutable::parse($runtime->last_seen_at)->addMinutes(15)):null;
            $available=$free&&$free->isFuture()?$free->toISOString():now()->toISOString();
            DB::table('licensing.installations')->where('id',$id)->update(['status'=>'revoked']);AccessSeats::revoke(['installation_id'=>$id]);
            CloudTickets::revokePending($l->id);
            DB::table('distribution.downloads')->where('license_id',$l->id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at'=>now()]);
            $result=['license_id'=>$l->id,'deployment'=>$l->deployment,'slot_available_at'=>$available];
            if($l->deployment==='local'){
                $key=\App\Services\ActivationKey::forVersion($row->plan_version_id);
                DB::table('licensing.licenses')->where('id',$l->id)->update(['key_hash'=>hash('sha256',$key),'key_hint'=>substr($key,-8),'activation_key_encrypted'=>Crypt::encryptString($key),'updated_at'=>now()]);
                DB::table('licensing.app_marks')->where('kind','account')->where('license_id',$l->id)->delete(); // Joined with the old key.
                $result['activation_key']=$key;
            }
            Audit::record('installation.transferred',$id,['license_id'=>$l->id,'reason'=>$d['reason'],'slot_available_at'=>$available],$r->user()->id);
            return response()->json($result)->header('Cache-Control','no-store');
        });
    }
}
