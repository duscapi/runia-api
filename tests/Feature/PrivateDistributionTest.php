<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{DistributionProof,InstallationProof,LeaseSigner,PrivateBundle};
use Illuminate\Foundation\Testing\{RefreshDatabase,RefreshDatabaseState};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
final class PrivateDistributionTest extends TestCase {
    use RefreshDatabase;
    protected function beforeRefreshingDatabase(): void {
        if(!app()->environment('testing')||DB::connection()->getDatabaseName()!=='runia_control_test'||DB::selectOne('select current_database() as name')->name!=='runia_control_test')throw new \RuntimeException('Use only the isolated runia_control_test database.');
        if(!RefreshDatabaseState::$migrated)DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    public function test_private_distribution_and_license_binding():void {
        $keyPath=tempnam(sys_get_temp_dir(),'runia-distribution-test-');file_put_contents($keyPath,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));config(['runia.signing_key_path'=>$keyPath]);
        $release=null;$base='/api/v1/admin/';$password='test-password-12345';
        try {
            $this->getJson($base.'distribution/releases')->assertUnauthorized();
            $owner=User::factory()->create(['email'=>'owner@example.test','password'=>$password]);$owner->is_owner=true;$owner->save();
            $login=function()use($owner){$this->withoutHeader('Authorization');$this->actingAs($owner,'web')->withSession(['runia.owner_session'=>\App\Services\OwnerSecurity::register($owner->id,request()),'runia.authenticated_at'=>time(),'runia.password_fingerprint'=>hash('sha256',$owner->password)]);};$login();
            $customer=$this->postJson($base.'customers',['name'=>'Demo'])->assertCreated()->json('id');
            $product=$this->postJson($base.'products',['name'=>'POS','code'=>'dist_demo'])->assertCreated()->json('id');
            $plan=$this->postJson($base.'plans',['product_id'=>$product,'code'=>'basic','name'=>'Basic','deployment'=>'local'])->assertCreated()->json('id');
            $version=$this->postJson($base.'plans/'.$plan.'/versions',['price_minor'=>1000,'currency'=>'PEN','billing_cycle'=>'once','max_installations'=>1,'entitlements'=>[]])->assertCreated()->json('id');
            $a=$this->postJson($base.'licenses',['customer_id'=>$customer,'plan_version_id'=>$version])->assertCreated()->json();
            $b=$this->postJson($base.'licenses',['customer_id'=>$customer,'plan_version_id'=>$version])->assertCreated()->json();
            $license=$a['license']['id'];$release=$this->postJson($base.'releases',['product_id'=>$product,'version'=>'1.0'])->assertCreated()->json('id');
            $zip=base64_decode('UEsDBBQAAAAAACOyiV0mYJFREQAAABEAAAAKAAAAcmVhZG1lLnR4dGRlbW8gdGVzdCBwYWNrYWdlUEsBAhQDFAAAAAAAI7KJXSZgkVERAAAAEQAAAAoAAAAAAAAAAAAAAIABAAAAAHJlYWRtZS50eHRQSwUGAAAAAAEAAQA4AAAAOQAAAAAA',true);
            $this->post($base.'distribution/releases/'.$release.'/upload',['password'=>$password,'package'=>UploadedFile::fake()->createWithContent('product.zip',$zip)],['Accept'=>'application/json'])->assertCreated()->assertJsonPath('sha256',hash('sha256',$zip));
            $issue=$base.'distribution/releases/'.$release.'/issue';
            $first=$this->postJson($issue,['password'=>$password,'license_id'=>$license])->assertCreated()->json();
            $second=$this->postJson($issue,['password'=>$password,'license_id'=>$license])->assertCreated()->json();
            $this->assertDatabaseHas('distribution.downloads',['id'=>$second['id'],'token_hash'=>hash('sha256',$second['download_token'])]);
            $this->getJson($base.'distribution/downloads?license_id='.$license)->assertOk()->assertJsonPath('total',2)->assertJsonMissingPath('data.0.token_hash')->assertJsonMissingPath('data.0.manifest');
            $this->withToken($first['download_token'])->postJson('/api/v1/distribution/download')->assertForbidden();
            $download=$this->withToken($second['download_token'])->postJson('/api/v1/distribution/download')->assertOk();$tar=$download->streamedContent();$this->assertSame($zip,substr($tar,512,strlen($zip)));
            $this->postJson('/api/v1/distribution/download')->assertForbidden();
            $this->withoutHeader('Authorization');app('auth')->forgetGuards();
            $activate=function(array $issued,?string $distribution){$pair=sodium_crypto_sign_keypair();$pub=LeaseSigner::base64url(sodium_crypto_sign_publickey($pair));$client=(string)Str::uuid();$nonce=(string)Str::uuid();$ts=time();$key=$issued['activation_key'];$message=DistributionProof::activation(InstallationProof::activationMessage($key,'dist_demo','local',$client,$pub,$ts,$nonce),$distribution);$data=['activation_key'=>$key,'product'=>'dist_demo','deployment'=>'local','client_id'=>$client,'public_key'=>$pub,'timestamp'=>$ts,'nonce'=>$nonce,'signature'=>LeaseSigner::base64url(sodium_crypto_sign_detached($message,sodium_crypto_sign_secretkey($pair)))];if($distribution)$data['distribution_id']=$distribution;return $this->postJson('/api/v1/licensing/activate',$data);};
            $activate($a,null)->assertForbidden();$activate($b,$second['id'])->assertForbidden();$activate($a,$first['id'])->assertForbidden();
            $installation=$activate($a,$second['id'])->assertCreated()->json('installation_id');
            $login();$this->postJson($base.'installations/'.$installation.'/transfer',['password'=>$password,'reason'=>'Reemplazo de servidor'])->assertOk()->assertJsonPath('license_id',$license)->assertJsonStructure(['activation_key','slot_available_at']);
            $this->assertDatabaseHas('licensing.installations',['id'=>$installation,'status'=>'revoked','distribution_id'=>$second['id']]);
            $this->postJson($base.'distribution/releases/'.$release.'/withdraw',['password'=>$password])->assertNoContent();
            $this->postJson($issue,['password'=>$password,'license_id'=>$license])->assertConflict();
        } finally {if($release&&is_file(PrivateBundle::path($release)))unlink(PrivateBundle::path($release));unlink($keyPath);}
    }
}
