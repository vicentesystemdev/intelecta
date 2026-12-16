$ErrorActionPreference='Stop'
$betaRoot='D:\INTELECTA_BETA03\app'
$python='C:\laragon\www\intelecta_lab\.venv\Scripts\python.exe'
if([Security.Principal.WindowsIdentity]::GetCurrent().Name -ine "$env:COMPUTERNAME\intelecta_beta03"){throw 'Ejecute con la cuenta Windows beta estándar.'}
if(@(Get-NetTCPConnection -State Listen -LocalPort 8010 -ErrorAction SilentlyContinue).Count){throw 'Puerto CAT ocupado: no iniciar otro proceso.'}
$line=Get-Content -LiteralPath "$betaRoot\.env"|Where-Object{$_ -match '^CAT_SERVICE_TOKEN='}
if(@($line).Count -ne 1 -or $line -notmatch '^CAT_SERVICE_TOKEN=([a-f0-9]{64})$'){throw 'Token local de servicio no configurado; no mostrarlo.'}
$env:INTELECTA_CAT_TOKEN=$Matches[1]
$env:PYTHONDONTWRITEBYTECODE='1'
try{
    $process=Start-Process -FilePath $python -ArgumentList '-B -m uvicorn asgi:app --host 127.0.0.1 --port 8010 --app-dir D:\INTELECTA_BETA03\app\services\cat --no-access-log' -WorkingDirectory "$betaRoot\services\cat" -WindowStyle Hidden -RedirectStandardOutput "$betaRoot\storage\logs\cat.stdout.log" -RedirectStandardError "$betaRoot\storage\logs\cat.stderr.log" -PassThru
    $deadline=[DateTime]::UtcNow.AddSeconds(15)
    do{$listener=@(Get-NetTCPConnection -State Listen -LocalPort 8010 -ErrorAction SilentlyContinue);if($listener.Count){break};if($process.HasExited){throw 'CAT terminó antes de abrir el puerto; revisar log saneado.'};Start-Sleep -Milliseconds 200}while([DateTime]::UtcNow -lt $deadline)
    if($listener.Count -ne 1 -or $listener[0].LocalAddress -ne '127.0.0.1'){throw 'Arranque CAT no acreditado; no tocar otros procesos.'}
    $actual=Get-CimInstance Win32_Process -Filter ('ProcessId='+$listener[0].OwningProcess)
    if($actual.ProcessId -ne $process.Id -and $actual.ParentProcessId -ne $process.Id){throw 'Proceso CAT no pertenece al arranque propio.'}
    if($actual.CommandLine -notlike '*uvicorn*asgi:app*' -or $actual.CommandLine -notlike '*INTELECTA_BETA03*services*cat*'){throw 'Identidad de proceso CAT ambigua.'}
    $actual|Select-Object ProcessId,ParentProcessId,ExecutablePath,CreationDate,@{Name='CreationUtcTicks';Expression={$_.CreationDate.ToUniversalTime().Ticks.ToString()}}|ConvertTo-Json|Set-Content "$betaRoot\storage\app\private\cat-process.json"
    Write-Output 'CAT experimental iniciado en 127.0.0.1:8010.'
}finally{Remove-Item Env:INTELECTA_CAT_TOKEN -ErrorAction SilentlyContinue}
