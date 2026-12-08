@echo off
rem Start the local WordPress dev server (no Docker, no system PHP).
setlocal
cd /d "%~dp0.."

if not exist ".tools\php\php.exe" (
  echo ERROR: falta .tools\php\php.exe. Ejecuta primero la preparacion del entorno.
  exit /b 1
)

echo.
echo   WP Booking - entorno local
echo   ---------------------------------------------
echo   Sitio:  http://localhost:8080
echo   Admin:  http://localhost:8080/wp-admin/
echo   Usuario: admin   Contrasena: Admin.Local.2026
echo.
echo   Ctrl+C para detener el servidor.
echo.

".tools\php\php.exe" -c ".tools\php\php.ini" -S 127.0.0.1:8080 -t wp dev\router.php
