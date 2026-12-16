$ErrorActionPreference='Stop'
$betaRoot='D:\INTELECTA_BETA03\app'
$record=Get-Content -LiteralPath "$betaRoot\storage\app\private\cat-process.json" -Raw|ConvertFrom-Json
$process=Get-CimInstance Win32_Process -Filter ('ProcessId='+$record.ProcessId)
if(!$process){Write-Output 'El proceso CAT registrado ya terminó.';exit 0}
if($process.CreationDate -ne [DateTime]$record.CreationDate -or $process.ExecutablePath -ine $record.ExecutablePath -or $process.CommandLine -notlike '*uvicorn*asgi:app*' -or $process.CommandLine -notlike '*INTELECTA_BETA03*services*cat*'){throw 'Identidad distinta: no detener.'}
$who=[Security.Principal.WindowsIdentity]::GetCurrent()
if((Invoke-CimMethod $process -MethodName GetOwnerSid).Sid -cne $who.User.Value){throw 'Proceso de otra cuenta: no detener.'}
Stop-Process -Id $process.ProcessId
Write-Output 'Detenido exclusivamente el cálculo CAT beta; PostgreSQL no intervenido.'
