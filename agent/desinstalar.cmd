@echo off
rem Detiene el agente y quita su arranque automatico (deja la carpeta y la configuracion).
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0desinstalar.ps1"
pause
