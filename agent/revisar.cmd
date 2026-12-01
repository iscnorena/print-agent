@echo off
rem Revisa impresora, SumatraPDF, servidor y token.
cd /d "%~dp0"
".venv\Scripts\python.exe" agent.py --check
pause
