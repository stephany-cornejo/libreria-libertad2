<?php

namespace App\Console\Commands;

use App\Services\ReporteInventarioService;
use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class VerificarDespliegue extends Command
{
    protected $signature = 'despliegue:verificar';

    protected $description = 'Revisa la configuración de producción en Vercel: URL, HTTPS, sesiones, MySQL, cron y respaldos externos';

    private array $filas = [];

    private int $errores = 0;

    public function handle(RespaldoService $respaldos, ReporteInventarioService $reportes): int
    {
        $url = (string) config('app.url');

        $this->revisar('APP_ENV=production', $this->laravel->isProduction(), config('app.env'));
        $this->revisar('APP_DEBUG desactivado', !config('app.debug'), ayuda: 'APP_DEBUG=false: con debug se muestran trazas y credenciales');
        $this->revisar('APP_KEY definida', strlen((string) config('app.key')) > 0, ayuda: 'php artisan key:generate (solo la primera vez)');
        $this->revisar('APP_URL con HTTPS', str_starts_with($url, 'https://'), $url);
        $this->revisar('Cookie de sesión solo por HTTPS', config('session.secure') === true, ayuda: 'SESSION_SECURE_COOKIE=true');
        $this->revisar('Sesión cifrada', (bool) config('session.encrypt'), ayuda: 'SESSION_ENCRYPT=true', aviso: true);
        $this->revisar('Sesiones en la base de datos', config('session.driver') === 'database', config('session.driver'), aviso: true);

        try {
            $conexion = DB::connection();
            $conexion->getPdo();
            $this->revisar('Conexión a la base', true, $conexion->getDriverName().' · '.$conexion->getDatabaseName());
            $this->revisar('Base MySQL/MariaDB', in_array($conexion->getDriverName(), ['mysql', 'mariadb'], true), $conexion->getDriverName());

            $pendientes = $respaldos->migracionesPendientes($conexion);
            $this->revisar('Sin migraciones pendientes', $pendientes === [], $pendientes ? implode(', ', $pendientes) : 'al día');
            $this->revisar('Tabla de sesiones', Schema::hasTable('sessions'), ayuda: 'php artisan migrate --force');

            $admins = DB::table('users')->join('roles', 'users.id_rol', '=', 'roles.id')
                ->where('roles.nombre', 'Administrador')->where('users.estado', 'activo')->count();
            $this->revisar('Administrador activo', $admins > 0, "{$admins} cuenta(s)", 'php artisan usuarios:crear-administrador');

            $inconsistencias = $reportes->inconsistencias();
            $this->revisar('Inventario consistente', $inconsistencias === [], count($inconsistencias).' producto(s) no cuadran', 'php artisan inventario:verificar', aviso: true);
        } catch (\Throwable $error) {
            $this->revisar('Conexión a la base', false, $error->getMessage());
        }

        // Vercel: varias instancias efímeras detrás de su proxy HTTPS.
        $this->revisar('Proxy de Vercel como confiable', (string) config('app.proxies_confiables') === '*',
            (string) config('app.proxies_confiables'), 'TRUSTED_PROXIES=*', aviso: true);
        $this->revisar('Mantenimiento compartido entre instancias', config('app.maintenance.driver') === 'cache',
            (string) config('app.maintenance.driver'), 'APP_MAINTENANCE_DRIVER=cache y APP_MAINTENANCE_STORE=database');
        $this->revisar('Caché compartida', in_array(config('cache.default'), ['database', 'redis'], true),
            (string) config('cache.default'), 'CACHE_STORE=database');
        $this->revisar('Logs a la consola de Vercel', config('logging.default') === 'stderr',
            (string) config('logging.default'), 'LOG_CHANNEL=stderr', aviso: true);
        $this->revisar('CRON_SECRET para el respaldo diario', strlen((string) config('respaldo.cron_secret')) >= 16,
            ayuda: 'CRON_SECRET con al menos 16 caracteres aleatorios');

        $almacen = app(\App\Services\AlmacenRespaldos::class);
        try {
            $externo = $almacen->externo();
            // Sin bucket la aplicación funciona, pero no hay respaldo automático: los respaldos
            // se hacen a mano desde una PC (respaldo:crear --env=production) y quedan en esa PC.
            $this->revisar('Disco externo de respaldos', $externo !== null, $externo ? (string) config('respaldo.disco') : 'sin bucket: respaldos manuales desde la PC',
                'RESPALDO_DISCO=respaldos y RESPALDO_S3_*: el disco del contenedor no conserva archivos', aviso: true);
            $ultimo = $externo ? $almacen->ultimo() : null;
            $this->revisar('Respaldo de las últimas 26 h', $ultimo !== null && $ultimo > time() - 26 * 3600,
                $ultimo ? 'último: '.date('Y-m-d H:i', $ultimo) : 'ninguno', 'revisa el Vercel Cron de /api/cron/respaldo', aviso: true);
        } catch (\Throwable $error) {
            $this->revisar('Disco externo de respaldos', false, $error->getMessage());
        }

        $this->table(['Comprobación', 'Estado', 'Detalle'], $this->filas);

        if ($this->errores > 0) {
            $this->components->error("{$this->errores} comprobación(es) fallaron. Corrígelas antes de publicar.");

            return self::FAILURE;
        }
        $this->components->info('La configuración está lista para producción.');

        return self::SUCCESS;
    }

    private function revisar(string $nombre, bool $correcto, string $detalle = '', string $ayuda = '', bool $aviso = false): void
    {
        $estado = $correcto ? 'OK' : ($aviso ? 'AVISO' : 'ERROR');
        $this->errores += $estado === 'ERROR' ? 1 : 0;
        $this->filas[] = [$nombre, $estado, trim($detalle.($correcto || $ayuda === '' ? '' : '; '.$ayuda), '; ')];
    }
}
