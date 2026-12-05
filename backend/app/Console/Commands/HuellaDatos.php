<?php

namespace App\Console\Commands;

use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HuellaDatos extends Command
{
    protected $signature = 'respaldo:huella
        {--guardar= : Guarda la huella en este archivo JSON}
        {--comparar= : Compara la base con una huella guardada antes}';

    protected $description = 'Calcula filas y huella de cada tabla para comprobar que un redespliegue conserva los datos y adjuntos';

    public function handle(RespaldoService $respaldos): int
    {
        $actual = $respaldos->huella(DB::connection());

        if ($ruta = $this->option('guardar')) {
            if (!is_dir(dirname($ruta))) {
                mkdir(dirname($ruta), 0750, true);
            }
            file_put_contents($ruta, json_encode([
                'creado' => now()->toIso8601String(),
                'tablas' => $actual,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->components->info("Huella guardada en {$ruta}");
        }

        if (!$ruta = $this->option('comparar')) {
            $this->table(['Tabla', 'Filas', 'SHA-256'], collect($actual)
                ->map(fn ($datos, $tabla) => [$tabla, $datos['filas'], substr($datos['sha256'], 0, 16).'…'])->values()->all());

            return self::SUCCESS;
        }

        $anterior = json_decode((string) @file_get_contents($ruta), true)['tablas'] ?? null;
        if (!is_array($anterior)) {
            $this->components->error("No se pudo leer la huella {$ruta}.");

            return self::FAILURE;
        }

        $filas = [];
        $cambios = 0;
        foreach (array_unique(array_merge(array_keys($anterior), array_keys($actual))) as $tabla) {
            $antes = $anterior[$tabla] ?? null;
            $ahora = $actual[$tabla] ?? null;
            $estado = match (true) {
                $antes === null => 'nueva',
                $ahora === null => 'ELIMINADA',
                $antes === $ahora => 'igual',
                // Una actualización agrega filas a migrations; las demás tablas deben quedar idénticas.
                $tabla === 'migrations' && $ahora['filas'] > $antes['filas'] => 'migraciones nuevas',
                default => 'CAMBIÓ',
            };
            if (in_array($estado, ['ELIMINADA', 'CAMBIÓ'], true)) {
                $cambios++;
            }
            $filas[] = [$tabla, $antes['filas'] ?? '—', $ahora['filas'] ?? '—', $estado];
        }
        $this->table(['Tabla', 'Filas antes', 'Filas ahora', 'Estado'], $filas);

        if ($cambios > 0) {
            $this->components->error("{$cambios} tabla(s) cambiaron o desaparecieron desde la huella guardada.");

            return self::FAILURE;
        }

        $this->components->info('Los datos y adjuntos se conservan igual que en la huella guardada.');

        return self::SUCCESS;
    }
}
