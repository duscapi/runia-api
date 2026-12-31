<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\LeaseSigner;
use App\Services\InstallationProof;
use App\Services\DeviceProof;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
class RuniaControlTest extends TestCase
{
    use RefreshDatabase;
    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'runia_control_test' || DB::selectOne('select current_database() as name')->name !== 'runia_control_test') {
            throw new \RuntimeException('Tests require an isolated PostgreSQL database named runia_control_test.');
        }
        if (!RefreshDatabaseState::$migrated) {
            DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
        }
    }
    private function owner(): User
    {
        $owner = User::factory()->create(['email'=>'owner@example.test','password'=>'test-password-12345']);
        $owner->is_owner = true; $owner->save();
        return $owner;
    }
    private function ownerSession(User $owner): void
    {
        $this->actingAs($owner, 'web')->withSession([
            'runia.owner_session' => \App\Services\OwnerSecurity::register($owner->id,request()),
            'runia.authenticated_at' => time(),
            'runia.password_fingerprint' => hash('sha256', $owner->password),
        ]);
    }
    public function test_private_routes_reject_anonymous_and_non_owner(): void
    {
        $this->getJson('/api/v1/admin/products')->assertUnauthorized();
        $this->get('/api/v1/admin/products')->assertUnauthorized();
        $this->get('/docs')->assertNotFound();
        $this->get('/login')->assertNotFound();
        $user = User::factory()->create();
        $this->postJson('/api/v1/admin/login',['email'=>$user->email,'password'=>'password'])->assertUnauthorized();
        $this->actingAs($user,'web')->getJson('/api/v1/admin/products')->assertForbidden();
        $this->postJson('/register',[])->assertNotFound();
    }
    public function test_owner_login_and_logout(): void
    {
        $owner = $this->owner();
        $this->postJson('/api/v1/admin/login',['email'=>$owner->email,'password'=>'incorrect'])->assertUnauthorized();
        $this->postJson('/api/v1/admin/login',['email'=>$owner->email,'password'=>'test-password-12345'])
            ->assertOk()->assertJsonPath('user.email',$owner->email)
            ->assertJsonMissingPath('token')->assertSessionHas('runia.authenticated_at');
        $this->assertAuthenticatedAs($owner,'web');
        $this->getJson('/api/v1/admin/me')->assertOk();
        $this->postJson('/api/v1/admin/logout')->assertNoContent();
        $this->assertGuest('web');
        $this->getJson('/api/v1/admin/me')->assertUnauthorized();
    }
    public function test_expired_session_and_old_bearer_rejected(): void
    {
        $owner = $this->owner();
        $token = $owner->createToken('legacy',['owner'],now()->addHour())->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/admin/me')->assertUnauthorized();
        $this->withoutHeader('Authorization');
        $this->ownerSession($owner);
        $this->withSession(['runia.authenticated_at'=>time()-28801])->getJson('/api/v1/admin/me')->assertUnauthorized();
    }
    public function test_password_reset_invalidates_session(): void
    {
        $owner = $this->owner();
        $this->ownerSession($owner);
        $owner->password = 'new-test-password-12345';
        $owner->save();
        $this->getJson('/api/v1/admin/me')->assertUnauthorized();
    }
    public function test_license_lifecycle_and_installation_limit(): void
    {
        $keyPath=tempnam(sys_get_temp_dir(),'runia-test-');
        file_put_contents($keyPath,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        config(['runia.signing_key_path'=>$keyPath]);
        try {
            $owner=$this->owner();
            $this->ownerSession($owner);
            $customer=$this->postJson('/api/v1/admin/customers',['name'=>'Demo'])->assertCreated()->json('id');
            $product=$this->postJson('/api/v1/admin/products',['name'=>'Demo POS','code'=>'demo'])->assertCreated()->json('id');
            $this->postJson('/api/v1/admin/features',['product_id'=>$product,'name'=>'Terminales','code'=>'terminals','kind'=>'limit'])->assertCreated();
            $plan=$this->postJson('/api/v1/admin/plans',['product_id'=>$product,'code'=>'basic','name'=>'Basic','deployment'=>'local'])->assertCreated()->json('id');
            $data=['price_minor'=>10000,'currency'=>'PEN','billing_cycle'=>'once','max_installations'=>1,'entitlements'=>['terminals'=>5]];
            $version=$this->postJson("/api/v1/admin/plans/$plan/versions",$data)->assertCreated()->json('id');
            $issued=$this->postJson('/api/v1/admin/licenses',['customer_id'=>$customer,'plan_version_id'=>$version])->assertCreated()->json();
            $version2=$this->postJson("/api/v1/admin/plans/$plan/versions",[...$data,'entitlements'=>['terminals'=>9]])->assertCreated()->assertJsonPath('version',2)->json('id');
            $key=$issued['activation_key']; $license=$issued['license']['id']; $client=(string)Str::uuid();
            $pair=sodium_crypto_sign_keypair();
            $public=LeaseSigner::base64url(sodium_crypto_sign_publickey($pair));
            $secret=sodium_crypto_sign_secretkey($pair);
            $makeActivation=function(string $clientId,string $deployment='local') use ($key,$public,$secret) {
                $timestamp=time();$nonce=(string)Str::uuid();
                $signature=LeaseSigner::base64url(sodium_crypto_sign_detached(InstallationProof::activationMessage($key,'demo',$deployment,$clientId,$public,$timestamp,$nonce),$secret));
                return ['activation_key'=>$key,'product'=>'demo','deployment'=>$deployment,'client_id'=>$clientId,'public_key'=>$public,'timestamp'=>$timestamp,'nonce'=>$nonce,'signature'=>$signature];
            };
            $input=$makeActivation($client);
            $this->postJson('/api/v1/licensing/activate',array_diff_key($input,['signature'=>true]))->assertUnprocessable();
            $this->postJson('/api/v1/licensing/activate',[...$input,'signature'=>str_repeat('A',86)])->assertUnauthorized();
            $this->postJson('/api/v1/licensing/activate',$makeActivation($client,'cloud'))->assertForbidden();
            $activation=$this->postJson('/api/v1/licensing/activate',$input)->assertCreated()->json();
            $this->postJson('/api/v1/licensing/activate',$input)->assertConflict();
            $this->postJson('/api/v1/licensing/activate',$makeActivation((string)Str::uuid()))->assertConflict();
            app('auth')->forgetGuards();
            $runtime=(string)Str::uuid();$runtimePair=sodium_crypto_sign_keypair();$runtimePub=LeaseSigner::base64url(sodium_crypto_sign_publickey($runtimePair));$runtimePriv=sodium_crypto_sign_secretkey($runtimePair);
            $makeProof=function (?string $runtimeOverride=null,?string $hardware=null) use ($activation,$client,$secret,$runtime,$runtimePub,$runtimePriv) {
                $timestamp=time(); $nonce=(string)Str::uuid(); $installation=$activation['installation_id'];
                $d=['product'=>'demo','deployment'=>'local','client_id'=>$client,'installation_id'=>$installation,'runtime_id'=>$runtimeOverride??$runtime,'runtime_public_key'=>$runtimePub,'hardware_digest'=>$hardware??str_repeat('a',64),'timestamp'=>$timestamp,'nonce'=>$nonce];
                return [...$d,'signature'=>LeaseSigner::base64url(sodium_crypto_sign_detached(DeviceProof::runtime($d),$secret)),'runtime_signature'=>LeaseSigner::base64url(sodium_crypto_sign_detached(DeviceProof::runtime($d),$runtimePriv))];
            };
            $proof=$makeProof();
            $this->withToken($activation['installation_credential'])->postJson('/api/v1/licensing/validate',[...$proof,'signature'=>str_repeat('A',86)])->assertUnauthorized();
            $lease=$this->withToken($activation['installation_credential'])->postJson('/api/v1/licensing/validate',$proof)->assertOk()->json('lease');
            $this->postJson('/api/v1/licensing/validate',$proof)->assertConflict();
            $this->postJson('/api/v1/licensing/validate',$makeProof((string)Str::uuid()))->assertConflict();
            // A restart also asks for the place once; it is a copy only when the first one is still alive.
            $this->assertDatabaseMissing('security.audit_logs',['action'=>'installation.runtime_conflict','target_id'=>$license]);
            $this->postJson('/api/v1/licensing/validate',$makeProof())->assertOk();
            $this->assertDatabaseHas('security.audit_logs',['action'=>'installation.runtime_conflict','target_id'=>$license]);
            $this->postJson('/api/v1/licensing/validate',$makeProof(null,str_repeat('b',64)))->assertConflict();
            $this->assertDatabaseHas('security.audit_logs',['action'=>'installation.hardware_mismatch','target_id'=>$license]);
            $makeDevice=function(string $action,string $deviceId,string $devicePublic,string $deviceSecret,?string $session=null,string $user='worker-1') use ($activation,$client,$secret,$runtime,$runtimePub,$runtimePriv) {
                $d=['product'=>'demo','deployment'=>'local','client_id'=>$client,'installation_id'=>$activation['installation_id'],'runtime_id'=>$runtime,'runtime_public_key'=>$runtimePub,'timestamp'=>time(),'nonce'=>(string)Str::uuid(),'device_id'=>$deviceId,'device_public_key'=>$devicePublic];
                if ($action==='devices/register') $d['label']='Caja de prueba'; else { $d['session_id']=$session;$d['user_ref']=$user; }
                $m=DeviceProof::message($action,$d);
                return $this->withToken($activation['installation_credential'])->postJson('/api/v1/licensing/'.$action,[...$d,'signature'=>LeaseSigner::base64url(sodium_crypto_sign_detached($m,$secret)),'device_signature'=>LeaseSigner::base64url(sodium_crypto_sign_detached($m,$deviceSecret)),'runtime_signature'=>LeaseSigner::base64url(sodium_crypto_sign_detached($m,$runtimePriv))]);
            };
            $devPair=sodium_crypto_sign_keypair(); $devId=(string)Str::uuid();$devPub=LeaseSigner::base64url(sodium_crypto_sign_publickey($devPair));$devPriv=sodium_crypto_sign_secretkey($devPair);$sid=(string)Str::uuid();
            $makeDevice('devices/register',$devId,$devPub,$devPriv)->assertCreated()->assertJsonPath('status','pending');
            $makeDevice('sessions/open',$devId,$devPub,$devPriv,$sid)->assertForbidden();
            $this->withoutHeader('Authorization');$this->ownerSession($owner);
            $this->getJson('/api/v1/admin/access/devices?license_id='.$license)->assertOk()->assertJsonPath('total',1);
            $this->postJson('/api/v1/admin/access/devices/'.$devId.'/approve')->assertNoContent();
            app('auth')->forgetGuards();
            $makeDevice('sessions/open',$devId,$devPub,$devPriv,$sid)->assertCreated();
            $makeDevice('sessions/open',$devId,$devPub,$devPriv,(string)Str::uuid())->assertConflict();
            $makeDevice('sessions/heartbeat',$devId,$devPub,$devPriv,$sid)->assertOk();
            $makeDevice('sessions/heartbeat',$devId,$devPub,$devPriv,$sid,'worker-2')->assertForbidden();
            $dev2=sodium_crypto_sign_keypair();$id2=(string)Str::uuid();$pub2=LeaseSigner::base64url(sodium_crypto_sign_publickey($dev2));$priv2=sodium_crypto_sign_secretkey($dev2);
            $makeDevice('devices/register',$id2,$pub2,$priv2)->assertCreated();
            $this->withoutHeader('Authorization');$this->ownerSession($owner);
            $this->postJson('/api/v1/admin/access/devices/'.$id2.'/approve')->assertNoContent();
            app('auth')->forgetGuards();
            $makeDevice('sessions/open',$id2,$pub2,$priv2,(string)Str::uuid())->assertConflict();
            $this->withoutHeader('Authorization');$this->ownerSession($owner);
            $this->postJson('/api/v1/admin/access/sessions/'.$sid.'/close')->assertNoContent();
            $this->getJson('/api/v1/admin/access/summary?license_id='.$license)->assertOk()->assertJsonPath('sessions',0)->assertJsonPath('reserved',1);
            app('auth')->forgetGuards();
            $makeDevice('sessions/heartbeat',$devId,$devPub,$devPriv,$sid)->assertConflict();
            $makeDevice('sessions/open',$id2,$pub2,$priv2,(string)Str::uuid())->assertConflict();
            DB::table('licensing.active_sessions')->where('id',$sid)->update(['expires_at'=>now()->subSecond()]);
            $sid2=(string)Str::uuid();$makeDevice('sessions/open',$id2,$pub2,$priv2,$sid2)->assertCreated();
            $this->withoutHeader('Authorization');$this->ownerSession($owner);
            $this->postJson('/api/v1/admin/access/devices/'.$id2.'/revoke')->assertNoContent();
            app('auth')->forgetGuards();
            $makeDevice('sessions/heartbeat',$id2,$pub2,$priv2,$sid2)->assertForbidden();
            [$header,$payload,$signature]=explode('.',$lease);
            $decode=fn($value)=>base64_decode(strtr($value,'-_','+/'),true);
            $claims=json_decode($decode($payload),true);
            $this->assertSame(5,$claims['entitlements']['terminals']);
            $this->assertTrue(sodium_crypto_sign_verify_detached($decode($signature),$header.'.'.$payload,$decode(app(LeaseSigner::class)->publicKey())));
            $this->withoutHeader('Authorization');
            $this->ownerSession($owner);
            $this->getJson('/api/v1/admin/plans?product_id='.$product)->assertOk()->assertJsonPath('total',1);
            $this->postJson("/api/v1/admin/licenses/$license/change-plan",['plan_version_id'=>$version2])->assertOk()->assertJsonPath('version',2)->assertJsonPath('entitlements.terminals',9);
            $this->patchJson("/api/v1/admin/licenses/$license/status",['status'=>'suspended'])->assertOk();
            app('auth')->forgetGuards();
            $this->withToken($activation['installation_credential'])->postJson('/api/v1/licensing/validate',$makeProof())->assertForbidden();
            $this->withoutHeader('Authorization');
            $this->ownerSession($owner);
            $this->patchJson("/api/v1/admin/licenses/$license/status",['status'=>'active'])->assertOk();
            app('auth')->forgetGuards();
            $lease2=$this->withToken($activation['installation_credential'])->postJson('/api/v1/licensing/validate',$makeProof())->assertOk()->json('lease');
            $this->assertSame(9,json_decode($decode(explode('.',$lease2)[1]),true)['entitlements']['terminals']);
            $this->withoutHeader('Authorization');
            $this->ownerSession($owner);
            $this->postJson('/api/v1/admin/installations/'.$activation['installation_id'].'/revoke')->assertNoContent();
            $this->postJson('/api/v1/licensing/activate',$input)->assertConflict();
            $this->postJson('/api/v1/licensing/activate',$makeActivation($client))->assertConflict();
            DB::table('licensing.installation_runtime')->where('installation_id',$activation['installation_id'])->update(['expires_at'=>now()->subSecond()]);
            $this->postJson('/api/v1/licensing/activate',$makeActivation($client))->assertCreated();
            $this->patchJson("/api/v1/admin/licenses/$license/status",['status'=>'revoked'])->assertOk();
            app('auth')->forgetGuards();
            $this->withToken($activation['installation_credential'])->postJson('/api/v1/licensing/validate',$makeProof())->assertForbidden();
        } finally { @unlink($keyPath); }
    }
    public function test_sale_discount_pending_payment_and_key_recovery(): void
    {
        $owner=$this->owner(); $this->ownerSession($owner);
        $base='/api/v1/admin/';
        $customer=$this->postJson($base.'customers',['name'=>'Cliente comercial'])->assertCreated()->json('id');
        $product=$this->postJson($base.'products',['name'=>'Producto','code'=>'sale_demo'])->assertCreated()->json('id');
        $plan=$this->postJson($base.'plans',['product_id'=>$product,'code'=>'monthly','name'=>'Mensual','deployment'=>'cloud'])->assertCreated()->json('id');
        $version=$this->postJson($base."plans/$plan/versions",['price_minor'=>10000,'currency'=>'PEN','billing_cycle'=>'monthly','max_installations'=>1,'entitlements'=>[]])->assertCreated()->json('id');
        $id=(string)Str::uuid();
        $body=['id'=>$id,'customer_id'=>$customer,'plan_version_id'=>$version,'discount_minor'=>2000,'discount_reason'=>'Apertura'];
        $this->postJson($base.'sales',[...$body,'discount_minor'=>10001])->assertUnprocessable();
        $this->postJson($base.'sales',[...$body,'discount_reason'=>null])->assertUnprocessable();
        $this->postJson($base.'sales',$body)->assertCreated()->assertJsonPath('sale.status','pending');
        $this->assertDatabaseCount('licensing.licenses',0);
        $this->assertDatabaseCount('billing.payments',0);
        $this->postJson($base.'sales',$body)->assertOk();
        $this->assertDatabaseCount('billing.sales',1);
        $paid=$this->postJson($base."sales/$id/pay",['reference'=>'DEMO-001'])->assertOk()->assertJsonPath('sale.status','paid')->json();
        $license=$paid['license']['id']; $key=$paid['activation_key'];
        $this->assertDatabaseHas('billing.payments',['license_id'=>$license,'amount_minor'=>8000,'currency'=>'PEN']);
        $this->postJson($base.'payments',['license_id'=>$license,'amount_minor'=>100,'currency'=>'USD','reference'=>'WRONG-CURRENCY','paid_at'=>now()->toIso8601String()])->assertUnprocessable();
        $this->postJson($base.'payments',['license_id'=>$license,'amount_minor'=>8000,'currency'=>'PEN','reference'=>' DEMO-001 ','paid_at'=>now()->toIso8601String()])->assertConflict();
        $this->assertDatabaseHas('billing.subscriptions',['license_id'=>$license,'status'=>'active']);
        $this->assertDatabaseHas('licensing.licenses',['id'=>$license,'key_hash'=>hash('sha256',$key)]);
        $this->assertNotSame($key,DB::table('licensing.licenses')->where('id',$license)->value('activation_key_encrypted'));
        $this->postJson($base."sales/$id/pay",['reference'=>'DEMO-001'])->assertOk()->assertJsonMissingPath('activation_key');
        $this->postJson($base."sales/$id/pay",['reference'=>'OTHER'])->assertConflict();
        $this->assertDatabaseCount('billing.payments',1);
        $this->assertDatabaseCount('licensing.licenses',1);
        $this->postJson($base."sales/$id/cancel")->assertConflict();
        $this->getJson($base."licenses/$license")->assertOk()->assertJsonMissingPath('activation_key_encrypted')->assertJsonMissingPath('activation_key');
        $this->postJson($base."licenses/$license/reveal-key",['password'=>'wrong'])->assertUnprocessable();
        $this->postJson($base."licenses/$license/reveal-key",['password'=>'test-password-12345'])->assertOk()->assertJsonPath('activation_key',$key);
        $this->assertDatabaseHas('security.audit_logs',['action'=>'license.key_revealed','target_id'=>$license]);
        DB::table('licensing.licenses')->where('id',$license)->update(['activation_key_encrypted'=>null]);
        $this->postJson($base."licenses/$license/reveal-key",['password'=>'test-password-12345'])->assertConflict();
        $this->postJson($base."licenses/$license/rotate-key")->assertUnprocessable();
        $this->postJson($base."licenses/$license/rotate-key",['password'=>'incorrect'])->assertUnprocessable();
        $this->assertDatabaseHas('licensing.licenses',['id'=>$license,'key_hash'=>hash('sha256',$key)]);
        $rotated=$this->postJson($base."licenses/$license/rotate-key",['password'=>'test-password-12345'])->assertOk()->json('activation_key');
        $this->assertNotSame($key,$rotated);
        $this->postJson($base."licenses/$license/reveal-key",['password'=>'test-password-12345'])->assertOk()->assertJsonPath('activation_key',$rotated);
        $second=(string)Str::uuid();
        $this->postJson($base.'sales',[...$body,'id'=>$second])->assertCreated();
        $this->postJson($base."sales/$second/cancel")->assertOk()->assertJsonPath('status','cancelled');
        $this->postJson($base."sales/$second/pay",['reference'=>'DEMO-002'])->assertConflict();
        $this->postJson($base.'sales',[...$body,'id'=>(string)Str::uuid(),'payment_reference'=>'DEMO-003'])->assertCreated()->assertJsonPath('sale.status','paid');
        $this->assertDatabaseCount('billing.payments',2);
        $this->assertDatabaseCount('licensing.licenses',2);
    }
    public function test_cloud_ticket_is_bound_single_use_expiring_and_revocable(): void
    {
        $keyPath=tempnam(sys_get_temp_dir(),'runia-cloud-');
        chmod($keyPath,0600);
        file_put_contents($keyPath,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        config(['runia.signing_key_path'=>$keyPath]);
        try {
            $owner=$this->owner(); $this->ownerSession($owner); $base='/api/v1/admin/';
            $customer=$this->postJson($base.'customers',['name'=>'Cloud client'])->assertCreated()->json('id');
            $product=$this->postJson($base.'products',['name'=>'Cloud POS','code'=>'cloud_demo'])->assertCreated()->json('id');
            $plan=$this->postJson($base.'plans',['product_id'=>$product,'code'=>'monthly','name'=>'Cloud','deployment'=>'cloud'])->assertCreated()->json('id');
            $version=$this->postJson($base."plans/$plan/versions",['price_minor'=>10000,'currency'=>'PEN','billing_cycle'=>'monthly','max_installations'=>2,'entitlements'=>[]])->assertCreated()->json('id');
            $issued=$this->postJson($base.'licenses',['customer_id'=>$customer,'plan_version_id'=>$version,'expires_at'=>now()->addMonth()->toIso8601String()])->assertCreated()->json();
            $id=$issued['license']['id']; $path=$base."licenses/$id/cloud-ticket";
            $pair=sodium_crypto_sign_keypair(); $public=LeaseSigner::base64url(sodium_crypto_sign_publickey($pair)); $private=sodium_crypto_sign_secretkey($pair); $client=(string)Str::uuid();
            $body=['password'=>'test-password-12345','client_id'=>$client,'public_key'=>$public];
            $activate=function(string $token, ?string $identity=null, string $deployment='cloud', ?string $pub=null, ?string $priv=null) use($client,$public,$private){
                $identity??=$client; $pub??=$public; $priv??=$private; $ts=time(); $nonce=(string)Str::uuid();
                $sig=LeaseSigner::base64url(sodium_crypto_sign_detached(InstallationProof::activationMessage($token,'cloud_demo',$deployment,$identity,$pub,$ts,$nonce),$priv));
                return $this->postJson('/api/v1/licensing/activate',['activation_key'=>$token,'product'=>'cloud_demo','deployment'=>$deployment,'client_id'=>$identity,'public_key'=>$pub,'timestamp'=>$ts,'nonce'=>$nonce,'signature'=>$sig]);
            };
            $this->postJson($path,[...$body,'password'=>'wrong'])->assertUnprocessable();
            $activate($issued['activation_key'])->assertForbidden();
            $old=$this->postJson($path,$body)->assertCreated()->json('activation_key');
            $token=$this->postJson($path,$body)->assertCreated()->json('activation_key');
            $activate($old)->assertForbidden();
            $activate($token,(string)Str::uuid())->assertForbidden();
            $other=sodium_crypto_sign_keypair();
            $activate($token,null,'cloud',LeaseSigner::base64url(sodium_crypto_sign_publickey($other)),sodium_crypto_sign_secretkey($other))->assertForbidden();
            $activate($token,null,'local')->assertForbidden();
            $this->postJson($path.'/revoke',['password'=>$body['password']])->assertOk()->assertJsonPath('revoked',1);
            $activate($token)->assertForbidden();
            $expired=$this->postJson($path,$body)->assertCreated()->json('activation_key');
            DB::table('licensing.cloud_tickets')->where('token_hash',hash('sha256',$expired))->update(['created_at'=>now()->subMinutes(20),'expires_at'=>now()->subMinute()]);
            $activate($expired)->assertForbidden();
            $token=$this->postJson($path,$body)->assertCreated()->json('activation_key');
            $this->assertDatabaseHas('licensing.cloud_tickets',['token_hash'=>hash('sha256',$token),'used_at'=>null]);
            $result=$activate($token)->assertCreated()->json();
            // The same server may repeat it when the answer was lost; nobody else, and never a second installation.
            $again=$activate($token)->assertCreated()->assertJsonPath('installation_id',$result['installation_id'])->json();
            $this->assertNotSame($result['installation_credential'],$again['installation_credential']); $result=$again;
            $activate($token,(string)Str::uuid())->assertForbidden();
            $this->assertDatabaseCount('licensing.installations',1);
            $this->assertNotNull(DB::table('licensing.cloud_tickets')->where('token_hash',hash('sha256',$token))->value('used_at'));
            $ts=time();$nonce=(string)Str::uuid();$installation=$result['installation_id'];
            $rp=sodium_crypto_sign_keypair();$d=['product'=>'cloud_demo','deployment'=>'cloud','client_id'=>$client,'installation_id'=>$installation,'runtime_id'=>(string)Str::uuid(),'runtime_public_key'=>LeaseSigner::base64url(sodium_crypto_sign_publickey($rp)),'hardware_digest'=>str_repeat('b',64),'timestamp'=>$ts,'nonce'=>$nonce];
            $sig=LeaseSigner::base64url(sodium_crypto_sign_detached(DeviceProof::runtime($d),$private));
            $this->withToken($result['installation_credential'])->postJson('/api/v1/licensing/validate',[...$d,'signature'=>$sig,'runtime_signature'=>LeaseSigner::base64url(sodium_crypto_sign_detached(DeviceProof::runtime($d),sodium_crypto_sign_secretkey($rp)))])->assertOk();
        } finally { @unlink($keyPath); }
    }

}
