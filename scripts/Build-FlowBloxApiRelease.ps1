param([Parameter(Mandatory = $true)][string]$Tag)
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
if ($Tag -cnotmatch '^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$') { throw 'Invalid version tag.' }
$paths = @(& git -C $repo ls-tree -r --name-only $Tag api)
if ($LASTEXITCODE -ne 0) { throw 'Release tag not found.' }
foreach ($path in $paths) {
    if (($path -like 'api/config/*' -and $path -notmatch '^api/config/([^/]+\.example\.php|\.htaccess)$') -or
        ($path -like 'api/_ratelimit/*' -and $path -ne 'api/_ratelimit/.htaccess') -or
        $path -like 'api/jobs/logs/*' -or $path -match '(^|/)(\.env|\.git)(/|$|\.)') {
        throw "Private runtime/config path found in release tag: $path"
    }
}
$out = Join-Path $repo 'artifacts'
New-Item -ItemType Directory -Force -Path $out | Out-Null
$archive = Join-Path $out "flowblox-api-$Tag.zip"
if (Test-Path -LiteralPath $archive) { throw 'Release package already exists; preserve or remove it explicitly.' }
# git archive packages the immutable tag, never untracked/ignored local config or state.
& git -C $repo archive --format=zip "--output=$archive" $Tag api README.md QUICKSTART.md LICENSE.txt
if ($LASTEXITCODE -ne 0) { throw 'Cannot archive release tag.' }
(Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant() + '  ' + (Split-Path -Leaf $archive) |
    Set-Content -LiteralPath ($archive + '.sha256') -Encoding ascii
Write-Host "Prepared $archive and checksum."
