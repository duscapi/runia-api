<?php
namespace App\Console\Commands;
use App\Services\LeaseSigner;
use Illuminate\Console\Command;
class RuniaKeys extends Command
{
    protected $signature = 'runia:keys';
    protected $description = 'Generate signing key once and print the public key';
    public function handle(LeaseSigner $signer): int
    {
        $path = config('runia.signing_key_path');
        if (!is_string($path) || $path === '' || is_link($path)) {
            $this->error('Ruta de firma insegura.'); return self::FAILURE;
        }
        $parent = realpath(dirname($path)); $public = realpath(public_path());
        if ($parent !== false && $public !== false && ($parent === $public || str_starts_with($parent, $public.DIRECTORY_SEPARATOR))) {
            $this->error('La clave no puede estar dentro de public/.'); return self::FAILURE;
        }
        if (!file_exists($path)) {
            if (!is_dir(dirname($path)) && !mkdir(dirname($path),0700,true)) return self::FAILURE;
            $parent = realpath(dirname($path));
            if ($parent === false || ($public !== false && ($parent === $public || str_starts_with($parent, $public.DIRECTORY_SEPARATOR)))) return self::FAILURE;
            $old = umask(0077); $file = @fopen($path,'x'); umask($old);
            if (!$file) { $this->error('No se pudo crear la clave.'); return self::FAILURE; }
            $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
            $data = base64_encode($secret).PHP_EOL;
            $written = fwrite($file,$data); fclose($file);
            if ($written !== strlen($data)) { @unlink($path); $this->error('Error escribiendo clave.'); return self::FAILURE; }
            if (!chmod($path,0600)) return self::FAILURE;
        }
        $this->info('Clave pública Ed25519 (base64url): '.$signer->publicKey());
        return self::SUCCESS;
    }
}
