# Installs the print agent on this Windows computer, or updates it in place:
#   1. Python 3.10+ and SumatraPDF (with winget when they are missing).
#   2. A private Python environment (.venv) with the agent's packages.
#   3. The setup questions: server, printer token, printer and paper.
#   4. Automatic start, hidden, every time this user signs in to Windows.
# Run it with instalar.cmd (double click). Nothing here needs administrator rights.

$ErrorActionPreference = 'Stop'
$AgentDir = $PSScriptRoot
Set-Location $AgentDir
. (Join-Path $AgentDir 'comun.ps1')

function Write-Step([string] $Text) {
    Write-Host ''
    Write-Host "==> $Text" -ForegroundColor Cyan
}

function Stop-Install([string] $Text) {
    Write-Host ''
    Write-Host "ERROR: $Text" -ForegroundColor Red
    exit 1
}

function Update-SessionPath {
    $env:Path = [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
}

function Find-Python {
    $candidates = @(@{ Exe = 'py'; Pre = @('-3') }, @{ Exe = 'python'; Pre = @() })
    foreach ($candidate in $candidates) {
        if (-not (Get-Command $candidate.Exe -ErrorAction SilentlyContinue)) { continue }
        try {
            $answer = & $candidate.Exe @($candidate.Pre) -c 'import sys; print(sys.version_info >= (3, 10))' 2>$null
        } catch {
            $answer = $null
        }
        if ($answer -eq 'True') { return $candidate }
    }
    return $null
}

function Find-Sumatra {
    $places = @(
        (Join-Path $env:ProgramFiles 'SumatraPDF\SumatraPDF.exe'),
        (Join-Path $env:LOCALAPPDATA 'SumatraPDF\SumatraPDF.exe'),
        (Join-Path $AgentDir 'SumatraPDF.exe')
    )
    if (${env:ProgramFiles(x86)}) { $places += (Join-Path ${env:ProgramFiles(x86)} 'SumatraPDF\SumatraPDF.exe') }
    return $places | Where-Object { Test-Path $_ } | Select-Object -First 1
}

function Install-WithWinget([string] $Id, [string] $Name) {
    if (-not (Get-Command winget -ErrorAction SilentlyContinue)) {
        Stop-Install "No encontré winget para instalar $Name. Instálalo a mano y vuelve a correr instalar.cmd."
    }
    Write-Host "Instalando $Name con winget (puede pedir que aceptes sus términos)..."
    & winget install -e --id $Id --silent
    if ($LASTEXITCODE -ne 0) { Stop-Install "winget no pudo instalar $Name (código $LASTEXITCODE)." }
    Update-SessionPath
}

Write-Host 'Instalador del agente de impresión' -ForegroundColor Green
Write-Host "Carpeta: $AgentDir"

Write-Step 'Python'
$python = Find-Python
if (-not $python) {
    Install-WithWinget 'Python.Python.3.13' 'Python 3.13'
    $python = Find-Python
    if (-not $python) { Stop-Install 'Python se instaló pero no aparece. Cierra esta ventana y vuelve a abrir instalar.cmd.' }
}
Write-Host ('Python: ' + (& $python.Exe @($python.Pre) --version))

Write-Step 'SumatraPDF (el programa que manda los PDF a la impresora)'
$sumatra = Find-Sumatra
if (-not $sumatra) {
    Install-WithWinget 'SumatraPDF.SumatraPDF' 'SumatraPDF'
    $sumatra = Find-Sumatra
    if (-not $sumatra) { Stop-Install 'SumatraPDF se instaló pero no lo encuentro. Copia SumatraPDF.exe a esta carpeta y vuelve a correr instalar.cmd.' }
}
Write-Host "SumatraPDF: $sumatra"

Write-Step 'Deteniendo el agente si ya estaba corriendo'
Stop-Agent $AgentDir

Write-Step 'Paquetes del agente'
$venvPython = Join-Path $AgentDir '.venv\Scripts\python.exe'
$venvWorks = $false
if (Test-Path $venvPython) {
    try { & $venvPython -c 'import sys' 2>$null; $venvWorks = ($LASTEXITCODE -eq 0) } catch { $venvWorks = $false }
}
if (-not $venvWorks) {
    # A .venv copied from another computer points to a Python that is not here.
    if (Test-Path (Join-Path $AgentDir '.venv')) { Remove-Item -Recurse -Force (Join-Path $AgentDir '.venv') }
    & $python.Exe @($python.Pre) -m venv .venv
    if ($LASTEXITCODE -ne 0) { Stop-Install 'No se pudo crear el entorno de Python (.venv).' }
}
& $venvPython -m pip install --disable-pip-version-check --quiet -r requirements.txt
if ($LASTEXITCODE -ne 0) { Stop-Install 'No se pudieron instalar los paquetes. Revisa el internet y vuelve a intentar.' }
Write-Host 'Paquetes listos.'

Write-Step 'Configuración'
$configured = (Test-Path (Join-Path $AgentDir 'config.yaml')) -and (Test-Path (Join-Path $AgentDir '.env'))
$runSetup = $true
if ($configured) {
    $answer = Read-Host 'Ya hay una configuración. ¿Quieres cambiarla (servidor, token o impresora)? [s/N]'
    $runSetup = $answer -match '^(s|si|sí)$'
}
if ($runSetup) {
    & $venvPython agent.py --setup
    if ($LASTEXITCODE -ne 0) { Stop-Install 'La configuración no se terminó. Vuelve a correr instalar.cmd.' }
}

Write-Step 'Arranque automático al entrar a Windows'
$mode = Register-AgentAutostart $AgentDir
if ($mode -eq 'task') {
    Write-Host "Quedó como tarea programada «$AgentTaskName» (se reinicia sola si se cierra)."
} else {
    Write-Host 'Quedó en la carpeta Inicio de Windows (no hubo permiso para crear la tarea programada).'
}

Write-Step 'Iniciando el agente'
Start-Agent $AgentDir $mode
Start-Sleep -Seconds 3

Write-Step 'Revisión'
& $venvPython agent.py --check
$checkOk = ($LASTEXITCODE -eq 0)

Write-Host ''
if ($checkOk) {
    Write-Host 'Listo. El agente ya está esperando trabajos y arrancará solo cada vez que entres a Windows.' -ForegroundColor Green
} else {
    Write-Host 'El agente quedó instalado, pero algo de la revisión falló (arriba dice qué). Corrígelo y usa revisar.cmd.' -ForegroundColor Yellow
}
Write-Host 'Para imprimir una prueba: arrastra un PDF sobre prueba.cmd. Los registros quedan en logs\agent.log.'
