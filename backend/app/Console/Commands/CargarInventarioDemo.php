<?php

namespace App\Console\Commands;

use App\Services\RespaldoService;
use Database\Seeders\InventarioSeeder;
use Database\Seeders\ProductosSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CargarInventarioDemo extends Command
{
    protected $signature = 'inventario:cargar-demo
        {--reemplazar : Respalda y BORRA categorías, proveedores, productos, movimientos y adjuntos antes de cargar}
        {--force : Permite ejecutarlo en producción y omite las confirmaciones}';

    protected $description = 'Carga los datos de demostración del inventario (separado de las migraciones)';

    public function handle(RespaldoService $respaldos): int
    {
        if ($this->laravel->isProduction() && !$this->option('force')) {
            $this->components->error('Los datos de demostración no se cargan en producción. Usa --force solo en una base de pruebas.');

            return self::FAILURE;
        }

        $reemplazar = (bool) $this->option('reemplazar');
        $propios = DB::table('productos')->where('codigo', 'not like', ProductosSeeder::PREFIJO.'%')->count();

        if ($reemplazar) {
            $pregunta = 'Se borrará el inventario actual ('.DB::table('productos')->count().' productos, '
                .DB::table('movimientos')->count().' movimientos) y se cargarán los datos demo. ¿Continuar?';
            if (!$this->option('force') && !$this->confirm($pregunta)) {
                return self::FAILURE;
            }
            $previo = CrearRespaldo::rutaNueva('previo-demo');
            $respaldos->crear(DB::connection(), $previo);
            $this->components->info('Inventario anterior respaldado en '.app(\App\Services\AlmacenRespaldos::class)->publicar($previo));
        } elseif ($propios > 0 && !$this->option('force')
            && !$this->confirm("La base ya tiene {$propios} producto(s) propios. Los datos demo se agregarán junto a ellos. ¿Continuar?")) {
            return self::FAILURE;
        }

        DB::transaction(function () use ($reemplazar) {
            if ($reemplazar) {
                foreach (['archivos_producto', 'movimientos', 'productos', 'proveedores', 'categorias'] as $tabla) {
                    DB::table($tabla)->delete();
                }
            }
            app(InventarioSeeder::class)->setContainer($this->laravel)->setCommand($this)->run();
        });

        $this->components->info('Datos de demostración cargados: '.DB::table('productos')->count().' productos, '
            .DB::table('movimientos')->count().' movimientos.');

        return self::SUCCESS;
    }
}
