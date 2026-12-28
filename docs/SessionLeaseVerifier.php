<?php
/** Standalone example; use only together with a currently valid runtime lease. */
final class SessionLeaseVerifier
{
    public static function verify(string $token,string $controlPublicKey,array $expected): array {
        if (strlen($token)>16384 || count($p=explode('.',$token))!==3) throw new RuntimeException('Token inválido');
        $dec=static function(string $s): string { $v=base64_decode(strtr($s,'-_','+/'),true);if($v===false||rtrim(strtr(base64_encode($v),'+/','-_'),'=')!==$s)throw new RuntimeException('Base64url inválido');return $v;};
        $pk=$dec($controlPublicKey);$sig=$dec($p[2]);
        if(strlen($pk)!==32||strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,$p[0].'.'.$p[1],$pk))throw new RuntimeException('Firma inválida');
        $h=json_decode($dec($p[0]),true,512,JSON_THROW_ON_ERROR);$c=json_decode($dec($p[1]),true,512,JSON_THROW_ON_ERROR);
        if(($h['alg']??null)!=='EdDSA'||($h['typ']??null)!=='JWT'||($c['iss']??null)!=='runia-control'||($c['purpose']??null)!=='device_session')throw new RuntimeException('Tipo inválido');
        foreach(['aud','sub','installation_id','runtime_id','runtime_public_key','device_id','device_public_key','session_id','user_ref','deployment'] as $k) if(!is_string($expected[$k]??null)||($c[$k]??null)!==$expected[$k])throw new RuntimeException('Identidad inválida');
        $now=time();if(!is_int($c['iat']??null)||!is_int($c['nbf']??null)||!is_int($c['exp']??null)||$c['iat']>$now||$c['nbf']!==$c['iat']||$c['exp']<=$now||$c['exp']-$c['iat']>120)throw new RuntimeException('Sesión vencida o inválida');
        return $c;
    }
}
