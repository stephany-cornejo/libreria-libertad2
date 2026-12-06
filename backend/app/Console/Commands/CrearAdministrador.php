<?php

namespace App\Console\Commands;

use App\Models\Rol;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CrearAdministrador extends Command
{
    protected $signature = 'usuarios:crear-administrador
        {usuario : Nombre de usuario para iniciar sesión}
        {--nombre= : Nombre completo}
        {--email= : Correo (opcional)}';

    protected $description = 'Crea la primera cuenta Administrador en una instalación nueva';

    public function handle(): int
    {
        if (!$this->input->isInteractive()) {
            $this->components->error('Ejecútalo en una terminal interactiva: la contraseña se pide sin mostrarla ni guardarla en el historial.');

            return self::FAILURE;
        }

        $datos = [
            'usuario' => (string) $this->argument('usuario'),
            'name' => $this->option('nombre') ?: (string) $this->argument('usuario'),
            'email' => $this->option('email') ?: null,
            'password' => (string) $this->secret('Contraseña (mínimo 12 caracteres)'),
        ];

        $validador = Validator::make($datos, [
            'usuario' => ['required', 'string', 'max:50', 'unique:users,usuario'],
            'name' => ['required', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:191', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12'],
        ]);
        if ($validador->fails()) {
            foreach ($validador->errors()->all() as $mensaje) {
                $this->components->error($mensaje);
            }

            return self::FAILURE;
        }
        if ($this->secret('Repite la contraseña') !== $datos['password']) {
            $this->components->error('Las contraseñas no coinciden.');

            return self::FAILURE;
        }

        $this->callSilently('db:seed', ['--class' => RolesSeeder::class, '--force' => true]);

        User::create($datos + [
            'id_rol' => Rol::where('nombre', 'Administrador')->value('id'),
            'estado' => 'activo',
        ]);

        $this->components->info("Administrador «{$datos['usuario']}» creado.");

        return self::SUCCESS;
    }
}
