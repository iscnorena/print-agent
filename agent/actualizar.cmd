@echo off
rem Descarga la version nueva del agente desde el servidor y lo reinicia.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0actualizar.ps1"
pause
