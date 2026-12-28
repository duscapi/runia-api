<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\Audit;
use App\Services\NotificationCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;
    protected function beforeRefreshingDatabase(): void {
        if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'runia_control_test' || DB::selectOne('select current_database() as name')->name !== 'runia_control_test') throw new \RuntimeException('Requires isolated runia_control_test database.');
        if (!RefreshDatabaseState::$migrated) DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    private function fixture(): array {
        $owner=User::factory()->create();$owner->is_owner=true;$owner->save();
        $this->actingAs($owner,'web')->withSession(['runia.owner_session'=>\App\Services\OwnerSecurity::register($owner->id,request()),'runia.authenticated_at'=>time(),'runia.password_fingerprint'=>hash('sha256',$owner->password),'runia.last_activity_at'=>time()]);
        $customer=(string)Str::uuid();$product=(string)Str::uuid();$plan=(string)Str::uuid();$version=(string)Str::uuid();$license=(string)Str::uuid();$sale=(string)Str::uuid();
        DB::table('core.customers')->insert(['id'=>$customer,'name'=>'Cliente prueba']);
        DB::table('catalog.products')->insert(['id'=>$product,'code'=>'demo','name'=>'Producto prueba']);
        DB::table('catalog.plans')->insert(['id'=>$plan,'product_id'=>$product,'code'=>'cloud','name'=>'Cloud','deployment'=>'cloud']);
        DB::table('catalog.plan_versions')->insert(['id'=>$version,'plan_id'=>$plan,'version'=>1,'price_minor'=>6900,'currency'=>'PEN','billing_cycle'=>'monthly','max_installations'=>1]);
        DB::table('licensing.licenses')->insert(['id'=>$license,'customer_id'=>$customer,'plan_version_id'=>$version,'key_hash'=>hash('sha256',$license),'key_hint'=>'demo','starts_at'=>now()->subDays(40),'expires_at'=>now()->subDay()]);
        DB::table('billing.sales')->insert(['id'=>$sale,'customer_id'=>$customer,'plan_version_id'=>$version,'price_minor'=>6900,'discount_minor'=>0,'currency'=>'PEN']);
        Audit::record('license.issued',$license,['secret'=>'never copied'],$owner->id);
        return compact('owner','customer','product','license','sale');
    }
    private function sync():void { app(NotificationCenter::class)->sync(); }
    public function test_private_routes():void {
        $this->getJson('/api/v1/admin/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/admin/notifications/refresh')->assertUnauthorized();
    }
    public function test_deduplicates_and_resolves_without_marking_read_as_resolution():void {
        $f=$this->fixture();$this->sync();$this->sync();
        $this->getJson('/api/v1/admin/notifications/summary')->assertOk()->assertJsonPath('open_alerts',2)->assertJsonPath('unread',3);
        $n=DB::table('security.notifications')->where('type','sale_pending')->first();
        $this->patchJson('/api/v1/admin/notifications/'.$n->id,['action'=>'read'])->assertOk();
        $this->getJson('/api/v1/admin/notifications/summary')->assertJsonPath('open_alerts',2)->assertJsonPath('unread',2);
        $this->patchJson('/api/v1/admin/notifications/'.$n->id,['action'=>'archive'])->assertConflict();
        DB::table('billing.sales')->where('id',$f['sale'])->update(['status'=>'cancelled']);$this->sync();
        $this->assertNotNull(DB::table('security.notifications')->where('id',$n->id)->value('resolved_at'));
        $this->patchJson('/api/v1/admin/notifications/'.$n->id,['action'=>'archive'])->assertOk();
        // Reopen an equivalent condition to ensure it becomes visible and unread again.
        DB::table('billing.sales')->where('id',$f['sale'])->update(['status'=>'pending']);$this->sync();
        $row=DB::table('security.notifications')->where('id',$n->id)->first();$this->assertNull($row->read_at);$this->assertNull($row->resolved_at);$this->assertNull($row->archived_at);
        $this->assertSame(3,DB::table('security.notifications')->count());
    }
    public function test_filters_preferences_and_no_audit_secrets():void {
        $f=$this->fixture();$this->sync();
        $r=$this->getJson('/api/v1/admin/notifications?customer_id='.$f['customer'].'&product_id='.$f['product'].'&kind=event')->assertOk()->assertJsonPath('total',1);
        $this->assertStringNotContainsString('never copied',$r->getContent());
        $this->patchJson('/api/v1/admin/notifications/preferences',['lead_days'=>7,'muted_types'=>['sale_pending']])->assertOk();
        $this->getJson('/api/v1/admin/notifications/summary')->assertJsonPath('open_alerts',1);
        $this->postJson('/api/v1/admin/notifications/read-all')->assertOk();
        $this->getJson('/api/v1/admin/notifications/summary')->assertJsonPath('unread',0);
        $this->assertSame(3,DB::table('security.notifications')->count());
    }
    public function test_rejected_activation_rate_limited_and_polling_does_not_extend_idle():void {
        $f=$this->fixture();$center=app(NotificationCenter::class);$center->rejectedActivation($f['license']);$center->rejectedActivation($f['license']);$this->sync();
        $this->getJson('/api/v1/admin/notifications?type=activation_rejected')->assertJsonPath('total',1);
        $last=time()-120;$this->withSession(['runia.last_activity_at'=>$last]);
        $this->getJson('/api/v1/admin/notifications/summary')->assertOk()->assertSessionHas('runia.last_activity_at',$last);
        $this->withSession(['runia.last_activity_at'=>time()-((int)config('session.lifetime')*60)-1]);
        $this->getJson('/api/v1/admin/notifications/summary')->assertUnauthorized();
    }
}
