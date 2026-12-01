@echo off
rem Arrastra un PDF sobre este archivo para imprimir una prueba en blanco y negro.
cd /d "%~dp0"
if "%~1"=="" (
  echo Arrastra un PDF sobre prueba.cmd para imprimirlo.
) else (
  ".venv\Scripts\python.exe" agent.py --test-print "%~1"
)
pause
