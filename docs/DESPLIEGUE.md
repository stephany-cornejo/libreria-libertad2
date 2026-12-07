# Despliegue en Vercel

Guía para publicar Librería Independencia en Vercel con dominio propio, HTTPS y MySQL, y para actualizarla sin perder datos ni adjuntos.

## Cómo queda publicada

```
Navegador ──HTTPS──► Vercel (dominio propio)
                       └─ contenedor: FrankenPHP + Laravel + frontend compilado
                              ├─► MySQL gestionado (externo)
                              └─► bucket S3/R2 (respaldos)
```

- Un solo dominio sirve la API (`/api/*`), el login y el frontend (`/spa/...` y cualquier otra ruta). La cookie de sesión y el CSRF funcionan sin CORS.
- El [`Dockerfile`](../Dockerfile) compila el frontend, instala el backend y arranca FrankenPHP. Vercel lo ejecuta como **Container Runtime**, que hoy está en Beta. [`vercel.json`](../vercel.json) envía todo el tráfico al contenedor y programa el respaldo diario.
- **El disco del contenedor es temporal.** Por eso:
  - los adjuntos se guardan en MySQL (tabla `archivos_producto`);
  - las sesiones, la caché y el modo mantenimiento usan la base de datos;
  - los respaldos se suben a un bucket compatible con S3.
- **No hay consola en el servidor.** Migraciones, respaldos, ensayos y la creación del administrador se ejecutan desde una PC del equipo contra la base de producción, con las mismas variables de entorno.

## Qué contratar

| Servicio | Para qué | Requisitos |
|---|---|---|
| **Vercel** | Aplicación y dominio con HTTPS | Proyecto vinculado desde la PC con la CLI de Vercel. No hace falta conectarlo a GitHub: se publica desde la PC. |
| **MySQL gestionado** | Base de datos | MySQL 8 de verdad: las migraciones usan claves foráneas y `ALTER TABLE` de MySQL. Evita compatibles como TiDB o Vitess. Por ejemplo, Aiven o DigitalOcean Managed MySQL, en una región del este de EE. UU. cerca de las funciones de Vercel. Dos bases: producción y ensayo. Conexión con TLS. |
| **Bucket S3 privado** | Respaldos | Cloudflare R2, AWS S3 o DigitalOcean Spaces. Crea una clave con acceso solo a ese bucket. |

Vercel no tiene IP fija en los planes básicos, así que el MySQL debe aceptar conexiones desde cualquier IP. Compénsalo con TLS obligatorio y una contraseña larga.

## Primera instalación

### 1. Base de datos y bucket

1. Crea el servicio MySQL y dentro las bases `libreria_independencia` y `libreria_independencia_ensayo`.
2. Anota el host, el puerto, el usuario y la contraseña.
3. Crea el bucket privado y una clave de acceso. Anota el endpoint, el bucket, la clave y el secreto.

### 2. Proyecto en Vercel

1. Instala la [CLI de Vercel](https://vercel.com/docs/cli) (`npm i -g vercel`), inicia sesión con `vercel login` y, desde la raíz del repositorio, crea y vincula el proyecto con `vercel link`. Vercel detecta `vercel.json` y el `Dockerfile`.
2. No conectes el repositorio de GitHub al proyecto: así ningún push publica nada, y solo `publicar.ps1` publica en producción, desde la PC. Si algún día se conecta, desactiva los despliegues automáticos de producción.
3. En **Settings → Environment Variables**, entorno **Production**, carga las variables de [`backend/.env.production.example`](../backend/.env.production.example) con los valores reales:
   - `APP_KEY`: genérala con `php artisan key:generate --show`.
   - `APP_URL` y `SANCTUM_STATEFUL_DOMAINS`.
   - `DB_*` y `DB_ENSAYO_DATABASE`.
   - `RESPALDO_S3_*`.
   - `CRON_SECRET`: genéralo con `php -r "echo bin2hex(random_bytes(24));"`.

   Marca como **Sensitive** (tipo *Secret*) solo `APP_KEY`, `CRON_SECRET`, `DB_PASSWORD`, `RESPALDO_S3_KEY` y `RESPALDO_S3_SECRET`; el resto, como valores normales (*Config*). Vercel no deja volver a leer un valor *Secret*: guarda esos cinco también en tu `backend/.env.production` y en un gestor de contraseñas.

   **No cargues las credenciales de producción en el entorno Preview.** Así, una vista previa nunca puede tocar la base real. Si quieres vistas previas funcionales, apúntalas a otra base y usa otro `APP_KEY`.
4. En **Settings → Domains**, agrega el dominio y crea en tu proveedor de DNS el registro que Vercel indique. Vercel emite el certificado HTTPS.
5. Guarda una copia de `APP_KEY` y de las credenciales fuera de Vercel.

### 3. Variables en tu equipo

En cada PC que vaya a publicar, instala la CLI de Vercel, inicia sesión y, desde la raíz del repositorio:

```powershell
vercel link
vercel env pull backend/.env.production --environment=production
```

`vercel env pull` trae los valores *Config*, pero los *Secret* llegan como `[SENSITIVE]`: reemplázalos a mano en `backend/.env.production` por los valores reales (los que guardaste en el gestor de contraseñas). `publicar.ps1` se niega a continuar mientras quede alguno sin reemplazar. No vuelvas a ejecutar `vercel env pull` sobre un archivo ya completo, porque lo sobrescribe.

`backend/.env.production` está en `.gitignore`. Todos los comandos siguientes se ejecutan desde `backend` y llevan `--env=production`, así que usan esas variables. Necesitas PHP 8.4 con `pdo_mysql` y Composer.

### 4. Esquema, roles y administrador

```powershell
composer install
php artisan migrate --force --env=production
php artisan db:seed --class=RolesSeeder --force --env=production
php artisan usuarios:crear-administrador admin --nombre="Nombre Apellido" --env=production
```

El último comando pide la contraseña sin mostrarla (mínimo 12 caracteres). Los datos de demostración **no** se cargan en producción.

### 5. Primera publicación

Etiqueta la versión aprobada y publícala:

```powershell
git tag v1.0.0; git push origin v1.0.0
./publicar.ps1 -Version v1.0.0
```

Abre el dominio, inicia sesión y prueba un producto con adjunto.

## Actualizar a una versión aprobada

Etiqueta la versión aprobada en `main` y ejecuta, desde una PC con `backend/.env.production` al día:

```powershell
./publicar.ps1 -Version v1.1.0
```

[`publicar.ps1`](../publicar.ps1) hace, en orden:

1. **Ensayo.** Ejecuta `respaldo:ensayar` sin tocar producción:
   - respalda producción y lo sube al bucket;
   - restaura la copia en la base de ensayo;
   - aplica allí las migraciones nuevas y comprueba que el inventario cuadra y que no se pierden filas ni adjuntos;
   - respalda y restaura la copia migrada.

   Si algo falla, se detiene antes de tocar nada.
2. **Mantenimiento.** Activa el modo mantenimiento para todas las instancias, guarda la huella de los datos y crea `previo-publicacion-*.json.gz` en el bucket.
3. **Migraciones** en producción.
4. **Publicación.** Exporta los archivos de la etiqueta a una carpeta temporal (solo lo confirmado en git: nunca los `.env` ni la base local), escribe el commit en `backend/VERSION` y ejecuta `vercel deploy --prod`. Vercel construye el `Dockerfile` y el script espera a que `/api/version` muestre el commit nuevo. Si la construcción falla, producción sigue con la versión anterior.
5. **Comprobación.** Verifica que los datos y adjuntos no cambiaron (`respaldo:huella`), revisa la configuración (`despliegue:verificar`) y quita el mantenimiento.

Si algo falla, la aplicación queda en mantenimiento y el script muestra cómo volver atrás:
- `vercel rollback` (o **Instant Rollback** en Vercel) para el código;
- `respaldo:restaurar` para los datos;
- `php artisan up --env=production` al terminar.

Con `-Simular` hace todo menos publicar en Vercel. Con `-SinEnsayo` omite el ensayo; úsalo solo si ya lo corriste con esa misma versión.

## Respaldos y restauración

| Comando (desde `backend`, con `--env=production`) | Qué hace |
|---|---|
| *(automático)* Vercel Cron → `/api/cron/respaldo` | Respaldo diario a las 02:30 de El Salvador (08:30 UTC). Lo sube al bucket y conserva los últimos 14 (`RESPALDO_CONSERVAR`). Está protegido con `CRON_SECRET`. |
| `php artisan respaldo:crear` | Respaldo manual: todas las tablas con datos, adjuntos incluidos. Queda una copia local y otra en el bucket. |
| `php artisan respaldo:restaurar --listar` | Lista los respaldos del bucket. |
| `php artisan respaldo:restaurar <nombre> --solo-verificar` | Descarga el respaldo y comprueba que está completo y sin alterar. |
| `php artisan respaldo:restaurar <nombre>` | Respalda el estado actual, reemplaza los datos y cierra las sesiones. Sobre una base vacía, primero crea el esquema. |
| `php artisan respaldo:huella --guardar=f.json` / `--comparar=f.json` | Filas y huella de cada tabla, para comprobar que nada cambió entre dos momentos. |

**Sin bucket** (`RESPALDO_DISCO` vacío) la aplicación funciona igual, pero no hay respaldo automático: el cron responde 503 y los respaldos se hacen a mano. El más fácil: doble clic en [`respaldar.cmd`](../respaldar.cmd), en la raíz del repositorio, desde una PC con `backend/.env.production`. Crea `manual-*.json.gz` en `backend/storage/app/private/respaldos` y abre esa carpeta. Hazlo al menos una vez por semana y copia el archivo fuera de la PC (USB o nube).

Los respaldos viajan por la conexión de Laravel, así que no hace falta `mysqldump`. Antes de restaurar se verifica su huella, y la carga se revierte si el resultado no coincide.

Para probar la restauración sin tocar producción usa `respaldo:ensayar`: incluye un ciclo completo de respaldo y restauración. Conviene ejecutarlo también cada cierto tiempo, aunque no haya versión nueva.

## Límites de Vercel que afectan a la aplicación

- **Cuerpo de petición: 4,5 MB.** Los adjuntos admiten 2 MB, así que caben.
- **Duración máxima por petición: 300 s.** El respaldo diario cabe con holgura mientras la base mida decenas de MB. Si la base crece mucho, ejecuta los respaldos desde una PC.
- **Instancias efímeras.** Tras 5 minutos sin tráfico se apagan, y la primera petición después puede tardar más.
- **Container Runtime en Beta.** Revisa los avisos de Vercel antes de cada versión. Si el servicio cambia, la aplicación puede moverse a otro hosting con el mismo `Dockerfile`.

## Revisión de seguridad y rendimiento

**Corregido en esta versión**

- La migración `renovar_catalogo_inventario` borraba el inventario y cargaba datos demo en cualquier base con datos. Ya no modifica datos. La carga demo pasó a `inventario:cargar-demo`, que se niega a correr en producción y, con `--reemplazar`, respalda antes de borrar.
- Dependencias de PHP con vulnerabilidades conocidas: laravel/framework (severidad alta: agotamiento de recursos en la validación numérica), symfony/http-kernel, symfony/routing y symfony/mailer. Se actualizaron dentro de las versiones permitidas y `composer audit` queda limpio.
- La URL de la API estaba fija en `127.0.0.1:8000`; ahora es relativa. CORS es configurable y queda vacío en producción.
- Redirección a HTTPS, cookie de sesión `Secure` y cifrada, HSTS, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy` y `Permissions-Policy`.
- El proxy de Vercel queda como proxy de confianza. Sin eso, Laravel no ve HTTPS ni la IP real, y el límite de 5 intentos de login sería común a todos los usuarios.
- Límite de 180 peticiones por minuto y usuario en la API.
- El modo mantenimiento, las sesiones y la caché se comparten entre instancias a través de la base.
- La imagen no incluye `.env`, respaldos, logs ni dependencias de desarrollo. Corre como `www-data` y no sirve archivos ocultos.
- El respaldo antes de migrar también está en `actualizar.ps1`, para las instalaciones locales.

**Revisado y correcto**

- Las rutas de la API exigen sesión, cuenta activa y rol. Las de administración, rol Administrador. El cron se autentica con un secreto comparado en tiempo constante.
- Login con límite de 5 intentos por minuto y regeneración de sesión. Sanctum cierra las demás sesiones al cambiar la contraseña.
- Adjuntos: el tipo se valida por contenido (PDF, PNG o JPG) y se descargan como `attachment` con `nosniff`.
- Las consultas de reportes están limitadas a 366 días. Los movimientos tienen índices por fecha, tipo y usuario.
- El PDF y el Excel se cargan solo al exportar, por lo que no pesan en la carga inicial. Los recursos del build se guardan en caché por un año.

**Pendiente, a decidir por el equipo**

- `npm audit` reporta 6 alertas moderadas, todas de `exceljs` → `archiver` → `glob`. El fallo está en patrones de archivos del disco, que no existen en el navegador. npm solo propone bajar `exceljs` a la versión 0.3, lo que rompería la exportación. Conviene revisarlo cuando salga una versión nueva de `exceljs`.
- La lista de productos se carga completa, sin paginar. Con miles de productos conviene paginar `/api/productos`.
- No hay Content-Security-Policy. Agregarla requiere probar en navegador la exportación a PDF y Excel.
- La contraseña de usuarios creados desde la aplicación exige 8 caracteres. Se puede subir a 12.

## Lista de publicación

- [ ] MySQL con las dos bases, bucket privado y variables de Production cargadas en Vercel, sin credenciales reales en Preview.
- [ ] Dominio propio con HTTPS en Vercel; la PC que publica tiene la CLI de Vercel con sesión iniciada y la carpeta vinculada (`vercel link`).
- [ ] `php artisan despliegue:verificar --env=production` sin errores.
- [ ] Versión aprobada etiquetada y `./publicar.ps1 -Version vX.Y.Z` terminado con «publicada».
- [ ] Prueba manual: login, adjunto descargado, movimiento registrado, reporte exportado.
- [ ] Al día siguiente, el respaldo del cron aparece en `respaldo:restaurar --listar --env=production`.
- [ ] Copia de `APP_KEY` y de las credenciales guardada fuera de Vercel.
