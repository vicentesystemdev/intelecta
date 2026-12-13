param([switch]$Regresiones, [string]$Filtro)
$ErrorActionPreference = 'Stop'
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..'))
if ([IO.Path]::GetFullPath((Get-Location).Path) -ne $root) { throw 'Ejecutar desde la raíz del worktree aislado.' }
$phpPath = (Get-Command php -CommandType Application).Source
$extensionPath = Join-Path (Split-Path $phpPath) 'ext'
$env:PAO_DISABLE = '1'
$arguments = @('-n', '-d', "extension_dir=$extensionPath", '-d', 'extension=pdo_sqlite', '-d', 'extension=sqlite3', '-d', 'extension=mbstring', '-d', 'extension=fileinfo', '-d', 'extension=openssl', '-d', 'allow_url_fopen=0', '-d', 'disable_functions=exec,shell_exec,system,passthru,popen,proc_open,fsockopen,pfsockopen,stream_socket_client', 'vendor/phpunit/phpunit/phpunit', '--bootstrap', 'tests/Support/observatorio-bootstrap.php', '--do-not-cache-result', '--testdox')
if ($Regresiones) {
    $arguments += @('--log-junit', 'storage/logs/observatorio-regresiones.xml')
    $arguments += @('tests/Feature/Academico/AmbitoDocenteTest.php', 'tests/Feature/Seguridad/RbacGovernanceTest.php')
} else {
    $arguments += @('--log-junit', 'storage/logs/observatorio-tests.xml')
    $arguments += @('tests/Feature/Analisis')
}
if($Filtro){$arguments += @('--filter', $Filtro)}
& $phpPath @arguments
exit $LASTEXITCODE
