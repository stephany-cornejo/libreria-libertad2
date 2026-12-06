<?php

namespace Tests\Feature\Despliegue;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\CreaDatosDeInventario;
use Tests\TestCase;

class ProduccionHttpTest extends TestCase
{
    use CreaDatosDeInventario, RefreshDatabase;

    public function test_las_respuestas_llevan_cabeceras_de_seguridad(): void
    {
        $this->comoAdministrador();

        $this->getJson('/api/perfil')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'same-origin')
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/api/perfil', ['Accept' => 'application/json'])
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_en_produccion_con_https_redirige_las_peticiones_http(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://libreria.ejemplo.com']);

        $this->get('http://libreria.ejemplo.com/productos?pagina=2')
            ->assertStatus(301)
            ->assertRedirect('https://libreria.ejemplo.com/productos?pagina=2');
    }

    public function test_la_spa_se_sirve_en_sus_rutas_y_la_api_sigue_respondiendo_json(): void
    {
        $indice = public_path('spa/index.html');
        $existia = is_file($indice);
        if (!$existia) {
            File::ensureDirectoryExists(dirname($indice));
            file_put_contents($indice, '<!doctype html><div id="root"></div>');
        }

        try {
            foreach (['/', '/login', '/dashboard', '/productos/15'] as $ruta) {
                $respuesta = $this->get($ruta)->assertOk();
                $this->assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $respuesta->baseResponse, $ruta);
                $this->assertSame(realpath($indice), $respuesta->baseResponse->getFile()->getRealPath());
            }
            $this->getJson('/api/no-existe')->assertNotFound()->assertHeader('Content-Type', 'application/json');
            $this->get('/up')->assertOk();
        } finally {
            if (!$existia) {
                File::deleteDirectory(dirname($indice));
            }
        }
    }

    public function test_la_api_limita_las_peticiones_por_usuario(): void
    {
        $this->comoEmpleado();

        for ($i = 0; $i < 180; $i++) {
            $this->getJson('/api/perfil')->assertOk();
        }
        $this->getJson('/api/perfil')->assertStatus(429);
    }

    public function test_verificar_despliegue_detecta_configuracion_insegura(): void
    {
        config(['app.debug' => true, 'app.url' => 'http://localhost', 'session.secure' => null]);

        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain('Corrígelas antes de publicar')
            ->assertFailed();
    }
}
