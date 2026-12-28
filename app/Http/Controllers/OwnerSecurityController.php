<?php
namespace App\Http\Controllers;
use App\Services\{Audit,OwnerSecurity};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
final class OwnerSecurityController extends Controller {
    public function index(Request $r){
        $id=$r->user('web')->id;$sid=$r->session()->get('runia.owner_session');
        $rows=OwnerSecurity::query($id)->whereNull('revoked_at')->where('expires_at','>',now())->where('last_seen_at','>',now()->subMinutes((int)config('session.lifetime')))->orderByDesc('last_seen_at')->paginate(25);
        return response()->json(['mfa_enabled'=>OwnerSecurity::mfa($id)!==null,'remaining_codes'=>DB::table('security.owner_recovery_codes')->where('user_id',$id)->whereNull('used_at')->count(),'current_session'=>$sid,'sessions'=>$rows]);
    }
    public function revoke(Request $r,string $id){
        $owner=$r->user('web')->id;abort_if($id===$r->session()->get('runia.owner_session'),422,'Usa Salir para cerrar la sesión actual.');
        DB::transaction(function()use($owner,$id){$n=OwnerSecurity::query($owner)->where('id',$id)->whereNull('revoked_at')->update(['revoked_at'=>now()]);abort_unless($n,404);Audit::record('owner.session_revoked',$id,[],$owner);});return response()->noContent();
    }
    public function revokeOthers(Request $r){
        $owner=$r->user('web')->id;$sid=$r->session()->get('runia.owner_session');
        DB::transaction(function()use($owner,$sid){OwnerSecurity::query($owner)->where('id','<>',$sid)->whereNull('revoked_at')->update(['revoked_at'=>now()]);Audit::record('owner.other_sessions_revoked',null,[],$owner);});return response()->noContent();
    }
}
