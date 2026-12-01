@echo off
rem Analiza con la IA local las imagenes ya escaneadas: personales o genericas, temas sugeridos y busqueda.
rem Todo ocurre en esta computadora; no se envia nada a internet.
cd /d "%~dp0"
py -3 banco.py ia
pause
