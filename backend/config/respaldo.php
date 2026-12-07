<?php

return [
    // Carpeta local donde se escribe cada respaldo. En Vercel el disco del contenedor es temporal:
    // ahí los respaldos solo sobreviven si además se suben al disco externo (RESPALDO_DISCO).
    'directorio' => env('RESPALDO_DIRECTORIO', storage_path('app/private/respaldos')),

    // Disco de config/filesystems.php donde se guarda una copia de cada respaldo
    // (por ejemplo "respaldos", un bucket S3 o R2). Vacío = solo la carpeta local.
    'disco' => env('RESPALDO_DISCO'),

    // Respaldos automáticos (respaldo-*.json.gz) que se conservan; los más antiguos se eliminan.
    'conservar' => (int) env('RESPALDO_CONSERVAR', 14),

    // Secreto con el que Vercel Cron llama a /api/cron/respaldo ("Authorization: Bearer ...").
    'cron_secret' => env('CRON_SECRET'),

    // Base vacía y dedicada donde respaldo:ensayar prueba la actualización. Usa el mismo
    // servidor y driver que la conexión principal; nunca debe ser la base de producción.
    'ensayo' => [
        'database' => env('DB_ENSAYO_DATABASE'),
        'username' => env('DB_ENSAYO_USERNAME'),
        'password' => env('DB_ENSAYO_PASSWORD'),
    ],
];
