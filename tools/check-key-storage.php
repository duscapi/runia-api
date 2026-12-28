<?php
// Standalone security regressions. Uses throwaway keys, never the real key.
require __DIR__.'/../app/Services/LeaseSigner.php';
use App\Services\LeaseSigner;
function config($key) { return $GLOBALS['keyPath']; }
function public_path() { return $GLOBALS['publicDir']; }
function checkKey(bool $expected, string $label): void {
    clearstatcache(true);
    try { (new LeaseSigner())->publicKey(); $actual = true; }
    catch (RuntimeException) { $actual = false; }
    if ($actual !== $expected) throw new RuntimeException('FAIL: '.$label);
    echo 'PASS: '.$label.PHP_EOL;
}
$root = sys_get_temp_dir().'/runia-key-test-'.bin2hex(random_bytes(8));
mkdir($root,0700); $publicDir=$root.'/public'; mkdir($publicDir,0700);
$keyPath=$root.'/key'; $secret=base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
try {
    checkKey(false,'Missing key rejected');
    file_put_contents($keyPath,$secret); chmod($keyPath,0600); checkKey(true,'Private key accepted');
    chmod($keyPath,0644); checkKey(false,'World-readable key rejected'); chmod($keyPath,0600);
    chmod($keyPath,0640); checkKey(false,'Group-readable key rejected'); chmod($keyPath,0600);
    $keyPath=$publicDir.'/key'; file_put_contents($keyPath,$secret); chmod($keyPath,0600); checkKey(false,'Public directory rejected');
    $keyPath=$root.'/symlink'; symlink($root.'/key',$keyPath); checkKey(false,'Symbolic link rejected');
    $keyPath=$root.'/key'; file_put_contents($keyPath,'invalid'); checkKey(false,'Malformed key rejected');
    echo "7 key storage checks passed.\n";
} finally { foreach([$root.'/symlink',$publicDir.'/key',$root.'/key'] as $f) if (is_link($f)||is_file($f)) unlink($f); rmdir($publicDir); rmdir($root); }
