<?php

namespace Tests\Feature\Despliegue;

use App\Services\AlmacenRespaldos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreaDatosDeInventario;
use Tests\TestCase;

class VercelTest extends TestCase
{
    use CreaDatosDeInventario, RefreshDatabase;

    private const SECRETO = 'secreto-de-prueba-0123456789';

    private string $carpeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carpeta = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vercel-test-'.uniqid();
        File::ensureDirectoryExists($this->carpeta);
        Storage::fake('respaldos');
        config([
            'respaldo.directorio' => $this->carpeta,
            'respaldo.disco' => 'respaldos',
            'respaldo.cron_secret' => self::SECRETO,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->carpeta);
        parent::tearDown();
    }

    public function test_el_cron_respalda_en_el_bucket_y_no_deja_copia_en_el_contenedor(): void
    {
        $this->crearProducto([], 4);

        $respuesta = $this->getJson('/api/cron/respaldo', ['Authorization' => 'Bearer '.self::SECRETO])
            ->assertOk()->assertJsonPath('filas.productos', 1);

        $archivos = Storage::disk('respaldos')->files('respaldos');
        $this->assertCount(1, $archivos);
        $this->assertSame('respaldos:'.$archivos[0], $respuesta->json('respaldo'));
        $this->assertSame([], glob($this->carpeta.'/*.json.gz'));
        $this->assertStringContainsString('"t":"productos"', gzdecode(Storage::disk('respaldos')->get($archivos[0])));
    }

    public function test_el_cron_rechaza_peticiones_sin_el_secreto(): void
    {
        $this->getJson('/api/cron/respaldo')->assertUnauthorized();
        $this->getJson('/api/cron/respaldo', ['Authorization' => 'Bearer otro-secreto-cualquiera'])->assertUnauthorized();

        config(['respaldo.cron_secret' => 'corto']);
        $this->getJson('/api/cron/respaldo', ['Authorization' => 'Bearer corto'])->assertUnauthorized();

        $this->assertSame([], Storage::disk('respaldos')->files('respaldos'));
    }

    public function test_el_cron_exige_disco_externo(): void
    {
        config(['respaldo.disco' => null]);

        $this->getJson('/api/cron/respaldo', ['Authorization' => 'Bearer '.self::SECRETO])->assertStatus(503);
    }

    public function test_la_rotacion_conserva_los_ultimos_en_el_bucket(): void
    {
        foreach (['20260101-000000', '20260102-000000', '20260103-000000'] as $fecha) {
            Storage::disk('respaldos')->put("respaldos/respaldo-{$fecha}.json.gz", 'x');
        }
        Storage::disk('respaldos')->put('respaldos/previo-publicacion-20260101-000000.json.gz', 'x');

        $this->artisan('respaldo:crear', ['--conservar' => 2])->assertSuccessful();

        $nombres = array_map('basename', Storage::disk('respaldos')->files('respaldos'));
        sort($nombres);
        $this->assertCount(3, $nombres);
        $this->assertContains('previo-publicacion-20260101-000000.json.gz', $nombres);
        $this->assertContains('respaldo-20260103-000000.json.gz', $nombres);
        $this->assertNotContains('respaldo-20260101-000000.json.gz', $nombres);
    }

    public function test_restaura_por_nombre_un_respaldo_que_solo_esta_en_el_bucket(): void
    {
        $producto = $this->crearProducto(['codigo' => 'REAL-001'], 6);
        $this->artisan('respaldo:crear', ['--prefijo' => 'manual'])->assertSuccessful();
        $nombre = basename(Storage::disk('respaldos')->files('respaldos')[0]);
        File::cleanDirectory($this->carpeta);

        $this->artisan('respaldo:restaurar', ['--listar' => true])->expectsOutputToContain($nombre)->assertSuccessful();
        $this->artisan('respaldo:restaurar', ['archivo' => $nombre, '--solo-verificar' => true])
            ->expectsOutputToContain('huella es correcta')->assertSuccessful();
        $this->assertFileExists($this->carpeta.'/'.$nombre);

        $this->artisan('respaldo:restaurar', ['archivo' => 'no-existe.json.gz'])->assertFailed();
        $this->assertTrue(DB::table('productos')->where('id', $producto->id)->exists());
    }

    public function test_la_copia_al_bucket_queda_completa(): void
    {
        $ruta = $this->carpeta.'/respaldo-x.json.gz';
        file_put_contents($ruta, str_repeat('a', 1000));

        $this->assertSame('respaldos:respaldos/respaldo-x.json.gz', app(AlmacenRespaldos::class)->publicar($ruta));
        $this->assertSame(1000, Storage::disk('respaldos')->size('respaldos/respaldo-x.json.gz'));
    }

    public function test_un_disco_local_en_la_misma_carpeta_no_se_sobrescribe(): void
    {
        config([
            'filesystems.disks.misma' => ['driver' => 'local', 'root' => dirname($this->carpeta.'/x')],
            'respaldo.directorio' => $this->carpeta.'/respaldos',
            'respaldo.disco' => 'misma',
        ]);
        File::ensureDirectoryExists($this->carpeta.'/respaldos');
        $ruta = $this->carpeta.'/respaldos/respaldo-x.json.gz';
        file_put_contents($ruta, 'contenido');

        $this->assertSame($ruta, app(AlmacenRespaldos::class)->publicar($ruta));
        $this->assertSame('contenido', file_get_contents($ruta));
    }

    public function test_la_version_responde_aun_en_modo_mantenimiento(): void
    {
        config(['app.version' => 'abcdef1234567890']);
        $this->getJson('/api/version')->assertOk()->assertExactJson(['commit' => 'abcdef123456']);

        $this->artisan('down')->assertSuccessful();
        try {
            $this->getJson('/api/version')->assertOk()->assertJsonPath('commit', 'abcdef123456');
            $this->getJson('/api/perfil')->assertStatus(503);
        } finally {
            $this->artisan('up');
        }
    }

    public function test_verificar_exige_la_configuracion_de_vercel(): void
    {
        config([
            'app.debug' => false, 'app.url' => 'https://libreria.ejemplo.com', 'session.secure' => true,
            'respaldo.disco' => null, 'respaldo.cron_secret' => null, 'app.maintenance.driver' => 'file',
        ]);
        $this->app['env'] = 'production';

        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain('Disco externo de respaldos')
            ->expectsOutputToContain('CRON_SECRET')
            ->expectsOutputToContain('Corrígelas antes de publicar')
            ->assertFailed();
    }
}
