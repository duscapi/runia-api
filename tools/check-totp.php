<?php
require __DIR__.'/../app/Services/Totp.php';
use App\Services\Totp;
$n=0;function check($v){global $n;if(!$v){fwrite(STDERR,"FAIL test ".($n+1)."\n");exit(1);}$n++;}
$s='12345678901234567890';
foreach([59=>'94287082',1111111109=>'07081804',1111111111=>'14050471',1234567890=>'89005924',2000000000=>'69279037',20000000000=>'65353130'] as $t=>$v)check(Totp::code($s,intdiv($t,30),8)===$v);
foreach(['f'=>'MY','fo'=>'MZXQ','foo'=>'MZXW6','foob'=>'MZXW6YQ','fooba'=>'MZXW6YTB','foobar'=>'MZXW6YTBOI'] as $s1=>$s2)check(Totp::encode($s1)===$s2);
$step=12345678;$c=Totp::code($s,$step);check(Totp::match($s,$c,$step*30)===$step);check(Totp::match($s,$c,$step*30,$step)===null);check(Totp::match($s,$c,($step+1)*30)===$step);check(Totp::match($s,$c,($step+2)*30)===null);check(Totp::match($s,'abc',$step*30)===null);echo "$n pruebas TOTP aprobadas\n";
