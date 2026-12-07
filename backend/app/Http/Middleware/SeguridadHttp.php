<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Redirige a HTTPS en producción y agrega cabeceras de seguridad a todas las respuestas.
 */
class SeguridadHttp
{
    public function handle(Request $request, Closure $next): Response
    {
        $httpsObligatorio = app()->isProduction() && str_starts_with((string) config('app.url'), 'https://');

        if ($httpsObligatorio && !$request->isSecure() && in_array($request->method(), ['GET', 'HEAD'], true)) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        $respuesta = $next($request);
        $cabeceras = $respuesta->headers;

        foreach ([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ] as $nombre => $valor) {
            if (!$cabeceras->has($nombre)) {
                $cabeceras->set($nombre, $valor);
            }
        }

        if ($request->isSecure()) {
            $cabeceras->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $respuesta;
    }
}
