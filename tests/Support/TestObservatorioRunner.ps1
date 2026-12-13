param([string]$Custodia, [string]$Caso, [string]$Directorio)
$ErrorActionPreference = 'Stop'
$env:GIT_OPTIONAL_LOCKS = '0'
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..'))
$realGit = @(Get-Command git -CommandType Application)[0].Source
$shell = (Get-Process -Id $PID).Path
$runner = Join-Path $PSScriptRoot 'RunObservatorio.ps1'

# Each simulated Git state lives in its own process. Never dirty the real tree.
if ($Caso) {
    function global:git {
        $arguments = @($args)
        $key = $arguments -join ' '
        Add-Content -LiteralPath (Join-Path $Directorio 'git-calls.log') -Value $key
        $global:LASTEXITCODE = 0
        if ($Caso -eq 'git-unavailable') { throw 'Simulated Git unavailable' }
        if ($key -eq 'rev-parse --show-toplevel') {
            if ($Caso -eq 'root-error') { $global:LASTEXITCODE = 128; return }
            if ($Caso -eq 'wrong-root') { return [IO.Path]::GetPathRoot($root) }
        }
        if ($key -eq 'branch --show-current') {
            if ($Caso -eq 'branch-error') { $global:LASTEXITCODE = 128; return }
            if ($Caso -eq 'wrong-branch') { return 'main' }
        }
        if ($key -eq 'remote get-url origin' -and $Caso -eq 'wrong-repo') { return 'https://example.invalid/other.git' }
        if ($key -eq 'rev-parse --verify HEAD') {
            if ($Caso -eq 'head-error') { $global:LASTEXITCODE = 128; return }
            if ($Caso -eq 'head-empty') { return }
            if ($Caso -eq 'head-invalid') { return 'not-a-commit' }
        }
        if ($key -eq 'status --porcelain=v1 -uall') {
            switch ($Caso) {
                'staged' { return 'M  synthetic-control.php' }
                'unstaged' { return ' M synthetic-control.php' }
                'untracked' { return '?? synthetic-control.php' }
                'status-error' { $global:LASTEXITCODE = 128; return }
            }
        }
        & $realGit @arguments
        $global:LASTEXITCODE = $LASTEXITCODE
    }
    # A clean control must reach this barrier. No PHP/Node process is launched.
    function global:Get-Command {
        param([string]$Name, [object]$CommandType)
        if ($Name -in @('php', 'node', 'npm', 'npm.cmd')) {
            Set-Content -LiteralPath (Join-Path $Directorio 'executable-barrier.txt') -Value $Name
            throw 'CONTROL: executable lookup reached; execution intentionally intercepted.'
        }
        Microsoft.PowerShell.Core\Get-Command @PSBoundParameters
    }
    try { & $runner -Custodia $Custodia -Compilar -Etiqueta 'C-control-interceptado' }
    catch { Write-Output $_.Exception.Message; exit 1 }
    exit 99
}

if ([IO.Path]::GetFullPath((Get-Location).Path) -ne $root) { throw 'STOP: control desde worktree exclusivo.' }
$head = & $realGit rev-parse --verify HEAD
if ($LASTEXITCODE -ne 0 -or $head -notmatch '^[0-9a-f]{40}$') { throw 'STOP: identidad del control no acreditada.' }
$status = @(& $realGit status --porcelain=v1 -uall)
if ($LASTEXITCODE -ne 0 -or $status.Count -gt 0) { throw 'STOP: control requiere código real limpio.' }
$paths = @(& $realGit ls-files)
if ($LASTEXITCODE -ne 0 -or $paths.Count -eq 0) { throw 'STOP: inventario no acreditado.' }
$files = @($paths | Sort-Object | ForEach-Object { [pscustomobject]@{path=$_;sha256=(Get-FileHash -LiteralPath (Join-Path $root $_)).Hash} })
if (-not $Custodia -or -not (Test-Path -LiteralPath $Custodia -PathType Leaf)) { throw 'STOP: custodia requerida.' }
$id = 'C-runner-control-' + [DateTimeOffset]::UtcNow.ToString('yyyyMMddTHHmmssZ') + '-' + [guid]::NewGuid().ToString('N').Substring(0,8)
$directory = Join-Path $root ('storage/logs/observatorio-v02/' + $id)
New-Item -ItemType Directory -Path $directory | Out-Null
$started = [DateTimeOffset]::UtcNow
$cases = @('staged','unstaged','untracked','git-unavailable','root-error','wrong-root','branch-error','wrong-branch','wrong-repo','head-error','head-empty','head-invalid','status-error','clean-control')
$results = @(foreach ($case in $cases) {
    $caseDirectory = Join-Path $directory $case
    New-Item -ItemType Directory -Path $caseDirectory | Out-Null
    & $shell -NoProfile -File $PSCommandPath -Custodia $Custodia -Caso $case -Directorio $caseDirectory *> (Join-Path $caseDirectory 'console.log')
    $exitCode = $LASTEXITCODE
    $barrier = Test-Path -LiteralPath (Join-Path $caseDirectory 'executable-barrier.txt')
    $log = Get-Content -Raw -LiteralPath (Join-Path $caseDirectory 'console.log')
    $expected = if ($case -eq 'clean-control') { $barrier -and $log.Contains('CONTROL:') } else { -not $barrier -and $log.Contains('STOP:') }
    [pscustomobject]@{case=$case;childExitCode=$exitCode;passed=($exitCode -eq 1 -and $expected);executableLookupReached=$barrier;phpStarted=$false;phpunitStarted=$false;buildStarted=$false;simulationOnly=$true}
})
$finalHead = & $realGit rev-parse --verify HEAD
$headExit = $LASTEXITCODE
$finalStatus = @(& $realGit status --porcelain=v1 -uall)
$statusExit = $LASTEXITCODE
$changed = @($files | Where-Object { -not (Test-Path -LiteralPath (Join-Path $root $_.path) -PathType Leaf) -or (Get-FileHash -LiteralPath (Join-Path $root $_.path)).Hash -ne $_.sha256 })
$passed = @($results | Where-Object { -not $_.passed }).Count -eq 0 -and $headExit -eq 0 -and $statusExit -eq 0 -and $head -eq $finalHead -and $finalStatus.Count -eq 0 -and $changed.Count -eq 0
[pscustomobject]@{
    cut='C';id=$id;head=$head;finalHead=$finalHead;dirty=$false;status=$status;finalStatus=$finalStatus
    trackedFiles=$files;changedDuringRun=$changed;cases=$results;exitCode=$(if($passed){0}else{1})
    method='Git function shim in isolated child process; executable lookup intercepted; real tree never dirtied; clean positive execution supplied separately by official runner.'
    startLaPaz=[TimeZoneInfo]::ConvertTimeBySystemTimeZoneId($started,'America/La_Paz').ToString('O')
    endLaPaz=[TimeZoneInfo]::ConvertTimeBySystemTimeZoneId([DateTimeOffset]::UtcNow,'America/La_Paz').ToString('O')
} | ConvertTo-Json -Depth 7 | Set-Content -LiteralPath (Join-Path $directory 'runner-control.json') -Encoding utf8
$results | Format-Table -AutoSize
Write-Output "EVIDENCE_DIRECTORY=$directory"
if (-not $passed) { throw 'STOP: falló prueba aislada del runner.' }
