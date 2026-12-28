<?php
// Standalone protocol regression test; no Laravel, Composer, DB or network needed.
require __DIR__.'/../app/Services/LeaseSigner.php';
require __DIR__.'/../app/Services/InstallationProof.php';
require __DIR__.'/../docs/LeaseVerifier.php';
require __DIR__.'/../docs/SessionLeaseVerifier.php';
require __DIR__.'/../app/Services/DeviceProof.php';
use App\Services\LeaseSigner;
use App\Services\InstallationProof;
function config($key) { return $GLOBALS['test_config'][$key] ?? null; }
$count=0;
function check(string $name,bool $condition): void {
    if (!$condition) throw new RuntimeException("FAIL: $name");
    $GLOBALS['count']++; echo "PASS: $name\n";
}
function rejects(string $name, callable $fn): void {
    try { $fn(); } catch (RuntimeException|JsonException $e) { check($name,true); return; }
    check($name,false);
}
$file=tempnam(sys_get_temp_dir(),'runia-crypto-');
try {
    file_put_contents($file,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
    $GLOBALS['test_config']['runia.signing_key_path']=$file;
    $signer=new LeaseSigner();
    $pair=sodium_crypto_sign_keypair(); $secret=sodium_crypto_sign_secretkey($pair);
    $public=LeaseSigner::base64url(sodium_crypto_sign_publickey($pair));
    $product='restaurant'; $client='1c0dcaa1-531e-43f8-9aba-c1cdb20dfc50'; $installation='bb691935-fb05-46fd-a906-b0fc6c8fd006'; $license='76b6be00-8ccc-4d3e-82ee-c1ac8f0f1fc6'; $nonce='db70c84a-29e1-4359-a081-4ee945f9023b'; $time=time();
    $msg=InstallationProof::message($product,'local',$client,$installation,$time,$nonce);
    $sig=LeaseSigner::base64url(sodium_crypto_sign_detached($msg,$secret));
    check('installation signature',InstallationProof::verify($public,$sig,$msg));
    check('modified message',!InstallationProof::verify($public,$sig,$msg.'x'));
    check('wrong public key',!InstallationProof::verify($signer->publicKey(),$sig,$msg));
    check('invalid encoding',InstallationProof::decode($public.'=',32)===null);
    check('canonical message', $msg===implode("\n",['runia-installation-v1','POST','/api/v1/licensing/validate',$product,'local',$client,$installation,(string)$time,$nonce]));
    check('canonical UUID case', $msg===InstallationProof::message($product,'local',strtoupper($client),strtoupper($installation),$time,strtoupper($nonce)));
    $activationKey='runia_lic_'.str_repeat('a',64);
    $am=InstallationProof::activationMessage($activationKey,$product,'local',$client,$public,$time,$nonce);
    $as=LeaseSigner::base64url(sodium_crypto_sign_detached($am,$secret));
    check('activation proof',InstallationProof::verify($public,$as,$am));
    check('activation canonical message',$am===implode("\n",['runia-activation-v1','POST','/api/v1/licensing/activate',hash('sha256',$activationKey),$product,'local',$client,$public,(string)$time,$nonce]));
    check('activation key substitution rejected',!InstallationProof::verify($public,$as,InstallationProof::activationMessage($activationKey.'x',$product,'local',$client,$public,$time,$nonce)));
    check('activation mode substitution rejected',!InstallationProof::verify($public,$as,InstallationProof::activationMessage($activationKey,$product,'cloud',$client,$public,$time,$nonce)));
    check('activation nonce substitution rejected',!InstallationProof::verify($public,$as,InstallationProof::activationMessage($activationKey,$product,'local',$client,$public,$time,$client)));
    check('activation and validation separated',!InstallationProof::verify($public,$as,$msg));
    check('activation private key required',!InstallationProof::verify($signer->publicKey(),$as,$am));
    $runtime='31b32de0-0f86-4a20-8137-3b73098a2cf0';
    $claims=['purpose'=>'runtime','hardware_digest'=>str_repeat('a',64),'runtime_id'=>$runtime,'runtime_public_key'=>$public,'max_devices'=>5,'max_sessions'=>3,'max_sessions_per_user'=>1,'iss'=>'runia-control','aud'=>$product,'sub'=>$license,'installation_id'=>$installation,'client_id'=>$client,'installation_public_key'=>$public,'deployment'=>'local','status'=>'active','iat'=>$time,'nbf'=>$time,'exp'=>$time+300,'entitlements'=>['inventory'=>true,'branches'=>3]];
    $verify=fn($token,$key=null,$p=null,$d='local',$ip=null)=>LeaseVerifier::verify($token,$key??$signer->publicKey(),$p??$product,$license,$installation,$client,$d,$ip??$public,$runtime,$public,str_repeat('a',64));
    $lease=$signer->sign($claims);
    check('signed lease and entitlements',$verify($lease)['entitlements']['branches']===3);
    rejects('tampered lease',fn()=>$verify($lease.'x'));
    rejects('wrong signing key',fn()=>$verify($lease,$public));
    rejects('wrong product',fn()=>$verify($lease,null,'wrong'));
    rejects('wrong deployment',fn()=>$verify($lease,null,null,'cloud'));
    rejects('wrong installation key',fn()=>$verify($lease,null,null,'local',$signer->publicKey()));
    rejects('expired lease',fn()=>$verify($signer->sign([...$claims,'exp'=>$time-1])));
    rejects('future lease',fn()=>$verify($signer->sign([...$claims,'iat'=>$time+60,'nbf'=>$time+60])));
    rejects('excessive lifetime',fn()=>$verify($signer->sign([...$claims,'exp'=>$time+901])));
    rejects('invalid entitlement',fn()=>$verify($signer->sign([...$claims,'entitlements'=>['branches'=>-1]])));
    rejects('revoked lease',fn()=>$verify($signer->sign([...$claims,'status'=>'revoked'])));
    check('empty permissions allowed', $verify($signer->sign([...$claims,'entitlements'=>(object)[]]))['entitlements']===[]);
    rejects('entitlements must be object',fn()=>$verify($signer->sign([...$claims,'entitlements'=>[]])));
    rejects('activation lease cannot authorize runtime',fn()=>$verify($signer->sign([...$claims,'purpose'=>'activation'])));
    rejects('runtime identity mismatch',fn()=>$verify($signer->sign([...$claims,'runtime_id'=>$client])));
    rejects('inconsistent quota',fn()=>$verify($signer->sign([...$claims,'max_sessions'=>6])));
    $d=['product'=>$product,'deployment'=>'local','client_id'=>$client,'installation_id'=>$installation,'runtime_id'=>$runtime,'runtime_public_key'=>$public,'hardware_digest'=>str_repeat('a',64),'device_id'=>$client,'device_public_key'=>$public,'session_id'=>$nonce,'user_ref'=>'worker-1','timestamp'=>$time,'nonce'=>$nonce];
    $rm=\App\Services\DeviceProof::runtime($d); $rs=LeaseSigner::base64url(sodium_crypto_sign_detached($rm,$secret));
    check('runtime signature valid',InstallationProof::verify($public,$rs,$rm));
    check('runtime key substitution rejected',!InstallationProof::verify($public,$rs,\App\Services\DeviceProof::runtime([...$d,'runtime_public_key'=>$signer->publicKey()])));
    check('hardware digest substitution rejected',!InstallationProof::verify($public,$rs,\App\Services\DeviceProof::runtime([...$d,'hardware_digest'=>str_repeat('b',64)])));
    rejects('lease hardware mismatch',fn()=>$verify($signer->sign([...$claims,'hardware_digest'=>str_repeat('b',64)])));
    check('runtime substitution rejected',!InstallationProof::verify($public,$rs,\App\Services\DeviceProof::runtime([...$d,'runtime_id'=>$client])));
    $dm=\App\Services\DeviceProof::message('sessions/open',$d); $ds=LeaseSigner::base64url(sodium_crypto_sign_detached($dm,$secret));
    check('device signature valid',InstallationProof::verify($public,$ds,$dm));
    foreach(['device_id'=>$license,'session_id'=>$license,'user_ref'=>'worker-2','runtime_id'=>$client,'runtime_public_key'=>$signer->publicKey(),'device_public_key'=>$signer->publicKey(),'nonce'=>$license] as $k=>$v) check('device proof binds '.$k,!InstallationProof::verify($public,$ds,\App\Services\DeviceProof::message('sessions/open',[...$d,$k=>$v])));
    check('action substitution rejected',!InstallationProof::verify($public,$ds,\App\Services\DeviceProof::message('sessions/heartbeat',$d)));
    $sc=['aud'=>$product,'sub'=>$license,'installation_id'=>$installation,'runtime_id'=>$runtime,'runtime_public_key'=>$public,'device_id'=>$client,'device_public_key'=>$public,'session_id'=>$nonce,'user_ref'=>'worker-1','deployment'=>'local'];
    $sessionClaims=[...$sc,'iss'=>'runia-control','purpose'=>'device_session','iat'=>$time,'nbf'=>$time,'exp'=>$time+120];
    check('session lease verified',SessionLeaseVerifier::verify($signer->sign($sessionClaims),$signer->publicKey(),$sc)['session_id']===$nonce);
    rejects('session user mismatch',fn()=>SessionLeaseVerifier::verify($signer->sign([...$sessionClaims,'user_ref'=>'worker-2']),$signer->publicKey(),$sc));
    rejects('session lifetime too long',fn()=>SessionLeaseVerifier::verify($signer->sign([...$sessionClaims,'exp'=>$time+121]),$signer->publicKey(),$sc));
    rejects('runtime token not a session',fn()=>SessionLeaseVerifier::verify($lease,$signer->publicKey(),$sc));
    echo "$count checks passed.\n";
} finally { unlink($file); }
