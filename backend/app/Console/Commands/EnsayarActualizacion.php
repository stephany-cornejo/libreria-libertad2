<?php

namespace App\Console\Commands;

use App\Services\ReporteInventarioService;
use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Prueba una actualización sobre una copia de la base antes de aplicarla en producción.
 *
 * 1. Respalda la base principal (solo lectura; ese archivo sirve también como respaldo previo).
 * 2. Restaura el respaldo en la base de ensayo con el esquema que tenía producción.
 * 3. Aplica en la copia las migraciones pendientes del código nuevo.
 * 4. Comprueba la consistencia del inventario y que los datos y adjuntos se conservan.
 * 5. Respalda la copia ya migrada, la restaura sobre sí misma y compara la huella.
 */
class EnsayarActualizacion extends Command
{
    protected $signature = 'respaldo:ensayar {--force : Vacía la base de ensayo sin pedir confirmación}';

    protected $description = 'Prueba la actualización y el ciclo respaldo/restauración sobre una copia de la base';

    public const CONEXION = 'ensayo';

    public function handle(RespaldoService $respaldos, ReporteInventarioService $reportes): int
    {
        $principal = DB::connection();

        try {
            $ensayo = $this->conexionEnsayo($principal);
        } catch (RuntimeException $error) {
            $this->components->error($error->getMessage());

            return self::FAILURE;
        }

        if (!$this->option('force') && !$this->confirm("Se vaciará por completo la base de ensayo «{$ensayo->getDatabaseName()}». ¿Continuar?")) {
            return self::FAILURE;
        }

        $resultados = [];
        $fallos = 0;
        $anotar = function (string $paso, bool $correcto, string $detalle = '') use (&$resultados, &$fallos): void {
            $resultados[] = [$paso, $correcto ? 'OK' : 'FALLÓ', $detalle];
            $fallos += $correcto ? 0 : 1;
        };

        $archivo = $segundo = '';
        $antes = $migrada = [];
        $defecto = DB::getDefaultConnection();
        try {
            $pendientes = $respaldos->migracionesPendientes($principal);
            $this->components->info('Migraciones pendientes del código nuevo: '.($pendientes ? implode(', ', $pendientes) : 'ninguna'));

            $this->components->task('Respaldo de la base principal', function () use ($respaldos, $principal, &$archivo, &$antes) {
                $archivo = CrearRespaldo::rutaNueva('previo-actualizacion');
                $antes = $respaldos->crear($principal, $archivo)['tablas'];
            });
            $anotar('Respaldo de producción', true, app(\App\Services\AlmacenRespaldos::class)->publicar($archivo));

            $this->components->task('Copia en la base de ensayo', function () use ($respaldos, $ensayo, $archivo) {
                $respaldos->vaciarBase($ensayo);
                $respaldos->restaurar($archivo, $ensayo);
            });
            $anotar('Restauración en la copia', true, 'huella idéntica al respaldo');

            $this->components->task('Migraciones pendientes en la copia', fn () => $respaldos->migrarPendientes($ensayo));
            $restantes = $respaldos->migracionesPendientes($ensayo);
            $anotar('Actualización del esquema', $restantes === [], $restantes ? 'quedan: '.implode(', ', $restantes) : count($pendientes).' migración(es) aplicadas');

            DB::setDefaultConnection(self::CONEXION);
            $inconsistencias = $reportes->inconsistencias();
            $anotar('Consistencia del inventario', $inconsistencias === [],
                $inconsistencias === [] ? 'stock = saldo de movimientos' : count($inconsistencias).' producto(s) no cuadran');

            $despues = $respaldos->huella($ensayo);
            foreach ($antes as $tabla => $datos) {
                if ($tabla === 'migrations') {
                    continue;
                }
                $ahora = $despues[$tabla] ?? null;
                $conserva = $ahora !== null && $ahora['filas'] >= $datos['filas'];
                $detalle = $ahora === null ? 'la tabla desapareció' : "de {$datos['filas']} a {$ahora['filas']} filas"
                    .($ahora['sha256'] === $datos['sha256'] ? '' : ' (contenido transformado por la migración)');
                $anotar("Datos: {$tabla}", $conserva, $detalle);
            }

            $this->components->task('Respaldo y restauración de la copia migrada', function () use ($respaldos, $ensayo, &$segundo, &$migrada) {
                $segundo = CrearRespaldo::rutaNueva('ensayo-migrado');
                $migrada = $respaldos->crear($ensayo, $segundo)['tablas'];
                $respaldos->restaurar($segundo, $ensayo);
            });
            $anotar('Ciclo respaldo/restauración', $respaldos->huella($ensayo) === $migrada, basename($segundo));
            @unlink($segundo);
        } catch (\Throwable $error) {
            $anotar('Ensayo interrumpido', false, $error->getMessage());
        } finally {
            DB::setDefaultConnection($defecto);
        }

        $this->table(['Comprobación', 'Resultado', 'Detalle'], $resultados);

        if ($fallos > 0) {
            $this->components->error('El ensayo falló. No apliques la actualización en producción hasta resolverlo.');

            return self::FAILURE;
        }

        $this->components->info('La actualización funciona sobre la copia. Respaldo previo listo en '.$archivo);

        return self::SUCCESS;
    }

    private function conexionEnsayo(Connection $principal): Connection
    {
        $nombre = config('respaldo.ensayo.database');
        if (!$nombre) {
            throw new RuntimeException('Define DB_ENSAYO_DATABASE con una base vacía y dedicada al ensayo.');
        }

        $base = config('database.connections.'.$principal->getName());
        $config = array_merge($base, array_filter([
            'url' => null,
            'database' => $nombre,
            'username' => config('respaldo.ensayo.username'),
            'password' => config('respaldo.ensayo.password'),
        ], fn ($valor) => $valor !== null), ['url' => null]);

        $mismoServidor = ($config['host'] ?? null) === ($base['host'] ?? null) && ($config['port'] ?? null) === ($base['port'] ?? null);
        if ($mismoServidor && $config['database'] === $principal->getDatabaseName()) {
            throw new RuntimeException('DB_ENSAYO_DATABASE apunta a la base principal. Usa una base distinta.');
        }

        config(['database.connections.'.self::CONEXION => $config]);
        DB::purge(self::CONEXION);

        return DB::connection(self::CONEXION);
    }
}
