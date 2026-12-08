[CmdletBinding(DefaultParameterSetName = 'Minor')]
param(
    [Parameter(ParameterSetName = 'Initial')][string]$InitialVersion,
    [Parameter(ParameterSetName = 'Major')][switch]$Major,
    [Parameter(ParameterSetName = 'Patch')][switch]$Patch
)
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
function Invoke-RepoGit([string[]]$Arguments) {
    $result = & git -C $repo @Arguments
    if ($LASTEXITCODE -ne 0) { throw 'Git command failed.' }
    return $result
}
if ((Invoke-RepoGit -Arguments @('branch','--show-current')) -cne 'main') { throw 'Release from main.' }
if (Invoke-RepoGit -Arguments @('status','--porcelain')) { throw 'Commit or preserve changes first; worktree must be clean.' }
$tags = @(Invoke-RepoGit -Arguments @('tag','--list','v*') | Where-Object { $_ -cmatch '^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$' })
if ($InitialVersion) {
    if ($tags.Count -ne 0) { throw 'InitialVersion is only allowed before the first release.' }
    $tag = 'v' + $InitialVersion
} else {
    if ($tags.Count -eq 0) { throw 'Create the initial release with -InitialVersion 1.0.21.' }
    $current = $tags | ForEach-Object { [version]$_.Substring(1) } | Sort-Object -Descending | Select-Object -First 1
    if ($Major) { $tag = "v$($current.Major + 1).0.0" }
    elseif ($Patch) { $tag = "v$($current.Major).$($current.Minor).$($current.Build + 1)" }
    else { $tag = "v$($current.Major).$($current.Minor + 1).0" }
}
if ($tag -cnotmatch '^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$') { throw 'Use vMAJOR.MINOR.PATCH.' }
Invoke-RepoGit -Arguments @('tag','-a',$tag,'-m',"FlowBlox API $tag")
Write-Host "Created local annotated tag $tag. Nothing pushed or published."
