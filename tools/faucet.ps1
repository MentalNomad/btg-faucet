[CmdletBinding()]
param(
    [Parameter(Mandatory)][ValidateSet('serve','recover')][string] $Action,
    [Parameter(Mandatory)][string] $Config,
    [ValidateRange(1024, 65535)][int] $Port = 8088
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$php = Join-Path $root '.local/runtime/php/php.exe'
$ext = Join-Path $root '.local/runtime/php/ext'
$public = Join-Path $root 'public'
if (!(Test-Path -LiteralPath $php)) { throw 'Run tools/install-php.ps1 first.' }
$env:FAUCET_CONFIG = (Resolve-Path -LiteralPath $Config).Path
$options = @('-n', '-d', "extension_dir=$ext", '-d', 'extension=curl', '-d', 'extension=pdo_sqlite',
             '-d', 'extension=openssl', '-d', 'display_errors=0', '-d', 'post_max_size=8K')
if ($Action -eq 'serve') {
    if (!(Test-Path -LiteralPath (Join-Path $public 'source.tar.gz'))) {
        throw 'Build public/source.tar.gz with tools/package.ps1 before serving.'
    }
    & $php @options -S "127.0.0.1:$Port" -t $public
} else {
    & $php @options (Join-Path $PSScriptRoot 'recover.php')
}
exit $LASTEXITCODE
