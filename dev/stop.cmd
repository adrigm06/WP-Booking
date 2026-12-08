@echo off
rem Stop the local WordPress dev server listening on 127.0.0.1:8080.
setlocal
set FOUND=0
for /f "tokens=5" %%p in ('netstat -ano ^| findstr /R /C:"TCP.*127.0.0.1:8080.*LISTENING"') do (
  echo Deteniendo proceso PID %%p ...
  taskkill /PID %%p /F >nul 2>&1
  set FOUND=1
)
if "%FOUND%"=="0" echo No hay ningun servidor escuchando en el puerto 8080.
