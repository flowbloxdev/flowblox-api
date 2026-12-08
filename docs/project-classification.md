# Project classification and usage

`Classification` is required metadata: `Solution` (default) or `Function` (reusable component).
POST defaults to Solution; PUT changes it only when explicitly supplied. Reuse never automatically changes intent.
`GET projects.php?classification=Function` or `Solution` filters before pagination; omission/empty returns both.

`UsedByCount` counts distinct visible projects referencing this project from their **current** content.
Anonymous callers see public referrers only; signed-in callers additionally see their own private referrers.
Published historical versions do not retain removed current references. This measures configured static reuse, not executions.

The shared `project_usage.php` parser reads bounded ZIP/JSON contents without filesystem extraction and selects only literal
`ExecuteProjectFlowBlock.ProjectSpaceGuid` values. Origin metadata, notes, duplicates, dynamic placeholders and self-references do not count.
`FbProjectUsage` has a unique source/GUID key and source/target foreign keys. Unknown targets retain their GUID with a nullable target ID;
creating the target resolves those incoming links. The sync inserts missing links, removes obsolete ones and leaves retained links untouched.
Content and links update in the same transaction with the source row locked. Metadata-only updates preserve links.

The existing migration runner supports SQL and PHP files in the **same** naturally sorted history, under its schema advisory lock.
PHP scripts return a callable accepting the existing connection and must not commit; success is recorded only after completion.
Migration 1 creates classification/usage storage; migration 2 invokes the shared parser/sync for each existing project (one archive at a time).
Invalid legacy archives are logged and skipped; a valid content update repairs their derived links.
Migration 3 applies the explicit reviewed classification seed in `project-classifications.json`, once. Other projects remain Solution.
The first request after deployment performs these migrations, including on a newly initialized DB. No manual DB changes are required.

Migration 4 translates stored `Standard` classifications to `Solution` and updates the column default. Historical migrations remain unchanged. The API accepts legacy `Standard` input as an alias; responses and new writes use `Solution`. Existing portal links using `classification=Standard` are normalized to `Solution`.

## Subflow metadata and visibility

Project metadata includes `SubFlowGuids`, a list of directly referenced Project Space GUIDs. No project archive is needed to traverse these links.
`GET project.php?guid=...&version=N` returns the selected stable snapshot's links; an unknown version returns 404.
Migration 5 creates the dependency index; migration 6 backfills current projects and stable snapshots using the same bounded parser.
The index retains literal version pins internally; `UsedByCount` continues to describe current content only.

Saving or publishing validates dependencies in the same transaction. Public projects may reference public projects only,
including references retained by published stable snapshots. Making a referenced project private is rejected while a public
parent still depends on it. Private projects may use their owner's private projects. Fixed local project paths are rejected
in uploaded archives; dynamic project-file parameters remain supported. Existing unresolved GUIDs remain represented in metadata.
