@echo off
rem Prepara esta computadora para el banco de imagenes: Python, Pillow y la IA local (CLIP en CPU).
rem Descarga una sola vez unos 2 GB (PyTorch y el modelo). Despues todo funciona sin internet.
cd /d "%~dp0"
py -3 --version >nul 2>nul
if errorlevel 1 (
  echo Instalando Python...
  winget install -e --id Python.Python.3.12 --silent
  echo.
  echo Cierra esta ventana y vuelve a abrir instalar.cmd para continuar.
  pause
  exit /b
)
echo Instalando paquetes de imagenes...
py -3 -m pip install --user -q --upgrade pip
py -3 -m pip install --user -q -r requirements.txt
if errorlevel 1 goto error
echo Instalando la IA local (PyTorch para CPU y CLIP multilingue)...
py -3 -m pip install --user -q torch --index-url https://download.pytorch.org/whl/cpu
if errorlevel 1 goto error
py -3 -m pip install --user -q -r requirements-ia.txt
if errorlevel 1 goto error
echo Descargando el modelo (solo esta vez)...
py -3 banco.py ia --solo-descargar
if errorlevel 1 goto error
echo.
echo Listo. Ahora: escanear.cmd, luego ia.cmd y luego galeria.cmd.
pause
exit /b
:error
echo.
echo Algo fallo. Revisa el internet y vuelve a correr instalar.cmd.
pause
