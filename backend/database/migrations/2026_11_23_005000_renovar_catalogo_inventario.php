<?php

use Illuminate\Database\Migrations\Migration;

/*
 * Esta migración borraba categorías, proveedores, productos y movimientos y los
 * reemplazaba por los datos de demostración en cualquier base que ya tuviera datos.
 * Al desplegar sobre una base real eso destruía el inventario, así que la carga de
 * datos demo quedó separada en un comando explícito:
 *
 *     php artisan inventario:cargar-demo               (agrega los datos demo)
 *     php artisan inventario:cargar-demo --reemplazar  (respalda y reemplaza el inventario)
 *
 * Se conserva el archivo para que las bases donde ya se ejecutó mantengan el mismo
 * historial de migraciones. Ya no modifica datos.
 */
return new class extends Migration {
    public function up(): void
    {
        //
    }

    public function down(): void
    {
        //
    }
};
