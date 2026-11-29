@echo off
rem Instala o actualiza el agente de impresion en esta computadora.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0instalar.ps1"
pause
