<?php
require __DIR__.'/../docs/DistributionVerifier.php';
if($argc<4||$argc>5){fwrite(STDERR,"Uso: php tools/verify-package.php DIRECTORIO CLAVE_PUBLICA PRODUCTO [LICENSE_ID]\n");exit(2);}
try {
    $dir=rtrim($argv[1],'/');$path=$dir.'/runia-manifest.jwt';
    if(!is_file($path)||filesize($path)>16384)throw new RuntimeException('Manifiesto ausente o demasiado grande');
    $claims=DistributionVerifier::verify(trim(file_get_contents($path)),$argv[2],$dir.'/software.zip',$argv[3],$argv[4]??null);
    echo json_encode($claims,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),PHP_EOL,"OK: firma y SHA-256 correctos.\n";
}catch(Throwable $e){fwrite(STDERR,"ERROR: ".$e->getMessage().PHP_EOL);exit(1);}
