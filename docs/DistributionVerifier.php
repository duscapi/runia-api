<?php
/** Independent verification of a signed distribution receipt and its ZIP. Do not trust keys supplied by the package. */
final class DistributionVerifier {
    private static function decode(string $s): string {
        if(!preg_match('/^[A-Za-z0-9_-]+$/D',$s))throw new RuntimeException('Base64url inválido');
        $raw=base64_decode(strtr($s,'-_','+/'),true);
        if($raw===false||rtrim(strtr(base64_encode($raw),'+/','-_'),'=')!==$s)throw new RuntimeException('Base64url inválido');return $raw;
    }
    public static function verify(string $token,string $trustedKey,string $package,string $product,?string $license=null): array {
        if(strlen($token)>16384||count($parts=explode('.',$token))!==3)throw new RuntimeException('Manifiesto inválido');
        [$h,$p,$s]=$parts;$key=self::decode($trustedKey);$sig=self::decode($s);
        if(strlen($key)!==32||strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,$h.'.'.$p,$key))throw new RuntimeException('Firma inválida');
        $header=json_decode(self::decode($h),true,512,JSON_THROW_ON_ERROR);$c=json_decode(self::decode($p),true,512,JSON_THROW_ON_ERROR);
        if(!is_array($c)||!is_array($header)||($header['alg']??null)!=='EdDSA'||($header['typ']??null)!=='JWT'||($c['iss']??null)!=='runia-control'||($c['purpose']??null)!=='distribution_manifest'||($c['aud']??null)!==$product||($c['deployment']??null)!=='local'||($license!==null&&($c['sub']??null)!==$license)||!is_int($c['iat']??null)||$c['iat']>time()+60||!is_int($c['size_bytes']??null)||$c['size_bytes']<1||$c['size_bytes']>104857600||!is_string($c['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$c['sha256'])||!is_string($c['version']??null))throw new RuntimeException('Manifiesto o destinatario inválido');
        foreach(['distribution_id','release_id','sub'] as $k)if(!is_string($c[$k]??null)||!preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D',$c[$k]))throw new RuntimeException('Identificador inválido');
        if(!is_file($package)||filesize($package)!==$c['size_bytes']||!hash_equals($c['sha256'],hash_file('sha256',$package)))throw new RuntimeException('Paquete modificado o incompleto');
        return $c;
    }
}
