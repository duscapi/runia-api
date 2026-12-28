<?php
namespace App\Services;

/** Versioned, deterministic signing format. No private key ever reaches Control. */
final class InstallationProof
{
    public static function message(string $product, string $deployment, string $clientId, string $installationId, int $timestamp, string $nonce): string
    {
        return implode("\n", ['runia-installation-v1', 'POST', '/api/v1/licensing/validate', $product, $deployment, strtolower($clientId), strtolower($installationId), (string) $timestamp, strtolower($nonce)]);
    }
    /** Activation proof binds the key, product, mode, client and freshness to the private key. */
    public static function activationMessage(string $activationKey, string $product, string $deployment, string $clientId, string $publicKey, int $timestamp, string $nonce): string
    {
        return implode("\n", ['runia-activation-v1', 'POST', '/api/v1/licensing/activate', hash('sha256', $activationKey), $product, $deployment, strtolower($clientId), $publicKey, (string) $timestamp, strtolower($nonce)]);
    }
    public static function decode(string $value, int $bytes): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) return null;
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded !== false && strlen($decoded) === $bytes && LeaseSigner::base64url($decoded) === $value ? $decoded : null;
    }
    public static function verify(string $key, string $signature, string $message): bool
    {
        $public = self::decode($key, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $sig = self::decode($signature, SODIUM_CRYPTO_SIGN_BYTES);
        return $public !== null && $sig !== null && sodium_crypto_sign_verify_detached($sig, $message, $public);
    }
}
