<?php

namespace App\Console\Commands;

use App\Services\AlmacenRespaldos;
use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RestaurarRespaldo extends Command
{
    protected $signature = 'respaldo:restaurar
        {archivo? : Ruta del respaldo .json.gz, o su nombre si está en el disco externo}
        {--listar : Muestra los respaldos disponibles y termina}
        {--solo-verificar : Comprueba el archivo sin tocar la base}
        {--sin-respaldo-previo : No respalda el estado actual antes de restaurar}
        {--force : No pide confirmación}';

    protected $description = 'Reemplaza los datos de la base por los de un respaldo verificado';

    public function handle(RespaldoService $respaldos, AlmacenRespaldos $almacen): int
    {
        if ($this->option('listar') || !$this->argument('archivo')) {
            $this->table(['Respaldos disponibles'], array_map(fn ($nombre) => [$nombre], $almacen->listar()));

            return self::SUCCESS;
        }

        $archivo = (string) $this->argument('archivo');

        try {
            if (!is_file($archivo)) {
                $archivo = $almacen->obtener($archivo);
            }
            $verificado = $respaldos->verificar($archivo);
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Creado', $verificado['cabecera']['creado']);
        $this->components->twoColumnDetail('Migraciones', (string) count($verificado['cabecera']['migraciones']));
        $this->table(['Tabla', 'Filas'], collect($verificado['tablas'])
            ->map(fn ($datos, $tabla) => [$tabla, $datos['filas']])->values()->all());
        $this->components->info('El respaldo está completo y su huella es correcta.');

        if ($this->option('solo-verificar')) {
            return self::SUCCESS;
        }

        $conexion = DB::connection();
        $base = $conexion->getDatabaseName();
        if (!$this->option('force') && !$this->confirm("Se reemplazarán TODOS los datos de la base «{$base}». ¿Continuar?")) {
            $this->components->warn('Restauración cancelada.');

            return self::FAILURE;
        }

        $tieneDatos = ($respaldos->migracionesAplicadas($conexion) ?? []) !== [];
        if ($tieneDatos && !$this->option('sin-respaldo-previo')) {
            $previo = CrearRespaldo::rutaNueva('previo-restauracion');
            $respaldos->crear($conexion, $previo);
            $this->components->info('Estado actual respaldado en '.$almacen->publicar($previo));
        }

        try {
            $respaldos->restaurar($archivo, $conexion);
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Datos restaurados y comprobados contra la huella del respaldo. Las sesiones abiertas se cerraron.');

        return self::SUCCESS;
    }
}
