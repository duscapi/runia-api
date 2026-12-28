<?php
namespace App\Http\Controllers;
use App\Services\NotificationCenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    public function __construct(private NotificationCenter $center) {}
    private function json($data) { return response()->json($data)->header('Cache-Control','no-store'); }
    public function summary() {
        $q=$this->center->visible()->whereNull('archived_at');
        $open=(clone $q)->where('kind','alert')->whereNull('resolved_at');
        return $this->json(['unread'=>(clone $q)->whereNull('read_at')->count(),'open_alerts'=>(clone $open)->count(),
            'critical'=>(clone $open)->where('priority','critical')->count(),'recent'=>(clone $q)->orderByDesc('created_at')->orderByDesc('id')->limit(6)->get(),
            'attention'=>$open->orderByRaw("CASE priority WHEN 'critical' THEN 0 WHEN 'high' THEN 1 ELSE 2 END")->orderByDesc('created_at')->orderByDesc('id')->limit(4)->get(),
            'synced_at'=>$this->center->preferences()['synced_at']]);
    }
    public function index(Request $r) {
        $d=$r->validate(['page'=>'sometimes|integer|min:1','per_page'=>'sometimes|integer|min:1|max:100',
            'state'=>'sometimes|in:all,unread,open,resolved,archived','kind'=>'sometimes|in:alert,event','priority'=>'sometimes|in:critical,high,medium,info',
            'type'=>['sometimes',Rule::in(NotificationCenter::TYPES)],'customer_id'=>'sometimes|uuid','product_id'=>'sometimes|uuid','q'=>'sometimes|string|max:150']);
        $q=$this->center->visible();$state=$d['state']??'all';
        if($state==='archived')$q->whereNotNull('archived_at');else $q->whereNull('archived_at');
        if($state==='unread')$q->whereNull('read_at');
        if($state==='open')$q->where('kind','alert')->whereNull('resolved_at');
        if($state==='resolved')$q->whereNotNull('resolved_at');
        foreach(['kind','priority','type','customer_id','product_id'] as $f)if(isset($d[$f]))$q->where($f,$d[$f]);
        if(!empty($d['q'])){$pattern='%'.str_replace(['!','%','_'],['!!','!%','!_'],$d['q']).'%';$q->where(fn($w)=>$w->whereRaw("title ILIKE ? ESCAPE '!'",[$pattern])->orWhereRaw("body ILIKE ? ESCAPE '!'",[$pattern]));}
        return $this->json($q->orderByDesc('created_at')->orderByDesc('id')->paginate((int)($d['per_page']??25)));
    }
    public function readAll(){ $count=$this->center->visible()->whereNull('archived_at')->whereNull('read_at')->update(['read_at'=>now()]);return $this->json(['updated'=>$count]); }
    public function update(Request $r,string $id){
        $d=$r->validate(['action'=>'required|in:read,unread,archive,restore']);
        return DB::transaction(function()use($id,$d){
            $q=DB::table('security.notifications')->where('id',$id);$n=(clone $q)->lockForUpdate()->first();abort_unless($n,404);
            abort_if($d['action']==='archive'&&$n->kind==='alert'&&!$n->resolved_at,409,'La alerta sigue abierta. Resuelve primero su causa.');
            $q->update(match($d['action']){'read'=>['read_at'=>$n->read_at??now()],'unread'=>['read_at'=>null],'archive'=>['archived_at'=>now(),'read_at'=>$n->read_at??now()],'restore'=>['archived_at'=>null]});
            return $this->json($q->first());
        });
    }
    public function preferences(){return $this->json($this->center->preferences());}
    public function savePreferences(Request $r){
        $d=$r->validate(['lead_days'=>'required|integer|in:1,7,30','muted_types'=>'present|array','muted_types.*'=>['string','distinct',Rule::in(NotificationCenter::TYPES)]]);
        DB::table('security.notification_preferences')->where('id',1)->update(['lead_days'=>$d['lead_days'],'muted_types'=>json_encode(array_values($d['muted_types']),JSON_THROW_ON_ERROR)]);
        $this->center->sync();return $this->preferences();
    }
    public function refresh(){ $this->center->sync();return $this->summary(); }
}
