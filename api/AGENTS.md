# Cloud API: current architecture

Read the repository-root `AGENTS.md` first. This directory serves an existing PHP HTTP API consumed by the FlowBlox desktop client and Cloud Portal. Preserve backward compatibility with the desktop client; endpoint filenames and JSON property casing are part of the contract.

## Request flow and shared infrastructure

- Individual endpoint scripts dispatch on `$_SERVER['REQUEST_METHOD']`.
- `db_connect.php` loads private database configuration, connects with mysqli, initializes the base schema when needed and applies tracked additive SQL/PHP migrations from `_private/sql/migrations/`. The base schema is `_private/sql/FlowBloxDb.sql`. Do not change production tables manually as part of an ordinary UI task.
- `api_bootstrap.php` applies filesystem-backed rate limiting, establishes JSON error handling and request IDs, and integrates automatic API maintenance. Public API reads still consume the read rate limit.
- `session_verification.php`: ordinary bearer-session validation (`requireLogin`, `getLoggedInUserId`). A public read must work without a token; owning/private operations require the appropriate checks.
- `api_helper.php`: common helpers, including GUID normalization. Project GUIDs are stored without separators; external clients can supply ordinary hyphenated GUIDs.
- `helpers/private_config.php` and ignored `config/*.php`: database, SMTP, VirusTotal and administrative configuration. Use example files and `../docs/api-operations.md`; never expose secret values.
- `helpers/admin_auth.php`: separate administrator key, distinct from user session tokens. `helpers/virus_scan_helper.php`: uploaded archive validation/scanning. Preserve both boundaries.

## Endpoint map

| Area | Files | Purpose |
| --- | --- | --- |
| Account lifecycle | `register.php`, `confirmRegistration.php`, `login.php`, `changePassword.php`, `generatePasswordResetCode.php`, `captcha.php`, `mailer.php` | Registration/confirmation, sessions, credential recovery, CAPTCHA and mail |
| Profiles | `userinfo.php` | Legacy private profile by token; public username lookup by `id` |
| Project discovery | `projects.php`, `helpers/project_search_helper.php` | Search and optional `mine` mode; paginated metadata with nested stable versions |
| Project CRUD | `project.php` | Metadata lookup and owner-only create/edit/delete |
| Current project payload | `project_content.php` | Base64 archive in `Content` |
| Stable project versions | `project_version.php`, `project_version_content.php` | Version metadata/actions and version archive in lowercase `content` |
| Extensions | `extensions.php`, `extension.php`, `helpers/extension_search_helper.php` | Extension discovery and management |
| Extension versions | `version.php`, `version_content.php` | Version metadata/content and dependencies |
| API metadata | `apimetadata.php` | Instance capabilities |
| Administrator operations | `admin/account.php`, `admin/cleanup.php` | Complete account erasure and explicit retention cleanup |
| Public job hook | `execute_jobs.php` | Acknowledges and triggers API-owned gated maintenance |

## Project contract and access

`constants/project_visibility.php`: `0` private, `1` public, `2` dedicated. Anonymous discovery returns public projects. `mine` requires login. Read access to stable version metadata/content uses `helpers/project_access.php`; never expose private existence or version history to unauthorized users. Mutation endpoints enforce ownership; projects with stable versions cannot be deleted through ordinary project deletion.

Project DTOs contain `Guid`, `Name`, `Description`, `Visibility`, `CreatedBy`, `CreatedAt`, `UpdatedAt`, `Revision`, `Versions`, `DownloadCount`, `Relevance`, `Classification`, `UsedByCount`. Version DTOs also expose `DownloadCount`. `CreatedBy` is a user ID, not a username. Public `userinfo.php?id=<id>` returns the shared profile shape with only `UserName` filled; names, email and products stay empty. Token profile behavior is different and must remain private. See `../docs/userinfo.md`.

`projects.php` accepts optional `limit` (1–100; default 100) and `offset` (non-negative; default 0). It still returns the existing JSON array. `X-Total-Count`, `X-Page-Count`, `X-Page-Size`, `X-Offset` carry paging metadata. Counts and result rows use identical access/search filters. The SQL orders by central relevance (currently download totals), pages projects before joining versions, and uses a project-ID tie-breaker for deterministic ordering. See `../docs/download-statistics.md` for counting and schema migration rules. See `../docs/project-pagination.md` for examples and edge cases.

Classification/filtering and idempotent reference synchronization are documented in `../docs/project-classification.md`. PHP migrations share the SQL migration ledger and transaction; they must not commit independently.

`GET project.php?guid=...&includeNotice=1` optionally adds `Notice` from the current project's archive; the ordinary DTO
and list responses remain unchanged. `helpers/project_notice.php` rechecks access, bounds the compressed archive and
the selected `project_file.json`, handles UTF-8 BOM, and returns only its root Notice. It never counts as a download.
An empty notice is `""`; an unreadable archive is `null`. No schema change or persisted Markdown copy is needed.

Project create/update revision responses and optional atomic `ExpectedRevision` checks are documented in
`../docs/project-revisions.md`. Working revisions start at 1 and advance once per successful metadata/content request; UpdatedAt remains display metadata.
Omitted conditions retain legacy behavior. Content responses include Revision and UpdatedAt from the same row as Content.

## Jobs and state

`jobs/cleanup.php` owns retention, database advisory locking and the central 24-hour success/five-minute retry gate. `helpers/maintenance.php` is a compatibility entry. `helpers/account_erasure.php` transactionally removes an account and its dependent records. `jobs/log.php` writes private daily summaries. Website jobs in `../jobs/` are separate and may only call the public API job hook. Configuration and retention rules are in `../docs/api-operations.md`.

## Verification

- PHP syntax: `php -l <changed-file>`.
- Existing DB/security suite: explicitly set `FLOWBLOX_RUN_DB_TESTS=1`, `FLOWBLOX_TEST_MYSQL_PORT=<isolated-loopback-port>`, then `php tests/api-security.php` from the repository root.
- Portal integration tests live in the separate flowbloxweb repository, using FLOWBLOX_API_SOURCE_ROOT to select this checkout. This verifies the 100-row legacy response, access filtering, more than 100 browsable projects, matching totals, multiple versions, validation and portal HTTP behavior.
- These suites create/drop randomly named schemas on a dedicated local instance and do not read deployment DB credentials. Never point tests at production or an ordinary working database.
