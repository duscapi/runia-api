<?php
namespace App\Console\Commands;
use App\Services\LeaseSigner;
use Illuminate\Console\Command;
/** Two-phase, explicitly coordinated with clients. Keeps old public key, never an extra old secret. */
final class RuniaSigningRotate extends Command {
    protected $signature='runia:signing-rotate {action : stage or activate}';
    protected $description='Stage a new signing key and activate only after SDK trust rollout';
    private function writeNew(string $path,string $value): void {
        $old=umask(0077);$f=@fopen($path,'xb');umask($old);
        if(!$f)throw new \RuntimeException('No se pudo crear archivo exclusivo.');
        try{if(fwrite($f,$value)!==strlen($value)||!fflush($f))throw new \RuntimeException('Escritura incompleta.');if(function_exists('fsync'))fsync($f);}finally{fclose($f);}
        if(!chmod($path,0600))throw new \RuntimeException('Permisos inseguros.');
    }
    public function handle(LeaseSigner $signer): int {
        $path=(string)config('runia.signing_key_path');$next=$path.'.next';$action=$this->argument('action');
        $old=$signer->publicKey();
        if(is_link($path)||is_link($next)||!is_file($path)||(fileperms($path)&0077)!==0){$this->error('Ruta de firma insegura.');return self::FAILURE;}
        if($action==='stage'){
            if(!file_exists($next))$this->writeNew($next,base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())).PHP_EOL);
        }elseif($action!=='activate'){$this->error('Usa stage o activate.');return self::FAILURE;}
        $raw=is_file($next)?base64_decode(trim(file_get_contents($next)),true):false;
        if($raw===false||strlen($raw)!==SODIUM_CRYPTO_SIGN_SECRETKEYBYTES||(fileperms($next)&0077)!==0){$this->error('Clave preparada inválida.');return self::FAILURE;}
        $new=LeaseSigner::base64url(sodium_crypto_sign_publickey_from_secretkey($raw));
        $this->info('Pública actual: '.$old);$this->info('Pública nueva: '.$new);
        if($action==='stage'){$this->warn('Distribuye ambas claves públicas por canal confiable y verifica el SDK/instalador antes de activar.');return self::SUCCESS;}
        if(!app()->isDownForMaintenance()||!$this->input->isInteractive()||$this->ask('Confirma que TODOS los verificadores confían en ambas claves. Escribe ROTAR')!=='ROTAR')return self::FAILURE;
        $archive=$path.'.public-'.$old;
        if(!file_exists($archive))$this->writeNew($archive,$old.PHP_EOL);
        if(!rename($next,$path)){$this->error('No se activó la clave nueva.');return self::FAILURE;}
        $this->info('Nueva clave activa. Reinicia los procesos PHP antes de reabrir el servicio.');return self::SUCCESS;
    }
}
