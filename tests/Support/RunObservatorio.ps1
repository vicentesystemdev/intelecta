param([switch]$Regresiones, [string]$Filtro, [switch]$Compilar, [string]$Custodia, [string]$Etiqueta = 'ejecucion')
$ErrorActionPreference = 'Stop'
$env:GIT_OPTIONAL_LOCKS = '0'
function Read-ObservatorioGit {
    $gitArguments = @($args)
    try { $output = @(& git @gitArguments 2>&1) }
    catch { throw 'STOP: no se puede acreditar identidad/estado Git.' }
    if ($LASTEXITCODE -ne 0) { throw 'STOP: Git no acredita identidad/estado.' }
    return $output
}
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..'))
if ([IO.Path]::GetFullPath((Get-Location).Path) -ne $root) { throw 'STOP: ejecutar desde el worktree exclusivo.' }
$gitRoot = @(Read-ObservatorioGit @('rev-parse', '--show-toplevel'))
if ($gitRoot.Count -ne 1 -or [IO.Path]::GetFullPath($gitRoot[0]) -ne $root) { throw 'STOP: raíz Git no acreditada.' }
if ((Read-ObservatorioGit @('branch', '--show-current')) -ne 'codex/obs-inc1-observatorio') { throw 'STOP: rama no autorizada.' }
if ((Read-ObservatorioGit @('remote', 'get-url', 'origin')) -ne 'https://github.com/vicentesystemdev/intelecta.git') { throw 'STOP: repositorio no autorizado.' }
$initialHead = @(Read-ObservatorioGit @('rev-parse', '--verify', 'HEAD'))
if ($initialHead.Count -ne 1 -or $initialHead[0] -notmatch '^[0-9a-f]{40}$') { throw 'STOP: HEAD no acreditado.' }
$initialStatus = @(Read-ObservatorioGit @('status', '--porcelain=v1', '-uall'))
if ($initialStatus.Count -gt 0) { throw 'STOP: árbol inicialmente sucio (staged/unstaged/untracked); no iniciar PHP/PHPUnit/build.' }
if ($Regresiones -and $Compilar) { throw 'STOP: seleccionar una ejecución.' }
if ($Etiqueta -notmatch '^[a-zA-Z0-9-]+$') { throw 'STOP: etiqueta inválida.' }
if (-not $Custodia -or -not (Test-Path -LiteralPath $Custodia -PathType Leaf)) { throw 'STOP: se requiere manifiesto de custodia del primer corte.' }
$custodyManifest = Get-Content -Raw -LiteralPath $Custodia | ConvertFrom-Json
if ($custodyManifest.artifacts.Count -ne 6) { throw 'STOP: custodia incompleta.' }
foreach ($artifact in $custodyManifest.artifacts) {
    if ((Get-FileHash -LiteralPath $artifact.originalPath -Algorithm SHA256).Hash -ne $artifact.originalSha256 -or
        (Get-FileHash -LiteralPath $artifact.custodyPath -Algorithm SHA256).Hash -ne $artifact.copySha256) { throw 'STOP: evidencia del primer corte alterada.' }
}
foreach ($path in @('.env', '.env.testing', '.env.local', '.env.production', 'bootstrap/cache/config.php', 'bootstrap/cache/observatorio-no-config.php')) {
    if (Test-Path -LiteralPath (Join-Path $root $path)) { throw "STOP: configuración inesperada $path" }
}
$phpPath = (Get-Command php -CommandType Application).Source
$extensionPath = Join-Path (Split-Path $phpPath) 'ext'
$phpOptions = @('-n', '-d', "extension_dir=$extensionPath", '-d', 'extension=pdo_sqlite', '-d', 'extension=sqlite3', '-d', 'extension=mbstring', '-d', 'extension=fileinfo', '-d', 'extension=openssl', '-d', 'allow_url_fopen=0', '-d', 'disable_functions=exec,shell_exec,system,passthru,popen,proc_open,fsockopen,pfsockopen,stream_socket_client')
$driver = & $phpPath @phpOptions -r 'echo implode(",", PDO::getAvailableDrivers());'
if ($LASTEXITCODE -ne 0 -or $driver -ne 'sqlite') { throw 'STOP: PDO debe ofrecer solamente SQLite.' }
if (-not (Select-String -LiteralPath (Join-Path $PSScriptRoot 'observatorio-bootstrap.php') -SimpleMatch "'DB_DATABASE' => ':memory:'" -Quiet)) { throw 'STOP: revisar bootstrap de aislamiento.' }
$env:PAO_DISABLE = '1'
$env:npm_config_cache = Join-Path $root 'storage\framework\cache\npm-cache'
$env:npm_config_update_notifier = 'false'
$id = $Etiqueta + '-' + [DateTimeOffset]::UtcNow.ToString('yyyyMMddTHHmmssZ') + '-' + [guid]::NewGuid().ToString('N').Substring(0, 8)
$directory = Join-Path $root ('storage\logs\observatorio-v02\' + $id)
if (Test-Path -LiteralPath $directory) { throw 'STOP: destino ocupado; nunca sobrescribir evidencias.' }
New-Item -ItemType Directory -Path $directory | Out-Null
$env:OBS_EVIDENCE_DIR = $directory
$probeCode = 'require "tests/Support/observatorio-bootstrap.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $db=Illuminate\Support\Facades\DB::connection(); $file=Illuminate\Support\Facades\DB::selectOne("PRAGMA database_list")->file; if($db->getDriverName()!=="sqlite" || $db->getDatabaseName()!==":memory:" || $file!==""){throw new RuntimeException("STOP: destino no efimero");} echo json_encode(["driver"=>$db->getDriverName(),"database"=>$db->getDatabaseName(),"file"=>$file,"pdoDrivers"=>PDO::getAvailableDrivers(),"environment"=>$app->environment(),"cache"=>config("cache.default"),"session"=>config("session.driver"),"mail"=>config("mail.default"),"queue"=>config("queue.default")]);'
$isolation = & $phpPath @phpOptions -r $probeCode
if ($LASTEXITCODE -ne 0) { throw 'STOP: falló comprobación efectiva previa al test.' }
$isolation | Set-Content -LiteralPath (Join-Path $directory 'isolation.json') -Encoding utf8
$tracked = @(Read-ObservatorioGit @('ls-files'))
if ($tracked.Count -eq 0) { throw 'STOP: inventario de código vacío.' }
$code = @($tracked | Sort-Object | ForEach-Object { [pscustomobject]@{path=$_;sha256=(Get-FileHash -LiteralPath (Join-Path $root $_) -Algorithm SHA256).Hash} })
$status = @(Read-ObservatorioGit @('status', '--porcelain=v1', '-uall'))
$head = Read-ObservatorioGit @('rev-parse', '--verify', 'HEAD')
if ($status.Count -gt 0 -or $head -ne $initialHead[0]) { throw 'STOP: estado Git cambió después del preflight.' }
$patch = @(Read-ObservatorioGit @('diff', '--binary', '--no-ext-diff', '--no-textconv', 'HEAD'))
[IO.File]::WriteAllText((Join-Path $directory 'tested-code.patch'), ($patch -join "`n"), [Text.UTF8Encoding]::new($false))
$versions = [ordered]@{php=(& $phpPath @phpOptions -r 'echo PHP_VERSION;');phpunit=(& $phpPath @phpOptions vendor/phpunit/phpunit/phpunit --version)}
$arguments = @('vendor/phpunit/phpunit/phpunit', '--bootstrap', 'tests/Support/observatorio-bootstrap.php', '--do-not-cache-result', '--testdox', '--log-junit', (Join-Path $directory 'results.xml'))
if ($Regresiones) { $arguments += @('tests/Feature/Academico/AmbitoDocenteTest.php', 'tests/Feature/Seguridad/RbacGovernanceTest.php') }
else { $arguments += @('tests/Feature/Analisis') }
if ($Filtro) { $arguments += @('--filter', $Filtro) }
$executable = $phpPath
$effectiveArguments = $phpOptions + $arguments
if ($Compilar) {
    $versions.node = node --version
    $versions.npm = npm --version
    $executable = (Get-Command npm.cmd).Source
    $effectiveArguments = @('run', 'build')
}
$started = [DateTimeOffset]::UtcNow
$exitCode = -1
# Recheck immediately before the tested executable, including build.
if (@(Read-ObservatorioGit @('status', '--porcelain=v1', '-uall')).Count -gt 0 -or
    (Read-ObservatorioGit @('rev-parse', '--verify', 'HEAD')) -ne $head) { throw 'STOP: estado Git cambió antes de ejecutar.' }
try {
    & $executable @effectiveArguments *> (Join-Path $directory 'console.log')
    $exitCode = $LASTEXITCODE
} finally {
    $finished = [DateTimeOffset]::UtcNow
    $changed = @($code | Where-Object { -not (Test-Path -LiteralPath (Join-Path $root $_.path) -PathType Leaf) -or (Get-FileHash -LiteralPath (Join-Path $root $_.path) -Algorithm SHA256).Hash -ne $_.sha256 })
    $gitStateError = $null
    $finalHead = $null
    $finalStatus = @()
    try {
        $finalHead = Read-ObservatorioGit @('rev-parse', '--verify', 'HEAD')
        $finalStatus = @(Read-ObservatorioGit @('status', '--porcelain=v1', '-uall'))
    } catch { $gitStateError = $_.Exception.Message }
    $artifacts = @(Get-ChildItem -LiteralPath $directory -File | ForEach-Object { [pscustomobject]@{name=$_.Name;bytes=$_.Length;sha256=(Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash} })
    $totals = $null
    if (Test-Path -LiteralPath (Join-Path $directory 'results.xml')) {
        [xml]$junit = Get-Content -Raw -LiteralPath (Join-Path $directory 'results.xml')
        $suite = $junit.testsuites.testsuite
        $totals = [pscustomobject]@{tests=$suite.tests;assertions=$suite.assertions;errors=$suite.errors;failures=$suite.failures;skipped=$suite.skipped;seconds=$suite.time}
    }
    [pscustomobject]@{
        cut='C — OBS-B01 y runner preventivo; SINTÉTICA / ENTORNO AISLADO';id=$id;cwd=$root;head=$head;dirty=($status.Count -gt 0);status=$status
        initialHead=$initialHead[0];initialStatus=$initialStatus;finalHead=$finalHead;finalStatus=$finalStatus;gitStateError=$gitStateError
        trackedFiles=$code;changedDuringRun=$changed;patchSha256=(Get-FileHash (Join-Path $directory 'tested-code.patch') -Algorithm SHA256).Hash
        executable=$executable;arguments=$effectiveArguments;versions=$versions;driver=$driver;database=':memory:'
        effectiveIsolation=($isolation | ConvertFrom-Json)
        isolation='Harness revisado; sin .env/caché; PHP -n PDO SQLite único; servicios aislados; custodia A verificada antes de ejecutar'
        startLaPaz=[TimeZoneInfo]::ConvertTimeBySystemTimeZoneId($started,'America/La_Paz').ToString('O')
        endLaPaz=[TimeZoneInfo]::ConvertTimeBySystemTimeZoneId($finished,'America/La_Paz').ToString('O')
        exitCode=$exitCode;totals=$totals;artifacts=$artifacts;custodyManifestSha256=(Get-FileHash -LiteralPath $Custodia -Algorithm SHA256).Hash
    } | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath (Join-Path $directory 'execution.json') -Encoding utf8
    Remove-Item Env:OBS_EVIDENCE_DIR -ErrorAction SilentlyContinue
}
Get-Content -LiteralPath (Join-Path $directory 'console.log')
Write-Output "EVIDENCE_DIRECTORY=$directory"
if ($changed.Count -gt 0 -or $gitStateError -or $finalHead -ne $head -or $finalStatus.Count -gt 0) { throw 'STOP: cambió código/identidad/estado durante la ejecución.' }
exit $exitCode
