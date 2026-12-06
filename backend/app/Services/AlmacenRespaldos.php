<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Dónde viven los respaldos: la carpeta local y, si RESPALDO_DISCO está configurado, una copia
 * en un disco externo (bucket S3/R2). En Vercel el disco del contenedor es temporal, así que
 * allí el disco externo es la única copia duradera.
 */
class AlmacenRespaldos
{
    private const CARPETA = 'respaldos';

    public function externo(): ?Filesystem
    {
        $disco = config('respaldo.disco');

        return $disco ? Storage::disk($disco) : null;
    }

    /** Sube una copia del respaldo local al disco externo, si hay uno. Devuelve dónde quedó. */
    public function publicar(string $rutaLocal): string
    {
        $disco = $this->externo();
        if (!$disco) {
            return $rutaLocal;
        }

        $destino = self::CARPETA.'/'.basename($rutaLocal);
        if (method_exists($disco, 'path') && config('filesystems.disks.'.config('respaldo.disco').'.driver') === 'local'
            && realpath(dirname($disco->path($destino))) === realpath(dirname($rutaLocal))) {
            // El disco "externo" es la misma carpeta local: copiarlo sobre sí mismo lo vaciaría.
            return $rutaLocal;
        }
        $flujo = fopen($rutaLocal, 'rb');
        try {
            if (!$disco->writeStream($destino, $flujo)) {
                throw new RuntimeException("No se pudo subir el respaldo a {$destino}.");
            }
        } finally {
            if (is_resource($flujo)) {
                fclose($flujo);
            }
        }

        if ($disco->size($destino) !== filesize($rutaLocal)) {
            throw new RuntimeException("La copia de {$destino} en el disco externo quedó incompleta.");
        }

        return config('respaldo.disco').':'.$destino;
    }

    /**
     * Respaldos con el prefijo, del más reciente al más antiguo, en el disco externo si hay uno.
     *
     * @return list<string>
     */
    public function listar(string $prefijo = ''): array
    {
        if ($disco = $this->externo()) {
            $nombres = array_map('basename', $disco->files(self::CARPETA));
        } else {
            $nombres = array_map('basename', glob($this->directorio().DIRECTORY_SEPARATOR.'*.json.gz') ?: []);
        }

        $nombres = array_values(array_filter($nombres,
            fn (string $nombre) => str_ends_with($nombre, '.json.gz') && ($prefijo === '' || str_starts_with($nombre, $prefijo.'-'))));
        rsort($nombres);

        return $nombres;
    }

    /** Elimina los respaldos automáticos más antiguos y devuelve los nombres borrados. */
    public function rotar(int $conservar, string $prefijo = 'respaldo'): array
    {
        if ($conservar < 1) {
            return [];
        }

        $sobrantes = array_slice($this->listar($prefijo), $conservar);
        foreach ($sobrantes as $nombre) {
            if ($disco = $this->externo()) {
                $disco->delete(self::CARPETA.'/'.$nombre);
            }
            $local = $this->directorio().DIRECTORY_SEPARATOR.$nombre;
            if (is_file($local)) {
                unlink($local);
            }
        }

        return $sobrantes;
    }

    /** Fecha (timestamp) del respaldo automático (respaldo-*) más reciente, o null si no hay ninguno. */
    public function ultimo(): ?int
    {
        // Los nombres llevan la fecha (prefijo-AAAAMMDD-HHMMSS), así que dentro de un prefijo
        // el orden alfabético es cronológico.
        $nombre = $this->listar('respaldo')[0] ?? null;
        if ($nombre === null) {
            return null;
        }

        return ($disco = $this->externo())
            ? $disco->lastModified(self::CARPETA.'/'.$nombre)
            : filemtime($this->directorio().DIRECTORY_SEPARATOR.$nombre);
    }

    /** Ruta local de un respaldo: lo descarga del disco externo si no está en la carpeta local. */
    public function obtener(string $nombre): string
    {
        $nombre = basename($nombre);
        $local = $this->directorio().DIRECTORY_SEPARATOR.$nombre;
        if (is_file($local)) {
            return $local;
        }

        $disco = $this->externo();
        if (!$disco || !$disco->exists(self::CARPETA.'/'.$nombre)) {
            throw new RuntimeException("No se encontró el respaldo {$nombre}.");
        }

        if (!is_dir($this->directorio())) {
            mkdir($this->directorio(), 0750, true);
        }
        $flujo = $disco->readStream(self::CARPETA.'/'.$nombre);
        $salida = fopen($local.'.parcial', 'wb');
        stream_copy_to_stream($flujo, $salida);
        fclose($salida);
        fclose($flujo);
        rename($local.'.parcial', $local);

        return $local;
    }

    private function directorio(): string
    {
        return rtrim(config('respaldo.directorio'), '/\\');
    }
}
