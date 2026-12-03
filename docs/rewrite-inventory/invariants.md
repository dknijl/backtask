# Document, attachment and editor invariants

The following checks exercise the native Laravel and Svelte implementation. They concern what a reader can see, what the editor can save and what the indexer can recover from a file.

| Property | Counterexample or boundary | Repeatable check |
| --- | --- | --- |
| The page count includes a page exactly once if the current actor has a live route to it in the selected projects. | A page owner in a project with Documents disabled previously received a count of one when search returned zero. | [256 two-project grant combinations through the search and analytics APIs](../../tests/Feature/Rewrite/DocumentVisibilityPropertyTest.php) |
| A document attachment returned by search has a readable project route compatible with both its upload and the caller's project filter. A workspace upload shared across projects uses the first eligible project in database order. | Revoking the selected project while retaining another can change the URL of the same file. | [Permission and route model](../../tests/formal/document_routes.smt2) and [Laravel API tests](../../tests/Feature/Rewrite/AttachmentSearchTest.php) |
| Filtering by sampled trigrams retains exact substring matches when the index is current or the row is marked dirty. The candidate limit falls back to the full search. | For the query `abcdef`, the text `def bcd abc` contains all three sampled trigrams in the wrong order. Live text and permission checks still decide the result. | [Substring and candidate limit model](../../tests/formal/attachment_candidates.smt2) |
| Splitting paragraphs across slides or introducing whitespace cannot remove later text within the 128 KiB normalized UTF-8 prefix. | 262,145 spaces on a first slide previously hid searchable text on a second slide. Reindexing preserves the old search text while the worker prepares the replacement. | [Extraction properties](../../tests/Feature/Rewrite/DocumentTextPropertyTest.php) and [upgrade and queue test](../../tests/Feature/Rewrite/AttachmentSearchTest.php) |
| Reopening supported Markdown preserves text, links, attachments and code. Rich-only formatting survives switching away from Markdown. | Literal `&copy;`, `&#91;`, punctuation in filenames and an initial `12) ` exposed lossy round trips. | [Seeded editor properties, including selections and undo](../../tests/frontend/editor-properties.test.mjs) |
| A workspace keeps its last authorized choice of Backlog mode across migrations and repeated seeding. A workspace with no saved choice defaults to on. | A PostgreSQL no-op migration still enters the ledger and must be recognized on a second migration run. | [Seven setting histories across three migration states](../../tests/Feature/Rewrite/WorkspaceModeUpgradePropertyTest.php) |
| Database preflight rejects drift in required tables, unknown migrations and duplicate ledger entries. It preserves domain data and the ledger while reporting the problem. | PostgreSQL accepted two copies of the baseline ledger entry. | [Transactional mutations of five schema objects and three ledger states](../../tests/Feature/Rewrite/CheckpointDriftPropertyTest.php) |
| Revoking the last team grant releases a team-only member. Explicit membership and promotion survive team removal. | Two releases in the same second could collide on the membership history key and leave access active. | [Team operation orders and roles](../../tests/Feature/Rewrite/TeamGrantOrderPropertyTest.php) |
| An archived project follows the reader's current access and permits restoration only for an authorized administrator. | Team membership, project role and whether the guest created the issue affect direct-link access while archived. | [Archive, access and restore properties](../../tests/Feature/Rewrite/ProjectArchiveAccessPropertyTest.php) |
| An old issue number checks access to its historical project and to the current issue. An attachment URL from a move checks its recorded project and access to the current issue. Copies have independent files. | The original URL, intermediate URL and copied file can have different visibility after two moves. | [Transfer and copy properties over three projects](../../tests/Feature/Rewrite/TransferredIssueLinksPropertyTest.php) |
| A changed, deleted or renamed attachment yields the same visible results on the accelerated and reference search paths. | A write can fall between the candidate probe and the final query. The final query reads both grants and candidates in one statement. | [Differential index tests](../../tests/Feature/Rewrite/AttachmentIndexContractTest.php) |

## Reproduction

Run these commands from the repository root with the native PHP and npm dependencies installed and Z3 on the path.

```sh
python3 tests/formal/check_invariants.py
php vendor/bin/phpunit --filter 'DocumentVisibilityPropertyTest|DocumentTextPropertyTest|AttachmentSearchTest'
php vendor/bin/phpunit --filter 'PropertyTest|AttachmentIndexContractTest'
node --test tests/frontend/editor-properties.test.mjs
PLANE_PROPERTY_SEED=20261203 PLANE_PROPERTY_CASE=107 node --test tests/frontend/editor-properties.test.mjs
php vendor/bin/phpunit tests/rewrite/AttachmentSearchBenchmark.php
```

The document-route proof treats valid project IDs as ordered positive ranks and checks the base case and induction step over an arbitrary finite list. Its premises include the live membership, page, asset and project joins. The search proof assumes one consistent read, complete dirty tracking and postings over the normalized text. The PHP tests exercise the joins and index through the application. The editor properties generate finite cases and print their seed and case number on failure.

The team proof checks arbitrary finite sequences of successful team grants, releases and direct admissions or promotions for one eligible user at a fixed workspace role. Its assumptions include serialized writes. The storage regression is exercised separately using a frozen clock on both databases. [Team membership transition model](../../tests/formal/team_membership.smt2)

The local Git history at the time of this review had one reachable commit, `3c7712e`. Working-tree tests and local snapshots supplied additional examples of regressions. They do not establish a complete historical bug list.
