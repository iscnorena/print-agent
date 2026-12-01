# Stops the agent and removes its automatic start. Keeps the folder, config.yaml and .env,
# so instalar.cmd can bring it back; delete the folder by hand to remove everything.

$ErrorActionPreference = 'Stop'
$AgentDir = $PSScriptRoot
. (Join-Path $AgentDir 'comun.ps1')

Stop-Agent $AgentDir
Unregister-AgentAutostart
Write-Host ''
Write-Host 'El agente quedó detenido y ya no arranca solo. La carpeta y la configuración siguen aquí.' -ForegroundColor Green
