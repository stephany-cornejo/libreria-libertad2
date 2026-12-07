# Librería Independencia

Sistema web de gestión de inventario para una librería. Permite administrar usuarios, categorías y productos, consultar existencias y ver el valor del inventario desde el Panel de Control.

El backend usa **Laravel, Sanctum y MySQL**. El frontend usa **React y Vite**. El Administrador gestiona usuarios y catálogo. El Empleado puede consultar los productos y el Panel de Control.

## Instalación local en Windows

Necesitas PHP 8.4 con `pdo_mysql` habilitado, Composer, Node.js 22.12 o superior y MySQL. Puedes iniciar MySQL desde WampServer.

Desde `backend`, instala las dependencias y prepara la configuración. Copia `.env.example` y genera la clave de aplicación solo en una instalación nueva.

```powershell
composer install
if (!(Test-Path .env)) {
    Copy-Item .env.example .env
    php artisan key:generate
}
```

Crea una base de datos vacía en MySQL y ajusta `.env` con su nombre y tus credenciales locales.

```dotenv
APP_URL=http://127.0.0.1:8000
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=libreria_independencia
DB_USERNAME=tu_usuario_mysql
DB_PASSWORD=tu_contraseña_mysql
```

```powershell
php artisan migrate
php artisan db:seed --class=RolesSeeder
php artisan serve --host=127.0.0.1 --port=8000
```

El seeder crea los roles Administrador y Empleado. En una instalación nueva, crea la primera cuenta Administrador con `php artisan usuarios:crear-administrador <usuario>`, que pide la contraseña sin mostrarla. Desde esa cuenta puedes registrar al resto de usuarios.

En otra terminal, desde `frontend`:

```powershell
npm ci
npm run dev -- --host 127.0.0.1 --port 5173 --strictPort
```

Abre [Librería Independencia en localhost](http://localhost:5173) o en [127.0.0.1](http://127.0.0.1:5173). El frontend usa el mismo nombre de host para la API y las cookies de sesión. Si tu archivo `.env` define `SANCTUM_STATEFUL_DOMAINS`, incluye `localhost:5173` y `127.0.0.1:5173` en la lista.

Para probar la versión compilada como en producción, ejecuta `npm run build` en `frontend`. El build se genera en `backend/public/spa` y queda disponible en [127.0.0.1:8000](http://127.0.0.1:8000), servido por Laravel.

## Datos de demostración

Las migraciones no cargan ni borran datos de inventario. Para cargar los datos demo, con un Administrador activo ya creado, ejecuta desde `backend`:

```powershell
php artisan inventario:cargar-demo
```

La carga incluye 12 categorías, 15 proveedores, 120 productos y 360 movimientos. Puede ejecutarse de nuevo sin duplicar registros ni volver a ajustar el stock, y conserva los usuarios y roles existentes. Con `--reemplazar`, primero respalda la base y luego borra el inventario actual (también los adjuntos) antes de cargar. El comando se niega a correr en producción.

## Respaldos y publicación

`actualizar.ps1` respalda la base local antes de migrar. Los respaldos quedan en `backend/storage/app/private/respaldos` y se restauran con `php artisan respaldo:restaurar <archivo>`.

La aplicación se publica en Vercel con MySQL externo y respaldos en un bucket S3. Para instalarla y publicar versiones, sigue [docs/DESPLIEGUE.md](docs/DESPLIEGUE.md). Las versiones aprobadas se publican con `./publicar.ps1 -Version vX.Y.Z`.
