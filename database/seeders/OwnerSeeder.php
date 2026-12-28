<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class OwnerSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Runia Control requiere PostgreSQL.');
        }
        if (User::where('is_owner', true)->exists()) {
            $this->command?->info('Ya existe un propietario. No se modificará.');
            return;
        }

        // Las variables son opcionales y se leen únicamente desde este seeder CLI.
        // Se recomienda introducir la contraseña en la terminal, no en .env.
        $email = env('RUNIA_OWNER_EMAIL');
        $password = env('RUNIA_OWNER_PASSWORD');
        $interactive = $this->command !== null && !$this->command->option('no-interaction');
        if (!is_string($email) || trim($email) === '') {
            if (!$interactive) {
                throw new RuntimeException('Configura RUNIA_OWNER_EMAIL o ejecuta el seeder en modo interactivo.');
            }
            $email = $this->command->ask('Correo del propietario');
        }
        $email = strtolower(trim((string) $email));
        if (!is_string($password) || $password === '') {
            if (!$interactive) {
                throw new RuntimeException('Ejecuta el seeder en modo interactivo o proporciona RUNIA_OWNER_PASSWORD mediante un secreto de entorno.');
            }
            $password = $this->command->secret('Contraseña del propietario (mínimo 14 caracteres)');
            $confirmation = $this->command->secret('Repetir contraseña');
            if ($password !== $confirmation) {
                throw new RuntimeException('Las contraseñas no coinciden.');
            }
        }
        $validator = Validator::make(compact('email', 'password'), [
            'email' => 'required|email|max:254',
            'password' => 'required|string|min:14|max:72',
        ]);
        if ($validator->fails() || !is_string($password) || strlen($password) > 72) {
            throw new RuntimeException('Correo inválido o contraseña fuera del rango permitido (14 caracteres como mínimo, 72 bytes como máximo).');
        }

        DB::transaction(function () use ($email, $password) {
            DB::statement('LOCK TABLE public.users IN SHARE ROW EXCLUSIVE MODE');
            if (User::where('is_owner', true)->exists()) {
                $this->command?->info('Ya existe un propietario. No se modificará.');
                return;
            }
            if (User::where('email', $email)->exists()) {
                throw new RuntimeException('El correo pertenece a otra cuenta. No se elevarán sus privilegios.');
            }
            $owner = new User([
                'name' => 'Runia Owner',
                'email' => $email,
                'password' => Hash::make($password),
            ]);
            $owner->is_owner = true;
            $owner->save();
            $this->command?->info('Propietario creado correctamente.');
        });
    }
}
