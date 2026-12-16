param([switch]$Inicializar)
$ErrorActionPreference='Stop'
$env:PSModulePath="$env:SystemRoot\System32\WindowsPowerShell\v1.0\Modules"
Import-Module "$env:SystemRoot\System32\WindowsPowerShell\v1.0\Modules\Microsoft.PowerShell.Security\Microsoft.PowerShell.Security.psd1"
$root='D:\INTELECTA_BETA04_BACKUPS'
$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User
if([Security.Principal.WindowsIdentity]::GetCurrent().Name -ine "$env:COMPUTERNAME\vicen"){throw 'Se requiere el custodio local PROME (vicen), no la cuenta web beta.'}
$volume=Get-BitLockerVolume -MountPoint 'D:' -ErrorAction Stop
if($volume.VolumeStatus -ne 'FullyEncrypted' -or $volume.ProtectionStatus -ne 'On' -or $volume.EncryptionPercentage -ne 100 -or $volume.LockStatus -ne 'Unlocked'){throw 'STOP: cifrado no acreditado.'}
$disk=Get-Volume -DriveLetter D -ErrorAction Stop
if($disk.FileSystem -ne 'NTFS' -or $disk.SizeRemaining -lt 2GB){throw 'STOP: capacidad o sistema de archivos.'}
foreach($path in @('D:\', $root)){
 if(Test-Path -LiteralPath $path){if((Get-Item -LiteralPath $path -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'STOP: punto de reanalisis.'}}
}
if(!(Test-Path -LiteralPath $root)){
 if(!$Inicializar){throw 'Deposito no preparado.'}
 New-Item -ItemType Directory -Path $root -ErrorAction Stop | Out-Null
 $acl=New-Object Security.AccessControl.DirectorySecurity
 $acl.SetAccessRuleProtection($true,$false)
 $acl.SetOwner($sid)
 foreach($s in @($sid.Value,'S-1-5-18','S-1-5-32-544')){
  $principal=New-Object Security.Principal.SecurityIdentifier($s)
  $rule=New-Object Security.AccessControl.FileSystemAccessRule($principal,'FullControl','ContainerInherit,ObjectInherit','None','Allow')
  $acl.AddAccessRule($rule)
 }
 Set-Acl -LiteralPath $root -AclObject $acl
}
$acl=Get-Acl -LiteralPath $root
$allowed=@($sid.Value,'S-1-5-18','S-1-5-32-544')
if(!$acl.AreAccessRulesProtected -or $acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne $sid.Value){throw 'STOP: propietario o herencia no conforme.'}
$rules=$acl.GetAccessRules($true,$true,[Security.Principal.SecurityIdentifier])
if(@($rules | Where-Object {$_.IdentityReference.Value -notin $allowed -or $_.AccessControlType -ne 'Allow' -or $_.IsInherited}).Count -gt 0 -or $rules.Count -ne 3){throw 'STOP: ACL no restringida.'}
$hbaVerified=$false
if(!$Inicializar){
 $admin=Get-Content -LiteralPath "$root\administracion-despues.json" -Raw | ConvertFrom-Json
 $hba='D:\INTELECTA_BETA03\pgdata\pg_hba.conf'
 if((Get-Item -LiteralPath $hba -Force).Attributes -band [IO.FileAttributes]::ReparsePoint){throw 'STOP: HBA redirigido.'}
 if((Get-FileHash -LiteralPath $hba -Algorithm SHA256).Hash -ne $admin.hbaSHA256){throw 'STOP: cambio de HBA; aislamiento no revalidado.'}
 $hbaVerified=$true
}
$r=[ordered]@{source='BK-DEMO-01';root='D:/INTELECTA_BETA04_BACKUPS';utc=[DateTime]::UtcNow.ToString('o');unix=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds();encrypted=$true;privateAcl=$true;noReparse=$true;hbaVerified=$hbaVerified;volumeId=$disk.UniqueId;encryptionMethod=[string]$volume.EncryptionMethod;freeBytes=$disk.SizeRemaining;ownerSid=$sid.Value;allowedSids=$allowed;recoveryCustody='Confirmacion previa de PROME; no se solicita ni registra clave.'}
$json=$r|ConvertTo-Json -Depth 5
$utf8=New-Object Text.UTF8Encoding($false)
[IO.File]::WriteAllText("$root\custodia-$([guid]::NewGuid().ToString()).json",$json,$utf8)
[IO.File]::WriteAllText("$root\custodia.json",$json,$utf8)
Write-Host 'Cifrado, capacidad y ACL privada conformes; web beta sin acceso al deposito.'
