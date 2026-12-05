<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::post('/logout', [AuthController::class, 'logout'])
    ->middleware('auth');

// El frontend compilado (frontend → public/spa) se sirve desde el mismo dominio que la API,
// así la cookie de sesión y el token CSRF funcionan sin CORS. Cualquier ruta de la SPA
// (/dashboard, /productos…) devuelve su index.html; React Router decide qué mostrar.
Route::get('/{ruta?}', function () {
    $indice = public_path('spa/index.html');
    if (!is_file($indice)) {
        return view('welcome');
    }

    return response()->file($indice, [
        'Content-Type' => 'text/html; charset=UTF-8',
        'Cache-Control' => 'no-cache',
    ]);
})->where('ruta', '(?!api(/|$)|sanctum(/|$)|storage/|spa/|up$).*');
