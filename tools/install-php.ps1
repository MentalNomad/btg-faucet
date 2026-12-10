[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path $root '.local/runtime'
New-Item -ItemType Directory -Force -Path $runtime | Out-Null
$zip = Join-Path $runtime 'php-8.5.12-1.zip'
$url = 'https://downloads.php.net/~windows/releases/archives/php-8.5.12-1-nts-Win32-vs17-x64.zip'
$sha256 = '2a36a2edcb7a5b9252f638fd5e4cf84d7f6e066092654220dc0b63e5cf4e9723'
if (!(Test-Path -LiteralPath $zip)) {
    curl.exe --fail --silent --show-error --location --output $zip $url
    if ($LASTEXITCODE -ne 0) { throw 'PHP download failed' }
}
if ((Get-FileHash -LiteralPath $zip).Hash -ne $sha256) { throw 'PHP archive SHA256 mismatch' }
$target = Join-Path $runtime 'php'
Expand-Archive -LiteralPath $zip -DestinationPath $target -Force
& (Join-Path $target 'php.exe') -n -v
if ($LASTEXITCODE -ne 0) { throw 'The pinned PHP runtime could not start' }
