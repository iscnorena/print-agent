@echo off
rem Copia las imagenes que sirven, ordenadas por tema, a una carpeta.
cd /d "%~dp0"
set "DESTINO=%~1"
if "%DESTINO%"=="" set "DESTINO=%USERPROFILE%\BancoImagenes\listas"
py -3 banco.py exportar "%DESTINO%"
start "" "%DESTINO%"
pause
