@echo off
rem Respaldo manual de la base de produccion. Doble clic para ejecutarlo.
rem Necesita backend\.env.production con los datos reales (ver docs\DESPLIEGUE.md).
chcp 65001 >nul
cd /d "%~dp0backend"
if not exist .env.production (
    echo Falta backend\.env.production. Sin ese archivo no se puede conectar a la base.
    pause
    exit /b 1
)
echo Creando respaldo de la base de produccion...
php artisan respaldo:crear --prefijo=manual --env=production
if errorlevel 1 (
    echo.
    echo El respaldo FALLO. Revisa el mensaje de arriba.
    pause
    exit /b 1
)
echo.
echo Listo. Copia el archivo nuevo a un USB o a Google Drive.
start "" "%~dp0backend\storage\app\private\respaldos"
pause
