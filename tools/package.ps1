[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
if (git -C $root status --porcelain) {
    throw 'Commit the source before packaging so the served source matches the candidate.'
}
$source = Join-Path $root 'public/source.tar.gz'
git -C $root archive --format=tar.gz --prefix=btg-faucet/ --output=$source HEAD
if ($LASTEXITCODE -ne 0) { throw 'Could not create corresponding source archive' }
Get-FileHash -LiteralPath $source
