@echo off
rem Arranca el agente ahora, oculto. Si ya esta corriendo, el segundo se cierra solo.
cd /d "%~dp0"
start "" ".venv\Scripts\pythonw.exe" "%~dp0agent.py" --run
echo Agente iniciado.
timeout /t 3 >nul
