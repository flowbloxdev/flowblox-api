# API releases

PHP requires no compiled application build. A release ZIP contains `api/`, README, Quickstart
and licensing, ready to upload without Composer. Configuration templates are included; real
configuration, runtime state, credentials and development files never belong in the ZIP.

Work on `main`; commit reviewed changes and leave the worktree clean. The first release is
explicitly initialized as `v1.0.21` after the initial commit:

```powershell
./scripts/New-FlowBloxReleaseTag.ps1 -InitialVersion 1.0.21
```

Further releases use `./scripts/New-FlowBloxReleaseTag.ps1`, incrementing minor by default.
Use `-Major` or `-Patch` only when explicitly intended. Tags are annotated and local only;
the helper never pushes, fetches or publishes, and never rewrites an existing tag.

To prepare a local deployment ZIP after a tag exists:

```powershell
./scripts/Build-FlowBloxApiRelease.ps1 -Tag v1.0.21
```

To publish when separately authorized, push main first and then the exact release tag.
The GitHub workflow checks the tag and main ancestry, runs offline checks, packages the tagged
commit, writes a SHA-256 checksum, and publishes a GitHub Release. A tag push is therefore a
publication action. Do not push merely to prepare a local release. Existing releases/tags must
not be overwritten. API and desktop versions are independent; matching the initial number
does not imply that every future desktop release needs an API release.
