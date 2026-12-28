<?php
namespace App\Http\Controllers;
use App\Services\Audit;
use App\Services\CloudTickets;
use App\Services\InstallationProof;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
final class CloudProvisioningController extends Controller
{
    private function confirm(Request $request, string $id, array $rules=[]): array
    {
        abort_unless(Str::isUuid($id),404);
        $data=$request->validate(['password'=>'required|string|max:72',...$rules]);
        if(strlen($data['password'])>72 || !Hash::check($data['password'],$request->user()->password)) {
            Audit::record('cloud.authorization_denied',$id,[],$request->user()->id);
            throw ValidationException::withMessages(['password'=>'Contraseña incorrecta.']);
        }
        unset($data['password']); return $data;
    }
    public function issue(Request $request,string $id)
    {
        $data=$this->confirm($request,$id,['client_id'=>'required|uuid','public_key'=>'required|string|size:43']);
        abort_unless(InstallationProof::decode($data['public_key'],SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)!==null,422,'Clave pública inválida.');
        return DB::transaction(function() use($request,$id,$data){
            $row=DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first(); abort_unless($row,404);
            $license=DB::table('licensing.license_summary')->where('id',$id)->first();
            abort_unless($license && $license->deployment==='cloud' && $license->status==='active' && $license->customer_status==='active' && $license->product_status==='active' && now()->gte(\Carbon\CarbonImmutable::parse($license->starts_at)) && (!$license->expires_at || now()->lt(\Carbon\CarbonImmutable::parse($license->expires_at))),409,'Licencia Cloud no disponible.');
            $active=\App\Services\InstallationCapacity::reserved($id);
            abort_if((clone $active)->where('i.client_id',strtolower($data['client_id']))->exists() || $active->count()>=$license->max_installations,409,'Instalación existente o límite alcanzado.');
            $ticket=CloudTickets::issue($row,$data['client_id'],$data['public_key']);
            Audit::record('cloud.authorization_issued',$id,['ticket_id'=>$ticket['id'],'client_id'=>strtolower($data['client_id'])],$request->user()->id);
            return response()->json($ticket,201)->header('Cache-Control','no-store');
        });
    }
    public function revoke(Request $request,string $id)
    {
        $this->confirm($request,$id);
        return DB::transaction(function() use($request,$id){
            abort_unless(DB::table('licensing.licenses')->where('id',$id)->lockForUpdate()->first(),404);
            $count=CloudTickets::revokePending($id);
            Audit::record('cloud.authorization_revoked',$id,['count'=>$count],$request->user()->id);
            return response()->json(['revoked'=>$count])->header('Cache-Control','no-store');
        });
    }
}
