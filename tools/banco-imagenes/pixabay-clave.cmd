@echo off
rem Guarda la clave de la API de Pixabay en esta computadora (no va al repositorio ni a ningun otro lado).
rem Se saca gratis en https://pixabay.com/api/docs/ despues de crear una cuenta.
cd /d "%~dp0"
py -3 banco.py pixabay-clave
pause
