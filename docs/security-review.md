# Pre-publication security review

This is a focused source review and local regression test, not an external penetration test
or a guarantee of security. Tests use synthetic records and an isolated loopback database.
No production data, real service keys or malware submissions are involved.

## Checked boundaries

- Anonymous project/extension/version writes require authentication. Account registration,
  CAPTCHA creation, confirmation and reset are deliberately public but have their own checks.
- Authenticated mutation endpoints check ownership before changing another account's objects
  or submitting its content to a scanner. The test matrix compares stored metadata, blobs and
  dependency records before/after rejected anonymous and foreign-account requests.
- Private/dedicated project downloads and version metadata stay owner-only. Public project
  downloads are intentional. Extension downloads require released/active content or ownership.
- Content download endpoints reject write methods. Invalid base64 and identifier arrays are
  rejected. JSON reads are bounded to 48 MiB and archive scanning to 32 MiB.
- Upload scanning fails closed; incomplete/missing/non-numeric verdicts cannot authorize an
  upload. No private scanner credential is needed in integration tests.
- Prepared SQL statements bind user input. Runtime/database exceptions are logged internally
  instead of exposing SQL details through endpoint error responses.
- Admin keys are separate from account sessions, require HTTPS and remain disabled by default.
  Tests cover permission failure, rollback and complete account deletion without affecting others.
- Password reset codes use cryptographic randomness, SHA-256 storage, a 15-minute expiry,
  five-attempt per-account budget, single use and revocation of existing sessions after success.
  Old pending reset codes are invalid until a new request creates an expiry. CAPTCHA reuse is
  prevented when requesting a reset. Changes are deployed with additive migration 007.
- Config, private SQL/vendor code, tools and runtime state have Apache deny rules. Keep those
  rules on deployment or configure equivalents in another server.

## Remaining operational considerations

Use HTTPS, current PHP/database versions, private config and least-privilege hosting access.
Apply web-server request/body/time limits, backups and monitoring appropriate to your deployment.
The built-in per-IP rate limiter is local to this installation; it does not replace upstream
DDoS protection. Download counters intentionally change on successful public downloads.
Six-digit password reset codes remain compatible with the desktop flow; the server now bounds
attempts and validity. Mail availability and spam controls require operational monitoring.
VirusTotal receives uploaded files and has external quotas/terms. Its verdict is not a proof
that a workflow or extension is safe to execute; review shared executable content before running it.
Long synchronous scans can still hit hosting/client timeouts.
