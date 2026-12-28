<?php
namespace App\Services;
use RuntimeException;
class LeaseSigner
{
    public static function base64url(string $data): string { return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); }
    public function secret(): string
    {
        $path = config('runia.signing_key_path');
        $real = is_string($path) && $path !== '' ? realpath($path) : false;
        $public = function_exists('public_path') ? realpath(public_path()) : false;
        $mode = $real === false ? false : fileperms($real);
        if ($real === false || $mode === false || is_link($path) || !is_file($real) || !is_readable($real)
            || ($mode & 0077) !== 0
            || ($public !== false && ($real === $public || str_starts_with($real, $public.DIRECTORY_SEPARATOR)))) {
            throw new RuntimeException('Signing key unavailable or unsafe. Check path and permissions.');
        }
        $contents = file_get_contents($real);
        $key = $contents === false ? false : base64_decode(trim($contents), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) throw new RuntimeException('Invalid signing key.');
        return $key;
    }
    public function publicKey(): string { return self::base64url(sodium_crypto_sign_publickey_from_secretkey($this->secret())); }
    public function sign(array $claims): string
    {
        $secret = $this->secret();
        $header = self::base64url(json_encode(['alg'=>'EdDSA','typ'=>'JWT'],JSON_THROW_ON_ERROR));
        $payload = self::base64url(json_encode($claims,JSON_THROW_ON_ERROR));
        return $header.'.'.$payload.'.'.self::base64url(sodium_crypto_sign_detached($header.'.'.$payload,$secret));
    }
}
