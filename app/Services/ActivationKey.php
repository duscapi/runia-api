<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
/** Activation keys: short for apps, so they fit in a message; long for servers. */
final class ActivationKey
{
    // Without 0/O, 1/I/L or U: easy to read aloud and copy by hand. 30^12 is about 59 bits.
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
    public static function forVersion(string $planVersionId): string
    {
        $prefix = DB::table('catalog.plan_versions as v')->join('catalog.plans as p', 'p.id', '=', 'v.plan_id')
            ->join('catalog.app_settings as a', 'a.product_id', '=', 'p.product_id')->where('v.id', $planVersionId)->value('a.key_prefix');
        return $prefix ? self::short($prefix) : 'runia_lic_'.bin2hex(random_bytes(32));
    }
    public static function short(string $prefix): string
    {
        $groups = [];
        for ($g = 0; $g < 3; $g++) {
            $text = '';
            for ($i = 0; $i < 4; $i++) $text .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            $groups[] = $text;
        }
        return $prefix.'-'.implode('-', $groups);
    }
    /** Accepts lower case, spaces or missing hyphens. Null when it cannot be a key of this product. */
    public static function normalize(string $typed, string $prefix): ?string
    {
        $clean = preg_replace('/[^A-Z0-9]/', '', strtoupper($typed)) ?? '';
        $body = strlen($clean) === strlen($prefix) + 12 && str_starts_with($clean, $prefix) ? substr($clean, strlen($prefix)) : $clean;
        return preg_match('/^['.self::ALPHABET.']{12}$/D', $body) ? $prefix.'-'.implode('-', str_split($body, 4)) : null;
    }
}
