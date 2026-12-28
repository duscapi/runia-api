<?php
namespace App\Console\Commands;
use App\Models\User;
use App\Services\{Totp,OwnerSecurity,Audit};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB,Crypt};
/** Local OS administrator is the recovery authority. No public enrolment/reset endpoint. */
final class RuniaMfa extends Command {
    protected $signature='runia:mfa {--reset : Replace existing authenticator and recovery codes}';
    protected $description='Enroll owner TOTP from a trusted interactive terminal';
    public function handle(): int {
        if(!$this->input->isInteractive()){$this->error('Requiere terminal interactiva.');return self::FAILURE;}
        $owner=User::where('is_owner',true)->sole();
        if(OwnerSecurity::mfa($owner->id)&&!$this->option('reset')){$this->error('2FA ya habilitado; usa --reset solo para recuperación o cambio de teléfono.');return self::FAILURE;}
        if(!$this->confirm('Configurar 2FA y cerrar todas las sesiones del propietario?'))return self::FAILURE;
        $secret=random_bytes(20);$this->line('Agrega una cuenta TOTP (SHA1, 6 dígitos, 30 segundos) en tu autenticador:');$this->line('Cuenta: '.$owner->email);$this->line('Secreto Base32: '.Totp::encode($secret));
        $code=(string)$this->secret('Código de 6 dígitos del autenticador');$step=Totp::match($secret,$code,time());
        if($step===null){$this->error('Código inválido; no se modificó nada.');return self::FAILURE;}
        $codes=[];for($n=0;$n<10;$n++)$codes[]=strtoupper(bin2hex(random_bytes(16)));
        DB::transaction(function()use($owner,$secret,$step,$codes){
            User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
            if(OwnerSecurity::mfa($owner->id)&&!$this->option('reset'))throw new \RuntimeException('2FA ya habilitado.');
            DB::table('security.owner_mfa')->updateOrInsert(['user_id'=>$owner->id],['secret_encrypted'=>Crypt::encryptString(base64_encode($secret)),'last_step'=>$step,'enabled_at'=>now()]);
            DB::table('security.owner_recovery_codes')->where('user_id',$owner->id)->delete();
            foreach($codes as $code)DB::table('security.owner_recovery_codes')->insert(['user_id'=>$owner->id,'code_hash'=>hash('sha256',$code)]);
            OwnerSecurity::revokeAll($owner->id);Audit::record('owner.mfa_enrolled',null,[],$owner->id);
        });
        $this->warn('Guarda fuera del servidor los 10 códigos de recuperación (una sola vez). No los compartas.');foreach($codes as $code)$this->line($code);return self::SUCCESS;
    }
}
