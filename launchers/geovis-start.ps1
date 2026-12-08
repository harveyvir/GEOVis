#Requires -Version 5.1
<#
.SYNOPSIS
  GEOVis one-action startup: Docker services + the host agent.

.DESCRIPTION
  Starts everything together: waits for the Docker Desktop engine
  (starting Docker Desktop if it is not running), runs
  `docker compose up -d` in this checkout, then starts the host agent
  if it is not already answering on http://127.0.0.1:18900/health.

  Two deployments, detected from where this checkout lives:
    - Native Windows (checkout on a Windows drive, e.g. C:\...):
      everything runs on Windows — Docker Desktop, and the agent
      under the Python with Playwright (the GEO conda env).
    - WSL (checkout inside a distro, i.e. a \\wsl$\... path):
      hands off to launchers/geovis-start.sh inside that distro,
      which does the same steps there. With Docker Engine in the
      distro, the app reaches the WSL agent through host-gateway.
      Windows provides only Chrome and built-in PowerShell; Python
      and Playwright stay in WSL. See collectors/AGENT.md for the
      different routing needed with an external Docker engine.

  The agent needs a Python with Playwright (the GEO conda env). The
  launcher prefers `conda run -n GEO python` when that env exists,
  else the `py -3` / `python` that imports Playwright. If none is
  found it refuses to start a useless agent — set up the GEO env
  first (see collectors/LOCAL_TEST.md). No config editing, no token
  copying: the agent generates its token on first run and the app
  reads it from collectors/agent.json automatically.

.PARAMETER Install
  Register this launcher to run at sign-in: a logon scheduled task
  named GEOVis (no admin rights needed; visible in Task Scheduler,
  removable with -Uninstall).

.PARAMETER Uninstall
  Remove the sign-in registration.

.PARAMETER DryRun
  Print what would happen; start nothing, change nothing.
  Read-only probes (docker info, the health check, the Python
  search) still run so the plan is accurate.

.PARAMETER AgentOnly
  Start only the Windows browser agent. Use when Docker services
  are managed separately, for example by Docker Engine inside WSL.
  Windows does not need Docker installed in this mode. -Install
  preserves this mode in the sign-in task.
#>
param(
    [switch]$Install,
    [switch]$Uninstall,
    [switch]$DryRun,
    [switch]$AgentOnly
)

$ErrorActionPreference = 'Stop'

$Checkout = Split-Path $PSScriptRoot -Parent
$AgentScript = Join-Path $Checkout 'collectors\geovis_agent.py'
$AgentUrl = 'http://127.0.0.1:18900/health'
$TaskName = 'GEOVis'

function Write-Info {
    param([string]$Message)
    Write-Host "geovis-start: $Message"
}

function Test-AgentUp {
    try {
        $response = Invoke-WebRequest -Uri $AgentUrl -UseBasicParsing -TimeoutSec 2 -ErrorAction Stop
        return ($response.StatusCode -eq 200)
    }
    catch {
        return $false
    }
}

function Wait-AgentUp {
    param([int]$Seconds = 20)
    $waited = 0
    while ($waited -lt $Seconds) {
        if (Test-AgentUp) { return $true }
        Start-Sleep -Seconds 2
        $waited += 2
    }
    return $false
}

function Wait-Docker {
    param([int]$Seconds = 120)
    $waited = 0
    while ($waited -lt $Seconds) {
        docker info *> $null
        if ($LASTEXITCODE -eq 0) { return $true }
        Start-Sleep -Seconds 5
        $waited += 5
    }
    return $false
}

# If the checkout lives inside WSL, return @{ Distro; LinuxPath };
# otherwise return $null. Detects both \\wsl$\<distro>\... and
# \\wsl.localhost\<distro>\... forms.
function Get-WslCheckout {
    if ($Checkout -match '^\\\\wsl(\$|\.localhost)\\([^\\]+)\\(.*)$') {
        $rest = $Matches[3] -replace '\\', '/'
        return @{ Distro = $Matches[2]; LinuxPath = "/$rest" }
    }
    return $null
}

# The Python the agent must run under: it shells out to the collector
# tools, so it needs the Playwright interpreter. Returns
# @{ Exe; Args; Desc } or $null.
function Test-AgentPython {
    param([string]$Exe, [string[]]$Arguments = @())
    try {
        & $Exe @Arguments -c "import playwright" *> $null
        return ($LASTEXITCODE -eq 0)
    }
    catch {
        # Missing environments and Windows' Store python alias can
        # emit stderr as a terminating error under PowerShell 5.1.
        return $false
    }
}

function Find-AgentPython {
    $conda = Get-Command conda -ErrorAction SilentlyContinue
    if ($null -ne $conda) {
        if (Test-AgentPython -Exe 'conda' -Arguments @('run', '-n', 'GEO', 'python')) {
            return @{ Exe = $conda.Source; Args = @('run', '-n', 'GEO', 'python'); Desc = 'conda run -n GEO python' }
        }
    }
    $py = Get-Command py -ErrorAction SilentlyContinue
    if ($null -ne $py) {
        if (Test-AgentPython -Exe 'py' -Arguments @('-3')) {
            return @{ Exe = $py.Source; Args = @('-3'); Desc = 'py -3' }
        }
    }
    $python = Get-Command python -ErrorAction SilentlyContinue
    if ($null -ne $python) {
        if (Test-AgentPython -Exe 'python') {
            return @{ Exe = $python.Source; Args = @(); Desc = 'python' }
        }
    }
    return $null
}

function Ensure-Docker {
    $docker = Get-Command docker -ErrorAction SilentlyContinue
    if ($null -eq $docker) {
        if ($DryRun) {
            Write-Info '[dry-run] would need: a docker CLI (Docker Desktop) — none found here'
            return
        }
        throw 'docker is not installed. Install Docker Desktop, then run this again.'
    }
    docker info *> $null
    if ($LASTEXITCODE -eq 0) {
        Write-Info 'Docker engine is up.'
        return
    }
    if ($DryRun) {
        Write-Info '[dry-run] would: start Docker Desktop and wait up to 2 minutes for the engine'
        return
    }
    $desktopExe = Join-Path $env:ProgramFiles 'Docker\Docker\Docker Desktop.exe'
    if (-not (Test-Path $desktopExe)) {
        throw 'Docker Desktop is not running and was not found at the usual location. Start Docker Desktop, then run this again.'
    }
    Write-Info 'Starting Docker Desktop...'
    Start-Process -FilePath $desktopExe
    if (Wait-Docker -Seconds 120) {
        Write-Info 'Docker engine is up.'
        return
    }
    throw 'Docker Desktop did not come up within 2 minutes. Start it by hand, then run this again.'
}

function Invoke-ComposeUp {
    $composeFile = Join-Path $Checkout 'docker-compose.yml'
    if ($DryRun) {
        Write-Info "[dry-run] would: docker compose -f $composeFile up -d"
        return
    }
    Write-Info 'Starting Docker services...'
    & docker compose -f $composeFile up -d
    if ($LASTEXITCODE -ne 0) {
        throw "'docker compose up -d' failed. See the output above."
    }
}

function Ensure-Agent {
    if (Test-AgentUp) {
        Write-Info "Host agent is already running ($AgentUrl)."
        return
    }
    $python = Find-AgentPython
    if ($null -eq $python) {
        if ($DryRun) {
            Write-Info '[dry-run] would need: a Python with Playwright (the GEO conda env) — none found here'
            return
        }
        throw 'No Python with Playwright found. Set up the GEO conda env first (see collectors/LOCAL_TEST.md) — starting the agent without it would leave collection broken.'
    }
    if ($DryRun) {
        Write-Info "[dry-run] would: start the host agent with: $($python.Desc) $AgentScript"
        return
    }
    $logDir = Join-Path $Checkout 'storage\logs'
    New-Item -ItemType Directory -Force -Path $logDir *> $null
    $outLog = Join-Path $logDir 'geovis-agent.out.log'
    $errLog = Join-Path $logDir 'geovis-agent.err.log'
    # Start-Process redirection needs fresh files; the .sh launcher
    # appends instead, but a failed start here must not be caused
    # by a stale log file.
    if (Test-Path $outLog) { Remove-Item $outLog }
    if (Test-Path $errLog) { Remove-Item $errLog }
    Write-Info "Starting the host agent ($($python.Desc))..."
    # Start-Process detaches: the agent keeps running after this script exits.
    $allArgs = $python.Args + @($AgentScript)
    Start-Process -FilePath $python.Exe -ArgumentList $allArgs -WindowStyle Hidden `
        -RedirectStandardOutput $outLog -RedirectStandardError $errLog
    if (Wait-AgentUp -Seconds 20) {
        Write-Info "Host agent is up ($AgentUrl)."
        return
    }
    throw "The host agent did not answer within 20 seconds. See $errLog."
}

function Install-Launcher {
    $scriptPath = Join-Path $PSScriptRoot 'geovis-start.ps1'
    $taskArguments = '-ExecutionPolicy Bypass -WindowStyle Hidden -File "' + $scriptPath + '"'
    if ($AgentOnly) {
        $taskArguments += ' -AgentOnly'
    }
    if ($DryRun) {
        Write-Info "[dry-run] would: register logon scheduled task '$TaskName' running powershell.exe $taskArguments"
        return
    }
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' `
        -Argument $taskArguments
    $trigger = New-ScheduledTaskTrigger -AtLogOn
    # One hour, not ten minutes: a first run can spend a while
    # pulling Docker images, and the task must not be killed mid-pull.
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
        -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 1)
    Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger `
        -Settings $settings -Description 'GEOVis: start Docker services and the host agent at sign-in.' -Force *> $null
    Write-Info "Installed sign-in task '$TaskName' (runs this launcher at logon)."
}

function Uninstall-Launcher {
    $task = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    if ($DryRun) {
        Write-Info "[dry-run] would: remove the logon scheduled task '$TaskName' (if it exists)"
        return
    }
    if ($null -ne $task) {
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
        Write-Info "Removed the sign-in task '$TaskName'."
    }
    else {
        Write-Info "No sign-in task '$TaskName' was installed."
    }
}

# --- main -----------------------------------------------------------------

if ($Install -and $Uninstall) {
    throw '--Install and --Uninstall cannot be combined.'
}

if ($Uninstall) {
    Uninstall-Launcher
    exit 0
}

$wsl = Get-WslCheckout
if ($AgentOnly -and $null -ne $wsl) {
    throw 'For a Windows agent, run -AgentOnly from a checkout on a Windows drive, such as D:\daily\personal\geovis, rather than a WSL UNC path.'
}
if ($null -ne $wsl) {
    Write-Info "Checkout lives inside WSL ($($wsl.Distro)); handing off to bash in that distro."
    Write-Info 'The agent and Python dependencies stay in WSL; Windows supplies Chrome. Docker Engine in that distro reaches the agent via host-gateway. See collectors/AGENT.md for external Docker engines.'
    $shPath = "$($wsl.LinuxPath)/launchers/geovis-start.sh"
    if ($Install) {
        # The scheduled task covers future sign-ins; the handoff
        # itself just starts things now, without --install.
        Install-Launcher
    }
    if ($DryRun) {
        Write-Info "[dry-run] would: wsl -d $($wsl.Distro) -- bash $shPath --dry-run"
        exit 0
    }
    & wsl -d $wsl.Distro -- bash $shPath
    exit $LASTEXITCODE
}

if (-not $AgentOnly) {
    Ensure-Docker
    Invoke-ComposeUp
}
if ($Install) {
    Install-Launcher
}
Ensure-Agent

if ($DryRun) {
    Write-Info 'Dry run complete. Nothing was started or installed.'
}
else {
    Write-Info 'Done. Host agent is running. The Accounts page shows Online once the app can reach port 18900.'
}
