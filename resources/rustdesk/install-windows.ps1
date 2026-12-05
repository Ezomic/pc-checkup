#Requires -RunAsAdministrator
<#
.SYNOPSIS
    Installs RustDesk silently, points it at the owner's own server and turns on
    unattended access.

.PARAMETER Password
    The permanent password for unattended access. Prompted for when left out.
    It is never stored in this file.
#>
param(
    [string]$Password
)

$ErrorActionPreference = 'Stop'

$ServerHost = '{{HOST}}'
$RelayHost = '{{RELAY}}'
$ServerKey = '{{KEY}}'
$Version = '{{VERSION}}'
$ExpectedSha256 = '{{SHA256}}'

if (-not $Password) {
    $secure = Read-Host 'Password for unattended access' -AsSecureString
    $Password = [System.Net.NetworkCredential]::new('', $secure).Password
}

if ($Password.Length -lt 8) {
    throw 'Use a password of at least 8 characters.'
}

$assetName = "rustdesk-$Version-x86_64.exe"
$installer = Join-Path $env:TEMP $assetName
Invoke-WebRequest "https://github.com/rustdesk/rustdesk/releases/download/$Version/$assetName" -OutFile $installer -UseBasicParsing

$actualSha256 = (Get-FileHash -Path $installer -Algorithm SHA256).Hash

if ($actualSha256 -ne $ExpectedSha256) {
    Remove-Item $installer -Force
    throw "The downloaded RustDesk $Version installer does not match its pinned SHA-256, so it was deleted and not run."
}

Write-Host "Installing RustDesk $Version..."
Start-Process $installer -ArgumentList '--silent-install' -Wait

$exe = Join-Path $env:ProgramFiles 'RustDesk\rustdesk.exe'

if (-not (Test-Path $exe)) {
    throw "RustDesk was not found at $exe after installing."
}

& $exe --install-service | Out-Null

for ($i = 0; $i -lt 30 -and -not (Get-Service 'RustDesk' -ErrorAction SilentlyContinue); $i++) {
    Start-Sleep -Seconds 1
}

Stop-Service 'RustDesk' -ErrorAction SilentlyContinue
Get-Process rustdesk -ErrorAction SilentlyContinue | Stop-Process -Force

$config = @"
rendezvous_server = '$ServerHost`:21116'
nat_type = 1
serial = 0

[options]
custom-rendezvous-server = '$ServerHost'
relay-server = '$RelayHost'
key = '$ServerKey'
"@

$folders = @(
    (Join-Path $env:APPDATA 'RustDesk\config'),
    'C:\Windows\ServiceProfiles\LocalService\AppData\Roaming\RustDesk\config'
)

foreach ($folder in $folders) {
    New-Item -ItemType Directory -Force -Path $folder | Out-Null
    Set-Content -Path (Join-Path $folder 'RustDesk2.toml') -Value $config -Encoding ASCII
}

Start-Service 'RustDesk'
Start-Process $exe -ArgumentList '--tray'
Start-Sleep -Seconds 5

& $exe --config "host=$ServerHost,key=$ServerKey,relay=$RelayHost" | Out-Null
& $exe --password $Password | Out-Null

if ($LASTEXITCODE -ne 0) {
    Write-Warning 'RustDesk did not accept the password. Open RustDesk once, then run this script again.'
}

$id = (& $exe --get-id | Out-String).Trim()
Write-Host "RustDesk is installed and points at $ServerHost."
Write-Host "This machine's RustDesk ID: $id"
