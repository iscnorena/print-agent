@echo off
rem Abre la galeria para revisar las imagenes (solo en esta computadora). Cierra esta ventana para terminar.
cd /d "%~dp0"
py -3 banco.py galeria
