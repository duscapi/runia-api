<?php
namespace Tests\Feature;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\{AccountProof,AppLicenses,DeviceProof,InstallationProof,LeaseSigner};
use Illuminate\Foundation\Testing\{RefreshDatabase,RefreshDatabaseState};
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
/** Runia serves any product: several at once, of any kind, set up from the panel. */
class ManyProductsTest extends TestCase
{
    use RefreshDatabase;
    private string $keyPath;
    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || DB::selectOne('select current_database() as name')->name !== 'runia_control_test') throw new \RuntimeException('Tests require runia_control_test.');
        if (!RefreshDatabaseState::$migrated) DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->keyPath=tempnam(sys_get_temp_dir(),'runia-many-'); file_put_contents($this->keyPath,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))); chmod($this->keyPath,0600);
        config(['runia.signing_key_path'=>$this->keyPath]);
        $owner=User::factory()->create(['password'=>'test-password-12345']); $owner->is_owner=true; $owner->save();
        $this->actingAs($owner,'web')->withSession(['runia.owner_session'=>\App\Services\OwnerSecurity::register($owner->id,request()),'runia.authenticated_at'=>time(),'runia.password_fingerprint'=>hash('sha256',$owner->password)]);
    }
    protected function tearDown(): void { @unlink($this->keyPath); parent::tearDown(); }
    private function pair(): array { $k=sodium_crypto_sign_keypair(); return [LeaseSigner::base64url(sodium_crypto_sign_publickey($k)),sodium_crypto_sign_secretkey($k)]; }
    private function sign(array $pair,string $m): string { return LeaseSigner::base64url(sodium_crypto_sign_detached($m,$pair[1])); }
    private function admin(string $path,array $d): string { return $this->postJson('/api/v1/admin/'.$path,$d)->assertCreated()->json('id'); }
    private function plan(string $product,string $code,int $price,string $cycle,bool $free=false): array
    {
        $plan=$this->admin('plans',['product_id'=>$product,'code'=>$code,'name'=>ucfirst($code),'deployment'=>'local','self_service'=>$free]);
        return [$plan,$this->admin("plans/$plan/versions",['price_minor'=>$price,'currency'=>'PEN','billing_cycle'=>$cycle,'max_installations'=>1,'entitlements'=>[]])];
    }
    private function signup(string $product,array $change=[])
    {
        $pair=$this->pair(); $d=$change+['product'=>$product,'deployment'=>'local','client_id'=>(string)Str::uuid(),'public_key'=>$pair[0],'name'=>'Botica Luz','tax_id'=>'20123456789','email'=>'luz@example.test','timestamp'=>time(),'nonce'=>(string)Str::uuid()];
        return $this->postJson('/api/v1/licensing/signup',$d+['signature'=>$this->sign($pair,AccountProof::signup($d))]);
    }
    private function app(string $action,string $product,array $extra,?array $pair=null)
    {
        $pair??=$this->pair(); $d=$extra+['product'=>$product,'client_id'=>(string)Str::uuid(),'public_key'=>$pair[0],'device'=>hash('sha256','pc-1'),'timestamp'=>time()];
        $subject=hash('sha256',implode("\n",[$d['email']??'',$d['business']??'',$action==='trial'?$d['name']:$d['key']]));
        return $this->postJson('/api/v1/app/'.$action,$d+['signature'=>$this->sign($pair,AppLicenses::message('/api/v1/app/'.$action,$d,$subject))]);
    }
    private function claims(string $lease): array { return json_decode(base64_decode(strtr(explode('.',$lease)[1],'-_','+/')),true); }

    public function test_one_customer_can_have_an_account_in_each_product(): void
    {
        foreach (['botica'=>'Botica','taller'=>'Taller'] as $code=>$name) $this->plan($this->admin('products',['code'=>$code,'name'=>$name]),'gratis',0,'once',true);
        $a=$this->signup('botica')->assertCreated()->json(); $b=$this->signup('taller')->assertCreated()->json();
        $this->assertNotSame($a['license_id'],$b['license_id']);
        $this->assertSame(1,DB::table('core.customers')->count());
        // Once per product, and nobody enters somebody else's record with another email.
        $this->signup('taller')->assertConflict();
        $this->plan($this->admin('products',['code'=>'gimnasio','name'=>'Gimnasio']),'gratis',0,'once',true);
        $this->signup('gimnasio',['email'=>'otro@example.test'])->assertConflict();
        DB::table('core.customers')->update(['status'=>'suspended']);
        $this->signup('gimnasio')->assertConflict();
        // Not every business has a RUC of eleven digits.
        $this->signup('gimnasio',['tax_id'=>'45678912','email'=>'dni@example.test'])->assertCreated();
    }
    public function test_the_panel_connects_a_server_product_and_an_app(): void
    {
        $server=$this->admin('products',['code'=>'taller','name'=>'Taller','activation_help'=>'Abre Taller y pega la clave.']);
        $this->getJson("/api/v1/admin/products/$server/connection")->assertOk()->assertJsonPath('kind','server')->assertJsonPath('product','taller')->assertJsonPath('app',null)->assertJsonPath('public_key',app(LeaseSigner::class)->publicKey())->assertJsonPath('activation_help','Abre Taller y pega la clave.');
        $app=$this->admin('products',['code'=>'puntoventa','name'=>'Punto de Venta']);
        $settings=['prefix'=>'punt','trial_days'=>10,'offline_days'=>7,'devices'=>2];
        $this->postJson("/api/v1/admin/products/$app/app",['trial_days'=>0]+$settings)->assertUnprocessable()->assertJsonPath('errors.trial_days.0','El dato días de prueba debe estar entre 1 y 90.');
        $this->postJson("/api/v1/admin/products/$app/app",$settings)->assertOk()->assertJsonPath('kind','app')->assertJsonPath('app.prefix','PUNT')->assertJsonPath('app.devices',2);
        $this->postJson("/api/v1/admin/products/$server/app",$settings)->assertConflict();
        $trial=$this->claims($this->app('trial','puntoventa',['name'=>'Bodega Ana'])->assertOk()->json('lease'));
        $this->assertSame(['puntoventa',true,2],[$trial['aud'],$trial['trial'],$trial['max_installations']]);
        $this->assertEqualsWithDelta(time()+10*86400,$trial['license_expires_at'],5);
        // Changing the conditions of the trial in the panel reaches the next customers.
        $plan=DB::table('catalog.plans')->where('product_id',$app)->value('id');
        $this->admin("plans/$plan/versions",['price_minor'=>0,'currency'=>'PEN','billing_cycle'=>'trial','max_installations'=>4,'entitlements'=>[]]);
        $this->getJson("/api/v1/admin/products/$app/connection")->assertJsonPath('app.devices',4);
        // Sold keys belong to one kind of product: it cannot be switched under a customer.
        [,$version]=$this->plan($server,'unico',5000,'once');
        $this->postJson('/api/v1/admin/licenses',['customer_id'=>$this->admin('customers',['name'=>'Ana']),'plan_version_id'=>$version])->assertCreated();
        $this->postJson("/api/v1/admin/products/$server/app",['prefix'=>'TALL']+$settings)->assertConflict();
        // Public downloads are opened from the panel, not only from an environment variable.
        $this->patchJson("/api/v1/admin/products/$app",['public_downloads'=>true])->assertOk()->assertJsonPath('public_downloads',true);
    }
    public function test_a_trial_and_a_subscription_buy_another_plan_without_a_new_key(): void
    {
        $product=$this->admin('products',['code'=>'puntoventa','name'=>'Punto de Venta']);
        $this->postJson("/api/v1/admin/products/$product/app",['prefix'=>'PUNT','trial_days'=>10,'offline_days'=>7,'devices'=>1])->assertOk();
        [,$monthly]=$this->plan($product,'mensual',3000,'monthly'); [,$yearly]=$this->plan($product,'anual',30000,'yearly'); [,$once]=$this->plan($product,'unico',90000,'once');
        $license=$this->claims($this->app('trial','puntoventa',['name'=>'Bodega Ana'])->json('lease'))['sub']; $customer=DB::table('core.customers')->value('id');
        $buy=fn(string $version,string $ref)=>$this->postJson('/api/v1/admin/sales',['id'=>(string)Str::uuid(),'customer_id'=>$customer,'plan_version_id'=>$version,'discount_minor'=>0,'payment_reference'=>$ref,'upgrade_license_id'=>$license]);
        $end=fn()=>\Carbon\CarbonImmutable::parse(DB::table('licensing.licenses')->where('id',$license)->value('expires_at'))->utc();
        $buy($monthly,'Yape 1')->assertCreated()->assertJsonPath('license.id',$license)->assertJsonMissingPath('activation_key');
        $first=$end(); $this->assertEqualsWithDelta(now()->addMonthNoOverflow()->timestamp,$first->timestamp,5);
        // The days already paid are kept.
        $buy($yearly,'Yape 2')->assertCreated(); $this->assertSame($first->addYearNoOverflow()->timestamp,$end()->timestamp);
        $this->assertSame(1,DB::table('billing.subscriptions')->count());
        $buy($once,'Yape 3')->assertCreated();
        $this->assertNull(DB::table('licensing.licenses')->where('id',$license)->value('expires_at')); $this->assertSame('cancelled',DB::table('billing.subscriptions')->value('status'));
        $buy($monthly,'Yape 4')->assertConflict();
    }
    public function test_lost_activation_answers_and_restarts_recover_alone(): void
    {
        $product=$this->admin('products',['code'=>'taller','name'=>'Taller']); [,$version]=$this->plan($product,'unico',5000,'once');
        $key=$this->postJson('/api/v1/admin/licenses',['customer_id'=>$this->admin('customers',['name'=>'Ana']),'plan_version_id'=>$version])->json('activation_key');
        $pair=$this->pair(); $client=(string)Str::uuid();
        $activate=function(?array $with=null) use ($key,$pair,$client) { $with??=$pair; $t=time(); $n=(string)Str::uuid();
            return $this->postJson('/api/v1/licensing/activate',['activation_key'=>$key,'product'=>'taller','deployment'=>'local','client_id'=>$client,'public_key'=>$with[0],'timestamp'=>$t,'nonce'=>$n,'signature'=>$this->sign($with,InstallationProof::activationMessage($key,'taller','local',$client,$with[0],$t,$n))]); };
        $lost=$activate()->assertCreated()->json(); $a=$activate()->assertCreated()->json();
        $this->assertSame($lost['installation_id'],$a['installation_id']); $activate($this->pair())->assertConflict();
        $validate=function(array $runtime,string $credential='',string $hardware='a') use ($a,$pair,$client) {
            $d=['product'=>'taller','deployment'=>'local','client_id'=>$client,'installation_id'=>$a['installation_id'],'runtime_id'=>$runtime[2],'runtime_public_key'=>$runtime[0],'hardware_digest'=>str_repeat($hardware,64),'timestamp'=>time(),'nonce'=>(string)Str::uuid()]; $m=DeviceProof::runtime($d);
            return $this->withToken($credential?:$a['installation_credential'])->postJson('/api/v1/licensing/validate',$d+['signature'=>$this->sign($pair,$m),'runtime_signature'=>$this->sign($runtime,$m)]); };
        $before=[...$this->pair(),(string)Str::uuid()]; $after=[...$this->pair(),(string)Str::uuid()];
        $validate($before,$lost['installation_credential'])->assertUnauthorized();
        $validate($before)->assertOk(); $validate($after)->assertConflict();
        DB::table('licensing.installation_runtime')->update(['last_seen_at'=>now()->subSeconds(121)]);
        $validate($after,'','b')->assertConflict(); $validate($after)->assertOk();
        // A plain restart does not accuse the customer of copying the program.
        $this->assertDatabaseMissing('security.audit_logs',['action'=>'installation.runtime_conflict']);
        $validate($before)->assertConflict(); $validate($after)->assertOk();
        $this->assertDatabaseHas('security.audit_logs',['action'=>'installation.runtime_conflict']);
    }
    public function test_programs_that_ask_once_a_day_get_days_without_opening_the_door_to_copies(): void
    {
        $product=$this->admin('products',['code'=>'taller','name'=>'Taller']); [,$version]=$this->plan($product,'unico',5000,'once');
        $issued=$this->postJson('/api/v1/admin/licenses',['customer_id'=>$this->admin('customers',['name'=>'Ana']),'plan_version_id'=>$version]); $key=$issued->json('activation_key');
        $activate=function(string $key) { $pair=$this->pair(); $client=(string)Str::uuid(); $t=time(); $n=(string)Str::uuid();
            $r=$this->postJson('/api/v1/licensing/activate',['activation_key'=>$key,'product'=>'taller','deployment'=>'local','client_id'=>$client,'public_key'=>$pair[0],'timestamp'=>$t,'nonce'=>$n,'signature'=>$this->sign($pair,InstallationProof::activationMessage($key,'taller','local',$client,$pair[0],$t,$n))]); return [$r,$pair,$client]; };
        [$r,$pair,$client]=$activate($key); $a=$r->assertCreated()->json();
        $validate=function(array $runtime,array $extra=['max_lease_seconds'=>691200]) use ($a,$pair,$client) {
            $d=['product'=>'taller','deployment'=>'local','client_id'=>$client,'installation_id'=>$a['installation_id'],'runtime_id'=>$runtime[2],'runtime_public_key'=>$runtime[0],'hardware_digest'=>str_repeat('a',64),'timestamp'=>time(),'nonce'=>(string)Str::uuid()]; $m=DeviceProof::runtime($d);
            return $this->withToken($a['installation_credential'])->postJson('/api/v1/licensing/validate',$d+$extra+['signature'=>$this->sign($pair,$m),'runtime_signature'=>$this->sign($runtime,$m)]); };
        $life=function($r) { $c=json_decode(base64_decode(strtr(explode('.',$r->assertOk()->json('lease'))[1],'-_','+/')),true); return $c['exp']-$c['iat']; };
        $one=[...$this->pair(),(string)Str::uuid()]; $two=[...$this->pair(),(string)Str::uuid()]; $three=[...$this->pair(),(string)Str::uuid()];
        // Programs already installed do not understand long leases: they must go on receiving the short one.
        $this->assertSame(300,$life($validate($one,[]))); $this->assertSame(300,$life($validate($one,['max_lease_seconds'=>900]))); $this->assertSame(604800,$life($validate($one)));
        $seen=fn(string $ago)=>DB::transaction(function() use ($ago) { DB::table('licensing.installation_runtime')->update(['last_seen_at'=>DB::raw("now() - interval '$ago'")]); DB::table('licensing.installations')->update(['last_seen_at'=>DB::raw("now() - interval '$ago'")]); });
        $offline=fn()=>$this->getJson('/api/v1/admin/alerts')->assertOk()->json('counts.offline');
        // Quiet since yesterday is normal; four days is not.
        $seen('26 hours'); $this->assertSame(0,$offline()); $this->getJson('/api/v1/admin/installations?connectivity=recent')->assertJsonPath('total',1);
        $seen('4 days'); $this->assertSame(1,$offline());
        // A restart takes its place at once. If the replaced one comes back, both were running: the owner is told and the first one keeps its place.
        $validate($two)->assertOk(); $this->assertDatabaseMissing('security.audit_logs',['action'=>'installation.runtime_conflict']);
        $seen('26 hours'); $validate($one)->assertOk(); $this->assertDatabaseHas('security.audit_logs',['action'=>'installation.runtime_conflict']);
        $seen('26 hours'); $validate($two)->assertConflict(); $validate($one)->assertOk(); $seen('1 hour'); $validate($three)->assertOk();
        // Moving to another computer does not wait for the days of the last lease.
        $seen('1 hour'); $moved=$this->postJson("/api/v1/admin/installations/{$a['installation_id']}/transfer",['password'=>'test-password-12345','reason'=>'PC nueva'])->assertOk()->json();
        $this->assertLessThanOrEqual(now()->addSecond()->timestamp,strtotime($moved['slot_available_at']));
        $activate($moved['activation_key'])[0]->assertCreated(); $validate($three)->assertForbidden();
    }
    public function test_messages_are_in_spanish_and_bad_input_is_not_a_server_error(): void
    {
        $this->postJson('/api/v1/admin/customers',['email'=>'x'])->assertUnprocessable()->assertJsonPath('errors.name.0','Falta el dato nombre.')->assertJsonPath('errors.email.0','El correo no es válido.');
        $this->getJson('/api/v1/admin/nada')->assertNotFound()->assertJsonPath('message','No se encontró lo que buscas.');
        $this->patchJson('/api/v1/admin/notifications/99999999999999999999',['action'=>'read'])->assertStatus(422)->assertJsonPath('message','Uno de los datos enviados no es válido.');
        // Every rule used by the API has its text.
        $used=[]; foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $f) if ($f->getExtension()==='php') { preg_match_all("/=>\s*'((?:sometimes|nullable|required|present|string|integer|uuid|date|in:)[^']*)'/",file_get_contents($f->getPathname()),$m); foreach ($m[1] as $rules) foreach (explode('|',preg_replace('/regex:.*\/D?/','regex',$rules)) as $r) $used[strtok($r,':')]=1; }
        $this->assertGreaterThan(8,count($used));
        foreach (array_diff(array_keys($used),['sometimes','nullable','datetime']) as $rule) $this->assertTrue(trans()->has('validation.'.$rule),$rule);
    }
    public function test_reports_follow_the_owners_calendar(): void
    {
        $product=$this->admin('products',['code'=>'taller','name'=>'Taller']); [,$version]=$this->plan($product,'unico',5000,'once');
        $license=$this->postJson('/api/v1/admin/licenses',['customer_id'=>$this->admin('customers',['name'=>'Ana']),'plan_version_id'=>$version])->json('license.id');
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-15 12:00:00 UTC')); config(['runia.owner_session_seconds'=>PHP_INT_MAX]);
        // Eight at night on the 31st in Lima is already the next month in UTC.
        DB::table('billing.payments')->insert(['id'=>(string)Str::uuid(),'license_id'=>$license,'amount_minor'=>5000,'currency'=>'PEN','reference'=>'x','paid_at'=>'2026-11-01 01:00:00+00']);
        $report=app(\App\Http\Controllers\WorkspaceController::class)->reports(\Illuminate\Http\Request::create('/','GET',['months'=>2]))->getData(true);
        $this->assertSame(['2026-10','2026-10'],[$report['first_month'],$report['monthly'][0]['month']]);
    }
    public function test_proxy_setting_gives_each_customer_its_own_address(): void
    {
        config(['runia.admin_cidrs'=>['10.9.0.0/16']]); $headers=['X-Forwarded-For'=>'10.9.0.1'];
        $this->getJson('/api/v1/admin/dashboard',$headers)->assertForbidden();
        try { config(['runia.trust_proxy'=>true]); (new AppServiceProvider(app()))->boot(); $this->getJson('/api/v1/admin/dashboard',$headers)->assertOk(); }
        finally { TrustProxies::flushState(); \Illuminate\Http\Request::setTrustedProxies([],-1); }
    }
    public function test_a_licence_is_found_by_the_tax_id_of_its_customer(): void
    {
        $p=$this->admin('products',['code'=>'ferre','name'=>'Ferre']); $this->plan($p,'gratis',0,'once',true); $this->signup('ferre')->assertCreated();
        $this->getJson('/api/v1/admin/licenses?q=20123456789')->assertOk()->assertJsonPath('total',1);
        $this->getJson('/api/v1/admin/licenses?q=20123456780')->assertOk()->assertJsonPath('total',0);
        // The start screen also offers to sell to those who have none.
        $this->admin('customers',['name'=>'Ferretería Sol']); $this->getJson('/api/v1/admin/customers?unlicensed=1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.name','Ferretería Sol');
    }
}
