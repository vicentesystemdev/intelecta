$ErrorActionPreference='Stop'
$Host.UI.RawUI.WindowTitle='INTELECTA BK-DEMO-01 - rol y custodia beta'
& "$PSScriptRoot\Custodia.ps1" -Inicializar
$root='D:\INTELECTA_BETA04_BACKUPS'
$php='C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe'
$psql='C:\laragon\bin\postgresql\postgresql\bin\psql.exe'
Write-Host 'PROME: se requiere la contrasena PostgreSQL existente de beta03_admin, puerto beta 5433. No es la contrasena Windows.'
$secure=Read-Host 'Contrasena administrativa PostgreSQL beta' -AsSecureString
$ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try{$env:PGPASSWORD=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)}finally{[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)}
try{
 foreach($name in @('PGSERVICE','PGSERVICEFILE','PGOPTIONS')){Remove-Item "Env:$name" -ErrorAction SilentlyContinue}
 & $php -c 'D:\INTELECTA_BETA03\runtime\php.ini' "$PSScriptRoot\administrar.php" antes
 if($LASTEXITCODE -ne 0){throw 'STOP antes de crear rol.'}
 & $psql -X --no-password -h 127.0.0.1 -p 5433 -U beta03_admin -d intelecta_beta04_trabajo -v ON_ERROR_STOP=1 -f "$PSScriptRoot\crear-rol.sql"
 if($LASTEXITCODE -ne 0){throw 'STOP en creacion; preservar estado y no repetir SQL.'}
 $hba='D:\INTELECTA_BETA03\pgdata\pg_hba.conf'
 if((Get-Item -LiteralPath $hba -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'STOP: HBA redirigido.'}
 $old=[IO.File]::ReadAllBytes($hba)
 $text=[Text.Encoding]::UTF8.GetString($old)
 if($text.Contains('beta04_backup') -or ($old[0] -eq 239 -and $old[1] -eq 187 -and $old[2] -eq 191)){throw 'STOP: HBA requiere conciliacion focal.'}
 $tag=[guid]::NewGuid().ToString()
 [IO.File]::WriteAllBytes("$root\hba-antes-$tag.conf",$old)
 $prefix=[Text.Encoding]::UTF8.GetBytes("# BK-DEMO-01: solamente beta04_backup; reglas anteriores preservadas debajo.`r`nhost intelecta_beta04_trabajo beta04_backup 127.0.0.1/32 scram-sha-256`r`nhost all beta04_backup 0.0.0.0/0 reject`r`nhost all beta04_backup ::/0 reject`r`n")
 $bytes=New-Object byte[] ($prefix.Length+$old.Length)
 [Array]::Copy($prefix,0,$bytes,0,$prefix.Length)
 [Array]::Copy($old,0,$bytes,$prefix.Length,$old.Length)
 [IO.File]::WriteAllBytes($hba,$bytes)
 [IO.File]::WriteAllBytes("$root\hba-despues-$tag.conf",[IO.File]::ReadAllBytes($hba))
 & $php -c 'D:\INTELECTA_BETA03\runtime\php.ini' "$PSScriptRoot\administrar.php" despues
 if($LASTEXITCODE -ne 0){throw 'STOP en verificacion; no restaurar ni recargar otra vez automaticamente.'}
 Write-Host 'Preparacion completada. Las reglas HBA nuevas afectan exclusivamente a beta04_backup. No hubo reinicio.'
}catch{Write-Host $_.Exception.Message -ForegroundColor Red}
finally{Remove-Item Env:PGPASSWORD -ErrorAction SilentlyContinue;$secure.Dispose()}
Read-Host 'Pulse Enter para cerrar'
