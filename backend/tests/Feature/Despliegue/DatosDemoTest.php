<?php

namespace Tests\Feature\Despliegue;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\CreaDatosDeInventario;
use Tests\TestCase;

class DatosDemoTest extends TestCase
{
    use CreaDatosDeInventario, RefreshDatabase;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'demo-test-'.uniqid();
        config(['respaldo.directorio' => $this->carpeta]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_la_migracion_de_catalogo_ya_no_borra_el_inventario_existente(): void
    {
        $this->crearProducto(['codigo' => 'REAL-001'], 8);
        $antes = [DB::table('productos')->count(), DB::table('movimientos')->count()];

        $migracion = require database_path('migrations/2026_11_23_005000_renovar_catalogo_inventario.php');
        $migracion->up();

        $this->assertSame($antes, [DB::table('productos')->count(), DB::table('movimientos')->count()]);
        $this->assertTrue(DB::table('productos')->where('codigo', 'REAL-001')->exists());
    }

    public function test_cargar_demo_agrega_el_catalogo_sin_duplicar_al_repetirse(): void
    {
        $this->crearUsuario();

        $this->artisan('inventario:cargar-demo')->assertSuccessful();
        $productos = DB::table('productos')->count();
        $movimientos = DB::table('movimientos')->count();
        $this->assertSame(120, $productos);

        $this->artisan('inventario:cargar-demo')->assertSuccessful();
        $this->assertSame([$productos, $movimientos], [DB::table('productos')->count(), DB::table('movimientos')->count()]);
        $this->artisan('inventario:verificar')->assertSuccessful();
    }

    public function test_cargar_demo_pide_confirmacion_si_hay_productos_propios(): void
    {
        $this->crearProducto(['codigo' => 'REAL-001']);

        $this->artisan('inventario:cargar-demo')
            ->expectsConfirmation('La base ya tiene 1 producto(s) propios. Los datos demo se agregarán junto a ellos. ¿Continuar?', 'no')
            ->assertFailed();
        $this->assertSame(1, DB::table('productos')->count());
    }

    public function test_reemplazar_respalda_antes_de_borrar_el_inventario(): void
    {
        $this->crearProducto(['codigo' => 'REAL-001'], 8);

        $this->artisan('inventario:cargar-demo', ['--reemplazar' => true, '--force' => true])->assertSuccessful();

        $this->assertFalse(DB::table('productos')->where('codigo', 'REAL-001')->exists());
        $this->assertSame(120, DB::table('productos')->count());
        $respaldos = glob($this->carpeta.'/previo-demo-*.json.gz');
        $this->assertCount(1, $respaldos);
        $this->assertStringContainsString('REAL-001', gzdecode(file_get_contents($respaldos[0])));
    }

    public function test_en_produccion_no_se_cargan_datos_demo_sin_force(): void
    {
        $this->crearUsuario();
        $this->app['env'] = 'production';

        $this->artisan('inventario:cargar-demo')->expectsOutputToContain('no se cargan en producción')->assertFailed();
        $this->assertSame(0, DB::table('productos')->count());
    }
}
