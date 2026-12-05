<?php

namespace App\Console\Commands;

use App\Services\AlmacenRespaldos;
use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CrearRespaldo extends Command
{
    protected $signature = 'respaldo:crear
        {--ruta= : Archivo de destino (.json.gz). Por defecto, la carpeta de respaldos}
        {--prefijo=respaldo : Prefijo del nombre del archivo}
        {--conservar= : Respaldos automáticos que se conservan (por defecto config respaldo.conservar)}';

    protected $description = 'Respalda todos los datos de la base, incluidos los adjuntos, y sube una copia al disco externo';

    public function handle(RespaldoService $respaldos, AlmacenRespaldos $almacen): int
    {
        $ruta = $this->option('ruta') ?: self::rutaNueva((string) $this->option('prefijo'));
        $resultado = $respaldos->crear(DB::connection(), $ruta);

        $this->table(['Tabla', 'Filas'], collect($resultado['tablas'])
            ->map(fn ($datos, $tabla) => [$tabla, $datos['filas']])->values()->all());
        $this->components->info("Respaldo creado: {$ruta} (".self::tamano($ruta).')');

        $copia = $almacen->publicar($ruta);
        if ($copia !== $ruta) {
            $this->components->info("Copia externa: {$copia}");
        }

        if (!$this->option('ruta') && $this->option('prefijo') === 'respaldo') {
            foreach ($almacen->rotar((int) ($this->option('conservar') ?? config('respaldo.conservar'))) as $antiguo) {
                $this->line("Respaldo antiguo eliminado: {$antiguo}");
            }
        }

        return self::SUCCESS;
    }

    public static function rutaNueva(string $prefijo): string
    {
        return rtrim(config('respaldo.directorio'), '/\\').DIRECTORY_SEPARATOR
            .$prefijo.'-'.now()->format('Ymd-His').'.json.gz';
    }

    public static function tamano(string $ruta): string
    {
        $bytes = filesize($ruta) ?: 0;

        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : round($bytes / 1024, 1).' KB';
    }
}
