# Run in Windows PowerShell as Administrator.
$ErrorActionPreference = 'Stop'
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
if (-not ([Security.Principal.WindowsPrincipal]$identity).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Open PowerShell as Administrator, then run this uninstaller.'
}

$installRoot = [Environment]::GetFolderPath('ProgramFiles')
$stateRoot = [Environment]::GetFolderPath('CommonApplicationData')
$serviceName = 'TaskFlowRemoteAgent'
$service = Get-Service -Name $serviceName -ErrorAction SilentlyContinue
if ($service) {
    if ($service.Status -ne 'Stopped') {
        Stop-Service -Name $serviceName -Force
        $service.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(30))
    }
    $service.Dispose()
    $result = & sc.exe delete $serviceName
    if ($LASTEXITCODE -notin @(0, 1060, 1072)) { throw ('Could not remove the TaskFlow service. ' + $result) }
}

foreach ($root in @($installRoot, $stateRoot)) {
    $resolvedRoot = (Resolve-Path -LiteralPath $root).ProviderPath
    $target = Join-Path $resolvedRoot 'TaskFlowAgent'
    if (-not (Test-Path -LiteralPath $target)) { continue }
    $directory = Get-Item -LiteralPath $target -Force
    if ($directory.FullName -ne $target -or -not $directory.PSIsContainer -or ($directory.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw ('Unexpected TaskFlow agent directory: ' + $target)
    }
    Remove-Item -LiteralPath $directory.FullName -Recurse -Force
}

Write-Host 'TaskFlow Agent removed from this PC. If it is still listed in TaskFlow, ask IT to remove its registration.'
