$ErrorActionPreference='Stop'
$betaRoot='D:\INTELECTA_BETA03\app'
$record=Get-Content -LiteralPath "$betaRoot\storage\app\private\cat-process.json" -Raw|ConvertFrom-Json
$process=Get-CimInstance Win32_Process -Filter ('ProcessId='+$record.ProcessId)
if(!$process){Write-Output 'El proceso CAT registrado ya terminó.';exit 0}
# PS5 ConvertTo-Json conserva milisegundos en /Date(...)/; no todos los microsegundos CIM.
# Recibos nuevos usan ticks UTC exactos. Para el recibo anterior, comparar a SU resolución,
# además de PID, padre, ejecutable, comando, SID y escucha local propios.
$creationMatches=if($record.CreationUtcTicks){$process.CreationDate.ToUniversalTime().Ticks.ToString() -ceq [string]$record.CreationUtcTicks}else{$process.CreationDate.ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ss.fffZ') -ceq ([DateTime]$record.CreationDate).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ss.fffZ')}
if(!$creationMatches -or $process.ParentProcessId -ne $record.ParentProcessId -or $process.ExecutablePath -ine $record.ExecutablePath -or $process.CommandLine -notlike '*uvicorn*asgi:app*' -or $process.CommandLine -notlike '*INTELECTA_BETA03*services*cat*'){throw 'Identidad distinta: no detener.'}
$who=[Security.Principal.WindowsIdentity]::GetCurrent()
if((Invoke-CimMethod $process -MethodName GetOwnerSid).Sid -cne $who.User.Value){throw 'Proceso de otra cuenta: no detener.'}
$listener=@(Get-NetTCPConnection -State Listen -LocalPort 8010 -ErrorAction SilentlyContinue)
if($listener.Count -ne 1 -or $listener[0].LocalAddress -ne '127.0.0.1' -or $listener[0].OwningProcess -ne $process.ProcessId){throw 'Escucha CAT distinta: no detener.'}
Stop-Process -Id $process.ProcessId
Write-Output 'Detenido exclusivamente el cálculo CAT beta; PostgreSQL no intervenido.'
