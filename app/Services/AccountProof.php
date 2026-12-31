<?php
namespace App\Services;
/** Canonical messages signed by the product for the customer's own account. */
final class AccountProof
{
    public static function signup(array $d): string {
        return implode("\n",['runia-signup-v1','POST','/api/v1/licensing/signup',$d['product'],$d['deployment'],strtolower($d['client_id']),$d['public_key'],hash('sha256',$d['name']),$d['tax_id'],hash('sha256',$d['email']),(string)(int)$d['timestamp'],strtolower($d['nonce'])]);
    }
    /** @param string $action plans or plan-request */
    public static function message(string $action,array $d): string {
        return implode("\n",['runia-account-v1','POST','/api/v1/licensing/'.$action,$d['product'],$d['deployment'],strtolower($d['client_id']),strtolower($d['installation_id']),strtolower($d['runtime_id']),$d['runtime_public_key'],strtolower($d['plan_version_id']??''),(string)(int)$d['timestamp'],strtolower($d['nonce'])]);
    }
}
