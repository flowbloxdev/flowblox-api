# Project working revisions

Each working has `Revision BIGINT NOT NULL DEFAULT 1`. New and migrated workings start at **1**; unknown client state
must be represented separately, not as revision 0. Revision is independent of stable version numbers and UpdatedAt.

## Write contract

`POST project.php` returns `projectGuid`, `Revision: 1` and the committed `UpdatedAt`.
`PUT project.php` accepts optional `ExpectedRevision` as a positive JSON integer:

```json
{"ProjectGuid":"<guid>","ExpectedRevision":1,"Description":"Updated description","ContentBase64":"<archive>"}
```

The server locks the project row, checks ownership and compares the expected revision with the stored revision.
A matching request atomically commits metadata, content, classification, dependency index and **one** revision increment.
Content-only SaveContent requests increment the working revision too. Combined content/metadata requests increment once,
not once per field. Repeated accepted requests count as new saves even if their supplied content is identical.

Success returns `success`, `Revision` and `UpdatedAt` for that exact committed update. Conflict returns HTTP 409 with
`errorCode: PROJECT_REVISION_CONFLICT`, current `Revision` and current `UpdatedAt`, without writing anything.
Invalid expected revisions return HTTP 400 / INVALID_EXPECTED_REVISION. Ownership checks precede revision disclosure.
Failed validation, scanning or dependency checks roll back content, metadata, revision and timestamp together.
The counter is a signed 64-bit positive integer; exhaustion fails without writes rather than wrapping around.

For compatibility, omitted ExpectedRevision retains unconditional owner-only updates. Such updates still increment
Revision under the row lock. Null, zero, negatives, strings, fractions, arrays and booleans are invalid conditions.
UpdatedAt is an ordinary modification date, never a concurrency token.
No synthetic date increments or timestamp conflict comparison remain. Existing date precision is unchanged.

## Read contract

Project metadata/discovery (`project.php`, `projects.php`) includes the current working Revision.
`GET project_content.php?guid=...` returns the existing Content plus Revision and UpdatedAt selected from the same row.
Clients can therefore associate the downloaded working with its actual baseline without an unrelated metadata fetch.
Counting downloads does not advance Revision. Stable snapshots and their VersionNumber values are unchanged;
a working Revision is not a new stable release and is not embedded into the caller's uploaded project JSON.

Migration `009_project_working_revision.php` adds the column/default to existing databases without rewriting payloads
or UpdatedAt. Repeated startup never resets advanced counters. The earlier date-precision migration remains additive;
it does not participate in concurrency control. Deploy the API first; desktop baseline/state integration follows afterward.

Clients must retain successful response revisions, distinguish conflict observations from their saved baseline, and
chain the returned revision across separate metadata/content requests. Prefer one combined publication request.
No automatic retry, merge or unconditional force overwrite is performed. Explicit overwrite must target an observed revision.

## Verification

`tests/project-revisions.php` uses isolated loopback databases. Coverage includes legacy migration/retry preservation,
create/update/read consistency, actual content saves, exactly-one combined increments, malformed/stale conditions,
ownership, rollback, clock independence and rechecking after a row-lock wait. A private endpoint/scanner fixture copy
replaces only the external scan verdict for content-save tests; the shipped scanner remains fail-closed and unchanged.
