# FlowBlox API

Host your own FlowBlox Project Space and Extension API in your company or home network.
FlowBlox is open source: choose where your shared workflows and extensions live, connect your
desktop clients to your instance, and extend the service to suit your needs.

This repository contains the PHP API, database schema/migrations and PHPMailer. It runs
independently of the FlowBlox website and Angular portal. Commercial licensing, product
assignments and license-token generation are not included. Ordinary accounts and the optional
administrative account-erasure and maintenance endpoints remain available.

Start with [QUICKSTART.md](QUICKSTART.md). Downloadable deployment ZIPs will appear under
[Releases](https://github.com/flowbloxdev/flowblox-api/releases) after a release is published.
Until then, clone this repository. GitHub's automatic source archives also contain development
files; deploy only `api/`, including its hidden `.htaccess` files and `_private/` dependencies.

## Requirements

- PHP 8.0 or newer; use a PHP branch still supported by your hosting provider.
- Extensions: mysqli with mysqlnd/get_result, curl, zip, GD with FreeType, OpenSSL and standard
  JSON, hash, filter, PCRE and zlib support.
- MySQL/MariaDB; verification uses MariaDB 10.4. The database user needs schema creation/alteration
  privileges as well as ordinary read/write privileges because startup applies migrations.
- Apache 2.4 with mod_rewrite and AllowOverride enabled, or equivalent web-server access rules.
- SMTP credentials for account confirmation and password-reset emails.
- A VirusTotal API key for project and extension content uploads. Metadata/downloads do not
  need it; uploads fail closed without scanning. Files are submitted to the external provider,
  so hosting this API locally does not make the configured upload scanning fully local.

PHP files run directly; no PHP compilation, Node runtime or Composer installation is required
on the server. PHPMailer is vendored with its own license under `api/_private/phpmailer/`.

## Installation and database

1. Copy the complete `api/` directory to your website's existing `/api/` location. This preserves
   `https://your-host/api/projects.php` and the other existing endpoints.
2. Copy `api/config/db_config.example.php` to `db_config.php`. Set `servername`, `port`, `username`,
   `password` and `dbname`. Prefer a dedicated database and user. An existing empty database is
   fine; the first request imports `api/_private/sql/FlowBloxDb.sql` and applies pending migrations.
   A missing database can be created only when the configured database user has that permission.
3. Copy `services_config.example.php` to `services_config.php`. Set `public_api_base_url` to the
   complete externally reachable API URL, including `/api`, and configure SMTP and VirusTotal.
4. Ensure PHP can write `api/_ratelimit/` and `api/jobs/logs/`. Keep these private. Test the metadata
   endpoint `/api/apimetadata.php`, then registration/confirmation with your own test account.
5. Connect FlowBlox using the exact options below. Each instance has its own accounts and catalog;
   pointing the client elsewhere does not copy an account or project to the new server.

Always keep `.htaccess` files in deployments. The `_private/` directory contains SQL and vendored
code and must never be directly served. Config, helpers, tools, jobs and runtime state are blocked
too; root API endpoints are the intended HTTP interface. On Nginx configure equivalent deny rules.

## Connect the FlowBlox desktop application

Open FlowBlox's options and set:

| Option key | Purpose | Example |
| --- | --- | --- |
| `Api.ProjectServiceBaseUrl` | Project Space | `https://knowledge.example.org/api` |
| `Api.ExtensionServiceBaseUrl` | Extension management | `https://knowledge.example.org/api` |

These are the names defined by `FlowBloxOptions`. Both can point to the same self-hosted API.
Use an address reachable from the client computers; `localhost` means that client's own computer.
Registration confirmation links use the configured public API base URL, never the incoming Host.

## Important configuration

Real config files are ignored by Git and excluded from release ZIPs. Do not edit the templates
with real credentials. Environment values override service settings; `.env` files are not loaded
automatically. Set variables in Apache/PHP or your service manager.

| Environment variable | Purpose |
| --- | --- |
| `FLOWBLOX_DB_CONFIG` | Absolute path to a private PHP database config |
| `FLOWBLOX_SERVICES_CONFIG` | Absolute path to a private PHP service config |
| `FLOWBLOX_SECURITY_CONFIG` | Absolute path to optional private admin config |
| `FLOWBLOX_PUBLIC_API_BASE_URL` | Public API URL used in confirmation emails |
| `FLOWBLOX_SMTP_HOST`, `_PORT`, `_ENCRYPTION` | SMTP connection settings |
| `FLOWBLOX_SMTP_USERNAME`, `_PASSWORD`, `_FROM_ADDRESS` | SMTP credentials and sender |
| `FLOWBLOX_VIRUSTOTAL_API_KEY` | VirusTotal credential |
| `FLOWBLOX_RATE_LIMIT_DIR` | Writable private rate-limit storage |
| `FLOWBLOX_API_JOB_LOG_DIR` | Writable private maintenance log directory |
| `FLOWBLOX_ADMIN_KEY_SHA256` | SHA-256 of optional admin bearer key |
| `FLOWBLOX_AUTO_MAINTENANCE=0` | Disable request-triggered maintenance |

SMTP defaults to STARTTLS on port 587; configure your provider's values and keep TLS verification
enabled. API_DEBUG must stay disabled outside development. HTTPS is recommended even inside a
private network because account tokens and credentials pass over the connection.

## Security review

See [docs/security-review.md](docs/security-review.md) for checked access boundaries and limits.
Password reset codes expire after 15 minutes and lock after five failed attempts; a successful
reset revokes old sessions. Migration 007 installs the required columns automatically.

## Administration and retention

There is currently no admin dashboard. Contributions and extensions are very welcome - feel
free to build one! The existing administrative endpoints are an intentionally small starting point.

There is no special admin user. To enable admin operations, run
`php api/tools/configure_admin_key.php` locally and save the displayed key privately. Only its
SHA-256 is stored in the ignored security config. Leave this unconfigured to disable admin access.
Use HTTPS and `Authorization: Bearer YOUR_ADMIN_KEY`; ordinary login tokens cannot administer users.

- `DELETE /api/admin/account.php` with JSON `{"AccountId":123}` permanently erases that account
  and its owned projects/extensions, versions, dependency links and sessions. Back up first.
- `POST /api/admin/cleanup.php` explicitly runs retention cleanup.
- `GET /api/execute_jobs.php` triggers the same gated maintenance without exposing admin operations.

Ordinary traffic triggers maintenance at most once per 24 hours after success, with a five-minute
retry gate for failures. Sessions are removed seven days after expiry, expired CAPTCHA records
after a seven-day retention period, and unconfirmed accounts after 30 days. Without traffic,
schedule the admin cleanup endpoint or public job hook yourself. No scheduler is installed here.
Backups, mail records and files already sent to VirusTotal require separate retention handling.

## Upload scanning and limits

Archive limits are 32 MiB compressed, 128 MiB total uncompressed and 1,024 entries; encrypted
archives, duplicate paths and traversal/absolute paths are rejected before scanning.

Uploads remain synchronous: content is accepted only after the VirusTotal scan allows it.
Submission and analysis requests share at most four requests in a rolling 60-second window per
key across local PHP workers. Polling pauses five seconds; the limiter adds the remaining wait
when full. Store the limiter on shared filesystem storage for these workers. Other deployments
using the same key are outside this local counter. Provider daily limits still apply.
Review VirusTotal's terms and suitability for the data you upload.

There are up to 60 polling attempts; HTTP and quota waits add to the total duration. Host request
limits and the desktop client's current three-minute timeout can interrupt long or concurrent
uploads. This release does not introduce background publishing or change the client timeout.

## Updating and moving from flowbloxweb

Back up the database and real configs. Deploy the new `api/` contents while preserving private
config, `_ratelimit/` and logs. Migrations run automatically; no production DB is modified by
preparing this repository. The public endpoint names and JSON casing stay compatible.
`userinfo.php` retains `Products: []` for old clients but no longer queries product tables.
Legacy commercial endpoints must be removed from an existing deployment, not merely overwritten.
Old commercial tables are not automatically dropped; review `docs/legacy-database.md` when moving
an existing database containing them. Fresh installs never create those tables.

## Local Apache mapping

Keep `flowbloxweb` and `flowblox-api` as sibling repositories. The supplied
`docs/apache-local.example.conf` maps `/flowbloxweb/api` to this repository's `api/` directory.
Include an adjusted copy in Apache, validate with `httpd -t`, and reload Apache. No nested Git
repository, junction or duplicate API checkout is required. FileZilla deploys this repo's `api/`
contents to the existing remote `/api/`; it does not need the local Alias configuration.

The website's public API URL and maintenance hook are configured in the website repository;
this API does not include that website or its Angular portal. Integration tests there accept
`FLOWBLOX_API_SOURCE_ROOT` pointing to this checkout.

## Development and releases

Tests are split into named, independent cases with fixtures and individual PASS/FAIL output.
Run `php tests/run.php` for offline checks. With the isolated database opt-in below, run
`php tests/run.php --database` for all suites. Select cases with, for example,
`php tests/api-security.php --filter=password-reset`. See [tests/README.md](tests/README.md).


Run `php tests/virus-total-rate-limit.php`, `php tests/project-notice.php`, and
`php tests/instance-config.php` and `php tests/upload-validation.php` without a database. DB tests require explicit
`FLOWBLOX_RUN_DB_TESTS=1` and `FLOWBLOX_TEST_MYSQL_PORT` pointing to an isolated loopback instance:
`php tests/api-security.php` and `php tests/subflow-dependencies.php`. They create random schemas
and remove them afterwards; never point them at production. Tests never need live provider keys.

See [docs/releases.md](docs/releases.md) for versioned ZIPs, SHA-256 checksums and annotated tags.
The initial version is `v1.0.21`; versions identify this API repository independently of desktop
releases. The project is MIT licensed; third-party components keep their own licenses.
