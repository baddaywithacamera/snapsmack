# SNAPSMACK_EOF_HEADER: last non-empty line must be # ===== SNAPSMACK EOF =====
param([Parameter(Mandatory = $true)][string]$Executable)

function Get-InstalledHqProcess([string]$Target) {
    $name = [IO.Path]::GetFileNameWithoutExtension($Target)
    foreach ($process in (Get-Process -ErrorAction Stop)) {
        if ($process.ProcessName -ine $name) { continue }
        try {
            $imagePath = $process.MainModule.FileName
            if ([string]::IsNullOrWhiteSpace($imagePath)) {
                throw 'The executable path for SNAP HQ could not be read.'
            }
            if ($imagePath -ieq $Target) { $process }
        } catch {
            if (!$process.HasExited) { throw }
        }
    }
}

function Confirm-HqClosed([string]$Target) {
    $running = @(Get-InstalledHqProcess $Target)
    if (!$running) { return $true }

    $answer = Read-Host 'SNAP HQ is still running and may be minimized. Quit SNAP HQ before installing? [y/N]'
    if ($answer -notmatch '^\s*y(?:es)?\s*$') { return $false }

    foreach ($process in $running) {
        if (!$process.HasExited) { [void]$process.CloseMainWindow() }
    }
    $deadline = [Diagnostics.Stopwatch]::StartNew()
    do {
        if (!(Get-InstalledHqProcess $Target)) { return $true }
        Start-Sleep -Milliseconds 250
    } while ($deadline.Elapsed.TotalSeconds -lt 8)

    return $false
}

if ($MyInvocation.InvocationName -ne '.') {
    try {
        if (Confirm-HqClosed ([IO.Path]::GetFullPath($Executable))) { exit 0 }
    } catch {
        Write-Host 'The installer could not confirm that SNAP HQ is closed.'
    }
    Write-Host 'Installation stopped. Use Quit SNAP HQ in the notification area or close its window, then run the installer again.'
    exit 1
}

# ===== SNAPSMACK EOF =====
