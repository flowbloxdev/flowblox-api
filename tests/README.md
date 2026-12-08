# Test cases

Tests are ordinary PHP CLI programs with named cases and no extra framework dependency.
Each case prints PASS/FAIL and its assertion count. Failures produce a non-zero process exit.
The runner reports failures and continues through the remaining cases. A filter matching no
cases fails rather than silently reporting success.

```powershell
php tests/run.php
php tests/upload-validation.php --filter=traversal
php tests/virus-total-rate-limit.php --filter=EightProcesses
```

Database tests require a dedicated loopback MySQL/MariaDB instance, never production:

```powershell
$env:FLOWBLOX_RUN_DB_TESTS = '1'
$env:FLOWBLOX_TEST_MYSQL_PORT = '33079'
php tests/run.php --database
php tests/api-security.php --filter=password-reset
php tests/subflow-dependencies.php --filter=StableReference
```

`support/DatabaseFixture.php` gives each database case its own random schema and temporary
configuration, and removes it in finally. Case selection/order does not depend on earlier
cases. HTTP servers, worker processes, rate-limit files, archives and environment overrides
are owned and cleaned by their fixtures. Production configuration and service keys are unused.

| Suite | Cases |
| --- | --- |
| api-security.php | Schema upgrades, mutation denial, profile privacy, visibility, reset expiry/attempts/session revocation, downloads, admin erasure and retention |
| subflow-dependencies.php | Publication visibility, historical/current references, portability and migration retry safety |
| virus-total-rate-limit.php | Rolling window, failed requests, independent keys, competing callers, eight processes and fail-closed storage |
| upload-validation.php | Completed scan verdicts, safe ZIP entries, traversal and malformed archives |
| project-notice.php | Unicode/BOM preservation and malformed archive/JSON rejection |
| instance-config.php | Correct confirmation URLs and invalid origin rejection |

Shared setup/teardown lives in support/. Scenario functions live in cases/; small parameterized
suites keep their named datasets beside the runner. workers/ contains only the isolated CLI
worker used for the real multiprocess limiter test. No test uploads a file to VirusTotal.
