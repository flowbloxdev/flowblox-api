# Download statistics and relevance

`DownloadCount` is an additive, zero-default counter on `FbProject`, `FbProjectVersion`, `Extension` and `ExtensionVersion`.
Metadata returns it at the item and version levels. Item metadata also exposes `Relevance`; the central
`fb_downloadRelevanceSql()` currently uses the total downloads. Both catalog queries sort by that expression before
paging, with deterministic secondary ordering. Change that one expression to change server-side relevance.

Each successful content response counts once. A version response increments both its version and parent in one
transaction using SQL increments, avoiding lost updates. Current project content increments only its parent.
Metadata, `hasContent`, rejected requests and missing/empty payloads do not count. Extension content uses the same
owner/active/released visibility rules as discovery. Content responses use `Cache-Control: no-store`.
Counters measure served responses, including repeated downloads and owner requests; they are not unique users,
completed network transfers or historical usage. No IP addresses or user download histories are stored.
Old deployments start at zero. A local client cache does not make another content request and therefore does not count.

## Schema migrations

The existing `FbSchemaMigration` table is the authoritative per-database ledger. No local JSON checkpoint is needed;
it could disagree with another deployment instance or a restored database. Bootstrap acquires the schema advisory
lock, installs `sql/FlowBloxDb.sql` when empty, then applies every unrecorded SQL script in `sql/migrations/`.
Natural filename ordering supports `flowblox_db_migration_script_0.sql`, `_1.sql`, `_2.sql`, `_10.sql`, etc.
Existing numbered migrations remain supported and recorded. A script is recorded only after all its statements succeed.
On failure startup fails without recording success; the next startup retries that script.

MySQL DDL can [commit implicitly](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html), so schema changes
must be additive and retry-safe rather than relying on transaction rollback. The download migration checks
`information_schema` before adding each column and is safe after partial completion or a fresh schema installation.
Do not edit already deployed migrations; add a new numbered script. Back up the database before deploying schema changes.

Verify with PHP lint and `tests/api-security.php` / `tests/cloud-portal.php` on an explicitly enabled isolated loopback DB.
