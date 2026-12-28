<?php
namespace App\Services;
/** RFC 4226/6238: SHA-1, 6 digits, 30 seconds. Pure functions for test vectors. */
final class Totp {
    private const ALPHABET='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public static function encode(string $bytes): string {
        $buffer=0;$bits=0;$out='';
        foreach(unpack('C*',$bytes)?:[] as $byte){$buffer=($buffer<<8)|$byte;$bits+=8;while($bits>=5){$bits-=5;$out.=self::ALPHABET[($buffer>>$bits)&31];}$buffer&=(1<<$bits)-1;}
        if($bits)$out.=self::ALPHABET[($buffer<<(5-$bits))&31];return $out;
    }
    public static function code(string $secret,int $step,int $digits=6): string {
        if($step<0||!in_array($digits,[6,8],true))throw new \InvalidArgumentException('Invalid TOTP parameters.');
        $h=hash_hmac('sha1',pack('N2',intdiv($step,4294967296),$step%4294967296),$secret,true);
        $offset=ord($h[19])&15;$number=unpack('N',substr($h,$offset,4))[1]&0x7fffffff;
        return str_pad((string)($number%(10**$digits)),$digits,'0',STR_PAD_LEFT);
    }
    public static function match(string $secret,string $code,int $now,int $last=-1): ?int {
        if(!preg_match('/^[0-9]{6}$/D',$code))return null;
        $step=intdiv($now,30);
        foreach([$step,$step-1,$step+1] as $candidate)if($candidate>=0&&$candidate>$last&&hash_equals(self::code($secret,$candidate),$code))return $candidate;
        return null;
    }
}
