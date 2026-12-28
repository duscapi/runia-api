<?php
require __DIR__.'/../app/Services/LeaseSigner.php';
require __DIR__.'/../app/Services/DistributionProof.php';
require __DIR__.'/../app/Services/PrivateBundle.php';
require __DIR__.'/../docs/DistributionVerifier.php';
use App\Services\{LeaseSigner,DistributionProof,PrivateBundle};
function config($key){return $GLOBALS['keyPath'];}
function ok($name,$value){if(!$value)throw new RuntimeException('FAIL: '.$name);echo 'PASS: '.$name.PHP_EOL;$GLOBALS['count']++;}
function reject($name,$fn){try{$fn();}catch(RuntimeException|JsonException $e){ok($name,true);return;}ok($name,false);}
$count=0;$keyPath=tempnam(sys_get_temp_dir(),'runia-key-');$package=tempnam(sys_get_temp_dir(),'runia-pkg-');
try{
 file_put_contents($keyPath,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));$signer=new LeaseSigner();
 $bytes="PK\x03\x04".random_bytes(777);file_put_contents($package,$bytes);
 $id='11111111-1111-4111-8111-111111111111';$release='22222222-2222-4222-8222-222222222222';$license='33333333-3333-4333-8333-333333333333';
 $claims=['iss'=>'runia-control','purpose'=>'distribution_manifest','aud'=>'restaurant','sub'=>$license,'distribution_id'=>$id,'release_id'=>$release,'version'=>'1.0','deployment'=>'local','sha256'=>hash('sha256',$bytes),'size_bytes'=>strlen($bytes),'iat'=>time()];
 $jwt=$signer->sign($claims);$verify=fn($t,$p='restaurant',$l=null)=>DistributionVerifier::verify($t,$signer->publicKey(),$package,$p,$l??$license);
 ok('signed manifest verifies',$verify($jwt)['distribution_id']===$id);
 reject('tampered signature',fn()=>$verify($jwt.'A'));
 reject('other product',fn()=>$verify($jwt,'other'));
 reject('other license',fn()=>$verify($jwt,'restaurant',$id));
 reject('wrong purpose',fn()=>$verify($signer->sign([...$claims,'purpose'=>'runtime'])));
 reject('wrong hash',fn()=>$verify($signer->sign([...$claims,'sha256'=>str_repeat('0',64)])));
 reject('wrong size',fn()=>$verify($signer->sign([...$claims,'size_bytes'=>1])));
 ok('signed activation binds distribution',DistributionProof::activation('activation',$id)==="activation\nrunia-distribution-v1\n$id");
 ok('legacy activation unchanged',DistributionProof::activation('activation',null)==='activation');
 $f=fopen($package,'rb');ob_start();PrivateBundle::write($f,strlen($bytes),$jwt);$tar=ob_get_clean();fclose($f);
 ok('tar length correct',strlen($tar)===PrivateBundle::size(strlen($bytes),strlen($jwt)));
 ok('tar payload identical',substr($tar,512,strlen($bytes))===$bytes);
 $offset=512+strlen($bytes)+strlen(PrivateBundle::padding(strlen($bytes)));ok('tar manifest identical',substr($tar,$offset+512,strlen($jwt))===$jwt);
 ok('tar end correct',substr($tar,-1024)===str_repeat("\0",1024));
 if(isset($argv[1]))file_put_contents($argv[1],$tar);
 file_put_contents($package,str_repeat('X',strlen($bytes)));clearstatcache(true,$package);reject('modified package rejected',fn()=>$verify($jwt));
 echo "$count checks passed.\n";
}finally{unlink($keyPath);unlink($package);}
