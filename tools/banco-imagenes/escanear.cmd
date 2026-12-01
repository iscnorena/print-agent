@echo off
rem Busca imagenes en una carpeta. Arrastra la carpeta sobre este archivo, o escribe la ruta.
cd /d "%~dp0"
py -3 -c "import PIL" 2>nul || py -3 -m pip install --user -q Pillow
py -3 -c "import pillow_heif" 2>nul || py -3 -m pip install --user -q pillow-heif
set "CARPETA=%~1"
if "%CARPETA%"=="" set /p "CARPETA=Ruta de la carpeta con las imagenes: "
py -3 banco.py escanear "%CARPETA%"
pause
