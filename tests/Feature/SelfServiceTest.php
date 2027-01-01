<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{AccountProof,DeviceProof,LeaseSigner};
use Illuminate\Foundation\Testing\{RefreshDatabase,RefreshDatabaseState};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
class SelfServiceTest extends TestCase
{
    use RefreshDatabase;
    private string $keyPath; private string $freePlan; private string $product; private array $pair; private array $runtime; private string $client; private string $runtimeId;
    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || DB::selectOne('select current_database() as name')->name !== 'runia_control_test') throw new \RuntimeException('Tests require runia_control_test.');
        if (!RefreshDatabaseState::$migrated) DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    protected function setUp(): void
    {
        parent::setUp();
        $this->keyPath=tempnam(sys_get_temp_dir(),'runia-self-'); file_put_contents($this->keyPath,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))); chmod($this->keyPath,0600);
        config(['runia.signing_key_path'=>$this->keyPath]);
        $owner=User::factory()->create(['password'=>'test-password-12345']); $owner->is_owner=true; $owner->save();
        $this->actingAs($owner,'web')->withSession(['runia.owner_session'=>\App\Services\OwnerSecurity::register($owner->id,request()),'runia.authenticated_at'=>time(),'runia.password_fingerprint'=>hash('sha256',$owner->password)]);
        $this->product=$this->admin('products',['code'=>'tavo','name'=>'TAVO']);
        $this->admin('features',['product_id'=>$this->product,'code'=>'users','name'=>'Usuarios','kind'=>'limit']);
        $this->freePlan=$this->admin('plans',['product_id'=>$this->product,'code'=>'gratis','name'=>'Gratis','deployment'=>'local','self_service'=>true]);
        $this->version($this->freePlan,0,'once',2); [$this->pair,$this->runtime]=[$this->pair(),$this->pair()]; $this->client=(string)Str::uuid(); $this->runtimeId=(string)Str::uuid();
    }
    protected function tearDown(): void { @unlink($this->keyPath); parent::tearDown(); }
    private function pair(): array { $k=sodium_crypto_sign_keypair(); return [LeaseSigner::base64url(sodium_crypto_sign_publickey($k)),sodium_crypto_sign_secretkey($k)]; }
    private function admin(string $path,array $d): string { return $this->postJson('/api/v1/admin/'.$path,$d)->assertCreated()->json('id'); }
    private function version(string $plan,int $price,string $cycle,int $users,int $status=201): ?string { return $this->postJson("/api/v1/admin/plans/$plan/versions",['price_minor'=>$price,'currency'=>'PEN','billing_cycle'=>$cycle,'max_installations'=>1,'entitlements'=>['users'=>$users]])->assertStatus($status)->json('id'); }
    private function paid(string $code='basico',int $price=6900,string $cycle='monthly'): string { return $this->version($this->admin('plans',['product_id'=>$this->product,'code'=>$code,'name'=>ucfirst($code),'deployment'=>'local']),$price,$cycle,5); }
    private function sign(array $pair,string $m): string { return LeaseSigner::base64url(sodium_crypto_sign_detached($m,$pair[1])); }
    private function signup(array $change=[],?array $pair=null,?string $client=null) {
        $pair??=$this->pair;
        $d=['product'=>'tavo','deployment'=>'local','client_id'=>$client??$this->client,'public_key'=>$pair[0],'name'=>'Mi Restaurante SAC','tax_id'=>'20123456789','email'=>'dueno@example.test','timestamp'=>time(),'nonce'=>(string)Str::uuid()];
        $d['signature']=$this->sign($pair,AccountProof::signup($d)); return $this->postJson('/api/v1/licensing/signup',[...$d,...$change]);
    }
    private function call2(string $action,array $a,array $extra=[]) {
        $d=['product'=>'tavo','deployment'=>'local','client_id'=>$this->client,'installation_id'=>$a['installation_id'],'runtime_id'=>$this->runtimeId,'runtime_public_key'=>$this->runtime[0],'timestamp'=>time(),'nonce'=>(string)Str::uuid(),...$extra];
        $m=$action==='validate'?DeviceProof::runtime($d):AccountProof::message($action,$d);
        return $this->withToken($a['installation_credential'])->postJson('/api/v1/licensing/'.$action,$d+['signature'=>$this->sign($this->pair,$m),'runtime_signature'=>$this->sign($this->runtime,$m)]);
    }
    private function claims(array $a): array { return json_decode(base64_decode(strtr(explode('.',$this->call2('validate',$a,['hardware_digest'=>str_repeat('a',64)])->assertOk()->json('lease'))[1],'-_','+/')),true); }

    public function test_signup_request_and_payment_upgrade_the_same_licence(): void
    {
        $basic=$this->paid(); $pro=$this->paid('pro',12900);
        $a=$this->signup()->assertCreated()->json();
        $this->assertSame(['users'=>2],$this->claims($a)['entitlements']);
        $this->call2('plans',$a)->assertOk()->assertJsonPath('current.free',true)->assertJsonCount(2,'plans')->assertJsonPath('plans.0.plan_version_id',$basic)->assertJsonPath('pending',null);
        $this->call2('plan-request',$a,['plan_version_id'=>$basic])->assertCreated()->assertJsonPath('pending.plan','Basico');
        $this->call2('plan-request',$a,['plan_version_id'=>$basic])->assertCreated();
        $this->assertSame(1,DB::table('billing.sales')->count());
        $this->call2('plan-request',$a,['plan_version_id'=>$pro])->assertCreated()->assertJsonPath('pending.plan','Pro');
        $this->assertSame(1,DB::table('billing.sales')->where('status','pending')->count());
        // Asking grants nothing.
        $this->assertSame(2,$this->claims($a)['entitlements']['users']);
        $sale=DB::table('billing.sales')->where('status','pending')->value('id');
        $this->postJson("/api/v1/admin/sales/$sale/pay",['reference'=>'Yape 1'])->assertOk()->assertJsonPath('upgraded',true)->assertJsonMissingPath('activation_key')->assertJsonPath('license.id',$a['license_id']);
        $this->postJson("/api/v1/admin/sales/$sale/pay",['reference'=>'Yape 1'])->assertOk();
        $this->assertSame(1,DB::table('billing.payments')->count()); $this->assertSame(1,DB::table('licensing.licenses')->count());
        $this->assertSame(5,$this->claims($a)['entitlements']['users']);
        $this->call2('plans',$a)->assertOk()->assertJsonPath('current.free',false)->assertJsonCount(0,'plans');
        $this->call2('plan-request',$a,['plan_version_id'=>$basic])->assertStatus(409);
        $this->getJson("/api/v1/admin/licenses/{$a['license_id']}/renewal-quote")->assertOk()->assertJsonPath('price_minor',12900);
    }
    public function test_the_web_version_opens_its_own_free_account(): void
    {
        $web=$this->admin('plans',['product_id'=>$this->product,'code'=>'web','name'=>'Gratis web','deployment'=>'cloud','self_service'=>true]); $this->version($web,0,'once',3);
        $this->paid(); $pro=$this->version($this->admin('plans',['product_id'=>$this->product,'code'=>'webpro','name'=>'Web Pro','deployment'=>'cloud']),9900,'monthly',9);
        $d=['product'=>'tavo','deployment'=>'cloud','client_id'=>$this->client,'public_key'=>$this->pair[0],'name'=>'Mi Restaurante SAC','tax_id'=>'20123456789','email'=>'dueno@example.test','timestamp'=>time(),'nonce'=>(string)Str::uuid()];
        $a=$this->postJson('/api/v1/licensing/signup',$d+['signature'=>$this->sign($this->pair,AccountProof::signup($d))])->assertCreated()->json();
        $this->assertSame('cloud',DB::table('licensing.license_summary')->where('id',$a['license_id'])->value('deployment'));
        // Only web plans are offered, and paying one keeps the same licence.
        $this->call2('plans',$a,['deployment'=>'cloud'])->assertOk()->assertJsonCount(1,'plans')->assertJsonPath('plans.0.plan_version_id',$pro);
        $this->call2('plan-request',$a,['deployment'=>'cloud','plan_version_id'=>$pro])->assertCreated();
        $this->postJson('/api/v1/admin/sales/'.DB::table('billing.sales')->value('id').'/pay',['reference'=>'Yape'])->assertOk()->assertJsonPath('license.id',$a['license_id']);
        // The same RUC cannot open a second account in the other version.
        $this->signup([],$this->pair(),(string)Str::uuid())->assertStatus(409);
    }
    public function test_owner_can_sell_a_plan_to_a_free_account(): void
    {
        $basic=$this->paid(); $a=$this->signup()->assertCreated()->json(); $customer=DB::table('core.customers')->value('id');
        $sale=['id'=>(string)Str::uuid(),'customer_id'=>$customer,'plan_version_id'=>$basic,'discount_minor'=>0,'payment_reference'=>'Efectivo','upgrade_license_id'=>$a['license_id']];
        $other=$this->admin('customers',['name'=>'Otro']);
        $this->postJson('/api/v1/admin/sales',['customer_id'=>$other]+$sale)->assertStatus(422);
        $this->postJson('/api/v1/admin/sales',$sale)->assertCreated()->assertJsonPath('upgraded',true);
        $this->postJson('/api/v1/admin/sales',['id'=>(string)Str::uuid()]+$sale)->assertStatus(409);
    }
    public function test_signup_limits(): void
    {
        $first=$this->signup()->assertCreated()->json(); $again=$this->signup()->assertCreated()->json();
        $this->assertSame($first['license_id'],$again['license_id']); $this->assertSame(1,DB::table('core.customers')->count());
        $this->call2('plans',$first)->assertUnauthorized(); $this->call2('plans',$again)->assertOk();
        // Another server cannot take over a registered RUC, and altered data breaks the signature.
        $this->signup([],$this->pair(),(string)Str::uuid())->assertStatus(409);
        $this->signup(['name'=>'Otro nombre'])->assertUnauthorized();
        config(['runia.signup_daily'=>1]); $this->travel(61)->seconds();
        $p=$this->pair(); $d=['product'=>'tavo','deployment'=>'local','client_id'=>(string)Str::uuid(),'public_key'=>$p[0],'name'=>'B','tax_id'=>'20999999999','email'=>'b@example.test','timestamp'=>time(),'nonce'=>(string)Str::uuid()];
        $this->postJson('/api/v1/licensing/signup',$d+['signature'=>$this->sign($p,AccountProof::signup($d))])->assertForbidden();
    }
    public function test_free_plan_rules(): void
    {
        $this->version($this->freePlan,100,'once',2,422); $this->version($this->freePlan,0,'monthly',2,422);
        $this->postJson('/api/v1/admin/plans',['product_id'=>$this->product,'code'=>'g2','name'=>'G2','deployment'=>'local','self_service'=>true])->assertStatus(409);
        $this->patchJson('/api/v1/admin/plans/'.$this->freePlan,['status'=>'archived'])->assertOk();
        $this->signup()->assertForbidden();
        $this->signup(['deployment'=>'cloud'])->assertStatus(401);
        $web=$this->admin('plans',['product_id'=>$this->product,'code'=>'g2','name'=>'G2','deployment'=>'cloud','self_service'=>true]);
        $this->postJson('/api/v1/admin/plans',['product_id'=>$this->product,'code'=>'g3','name'=>'G3','deployment'=>'cloud','self_service'=>true])->assertStatus(409);
        $this->version($web,0,'once',3);
        $this->paid('caro'); $plan=DB::table('catalog.plans')->where('code','caro')->value('id');
        $this->patchJson("/api/v1/admin/plans/$plan",['self_service'=>true])->assertStatus(409);
    }
}
