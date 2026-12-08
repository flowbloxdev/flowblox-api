# FlowBlox API

Standalone PHP/MySQL service for FlowBlox Project Space and Extensions. Runtime files are under
`api/`, including private SQL migrations and vendored PHPMailer under `api/_private/`.
Read `api/AGENTS.md` for contracts and `README.md` for setup.
Preserve endpoint names, access checks and JSON casing. No commercial/licensing subsystem exists.
Never commit private config, keys, state or logs. Only `api/config/*.example.php` templates belong in Git.
Use synthetic fixtures and isolated loopback databases. Never use deployment credentials in tests.
Do not commit, push or deploy without user authorization.

For a release/tag request, first read `docs/releases.md`. Use `scripts/New-FlowBloxReleaseTag.ps1`.
Default to a minor increment. Major or patch increments require explicit instruction. Create only
a local annotated tag; pushing or publishing requires a separate explicit request.
