<#
.SYNOPSIS
Publica en Vercel una versión aprobada sin perder datos ni adjuntos.

.DESCRIPTION
Vercel no da consola en el servidor, así que los pasos de base de datos se ejecutan desde este
equipo contra la base de producción, con las variables de backend/.env.production
(vercel env pull trae los valores normales; los Secret se completan a mano, ver docs/DESPLIEGUE.md).

1. Cambia a la etiqueta aprobada e instala las dependencias de PHP.
2. Ensaya la actualización sobre la base de ensayo (respaldo:ensayar).
3. Activa el modo mantenimiento (compartido por todas las instancias), guarda la huella y respalda.
4. Migra la base de producción.
5. Publica: empuja la etiqueta a la rama de producción de Vercel y espera a que esté activa.
6. Comprueba que los datos y adjuntos no cambiaron y verifica la configuración.
7. Desactiva el modo mantenimiento.
Si algo falla, la aplicación queda en mantenimiento y se muestra cómo volver atrás.

.EXAMPLE
./publicar.ps1 -Version v1.0.0
./publicar.ps1 -Version v1.0.0 -Simular   # todo menos publicar en Vercel
#>
param(
    [Parameter(Mandatory = $true)][string]$Version,
    [string]$RamaProduccion = 'produccion',
    [switch]$SinEnsayo,
    [switch]$Simular,
    [int]$EsperaMinutos = 20,
    [string]$Php
)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

function Paso([string]$texto) { Write-Host "`n==> $texto" -ForegroundColor Cyan }
function Artisan {
    Invoke-Nativo $script:Php artisan @args --env=production
    if ($LASTEXITCODE) { throw "Falló: php artisan $($args -join ' ')" }
}
# Windows PowerShell 5.1 convierte en error cualquier línea que un programa escriba en stderr
# (git y composer informan su progreso por ahí). Se muestran como texto y se decide por $LASTEXITCODE.
function Invoke-Nativo {
    $anterior = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $programa, $argumentos = $args
        & $programa @argumentos 2>&1 | ForEach-Object { Write-Host "$_" }
    } finally { $ErrorActionPreference = $anterior }
}
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

if (!$Php) { $Php = (Get-Command php -ErrorAction SilentlyContinue).Source }
if (!$Php) { $Php = Get-ChildItem 'C:\wamp64\bin\php\php8.4*\php.exe' -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1 -ExpandProperty FullName }
if (!$Php) { throw 'No se encontró PHP 8.4.' }
$script:Php = $Php

if (git status --porcelain --untracked-files=no) { throw 'Hay cambios sin confirmar. Guárdalos antes de publicar.' }
$entorno = Join-Path $PSScriptRoot 'backend/.env.production'
if (!(Test-Path $entorno)) { throw 'Falta backend/.env.production. Ejecuta vercel env pull backend/.env.production --environment=production y completa los valores Secret (docs/DESPLIEGUE.md).' }
$url = ((Get-Content $entorno | Where-Object { $_ -match '^APP_URL=' }) -replace '^APP_URL=', '').Trim('"', ' ').TrimEnd('/')
if ($url -notmatch '^https://') { throw "APP_URL de backend/.env.production debe usar https:// ($url)." }
$sinCompletar = Get-Content $entorno | Where-Object { $_ -match '^(APP_KEY|CRON_SECRET|DB_HOST|DB_USERNAME|DB_PASSWORD|RESPALDO_S3_KEY|RESPALDO_S3_SECRET)=\s*("?\[SENSITIVE\]"?)?\s*$' } | ForEach-Object { ($_ -split '=')[0] }
if ($sinCompletar) { throw "Completa en backend/.env.production los valores reales de: $($sinCompletar -join ', ') (vercel env pull no trae los valores Secret)." }

$ramaOriginal = git rev-parse --abbrev-ref HEAD
$enMantenimiento = $false
$empujado = $false
$huella = Join-Path $PSScriptRoot 'backend/storage/app/private/respaldos/huella-antes-publicacion.json'

try {
    Paso "Versión $Version"
    Invoke-Nativo git fetch --tags --force --quiet origin
    if ($LASTEXITCODE) { throw 'No se pudo consultar origin.' }
    $commit = (git rev-parse "$Version^{commit}").Trim()
    if ($LASTEXITCODE) { throw "No existe la versión $Version." }
    Invoke-Nativo git checkout --quiet $commit
    if ($LASTEXITCODE) { throw "No se pudo cambiar a $Version." }

    Push-Location backend
    try {
        Invoke-Nativo composer install --no-interaction --no-progress --quiet
        if ($LASTEXITCODE) { throw 'Falló composer install.' }

        if (!$SinEnsayo) {
            Paso 'Ensayo de la actualización sobre la base de ensayo'
            Artisan respaldo:ensayar --force
        }

        Paso 'Modo mantenimiento, huella y respaldo'
        Artisan down --retry=30
        $enMantenimiento = $true
        Artisan respaldo:huella "--guardar=$huella"
        Artisan respaldo:crear --prefijo=previo-publicacion

        Paso 'Migraciones en producción'
        Artisan migrate --force
    } finally { Pop-Location }

    if ($Simular) {
        Write-Warning "Simulación: no se publica $Version en Vercel."
    } else {
        Paso "Publicación en Vercel (rama $RamaProduccion)"
        Invoke-Nativo git push --force origin "${commit}:refs/heads/$RamaProduccion"
        if ($LASTEXITCODE) { throw "No se pudo actualizar la rama $RamaProduccion." }
        $empujado = $true
        $corto = $commit.Substring(0, 12)
        $limite = (Get-Date).AddMinutes($EsperaMinutos)
        do {
            Start-Sleep -Seconds 15
            try { $activo = (Invoke-RestMethod "$url/api/version" -TimeoutSec 10).commit } catch { $activo = $null }
            Write-Host "  versión activa: $activo (esperando $corto)"
        } until ($activo -eq $corto -or (Get-Date) -gt $limite)
        if ($activo -ne $corto) { throw "Vercel no activó $Version en $EsperaMinutos minutos. Revisa el despliegue en Vercel." }
    }

    Push-Location backend
    try {
        Paso 'Datos y adjuntos tras el redespliegue'
        Artisan respaldo:huella "--comparar=$huella"
        Paso 'Verificación de producción'
        Artisan despliegue:verificar
        Paso 'Fin del mantenimiento'
        Artisan up
        $enMantenimiento = $false
    } finally { Pop-Location }

    Write-Host "`n$Version publicada en $url" -ForegroundColor Green
} catch {
    Write-Host "`n!!  $($_.Exception.Message)" -ForegroundColor Red
    if ($enMantenimiento) {
        Write-Host '    La aplicación sigue en mantenimiento. Para volver atrás:' -ForegroundColor Yellow
        if ($empujado) { Write-Host '    - en Vercel, Deployments: "Instant Rollback" al despliegue anterior;' -ForegroundColor Yellow }
        Write-Host '    - si la migración dañó datos: cd backend; php artisan respaldo:restaurar previo-publicacion-<fecha>.json.gz --env=production' -ForegroundColor Yellow
        Write-Host '      (php artisan respaldo:restaurar --listar --env=production muestra los disponibles);' -ForegroundColor Yellow
        Write-Host '    - al terminar: php artisan up --env=production' -ForegroundColor Yellow
    }
    exit 1
} finally {
    git checkout --quiet $ramaOriginal 2>$null
}
