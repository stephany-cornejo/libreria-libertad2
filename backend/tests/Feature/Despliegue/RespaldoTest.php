<?php

namespace Tests\Feature\Despliegue;

use App\Services\InventarioService;
use App\Services\RespaldoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Concerns\CreaDatosDeInventario;
use Tests\TestCase;

class RespaldoTest extends TestCase
{
    use CreaDatosDeInventario, RefreshDatabase;

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'respaldo-test-'.uniqid();
        File::ensureDirectoryExists($this->carpeta);
        config(['respaldo.directorio' => $this->carpeta]);
    }

    protected function tearDown(): void
    {
        foreach (['destino', 'ensayo'] as $conexion) {
            DB::purge($conexion);
        }
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_respalda_y_restaura_en_una_base_vacia_con_datos_y_adjuntos_identicos(): void
    {
        [$pdf, $productoId] = $this->sembrarDatos();
        $servicio = app(RespaldoService::class);
        $archivo = $this->carpeta.'/r.json.gz';

        $creado = $servicio->crear(DB::connection(), $archivo);
        $this->assertSame($creado['tablas'], $servicio->verificar($archivo)['tablas']);
        $this->assertSame(1, $creado['tablas']['archivos_producto']['filas']);

        $destino = $this->baseSqlite('destino');
        $servicio->restaurar($archivo, $destino);

        $this->assertSame($servicio->huella(DB::connection()), $servicio->huella($destino));
        $this->assertSame(
            DB::table('migrations')->pluck('migration')->all(),
            $destino->table('migrations')->orderBy('id')->pluck('migration')->all(),
        );
        $adjunto = $destino->table('archivos_producto')->where('producto_id', $productoId)->first();
        $this->assertSame($pdf, base64_decode($adjunto->contenido));
        $this->assertSame(DB::table('productos')->where('id', $productoId)->value('stock'),
            $destino->table('productos')->where('id', $productoId)->value('stock'));
    }

    public function test_un_respaldo_danado_o_truncado_se_rechaza_sin_tocar_la_base(): void
    {
        $this->sembrarDatos();
        $servicio = app(RespaldoService::class);
        $archivo = $this->carpeta.'/r.json.gz';
        $servicio->crear(DB::connection(), $archivo);

        $lineas = explode("\n", trim(gzdecode(file_get_contents($archivo))));
        $alterado = $this->carpeta.'/alterado.json.gz';
        file_put_contents($alterado, gzencode(implode("\n", array_map(
            fn ($l) => str_contains($l, '"t":"productos"') ? preg_replace('/"stock":\d+/', '"stock":999', $l) : $l,
            $lineas,
        ))));
        $truncado = $this->carpeta.'/truncado.json.gz';
        file_put_contents($truncado, gzencode(implode("\n", array_slice($lineas, 0, -3))));

        $destino = $this->baseSqlite('destino');
        foreach ([$alterado => 'dañado', $truncado => 'incompleto'] as $ruta => $mensaje) {
            try {
                $servicio->restaurar($ruta, $destino);
                $this->fail("Se aceptó un respaldo {$mensaje}.");
            } catch (RuntimeException $error) {
                $this->assertStringContainsString($mensaje, $error->getMessage());
            }
        }
        $this->assertSame([], $destino->getSchemaBuilder()->getTableListing(schemaQualified: false));
    }

    public function test_restaurar_reemplaza_los_datos_y_cierra_las_sesiones(): void
    {
        $this->sembrarDatos();
        $servicio = app(RespaldoService::class);
        $archivo = $this->carpeta.'/r.json.gz';
        $servicio->crear(DB::connection(), $archivo);
        $huella = $servicio->huella(DB::connection());

        $destino = $this->baseSqlite('destino');
        $servicio->restaurar($archivo, $destino);
        $destino->table('productos')->update(['nombre' => 'Modificado']);
        $destino->table('archivos_producto')->delete();
        $destino->table('sessions')->insert(['id' => 'abc', 'payload' => 'x', 'last_activity' => time()]);

        $servicio->restaurar($archivo, $destino);

        $this->assertSame($huella, $servicio->huella($destino));
        $this->assertSame(0, $destino->table('sessions')->count());
    }

    public function test_rechaza_restaurar_sobre_una_base_con_otra_version_del_esquema(): void
    {
        $servicio = app(RespaldoService::class);
        $archivo = $this->carpeta.'/r.json.gz';
        $servicio->crear(DB::connection(), $archivo);

        $destino = $this->baseSqlite('destino');
        $servicio->restaurar($archivo, $destino);
        $destino->table('migrations')->insert(['migration' => '2099_01_01_000000_futura', 'batch' => 9]);

        $this->expectExceptionMessage('otra versión del esquema');
        $servicio->restaurar($archivo, $destino);
    }

    public function test_solo_respalda_las_tablas_de_su_propia_base(): void
    {
        // En MySQL, un usuario con acceso a producción y a ensayo "ve" las tablas de ambas bases.
        $destino = $this->baseSqlite('destino');
        $destino->statement('CREATE TABLE propia (id INTEGER PRIMARY KEY)');
        $otra = $this->carpeta.'/otra.sqlite';
        touch($otra);
        $destino->statement("ATTACH DATABASE '".str_replace("'", "''", $otra)."' AS otra");
        $destino->statement('CREATE TABLE otra.ajena (id INTEGER PRIMARY KEY)');

        $this->assertSame(['propia'], app(RespaldoService::class)->tablas($destino));
        $destino->statement('DETACH DATABASE otra');
    }

    public function test_comandos_crear_verificar_y_restaurar(): void
    {
        $this->sembrarDatos();
        $this->artisan('respaldo:crear')->assertSuccessful();
        $archivos = glob($this->carpeta.'/respaldo-*.json.gz');
        $this->assertCount(1, $archivos);

        $this->artisan('respaldo:restaurar', ['archivo' => $archivos[0], '--solo-verificar' => true])
            ->expectsOutputToContain('huella es correcta')->assertSuccessful();
        $this->artisan('respaldo:restaurar', ['archivo' => $this->carpeta.'/no-existe.json.gz'])->assertFailed();
    }

    public function test_respaldo_crear_conserva_solo_los_ultimos(): void
    {
        foreach (['20260101-000000', '20260102-000000', '20260103-000000'] as $fecha) {
            touch($this->carpeta."/respaldo-{$fecha}.json.gz");
        }
        touch($this->carpeta.'/previo-restauracion-20260101-000000.json.gz');

        $this->artisan('respaldo:crear', ['--conservar' => 2])->assertSuccessful();

        $restantes = array_map('basename', glob($this->carpeta.'/*.json.gz'));
        $this->assertCount(3, $restantes);
        $this->assertContains('respaldo-20260103-000000.json.gz', $restantes);
        $this->assertContains('previo-restauracion-20260101-000000.json.gz', $restantes);
    }

    public function test_ensayo_aplica_la_actualizacion_sobre_una_copia_sin_tocar_produccion(): void
    {
        $this->sembrarDatos(adjunto: false);
        // Simula producción una versión atrás: aún no tiene la migración de adjuntos.
        $this->artisan('migrate:rollback', ['--step' => 1])->assertSuccessful();
        $huellaProduccion = app(RespaldoService::class)->huella(DB::connection());

        $ensayo = $this->carpeta.'/ensayo.sqlite';
        touch($ensayo);
        config(['respaldo.ensayo.database' => $ensayo]);

        $this->artisan('respaldo:ensayar', ['--force' => true])
            ->expectsOutputToContain('2026_11_23_010000_create_archivos_producto')
            ->expectsOutputToContain('La actualización funciona sobre la copia')
            ->assertSuccessful();

        $copia = DB::connection('ensayo');
        $this->assertTrue($copia->getSchemaBuilder()->hasTable('archivos_producto'));
        $this->assertSame(DB::table('movimientos')->count(), $copia->table('movimientos')->count());
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('archivos_producto'), 'El ensayo no debe migrar producción.');
        $this->assertSame($huellaProduccion, app(RespaldoService::class)->huella(DB::connection()));
        $this->assertCount(1, glob($this->carpeta.'/previo-actualizacion-*.json.gz'));
    }

    public function test_ensayo_se_niega_a_usar_la_base_principal(): void
    {
        config(['respaldo.ensayo.database' => DB::connection()->getDatabaseName()]);
        $this->artisan('respaldo:ensayar', ['--force' => true])
            ->expectsOutputToContain('apunta a la base principal')->assertFailed();

        config(['respaldo.ensayo.database' => null]);
        $this->artisan('respaldo:ensayar', ['--force' => true])->assertFailed();
    }

    public function test_huella_detecta_cambios_entre_antes_y_despues_del_redespliegue(): void
    {
        $this->sembrarDatos();
        $guardada = $this->carpeta.'/huella.json';

        $this->artisan('respaldo:huella', ['--guardar' => $guardada])->assertSuccessful();
        $this->artisan('respaldo:huella', ['--comparar' => $guardada])
            ->expectsOutputToContain('se conservan')->assertSuccessful();

        DB::table('archivos_producto')->delete();
        $this->artisan('respaldo:huella', ['--comparar' => $guardada])->assertFailed();
    }

    /** @return array{0: string, 1: int} */
    private function sembrarDatos(bool $adjunto = true): array
    {
        $admin = $this->comoAdministrador();
        $producto = $this->crearProducto(['nombre' => 'Diccionario ñandú «ilustrado»'], 12);
        app(InventarioService::class)->registrar($admin, [
            'producto_id' => $producto->id, 'concepto' => 'venta', 'cantidad' => 3,
        ]);

        $pdf = "%PDF-1.4\n".random_bytes(2048)."\n%%EOF";
        if ($adjunto) {
            $this->postJson('/api/productos/'.$producto->id.'/archivos', [
                'archivo' => UploadedFile::fake()->createWithContent('Ficha.pdf', $pdf),
            ])->assertCreated();
        }

        return [$pdf, $producto->id];
    }

    private function baseSqlite(string $nombre): \Illuminate\Database\Connection
    {
        $ruta = $this->carpeta."/{$nombre}.sqlite";
        touch($ruta);
        config(["database.connections.{$nombre}" => array_merge(config('database.connections.sqlite'), ['database' => $ruta])]);
        DB::purge($nombre);

        return DB::connection($nombre);
    }
}
