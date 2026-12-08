# Project search pagination

`GET /api/projects.php` preserves the existing JSON **array** and project DTOs. Without pagination parameters it returns the first 100 matching projects as before. All additional matching projects are now reachable through optional pagination.

| Query parameter | Default | Meaning |
| --- | --- | --- |
| `limit` | `100` | Projects per request; integer 1–100. |
| `offset` | `0` | Matching projects to skip; non-negative integer. |
| `searchForName` | omitted | Existing name search; empty string lists all accessible projects. |
| `mine` | omitted | Existing authenticated own-project mode, unchanged. |

| Response header | Meaning |
| --- | --- |
| `X-Total-Count` | Matching project count before pagination. |
| `X-Page-Count` | `ceil(total / limit)`; zero when there are no matches. |
| `X-Page-Size` | Effective limit. |
| `X-Offset` | Effective offset. |

Example: `GET /api/projects.php?searchForName=&limit=12&offset=12` returns page two. For 105 public projects the headers report total 105, page count 9, page size 12 and offset 12. Convert a one-based page number with `offset = (page - 1) * limit`. Beyond the last project the response is `[]`, HTTP 200, with the real total. Invalid pagination values or array-valued search input return HTTP 400.

Counts use the same authentication, visibility and search filters as the rows. Projects are paged **before** joining stable versions: multiple versions do not inflate counts or consume multiple slots. Ordering is relevance (currently total downloads) descending, updated date descending, name ascending, project ID ascending, then version number descending. The ID tie-breaker makes pagination deterministic for unchanged data. Concurrent downloads, inserts or edits can move rows between ordinary offset pages; this is not a snapshot contract.

Headers are listed in `Access-Control-Expose-Headers`. This exposes paging metadata only where cross-origin access is already allowed; it does not grant a new origin permission. The portal uses same-origin requests.

No JSON envelope is introduced. DTOs additionally expose DownloadCount and item Relevance; see download-statistics.md. Existing C# clients ignore the added headers; updated clients can opt into paging while retaining their current project DTOs. The Cloud Portal requests 12 projects per page and uses the headers for its paginator.
