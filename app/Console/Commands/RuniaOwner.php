<?php
namespace App\Console\Commands;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
class RuniaOwner extends Command
{
    protected $signature = 'runia:owner {email} {--reset : Reset password of the existing owner}';
    protected $description = 'Create the only owner or explicitly reset their password';
    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        $password = $this->secret('Contraseña (mínimo 14 caracteres)');
        $confirmation = $this->secret('Repetir contraseña');
        $validator = Validator::make(compact('email','password'), ['email'=>'required|email|max:254','password'=>'required|string|min:14|max:72']);
        if ($validator->fails() || $password !== $confirmation || strlen((string) $password)>72) {
            $this->error('Correo o contraseña inválidos, o las contraseñas no coinciden.'); return self::FAILURE;
        }
        return DB::transaction(function () use ($email,$password) {
            DB::statement('LOCK TABLE public.users IN SHARE ROW EXCLUSIVE MODE');
            $owner = User::where('is_owner',true)->lockForUpdate()->first();
            if ($owner) {
                if (!$this->option('reset') || $owner->email !== $email) {
                    $this->error('Ya existe un propietario. Usa --reset con su correo para recuperar el acceso.'); return self::FAILURE;
                }
                $owner->password = Hash::make($password);
                $owner->remember_token = null;
                $owner->save(); $owner->tokens()->delete();
                \App\Services\OwnerSecurity::revokeAll($owner->id);
                \App\Services\Audit::record('owner.password_reset',null,[],$owner->id);
            } else {
                if (User::where('email',$email)->exists()) { $this->error('Correo ocupado por una cuenta no propietaria.'); return self::FAILURE; }
                $owner = new User(['name'=>'Runia Owner','email'=>$email,'password'=>Hash::make($password)]);
                $owner->is_owner = true; $owner->save();
            }
            $this->info('Propietario configurado.'); return self::SUCCESS;
        });
    }
}
