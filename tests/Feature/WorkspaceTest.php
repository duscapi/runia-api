<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\LicenseIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;
    protected function beforeRefreshingDatabase(): void {
        if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'runia_control_test' || DB::selectOne('select current_database() as name')->name !== 'runia_control_test') throw new \RuntimeException('Requires isolated runia_control_test database.');
        if (!RefreshDatabaseState::$migrated) DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    private function fixture(): array {
        $owner=User::factory()->create(['email'=>'workspace@example.test']);$owner->is_owner=true;$owner->save();
        $this->actingAs($owner,'web')->withSession(['runia.owner_session'=>\App\Services\OwnerSecurity::register($owner->id,request()),'runia.authenticated_at'=>time(),'runia.password_fingerprint'=>hash('sha256',$owner->password)]);
        $customer=(string)Str::uuid();$other=(string)Str::uuid();$product=(string)Str::uuid();$plan=(string)Str::uuid();$version=(string)Str::uuid();
        DB::table('core.customers')->insert([['id'=>$customer,'name'=>'Principal'],['id'=>$other,'name'=>'Otro']]);
        DB::table('catalog.products')->insert(['id'=>$product,'name'=>'Demo','code'=>'demo']);
        DB::table('catalog.plans')->insert(['id'=>$plan,'product_id'=>$product,'name'=>'Cloud','code'=>'cloud','deployment'=>'cloud']);
        DB::table('catalog.plan_versions')->insert(['id'=>$version,'plan_id'=>$plan,'version'=>1,'price_minor'=>12900,'currency'=>'PEN','billing_cycle'=>'monthly','max_installations'=>1]);
        $issue=fn($c)=>DB::transaction(fn()=>app(LicenseIssuer::class)->issue(['customer_id'=>$c,'plan_version_id'=>$version,'starts_at'=>now()->subDays(15)->toIso8601String(),'expires_at'=>now()->addDays(10)->toIso8601String()],$owner->id));
        $license=$issue($customer)['license']->id;$otherLicense=$issue($other)['license']->id;
        DB::table('billing.payments')->insert(['id'=>(string)Str::uuid(),'license_id'=>$otherLicense,'amount_minor'=>500,'currency'=>'USD','reference'=>'other','paid_at'=>now()]);
        return compact('customer','other','product','version','license','otherLicense');
    }
    public function test_workspace_is_private():void {
        $this->getJson('/api/v1/admin/reports')->assertUnauthorized();
        $this->getJson('/api/v1/admin/alerts')->assertUnauthorized();
        $this->getJson('/api/v1/admin/profiles/customers/'.Str::uuid())->assertUnauthorized();
    }
    public function test_profiles_scope_and_reports_separate_currencies():void {
        $f=$this->fixture();$this->getJson('/api/v1/admin/profiles/customers/'.$f['customer'])->assertOk()->assertJsonPath('counts.licenses',1)->assertJsonPath('paid',[]);
        $this->getJson('/api/v1/admin/profiles/products/'.$f['product'])->assertOk()->assertJsonPath('counts.licenses',2)->assertJsonPath('paid.0.currency','USD');
        $this->getJson('/api/v1/admin/payments?customer_id='.$f['customer'])->assertOk()->assertJsonPath('total',0);
        $this->getJson('/api/v1/admin/subscriptions?customer_id='.$f['customer'])->assertOk()->assertJsonPath('total',1);
        $this->getJson('/api/v1/admin/reports?months=3')->assertOk()->assertJsonPath('paid.0.currency','USD');
        $this->getJson('/api/v1/admin/alerts')->assertOk()->assertJsonPath('counts.expiring',2);
    }
    public function test_alerts_pending_sales_filter_uses_sale_status():void {
        $f=$this->fixture();
        // A suspended customer may still have an outstanding sale.
        DB::table('core.customers')->where('id',$f['customer'])->update(['status'=>'suspended']);
        $pending=(string)Str::uuid();
        DB::table('billing.sales')->insert([
            ['id'=>$pending,'customer_id'=>$f['customer'],'plan_version_id'=>$f['version'],'price_minor'=>12900,'discount_minor'=>0,'currency'=>'PEN','status'=>'pending'],
            ['id'=>(string)Str::uuid(),'customer_id'=>$f['other'],'plan_version_id'=>$f['version'],'price_minor'=>12900,'discount_minor'=>0,'currency'=>'PEN','status'=>'cancelled'],
        ]);
        $this->getJson('/api/v1/admin/alerts')->assertOk()
            ->assertJsonPath('counts.pending',1)->assertJsonCount(1,'pending')
            ->assertJsonPath('pending.0.id',$pending)->assertJsonPath('pending.0.customer_name','Principal');
    }
    public function test_renewal_is_atomic_and_idempotent_and_rejects_stale_quote():void {
        $f=$this->fixture();$path='/api/v1/admin/licenses/'.$f['license'];
        $quote=$this->getJson($path.'/renewal-quote')->assertOk()->json();
        $d=['id'=>(string)Str::uuid(),'plan_version_id'=>$quote['plan_version_id'],'previous_expires_at'=>$quote['previous_expires_at'],'discount_minor'=>900,'discount_reason'=>'Demo','reference'=>'renew-001'];
        $r=$this->postJson($path.'/renewal-payment',$d)->assertCreated()->json();
        $this->assertDatabaseHas('billing.payments',['license_id'=>$f['license'],'amount_minor'=>12000,'reference'=>'renew-001']);
        $this->assertDatabaseHas('billing.renewals',['id'=>$d['id'],'discount_minor'=>900]);
        $this->postJson($path.'/renewal-payment',$d)->assertOk()->assertJsonPath('id',$d['id']);
        $this->postJson($path.'/renewal-payment',[...$d,'id'=>(string)Str::uuid(),'reference'=>'renew-002'])->assertConflict();
        $this->assertSame(1,DB::table('billing.payments')->where('license_id',$f['license'])->count());
        $this->assertSame(1,DB::table('billing.renewals')->where('license_id',$f['license'])->count());
        $this->assertSame(DB::table('licensing.licenses')->where('id',$f['license'])->value('expires_at'),DB::table('billing.subscriptions')->where('license_id',$f['license'])->value('next_due_at'));
        $this->getJson('/api/v1/admin/renewals?customer_id='.$f['customer'])->assertOk()->assertJsonPath('total',1);
    }
}
