<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{OwnerSecurity,Totp};
use Illuminate\Foundation\Testing\{RefreshDatabase,RefreshDatabaseState};
use Illuminate\Support\Facades\{DB,Crypt,Auth};
use Tests\TestCase;
final class OwnerSecurityTest extends TestCase {
 use RefreshDatabase;
 protected function beforeRefreshingDatabase(): void {
  if(!app()->environment('testing')||DB::connection()->getDatabaseName()!=='runia_control_test'||DB::selectOne('select current_database() as name')->name!=='runia_control_test')throw new \RuntimeException('Isolated DB required.');
  if(!RefreshDatabaseState::$migrated)DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
 }
 public function test_mfa_replay_recovery_and_session_revocation(): void {
  $owner=User::factory()->create(['email'=>'mfa@example.test','password'=>'secure-test-password']);$owner->is_owner=true;$owner->save();
  $secret=random_bytes(20);$recovery=strtoupper(bin2hex(random_bytes(16)));
  DB::table('security.owner_mfa')->insert(['user_id'=>$owner->id,'secret_encrypted'=>Crypt::encryptString(base64_encode($secret))]);
  DB::table('security.owner_recovery_codes')->insert(['user_id'=>$owner->id,'code_hash'=>hash('sha256',$recovery)]);
  $data=['email'=>$owner->email,'password'=>'secure-test-password'];$base='/api/v1/admin/';
  $this->postJson($base.'login',$data)->assertUnprocessable();$this->assertGuest('web');
  $code=Totp::code($secret,intdiv(time(),30));$this->postJson($base.'login',[...$data,'code'=>$code])->assertOk();
  $this->getJson($base.'security/sessions')->assertOk()->assertJsonPath('mfa_enabled',true)->assertJsonPath('remaining_codes',1);
  $this->postJson($base.'logout')->assertNoContent();
  $this->postJson($base.'login',[...$data,'code'=>$code])->assertUnprocessable();
  $this->postJson($base.'login',[...$data,'code'=>$recovery])->assertOk();
  $other=OwnerSecurity::register($owner->id,request());$this->postJson($base.'security/sessions/'.$other.'/revoke')->assertNoContent();$this->assertFalse(OwnerSecurity::active($owner->id,$other));
  $current=$this->getJson($base.'security/sessions')->assertOk()->assertJsonPath('remaining_codes',0)->json('current_session');
  OwnerSecurity::query($owner->id)->where('id',$current)->update(['revoked_at'=>now()]);
  $this->getJson($base.'me')->assertUnauthorized();
  $this->postJson($base.'login',[...$data,'code'=>$recovery])->assertUnprocessable();
 }
}
