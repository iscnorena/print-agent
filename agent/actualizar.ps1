# Updates the print agent from the server and restarts it. Keeps config.yaml, .env and logs.
# Run it with actualizar.cmd (double click). Nothing here needs administrator rights.

$ErrorActionPreference = 'Stop'
$AgentDir = $PSScriptRoot
Set-Location $AgentDir
. (Join-Path $AgentDir 'comun.ps1')

$venvPython = Join-Path $AgentDir '.venv\Scripts\python.exe'
if (-not (Test-Path $venvPython)) {
    Write-Host 'El agente no está instalado en esta carpeta. Abre instalar.cmd primero.' -ForegroundColor Red
    exit 1
}

Write-Host 'Buscando una versión nueva del agente...' -ForegroundColor Cyan
& $venvPython agent.py --update
$code = $LASTEXITCODE
if ($code -eq 10) { exit 0 }
if ($code -ne 0) {
    Write-Host 'No se actualizó. El agente sigue funcionando con la versión que tenía.' -ForegroundColor Yellow
    exit 1
}

Write-Host ''
Write-Host 'Reiniciando el agente...' -ForegroundColor Cyan
Stop-Agent $AgentDir
& $venvPython -m pip install --disable-pip-version-check --quiet -r requirements.txt
if ($LASTEXITCODE -ne 0) { Write-Host 'No se pudieron instalar los paquetes nuevos; revisa el internet.' -ForegroundColor Yellow }
$mode = if (Get-ScheduledTask -TaskName $AgentTaskName -ErrorAction SilentlyContinue) { 'task' } else { 'startup' }
Start-Agent $AgentDir $mode
Start-Sleep -Seconds 3

& $venvPython agent.py --check
if ($LASTEXITCODE -eq 0) {
    Write-Host 'Listo. El agente ya corre con la versión nueva.' -ForegroundColor Green
} else {
    Write-Host 'El agente se actualizó, pero algo de la revisión falló (arriba dice qué).' -ForegroundColor Yellow
}
