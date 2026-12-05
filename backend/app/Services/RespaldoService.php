<?php

namespace App\Services;

use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migrator;
use JsonException;
use RuntimeException;

/**
 * Respaldo y restauración de la base a través de la conexión de Laravel.
 *
 * No depende de mysqldump, así que funciona en hostings sin acceso a la consola de MySQL.
 * El archivo es JSON por líneas comprimido con gzip:
 *   1.ª línea: cabecera (formato, fecha, driver, migraciones aplicadas y orden de tablas)
 *   líneas intermedias: {"t": tabla, "f": fila}
 *   última línea: {"fin": {tabla: {filas, sha256}}}
 * La huella final permite detectar un archivo truncado o alterado antes de tocar la base.
 *
 * Los adjuntos de productos se guardan en la tabla archivos_producto, así que viajan en el
 * mismo respaldo que el resto de los datos.
 */
class RespaldoService
{
    public const FORMATO = 'libreria-independencia-respaldo';

    public const VERSION = 1;

    /** Estado temporal que no se respalda; se vacía al restaurar. */
    public const TABLAS_TEMPORALES = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];

    private const LOTE_LECTURA = 500;

    private const LOTE_INSERCION = 200;

    /** Tablas con filas pesadas (adjuntos de hasta ~2,8 MB en base64). */
    private const TABLAS_PESADAS = ['archivos_producto' => ['leer' => 10, 'insertar' => 1]];

    /**
     * Tablas con datos, ordenadas para que cada tabla aparezca después de las que referencia.
     *
     * @return list<string>
     */
    public function tablas(Connection $conexion): array
    {
        $esquema = $conexion->getSchemaBuilder();
        $tablas = array_values(array_filter(
            $this->tablasDeLaBase($conexion),
            fn (string $tabla) => !in_array($tabla, self::TABLAS_TEMPORALES, true) && !str_starts_with($tabla, 'sqlite_'),
        ));
        sort($tablas);

        $dependencias = [];
        foreach ($tablas as $tabla) {
            $dependencias[$tabla] = array_values(array_unique(array_filter(
                array_column($esquema->getForeignKeys($tabla), 'foreign_table'),
                fn (string $referida) => $referida !== $tabla && in_array($referida, $tablas, true),
            )));
        }

        $ordenadas = [];
        $visitando = [];
        $visitar = function (string $tabla) use (&$visitar, &$ordenadas, &$visitando, $dependencias): void {
            if (in_array($tabla, $ordenadas, true)) {
                return;
            }
            if (isset($visitando[$tabla])) {
                throw new RuntimeException("Referencia circular entre tablas en {$tabla}.");
            }
            $visitando[$tabla] = true;
            foreach ($dependencias[$tabla] as $referida) {
                $visitar($referida);
            }
            unset($visitando[$tabla]);
            $ordenadas[] = $tabla;
        };
        foreach ($tablas as $tabla) {
            $visitar($tabla);
        }

        return $ordenadas;
    }

    /**
     * Número de filas y huella SHA-256 de cada tabla con datos.
     *
     * @return array<string, array{filas: int, sha256: string}>
     */
    public function huella(Connection $conexion): array
    {
        $huella = [];
        foreach ($this->tablas($conexion) as $tabla) {
            $contexto = hash_init('sha256');
            $filas = 0;
            foreach ($this->filas($conexion, $tabla) as $fila) {
                hash_update($contexto, $this->lineaHuella($fila));
                $filas++;
            }
            $huella[$tabla] = ['filas' => $filas, 'sha256' => hash_final($contexto)];
        }

        return $huella;
    }

    /**
     * Escribe un respaldo completo y coherente de la conexión en $ruta.
     *
     * @return array{cabecera: array, tablas: array<string, array{filas: int, sha256: string}>}
     */
    public function crear(Connection $conexion, string $ruta): array
    {
        $directorio = dirname($ruta);
        if (!is_dir($directorio) && !mkdir($directorio, 0750, true) && !is_dir($directorio)) {
            throw new RuntimeException("No se pudo crear la carpeta {$directorio}.");
        }

        $temporal = $ruta.'.parcial';
        $gz = gzopen($temporal, 'wb6');
        if ($gz === false) {
            throw new RuntimeException("No se pudo escribir {$temporal}.");
        }

        try {
            // Una sola transacción da una vista coherente de todas las tablas (InnoDB / SQLite).
            $resultado = $conexion->transaction(function () use ($conexion, $gz) {
                $tablas = $this->tablas($conexion);
                $cabecera = [
                    'formato' => self::FORMATO,
                    'version' => self::VERSION,
                    'creado' => now()->toIso8601String(),
                    'driver' => $conexion->getDriverName(),
                    'aplicacion' => config('app.name'),
                    'migraciones' => $this->migracionesAplicadas($conexion) ?? [],
                    'tablas' => $tablas,
                ];
                $this->escribir($gz, $cabecera);

                $resumen = [];
                foreach ($tablas as $tabla) {
                    $contexto = hash_init('sha256');
                    $filas = 0;
                    foreach ($this->filas($conexion, $tabla) as $fila) {
                        $this->escribir($gz, ['t' => $tabla, 'f' => $fila]);
                        hash_update($contexto, $this->lineaHuella($fila));
                        $filas++;
                    }
                    $resumen[$tabla] = ['filas' => $filas, 'sha256' => hash_final($contexto)];
                }
                $this->escribir($gz, ['fin' => $resumen]);

                return ['cabecera' => $cabecera, 'tablas' => $resumen];
            });
        } catch (\Throwable $error) {
            gzclose($gz);
            @unlink($temporal);
            throw $error;
        }

        if (!gzclose($gz) || !rename($temporal, $ruta)) {
            @unlink($temporal);
            throw new RuntimeException("No se pudo completar el respaldo {$ruta}.");
        }
        @chmod($ruta, 0640);

        return $resultado;
    }

    /**
     * Lee el respaldo completo y comprueba su huella sin tocar ninguna base.
     *
     * @return array{cabecera: array, tablas: array<string, array{filas: int, sha256: string}>}
     */
    public function verificar(string $ruta): array
    {
        $cabecera = null;
        $fin = null;
        $contextos = [];
        $filas = [];

        foreach ($this->lineas($ruta) as $numero => $linea) {
            if ($fin !== null) {
                throw new RuntimeException("El respaldo tiene datos después del cierre (línea {$numero}).");
            }
            if ($cabecera === null) {
                if (($linea['formato'] ?? null) !== self::FORMATO) {
                    throw new RuntimeException('El archivo no es un respaldo de Librería Independencia.');
                }
                if (($linea['version'] ?? null) !== self::VERSION) {
                    throw new RuntimeException('El respaldo usa una versión de formato que esta aplicación no reconoce.');
                }
                $cabecera = $linea;
                foreach ($cabecera['tablas'] as $tabla) {
                    $contextos[$tabla] = hash_init('sha256');
                    $filas[$tabla] = 0;
                }

                continue;
            }
            if (array_key_exists('fin', $linea)) {
                $fin = $linea['fin'];

                continue;
            }
            $tabla = $linea['t'] ?? null;
            if (!isset($contextos[$tabla]) || !is_array($linea['f'] ?? null)) {
                throw new RuntimeException("Línea {$numero} del respaldo no válida.");
            }
            hash_update($contextos[$tabla], $this->lineaHuella($linea['f']));
            $filas[$tabla]++;
        }

        if ($cabecera === null || $fin === null) {
            throw new RuntimeException('El respaldo está incompleto: falta la cabecera o el cierre.');
        }

        $tablas = [];
        foreach ($contextos as $tabla => $contexto) {
            $tablas[$tabla] = ['filas' => $filas[$tabla], 'sha256' => hash_final($contexto)];
        }
        if ($tablas !== $fin) {
            throw new RuntimeException('El respaldo está dañado: su contenido no coincide con la huella registrada.');
        }

        return ['cabecera' => $cabecera, 'tablas' => $tablas];
    }

    /**
     * Reemplaza todos los datos de la conexión por los del respaldo.
     *
     * Si la base destino está vacía, primero crea el esquema con las mismas migraciones que tenía
     * la base respaldada. Si ya tiene esquema, sus migraciones deben coincidir con las del respaldo.
     * La carga ocurre en una transacción y se revierte si la huella final no coincide.
     *
     * @return array{cabecera: array, tablas: array<string, array{filas: int, sha256: string}>}
     */
    public function restaurar(string $ruta, Connection $conexion): array
    {
        $respaldo = $this->verificar($ruta);
        $cabecera = $respaldo['cabecera'];

        if ($cabecera['driver'] !== $conexion->getDriverName()) {
            throw new RuntimeException(
                "El respaldo es de {$cabecera['driver']} y la base destino usa {$conexion->getDriverName()}."
            );
        }

        $this->prepararEsquema($conexion, $cabecera['migraciones']);

        $tablas = $this->tablas($conexion);
        if (array_diff($cabecera['tablas'], $tablas) || array_diff($tablas, $cabecera['tablas'])) {
            throw new RuntimeException('Las tablas de la base destino no coinciden con las del respaldo.');
        }

        $esquema = $conexion->getSchemaBuilder();
        // En SQLite el PRAGMA no tiene efecto dentro de una transacción; el orden de tablas lo cubre.
        $esquema->disableForeignKeyConstraints();
        try {
            $conexion->transaction(function () use ($conexion, $ruta, $respaldo, $tablas, $esquema) {
                foreach (self::TABLAS_TEMPORALES as $temporal) {
                    if ($esquema->hasTable($temporal)) {
                        $conexion->table($temporal)->delete();
                    }
                }
                foreach (array_reverse($tablas) as $tabla) {
                    $conexion->table($tabla)->delete();
                }

                $pendientes = [];
                $vaciar = function (string $tabla) use ($conexion, &$pendientes): void {
                    if (!empty($pendientes[$tabla])) {
                        $conexion->table($tabla)->insert($pendientes[$tabla]);
                        $pendientes[$tabla] = [];
                    }
                };
                $primera = true;
                foreach ($this->lineas($ruta) as $linea) {
                    if ($primera || isset($linea['fin'])) {
                        $primera = false;

                        continue;
                    }
                    $tabla = $linea['t'];
                    $pendientes[$tabla][] = $linea['f'];
                    if (count($pendientes[$tabla]) >= (self::TABLAS_PESADAS[$tabla]['insertar'] ?? self::LOTE_INSERCION)) {
                        $vaciar($tabla);
                    }
                }
                // El archivo sigue el orden de dependencias; se vacía en ese mismo orden.
                foreach ($tablas as $tabla) {
                    $vaciar($tabla);
                }

                if ($this->huella($conexion) !== $respaldo['tablas']) {
                    throw new RuntimeException('Los datos cargados no coinciden con el respaldo; la restauración se revirtió.');
                }
            });
        } finally {
            $esquema->enableForeignKeyConstraints();
        }

        return $respaldo;
    }

    /**
     * Migraciones aplicadas en la conexión, o null si no existe la tabla de migraciones.
     *
     * @return list<string>|null
     */
    public function migracionesAplicadas(Connection $conexion): ?array
    {
        $tabla = $this->tablaMigraciones();
        if (!$conexion->getSchemaBuilder()->hasTable($tabla)) {
            return null;
        }

        return $conexion->table($tabla)->orderBy('id')->pluck('migration')->all();
    }

    /** Ejecuta las migraciones pendientes del código actual sobre la conexión. */
    public function migrarPendientes(Connection $conexion): array
    {
        $migrator = $this->migrator();

        return $migrator->usingConnection($conexion->getName(), function () use ($migrator) {
            if (!$migrator->repositoryExists()) {
                $migrator->getRepository()->createRepository();
            }

            return $migrator->run($this->rutasMigraciones($migrator));
        });
    }

    /**
     * Migraciones del código que aún no se aplicaron en la conexión.
     *
     * @return list<string>
     */
    public function migracionesPendientes(Connection $conexion): array
    {
        $migrator = $this->migrator();
        $aplicadas = $this->migracionesAplicadas($conexion) ?? [];

        return array_values(array_diff(
            array_keys($migrator->getMigrationFiles($this->rutasMigraciones($migrator))),
            $aplicadas,
        ));
    }

    /** Elimina todas las tablas de la conexión. Solo para la base de ensayo. */
    public function vaciarBase(Connection $conexion): void
    {
        $conexion->getSchemaBuilder()->dropAllTables();
    }

    private function prepararEsquema(Connection $conexion, array $migraciones): void
    {
        $aplicadas = $this->migracionesAplicadas($conexion);

        if ($aplicadas === null || $aplicadas === []) {
            $otras = array_diff($this->tablasDeLaBase($conexion), [$this->tablaMigraciones()]);
            if ($otras !== []) {
                throw new RuntimeException('La base destino tiene tablas pero no historial de migraciones. Restaura sobre una base vacía.');
            }
            $this->ejecutarMigraciones($conexion, $migraciones);

            return;
        }

        $faltan = array_diff($migraciones, $aplicadas);
        $sobran = array_diff($aplicadas, $migraciones);
        if ($faltan || $sobran) {
            throw new RuntimeException(
                'La base destino tiene otra versión del esquema que el respaldo. '
                .'Restaura sobre una base vacía o sobre una con las mismas migraciones.'
                .($faltan ? ' Faltan: '.implode(', ', $faltan).'.' : '')
                .($sobran ? ' Sobran: '.implode(', ', $sobran).'.' : '')
            );
        }
    }

    /** Crea el esquema de una base vacía aplicando solo las migraciones indicadas, en orden. */
    private function ejecutarMigraciones(Connection $conexion, array $migraciones): void
    {
        $migrator = $this->migrator();
        $migrator->usingConnection($conexion->getName(), function () use ($migrator, $migraciones) {
            if (!$migrator->repositoryExists()) {
                $migrator->getRepository()->createRepository();
            }
            $archivos = $migrator->getMigrationFiles($this->rutasMigraciones($migrator));
            $faltantes = array_diff($migraciones, array_keys($archivos));
            if ($faltantes) {
                throw new RuntimeException('El código no tiene estas migraciones del respaldo: '.implode(', ', $faltantes).'.');
            }
            $migrator->runPending(array_values(array_intersect_key($archivos, array_flip($migraciones))));
        });
    }

    /**
     * Tablas de la base de la conexión, y solo de ella. Sin esquema, Laravel lista las tablas de
     * todas las bases que el usuario MySQL puede ver (por ejemplo, producción y ensayo a la vez).
     *
     * @return list<string>
     */
    private function tablasDeLaBase(Connection $conexion): array
    {
        $esquema = $conexion->getSchemaBuilder();

        return $esquema->getTableListing($esquema->getCurrentSchemaListing(), schemaQualified: false);
    }

    /** @return Generator<int, array<string, mixed>> */
    private function filas(Connection $conexion, string $tabla): Generator
    {
        $clave = $this->clavePrimaria($conexion, $tabla);
        $lote = self::TABLAS_PESADAS[$tabla]['leer'] ?? self::LOTE_LECTURA;
        $consulta = $conexion->table($tabla);

        $cursor = count($clave) === 1
            ? $consulta->lazyById($lote, $clave[0])
            : (function () use ($consulta, $clave, $lote) {
                foreach ($clave as $columna) {
                    $consulta->orderBy($columna);
                }

                return $consulta->lazy($lote);
            })();

        foreach ($cursor as $fila) {
            yield (array) $fila;
        }
    }

    /** @return list<string> */
    private function clavePrimaria(Connection $conexion, string $tabla): array
    {
        $esquema = $conexion->getSchemaBuilder();
        foreach ($esquema->getIndexes($tabla) as $indice) {
            if ($indice['primary']) {
                return $indice['columns'];
            }
        }

        return $esquema->getColumnListing($tabla);
    }

    /** Texto canónico de una fila: los valores se comparan como texto para no depender del tipo PHP. */
    private function lineaHuella(array $fila): string
    {
        $normalizada = array_map(
            fn ($valor) => $valor === null ? null : (is_bool($valor) ? (string) (int) $valor : (string) $valor),
            $fila,
        );

        return json_encode($normalizada, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }

    /** @param resource $gz */
    private function escribir($gz, array $datos): void
    {
        $linea = json_encode($datos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)."\n";
        if (gzwrite($gz, $linea) !== strlen($linea)) {
            throw new RuntimeException('No se pudo escribir el respaldo. Revisa el espacio en disco.');
        }
    }

    /** @return Generator<int, array> */
    private function lineas(string $ruta): Generator
    {
        if (!is_file($ruta) || !is_readable($ruta)) {
            throw new RuntimeException("No se encontró el respaldo {$ruta}.");
        }
        $gz = gzopen($ruta, 'rb');
        if ($gz === false) {
            throw new RuntimeException("No se pudo abrir {$ruta}.");
        }

        try {
            $numero = 0;
            while (($linea = gzgets($gz)) !== false) {
                $numero++;
                if (trim($linea) === '') {
                    continue;
                }
                try {
                    yield $numero => json_decode($linea, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new RuntimeException("El respaldo está dañado en la línea {$numero}.");
                }
            }
        } finally {
            gzclose($gz);
        }
    }

    private function migrator(): Migrator
    {
        return app('migrator');
    }

    /** @return list<string> */
    private function rutasMigraciones(Migrator $migrator): array
    {
        return array_merge([database_path('migrations')], $migrator->paths());
    }

    private function tablaMigraciones(): string
    {
        $config = config('database.migrations');

        return is_array($config) ? ($config['table'] ?? 'migrations') : ($config ?: 'migrations');
    }
}
