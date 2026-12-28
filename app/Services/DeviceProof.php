<?php
namespace App\Services;
/** Both the installation and the device sign the same canonical message. */
final class DeviceProof
{
    public static function runtime(array $d): string {
        return implode("\n",['runia-runtime-v2.1','POST','/api/v1/licensing/validate',$d['product'],$d['deployment'],strtolower($d['client_id']),strtolower($d['installation_id']),strtolower($d['runtime_id']),$d['runtime_public_key'],$d['hardware_digest'],(string)(int)$d['timestamp'],strtolower($d['nonce'])]);
    }
    public static function message(string $action,array $d): string {
        return implode("\n",['runia-device-v2','POST','/api/v1/licensing/'.$action,$d['product'],$d['deployment'],strtolower($d['client_id']),strtolower($d['installation_id']),strtolower($d['runtime_id']),$d['runtime_public_key'],strtolower($d['device_id']),$d['device_public_key'],strtolower($d['session_id']??''),$d['user_ref']??'',hash('sha256',$d['label']??''),(string)(int)$d['timestamp'],strtolower($d['nonce'])]);
    }
}
