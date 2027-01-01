<?php
/** Ejemplo de verificador PHP independiente; integrar en el backend del producto. */
final class LeaseVerifier
{
    private static function decode(string $data): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D',$data)) throw new RuntimeException('Base64url inválido');
        $result=base64_decode(strtr($data,'-_','+/'),true);
        if ($result===false || rtrim(strtr(base64_encode($result), '+/', '-_'),'=')!==$data) throw new RuntimeException('Base64url inválido');
        return $result;
    }
    public static function verify(string $token,string $publicKey,string $product,string $licenseId,string $installationId,string $clientId,string $deployment,string $installationPublicKey,string $runtimeId,string $runtimePublicKey,string $hardwareDigest): array
    {
        if (strlen($token)>65536) throw new RuntimeException('Token excesivo');
        $parts=explode('.',$token);
        if (count($parts)!==3) throw new RuntimeException('Formato inválido');
        [$header,$payload,$signature]=$parts;
        $key=self::decode($publicKey); $sig=self::decode($signature);
        if (strlen($key)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($sig)!==SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($sig,$header.'.'.$payload,$key)) throw new RuntimeException('Firma inválida');
        $h=json_decode(self::decode($header),true,512,JSON_THROW_ON_ERROR);
        $raw=self::decode($payload);
        $c=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $object=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
        if (!is_object($object) || !is_object($object->entitlements??null)) throw new RuntimeException('Permisos inválidos');
        $now=time();
        if (!is_array($h)||!is_array($c)||($h['typ']??null)!=='JWT'||($h['alg']??null)!=='EdDSA'||($c['iss']??null)!=='runia-control'||($c['aud']??null)!==$product||($c['sub']??null)!==$licenseId||($c['installation_id']??null)!==$installationId||($c['client_id']??null)!==strtolower($clientId)||($c['deployment']??null)!==$deployment||($c['installation_public_key']??null)!==$installationPublicKey||($c['status']??null)!=='active'||($c['purpose']??null)!=='runtime'||($c['runtime_id']??null)!==strtolower($runtimeId)||($c['runtime_public_key']??null)!==$runtimePublicKey||!preg_match('/^[a-f0-9]{64}$/D',$hardwareDigest)||($c['hardware_digest']??null)!==$hardwareDigest||!is_int($c['exp']??null)||!is_int($c['nbf']??null)||!is_int($c['iat']??null)||$c['exp']<=$now||$c['nbf']>$now||$c['iat']>$now||$c['exp']<=$c['iat']||$c['nbf']!==$c['iat']||$c['exp']-$c['iat']>691200||!is_array($c['entitlements']??null)) throw new RuntimeException('Autorización inválida o vencida');
        foreach (['max_devices','max_sessions','max_sessions_per_user'] as $field) if (!is_int($c[$field]??null)||$c[$field]<1||$c[$field]>10000) throw new RuntimeException('Cupo inválido');
        if ($c['max_sessions_per_user']>$c['max_sessions']||$c['max_sessions']>$c['max_devices']) throw new RuntimeException('Cupos inconsistentes');
        foreach ($c['entitlements'] as $name=>$value) {
            if (!is_string($name)||!preg_match('/^[a-z][a-z0-9_]*$/D',$name)||(!is_bool($value)&&(!is_int($value)||$value<0||$value>1000000))) throw new RuntimeException('Permiso inválido');
        }
        return $c;
    }
}
