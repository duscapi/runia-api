<?php
namespace App\Console\Commands;
use App\Services\{Audit,OwnerSecurity};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Crypt};
/** Re-encrypt persistent secrets using the current APP_KEY after configuring APP_PREVIOUS_KEYS. */
final class RuniaReencrypt extends Command {
    protected $signature='runia:reencrypt';
    protected $description='Re-encrypt stored activation keys and TOTP secrets; invalidate owner sessions';
    public function handle(): int {
        if(!app()->isDownForMaintenance()||!config('app.previous_keys')){$this->error('Requiere modo mantenimiento y APP_PREVIOUS_KEYS.');return self::FAILURE;}
        try {
            $counts=DB::transaction(function(){
                // Stop PHP-FPM/other workers too: maintenance alone does not stop in-flight requests.
                DB::statement('LOCK TABLE public.users, licensing.licenses, security.owner_mfa IN SHARE ROW EXCLUSIVE MODE');
                $n=0;$m=0;
                foreach(DB::table('licensing.licenses')->whereNotNull('activation_key_encrypted')->orderBy('id')->cursor() as $row){
                    $plain=Crypt::decryptString($row->activation_key_encrypted);
                    if(!hash_equals($row->key_hash,hash('sha256',$plain)))throw new \RuntimeException('Invalid stored key');
                    DB::table('licensing.licenses')->where('id',$row->id)->update(['activation_key_encrypted'=>Crypt::encryptString($plain)]);$n++;
                }
                foreach(DB::table('security.owner_mfa')->get() as $row){
                    $plain=Crypt::decryptString($row->secret_encrypted);
                    $raw=base64_decode($plain,true);if($raw===false||strlen($raw)!==20)throw new \RuntimeException('Invalid stored MFA secret');
                    DB::table('security.owner_mfa')->where('user_id',$row->user_id)->update(['secret_encrypted'=>Crypt::encryptString($plain)]);$m++;
                }
                foreach(DB::table('public.users')->where('is_owner',true)->pluck('id') as $id)OwnerSecurity::revokeAll($id);
                Audit::record('security.encryption_rotated',null,['licenses'=>$n,'mfa'=>$m]);return [$n,$m];
            });
        } catch(\Throwable){$this->error('No se completó la rotación; transacción revertida. Conserva ambas claves.');return self::FAILURE;}
        $this->info("Re-cifrados: {$counts[0]} licencias, {$counts[1]} autenticadores. Sesiones revocadas.");
        $this->warn('Retira APP_PREVIOUS_KEYS de la configuración activa, conserva la copia cifrada histórica y comprueba el cifrado antes de levantar el servicio.');return self::SUCCESS;
    }
}
