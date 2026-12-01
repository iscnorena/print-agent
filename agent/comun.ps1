# Helpers shared by instalar.ps1 and desinstalar.ps1: start, stop and autostart of the agent.

$AgentTaskName = 'Agente de impresion'
$AgentShortcut = Join-Path ([Environment]::GetFolderPath('Startup')) 'Agente de impresion.lnk'

function Get-AgentScript([string] $AgentDir) { Join-Path $AgentDir 'agent.py' }
function Get-AgentPythonw([string] $AgentDir) { Join-Path $AgentDir '.venv\Scripts\pythonw.exe' }

function Stop-Agent([string] $AgentDir) {
    if (Get-ScheduledTask -TaskName $AgentTaskName -ErrorAction SilentlyContinue) {
        Stop-ScheduledTask -TaskName $AgentTaskName -ErrorAction SilentlyContinue
    }
    # The .venv launcher starts the real Python as a child; both carry agent.py in the command line.
    $script = (Get-AgentScript $AgentDir).ToLower()
    Get-CimInstance Win32_Process -Filter "Name = 'python.exe' OR Name = 'pythonw.exe'" |
        Where-Object { $_.CommandLine -and $_.CommandLine.ToLower().Contains($script) -and $_.CommandLine.Contains('--run') } |
        ForEach-Object {
            Write-Host "Deteniendo el agente (proceso $($_.ProcessId))."
            Invoke-CimMethod -InputObject $_ -MethodName Terminate | Out-Null
        }
}

# Returns 'task' (scheduled task, restarts by itself) or 'startup' (shortcut in the Startup folder).
function Register-AgentAutostart([string] $AgentDir) {
    $pythonw = Get-AgentPythonw $AgentDir
    $arguments = '"' + (Get-AgentScript $AgentDir) + '" --run'
    $user = "$env:USERDOMAIN\$env:USERNAME"
    try {
        $action = New-ScheduledTaskAction -Execute $pythonw -Argument $arguments -WorkingDirectory $AgentDir
        $trigger = New-ScheduledTaskTrigger -AtLogOn -User $user
        $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable `
            -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) -MultipleInstances IgnoreNew
        # Interactive: the printers and SumatraPDF belong to this user's session.
        $principal = New-ScheduledTaskPrincipal -UserId $user -LogonType Interactive -RunLevel Limited
        Register-ScheduledTask -TaskName $AgentTaskName -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Force | Out-Null
        if (Test-Path $AgentShortcut) { Remove-Item $AgentShortcut -Force }
        return 'task'
    } catch {
        $shell = New-Object -ComObject WScript.Shell
        $link = $shell.CreateShortcut($AgentShortcut)
        $link.TargetPath = $pythonw
        $link.Arguments = $arguments
        $link.WorkingDirectory = $AgentDir
        $link.Save()
        return 'startup'
    }
}

function Start-Agent([string] $AgentDir, [string] $Mode) {
    if ($Mode -eq 'task') {
        Start-ScheduledTask -TaskName $AgentTaskName
    } else {
        Start-Process -FilePath (Get-AgentPythonw $AgentDir) -ArgumentList ('"' + (Get-AgentScript $AgentDir) + '"'), '--run' -WorkingDirectory $AgentDir
    }
}

function Unregister-AgentAutostart {
    if (Get-ScheduledTask -TaskName $AgentTaskName -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $AgentTaskName -Confirm:$false
        Write-Host "Se quitó la tarea programada «$AgentTaskName»."
    }
    if (Test-Path $AgentShortcut) {
        Remove-Item $AgentShortcut -Force
        Write-Host 'Se quitó el acceso de la carpeta Inicio.'
    }
}
