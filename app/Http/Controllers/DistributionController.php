<?php
namespace App\Http\Controllers;
use App\Services\{Audit,LeaseSigner,PrivateBundle};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
final class DistributionController extends Controller {
    private function confirm(Request $r,array $rules=[]): array {
        $d=$r->validate(['password'=>'required|string|max:72',...$rules]);
        if(strlen($d['password'])>72 || !Hash::check($d['password'],$r->user()->password)) throw ValidationException::withMessages(['password'=>'Contraseña incorrecta.']);
        unset($d['password']);return $d;
    }
    private function valid($l): bool {return $l && $l->status==='active' && $l->customer_status==='active' && $l->product_status==='active' && $l->deployment==='local' && now()->gte(\Carbon\CarbonImmutable::parse($l->starts_at)) && (!$l->expires_at || now()->lt(\Carbon\CarbonImmutable::parse($l->expires_at)));}
    public function releases(Request $r) {
        $d=$r->validate(['per_page'=>'sometimes|integer|min:1|max:100','page'=>'sometimes|integer|min:1','product_id'=>'sometimes|uuid','release_id'=>'sometimes|uuid','q'=>'sometimes|string|max:100']);
        $q=DB::table('distribution.releases as r')->join('catalog.products as p','p.id','=','r.product_id')->leftJoin('distribution.artifacts as a','a.release_id','=','r.id')->select('r.id','r.product_id','r.version','r.created_at','r.sha256','p.name as product_name','p.code as product_code','a.release_id as artifact_id','a.size_bytes','a.withdrawn_at');
        if(isset($d['product_id']))$q->where('r.product_id',$d['product_id']);
        if(isset($d['release_id']))$q->where('r.id',$d['release_id']);
        if(isset($d['q']))$q->where(fn($w)=>$w->whereRaw('strpos(lower(r.version),lower(?))>0',[$d['q']])->orWhereRaw('strpos(lower(p.name),lower(?))>0',[$d['q']]));
        return $q->orderByDesc('r.created_at')->orderBy('r.id')->paginate($d['per_page']??25);
    }
    public function licenses(Request $r) {
        $d=$r->validate(['product_id'=>'required|uuid','q'=>'sometimes|string|max:150','page'=>'sometimes|integer|min:1','per_page'=>'sometimes|integer|min:1|max:100']);
        $q=DB::table('licensing.license_summary as l')->join('core.customers as c','c.id','=','l.customer_id')->where('l.product_id',$d['product_id'])->where('l.deployment','local')->where('l.status','active')->where('l.customer_status','active')->where('l.product_status','active')->where('l.starts_at','<=',now())->where(fn($w)=>$w->whereNull('l.expires_at')->orWhere('l.expires_at','>',now()))->select('l.id','l.plan_code','l.key_hint','c.name as customer_name');
        if(isset($d['q']))$q->where(fn($w)=>$w->whereRaw('strpos(lower(c.name),lower(?))>0',[$d['q']])->orWhereRaw('strpos(CAST(l.id AS text),lower(?))>0',[$d['q']])->orWhereRaw('strpos(lower(l.plan_code),lower(?))>0',[$d['q']])->orWhereRaw('strpos(lower(l.key_hint),lower(?))>0',[$d['q']]));
        return $q->orderBy('c.name')->orderBy('l.id')->paginate($d['per_page']??25);
    }
    public function upload(Request $r,string $id) {
        $this->confirm($r,['package'=>'required|file|max:102400']);$file=$r->file('package');
        $source=$file->getRealPath(); $size=$file->getSize(); $fp=fopen($source,'rb'); $magic=fread($fp,4);fclose($fp);
        abort_unless($magic==="PK\x03\x04" && $size>0 && $size<=104857600,422,'Sube un ZIP no vacío, de hasta 100 MiB.');
        $sha=hash_file('sha256',$source);abort_unless(is_string($sha),422,'No se pudo calcular el hash.');
        $dest=PrivateBundle::path($id);$moved=false;
        try {return DB::transaction(function()use($r,$id,$file,$size,$sha,$dest,&$moved){
            $release=DB::table('distribution.releases')->where('id',$id)->first();abort_unless($release,404);
            DB::table('catalog.products')->where('id',$release->product_id)->lockForUpdate()->first();
            $release=DB::table('distribution.releases')->where('id',$id)->lockForUpdate()->first();
            abort_if(DB::table('distribution.artifacts')->where('release_id',$id)->exists(),409,'El paquete es inmutable. Crea otra versión.');
            abort_if($release->sha256 && !hash_equals($release->sha256,$sha),422,'El SHA-256 no coincide con el registrado.');
            $dir=dirname($dest);if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))abort(503,'Almacenamiento no disponible.');
            abort_if(is_link($dir)||is_link($dest)||file_exists($dest),409,'Ruta de almacenamiento ocupada. Revisa el servidor.');
            abort_unless(chmod($dir,0700),503,'No se pudo proteger el directorio de paquetes.');
            $file->move($dir,basename($dest));$moved=true;abort_unless(chmod($dest,0600),503,'No se pudieron proteger los permisos.');
            DB::table('distribution.artifacts')->insert(['release_id'=>$id,'sha256'=>$sha,'size_bytes'=>$size]);
            DB::table('distribution.releases')->where('id',$id)->update(['sha256'=>$sha]);
            Audit::record('distribution.published',$id,['sha256'=>$sha],$r->user()->id);
            return response()->json(['release_id'=>$id,'sha256'=>$sha,'size_bytes'=>$size],201);
        });}catch(\Throwable $e){if($moved&&is_file($dest))unlink($dest);throw $e;}
    }
    public function withdraw(Request $r,string $id) {
        $this->confirm($r);
        return DB::transaction(function()use($r,$id){
            $a=DB::table('distribution.artifacts')->where('release_id',$id)->lockForUpdate()->first();abort_unless($a,404);
            if(!$a->withdrawn_at){DB::table('distribution.artifacts')->where('release_id',$id)->update(['withdrawn_at'=>now()]);DB::table('distribution.downloads')->where('release_id',$id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at'=>now()]);Audit::record('distribution.withdrawn',$id,[],$r->user()->id);}
            return response()->noContent();
        });
    }
    public function issue(Request $r,string $id,LeaseSigner $signer) {
        $d=$this->confirm($r,['license_id'=>'required|uuid']);
        return DB::transaction(function()use($r,$id,$d,$signer){
            $row=DB::table('licensing.licenses')->where('id',$d['license_id'])->lockForUpdate()->first();abort_unless($row,404);
            $l=DB::table('licensing.license_summary')->where('id',$row->id)->first();abort_unless($this->valid($l),403,'Licencia Local no vigente.');
            $a=DB::table('distribution.artifacts')->where('release_id',$id)->lockForUpdate()->first();$release=DB::table('distribution.releases')->where('id',$id)->first();
            abort_unless($a && !$a->withdrawn_at && $release && $release->product_id===$l->product_id,409,'Paquete no disponible para esta licencia.');
            $uuid=(string)Str::uuid();$token='runia_dl_'.bin2hex(random_bytes(32));$expires=now()->addMinutes(30);
            $manifest=$signer->sign(['iss'=>'runia-control','purpose'=>'distribution_manifest','aud'=>$l->product_code,'sub'=>$l->id,'distribution_id'=>$uuid,'release_id'=>$id,'version'=>$release->version,'deployment'=>'local','sha256'=>$a->sha256,'size_bytes'=>(int)$a->size_bytes,'iat'=>time()]);
            DB::table('distribution.downloads')->where('license_id',$l->id)->where('release_id',$id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at'=>now()]);
            DB::table('distribution.downloads')->insert(['id'=>$uuid,'release_id'=>$id,'license_id'=>$l->id,'token_hash'=>hash('sha256',$token),'manifest'=>$manifest,'expires_at'=>$expires]);
            Audit::record('distribution.issued',$uuid,['license_id'=>$l->id,'release_id'=>$id],$r->user()->id);
            return response()->json(['id'=>$uuid,'download_token'=>$token,'expires_at'=>$expires->toISOString()],201)->header('Cache-Control','no-store');
        });
    }
    public function history(Request $r) {
        $d=$r->validate(['per_page'=>'sometimes|integer|min:1|max:100','page'=>'sometimes|integer|min:1','license_id'=>'sometimes|uuid','release_id'=>'sometimes|uuid','status'=>'sometimes|in:pending,used,revoked,expired']);
        $q=DB::table('distribution.downloads as d')->join('distribution.releases as r','r.id','=','d.release_id')->join('catalog.products as p','p.id','=','r.product_id')->join('licensing.licenses as l','l.id','=','d.license_id')->join('core.customers as c','c.id','=','l.customer_id')->select('d.id','d.release_id','d.license_id','d.created_at','d.expires_at','d.used_at','d.revoked_at','r.version','p.name as product_name','c.name as customer_name')->selectRaw("CASE WHEN d.used_at IS NOT NULL THEN 'used' WHEN d.revoked_at IS NOT NULL THEN 'revoked' WHEN d.expires_at<=now() THEN 'expired' ELSE 'pending' END AS status");
        foreach(['license_id','release_id'] as $k)if(isset($d[$k]))$q->where('d.'.$k,$d[$k]);
        if(isset($d['status']))$q->whereRaw("(CASE WHEN d.used_at IS NOT NULL THEN 'used' WHEN d.revoked_at IS NOT NULL THEN 'revoked' WHEN d.expires_at<=now() THEN 'expired' ELSE 'pending' END)=?",[$d['status']]);
        return $q->orderByDesc('d.created_at')->orderBy('d.id')->paginate($d['per_page']??25);
    }
    public function revoke(Request $r,string $id) {
        $this->confirm($r);
        return DB::transaction(function()use($r,$id){
            $d=DB::table('distribution.downloads')->where('id',$id)->first();abort_unless($d,404);
            DB::table('licensing.licenses')->where('id',$d->license_id)->lockForUpdate()->first();
            $d=DB::table('distribution.downloads')->where('id',$id)->lockForUpdate()->first();abort_if($d->used_at,409,'Código ya consumido.');
            if(!$d->revoked_at){DB::table('distribution.downloads')->where('id',$id)->update(['revoked_at'=>now()]);Audit::record('distribution.revoked',$id,[],$r->user()->id);}
            return response()->noContent();
        });
    }
    public function download(Request $r) {
        $token=$r->bearerToken();abort_unless(is_string($token)&&preg_match('/^runia_dl_[a-f0-9]{64}$/D',$token),401,'Código requerido.');
        $hash=hash('sha256',$token);$fp=null;
        try {$bundle=DB::transaction(function()use($hash,&$fp){
            $d=DB::table('distribution.downloads')->where('token_hash',$hash)->first();abort_unless($d,403,'Descarga no autorizada.');
            DB::table('licensing.licenses')->where('id',$d->license_id)->lockForUpdate()->first();
            $l=DB::table('licensing.license_summary')->where('id',$d->license_id)->first();abort_unless($this->valid($l),403,'Descarga no autorizada.');
            $a=DB::table('distribution.artifacts')->where('release_id',$d->release_id)->lockForUpdate()->first();
            $d=DB::table('distribution.downloads')->where('id',$d->id)->lockForUpdate()->first();
            abort_unless($a&&!$a->withdrawn_at&&!$d->used_at&&!$d->revoked_at&&now()->lt(\Carbon\CarbonImmutable::parse($d->expires_at)),403,'Descarga no autorizada.');
            $path=PrivateBundle::path($d->release_id);abort_unless(is_file($path)&&!is_link($path),503,'Paquete no disponible.');
            $fp=fopen($path,'rb');abort_unless(is_resource($fp),503,'Paquete no disponible.');
            $ctx=hash_init('sha256');$bytes=hash_update_stream($ctx,$fp);$sha=hash_final($ctx);rewind($fp);
            abort_unless($bytes===(int)$a->size_bytes&&hash_equals($a->sha256,$sha),503,'Integridad del paquete incorrecta.');
            abort_unless(now()->lt(\Carbon\CarbonImmutable::parse($d->expires_at)),403,'Código vencido.');
            DB::table('distribution.downloads')->where('id',$d->id)->update(['used_at'=>now()]);
            Audit::record('distribution.download_started',$d->id,['license_id'=>$d->license_id,'release_id'=>$d->release_id]);
            return ['id'=>$d->id,'size'=>(int)$a->size_bytes,'manifest'=>$d->manifest];
        });}catch(\Throwable $e){if(is_resource($fp))fclose($fp);throw $e;}
        return response()->streamDownload(function()use($fp,$bundle){try{PrivateBundle::write($fp,$bundle['size'],$bundle['manifest']);}finally{fclose($fp);}},'runia-'.$bundle['id'].'.tar',['Content-Type'=>'application/x-tar','Content-Length'=>(string)PrivateBundle::size($bundle['size'],strlen($bundle['manifest'])),'Cache-Control'=>'no-store','X-Accel-Buffering'=>'no']);
    }
}
