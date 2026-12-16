param([Parameter(Mandatory=$true)][ValidatePattern('^[0-9a-fA-F-]{36}$')][string]$Id)
$ErrorActionPreference='Stop'
$Host.UI.RawUI.WindowTitle='INTELECTA BK-DEMO-01 - ejecutor local supervisado'
& "$PSScriptRoot\Custodia.ps1"
Set-Location -LiteralPath 'D:\INTELECTA_BETA03\app'
Write-Host "Solicitud $Id. Destino fijo: intelecta_beta04_trabajo, 127.0.0.1:5433. No se restaurara ni se reintentara."
$secure=Read-Host 'Contrasena PostgreSQL exclusiva de beta04_backup' -AsSecureString
$ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try{$env:BK_DEMO_PASSWORD=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)}finally{[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)}
try{
 & 'C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe' -c 'D:\INTELECTA_BETA03\runtime\php.ini' artisan beta:backup $Id
 Write-Host "Codigo de salida: $LASTEXITCODE. Conservar evidencias y parciales."
}finally{Remove-Item Env:BK_DEMO_PASSWORD -ErrorAction SilentlyContinue;$secure.Dispose()}
Read-Host 'Pulse Enter para cerrar'
