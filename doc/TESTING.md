# Doctis Testing Guide

This document indexes every test method available in the Doctis codebase:
what each one covers, when to reach for it, and how to run it. It is a map,
not a tutorial — each section links to the authoritative source (script
`--help`, source file, or a design doc) for full detail.

Unless a section specifies a remote target, commands run **locally on the
native development VM** (`10.0.0.109`),
whose nginx serves the running clone at `/var/www/html/doctis` as
`http://10.0.0.109/doctis/`. See [CLAUDE.md](../CLAUDE.md)'s Development
Environment section and [DEV-SETUP.md](../DEV-SETUP.md). Deploy a change to
the running clone before testing it. The former vaio host is no longer the
test environment; older run records below that mention it are history.

The VM holds persistent data (imported projects and the HCR571 pilot), and its
outbound email is live. Use throwaway projects for anything destructive, and
turn email notifications off before tests that queue mail in bulk.

---

## 1. Overview — which test method for which change

| You changed... | Use |
|---|---|
| PHP core/API logic with no git or SOAP surface | §2 PHPUnit |
| SOAP endpoint (dwg, primary file, attachment) | §3 `doctis-soap-test.sh` |
| Document SOAP update, monitors, notes, relationships (`mc_dwg_api.php`) | §2 `tests/soap/DwgApiTest.php` |
| Git storage backend / repository resolution / path handling | §4 `test-git-php.php` + `test-git-doctis.php` |
| Repository import (`admin/import-git-repo.php`) | §5 Import dry-run/real-run against a scratch repo |
| Smart HTTP gateway (clone/push, auth, hook enforcement) | §6 remote clone/push script, or §4's hook-enforcement steps |
| Source repository release records, push policy | §4 `test-git-doctis.php` steps 14-15; a real push per [doc/git/SOURCE_REPOSITORIES.md](git/SOURCE_REPOSITORIES.md) §10 |
| Git LFS (server, pointer resolution) | §4 `test-git-doctis.php` step 19; a real `git-lfs` client round trip per [doc/git/GIT_LFS.md](git/GIT_LFS.md) §9 |
| A page, form, or workflow with no good headless test | §7 curl-based testing |
| AI Meeting Assistant, meetings, My Meetings, minutes approval | §7a meeting end-to-end |
| Organisation chart, PDF and Visio CSV export | §2 `OrgChartTest` and the chart's HTML/PDF/CSV modes |
| Documentation Topics (catalogues, tags, applicability, Topics page) | §2 `TopicApiTest` + §7b |
| Document publishing (Publish button, website, project Publishing settings) | §2 `DwgPublishTest` + §7d |
| Metadata cut-over (`admin/doctis-metadata-cutover.php`) | §2 `DwgMetadataStripTest` + a `--dry-run --diff` on the VM |
| Anything touching schema | §8: upgrade (new table) or rebuild (changed table) first, then re-run the relevant suite above |
| You aren't sure what else broke | §9 full regression sweep |

---

## 2. PHPUnit (`tests/`)

For persistent project storage, run `RepositoryAssociationTest` with
`RepositoryBrowserTest` and `ProjectOwnerTest` against an isolated database.
The association suite uses temporary Git/LFS stores and disposable records. It
covers reparenting, first upload, registration of existing files/trees, Drafts,
historical commits, shared-store ownership, membership/collision scope, legacy
backfill, missing objects, copied stores requiring explicit selection, rollback,
two-process first use, failed-write retry and registered LFS payload availability.
Also run `admin/test-git-doctis.php` and the Git mechanics script against a
disposable target after inspecting their storage paths.

HTTP checks must cover owned/shared/prospective labels, explicit-assignment
confirmation, stale forms, CSRF rejection, policy controls limited to the owner,
administrator-only backfill preview/apply, ordinary-user denial and Hindi text.
Viewing or cloning must not create associations. Existing-data rollout is in
[Project repository linkage](git/PROJECT_REPOSITORY_LINKAGE_PLAN.md#9-storage-association-implementation-and-rollout).
The code reuses the existing association/config tables; no schema rebuild or
incremental DDL script is needed.

For source-document README previews, run `RepositoryPreviewTest`. Its temporary
Git fixtures cover recorded commits versus HEAD, subtree roots, case variants,
missing files, size/encoding limits, symlinks, LFS pointers, Markdown formatting,
heading anchors, unsafe HTML/URLs and permission-aware relative links. Check the
actual document page as a reporter, developer, viewer below the primary-content
threshold and a non-member of a private project. Ordinary file records and source
trees without a README must remain unchanged. Viewing must preserve registered
versions and Git refs and queue no email.

Verified on PHP 8.4, 7 December 2026: **6 tests / 116 assertions**, **20 HTTP
checks**, and Hindi UI rendering in a separate disposable database and Git store.
These checks did not deploy code or modify operational VM/remote data.

Verified on PHP 8.4, 28 November 2026: **550 core tests / 2,104 assertions**, with
one existing skip. This includes 16 association cases; Git mapping passed
**231 checks** and Git mechanics **20 checks** (the latter with its fixture
paths redirected under `/tmp` and identity set only for the test process).
There were **27 HTTP/state checks** and **two Hindi rendering checks**, covering
assignment/creation confirmation, genuinely stale previews, CSRF and access
denial, owner-only policy controls and backfill application. Mail remained
disabled with an empty test queue. No operational code or mappings were deployed
or changed; the VM's existing data received a read-only association preflight.

The GitHub Actions matrix requires PHP 8.2, 8.3 and 8.4, with PHP 8.5 as
an experimental job. PHP 8.2 is the minimum supported runtime, enforced by
both Composer and the application bootstrap. PHP 7.4, 8.0 and 8.1 are not
supported. PHP 8.0 has a known repeated-time conversion defect ([PHP bug
80664](https://bugs.php.net/bug.php?id=80664), fixed in 8.1); the meeting
timezone regression remains enabled for every supported version.

For document-view metadata, verify default and explicit
`dwg_view_page_fields` lists through `dwg_view.php`: Classification is enabled
by default, an explicit list may hide it, and Severity/Reproducibility/Resolution
must stay absent even if a legacy list includes them. Check stored Classification
is escaped. Classification replaces Publisher in the upper metadata heading
row and its matching value row. Status, Due Date and Priority share the final
row as three label/value pairs in the same six-column table, without a nested
table. Hidden fields retain empty cells so the other fields do not shift.
No schema update is required. On deployment, an explicit
configuration override that omits `classification` must be updated to include
it if the field is wanted.

Verified on PHP 8.4, 2026-11-15: 22 HTTP checks against a temporary loopback
instance with a synthetic private document/project, plus the full `mantis`
suite (488 tests, 1,857 assertions, one pre-existing skip). Email was disabled;
the synthetic HTTP records and temporary server were removed afterwards.

For managed companies, run `CompanyTest`, `UserProfileUpdateCommandTest` and
`UserUpdateProfileCommandTest` on schema 82. The company suite applies the
tracked migration to temporary legacy tables and compares its result with
the canonical user definition. Also run `OrgChartTest`, `AiKnowledgeTest`,
`AiSessionTest` and meeting tests when changing the joined company labels.
Schema/update and isolated HTTP verification details are in
[COMPANIES.md](COMPANIES.md). Do not run new profile code against the old
free-text-company schema or load an old user dump directly into schema 82.

For managed email domains, run `EmailDomainTest`, `LoginIdentifierTest` and
`UserNamePolicyTest` on an isolated database with email disabled. The domain
suite covers global DB overrides, empty versus missing values, exact matching,
invalid inputs, stale edits, scoped conflicts, write access, malformed-policy
repair and rollback when the second list write fails. HTTP verification must
also exercise Review/Save, CSRF denial, truncated forms, affected accounts,
ordinary-user denial, sign-up, retained login and English/Hindi help. See
[EMAIL_DOMAINS_PLAN.md](EMAIL_DOMAINS_PLAN.md) for migration and operation.

Verified on PHP 8.4, 18 November 2026, in a disposable database: the full
`mantis` suite passed **534 tests / 2,020 assertions**, with one existing skip.
There were **32 HTTP checks** plus a malformed-policy browser repair test.
The one-time migration was checked for dry-run behaviour and idempotence.

For username/email login, run `LoginIdentifierTest` with `UserNamePolicyTest`.
The login suite creates/deletes disposable accounts, disables outgoing email,
and restores its process-local configuration. It covers case-insensitive
email matching, special characters, username precedence, duplicate/disabled
accounts, registration-policy changes, the opt-out setting and shared failed
login counters. Verified on PHP 8.4 on 2026-11-06: 28 combined tests,
108 assertions. A temporary loopback HTTP instance also verified the two-step
form, username/email login issuing the same account cookie, and wrong-password
rejection. The deployed VM configuration was not changed by these checks.

For organisation charts, run `OrgChartTest`. These tests use synthetic arrays
without changing database records. They cover blank Real Name filtering,
reports to omitted managers, external managers, disconnected components and
cycles, PDF graph labels, duplicate names, CSV round trips and spreadsheet
formula protection. Verified on PHP 8.4 on 2026-11-02: 8 tests, 45 assertions.
Read-only page checks in a temporary checkout matched HTML/CSV users against
enabled accounts with Real Names and generated a complete PDF. Actual Visio
import remains an operator acceptance check; steps are in the user manual.

For the screen layout switch, check that the default view matches
`?layout=vertical`, and check the alternative `?layout=horizontal`
in a browser with a wide reporting group, several nested branches, a single
report, multiple roots and external managers. The root must be above a
horizontal row of its direct reports; all deeper siblings must share an indent
and follow the preceding sibling's entire subtree. Each left connector must
stop at its own last report, and each first-row card must connect to its subtree
even when the subtree is wider than the card. Both layouts must retain the same
users and reporting relationships, escape staff text, and offer a link back to
the other layout. PDF and CSV export remain independent of the screen layout
selection.

With a chart larger than the browser window in both directions, verify the
chart's horizontal and vertical scrollbars are visible within the window.
Scroll each axis independently, resize the window and change layouts; both
scrollbars must remain accessible without scrolling to the end of the chart
through the page. Check a small chart does not gain unnecessary height and
that the chart can receive keyboard focus for scrolling.

For meeting timezone changes, run `MeetingTimezoneTest` and `MeetingApiTest`.
The timezone suite covers both Sydney DST transitions, other regions and a
half-hour clock change, invalid/gap/overlap input, saved series zones despite
changed account/process zones, paused scheduling, dry runs, AI follow-ups and
UTC calendar exports. Use disposable fixtures, turn email off in the test
process, and disable meeting document storage for every department. These
tests exercise the AI document processor without calling an AI provider.

Existing schema-80 databases need
`admin/tools/schema-updates/2026-11-01_meeting-timezones.sql` before running
the updated code. It adds the canonical columns and pauses old recurring
series for explicit timezone confirmation; it does not convert timestamps or
change the schema version. Back up first on live. Compare both altered tables
with steps 60 and 63 of `admin/schema.php`.

Verified on the native VM, 2026-11-01: 48 combined meeting/timezone cases
(261 assertions), plus the schema-update regression (8 assertions). The schema
test applies the tracked SQL to temporary legacy tables and compares it with
fresh canonical definitions. HTTP checks covered named-zone forms, recurrence
saving, invalid input without partial updates, both repeated-time choices,
location-only edits and the downloaded calendar. Fixtures were removed; no
emails or external AI calls were made.

**What it covers:** MantisBT core API unit tests and the Doctis tests in
`tests/Mantis/` (`Topic*Test`, `MeetingApiTest`, `AiKnowledgeTest`, `UserNamePolicyTest`,
`DwgOwnershipTest`, `UserTransferTest`, `ProjectOwnerTest` and
others), plus SOAP integration tests (`tests/soap/`) via PHP's SoapClient.
New document-domain unit tests belong in `tests/Mantis/`.

**Setup (one-time, already done on the VM):** in the running clone,
`composer install`, then `cp tests/bootstrap.php.sample tests/bootstrap.php`
and set `MANTIS_TESTSUITE_SOAP_HOST`, `USERNAME` and `PASSWORD`. The VM's
`tests/bootstrap.php` (gitignored) points SOAP at
`http://10.0.0.109/doctis/api/soap/mantisconnect.php?wsdl` as administrator.

**Run** in the running clone, after deploying the change:
```bash
cd /var/www/html/doctis
sudo -u www-data vendor/bin/phpunit --testsuite mantis     # 423 tests, 2026-11-01
sudo -u www-data vendor/bin/phpunit tests/soap/DwgApiTest.php   # document SOAP API, own scratch project
vendor/bin/phpunit --testsuite mantis --filter Topic       # a filtered run also works as robert
```

Config: [phpunit.xml](../phpunit.xml) — three suites (`mantis`, `soap`,
`mantis core formatting`). A `rest` suite exists but is commented out: its
tests target stock MantisBT REST (`MANTIS_TESTSUITE_REST_HOST`), not the
Doctis `documents`, `licenses` and `topics` routes.

For administrator profile editing, run:
```bash
sudo -u www-data vendor/bin/phpunit --testsuite mantis --filter UserUpdateProfileCommandTest --do-not-cache-result
```
The 14 cases cover all additional profile fields, clearing and omitted values,
length limits, invalid input without partial updates, protected/disabled users
and access denial, plus the installed and canonical schema invitation defaults.
Fixtures have blank primary emails and update notifications
are disabled for each command, so these tests do not queue mail.

The `UserProfileUpdateCommandTest` filter covers self-service profile updates,
including timezone and preservation of saved invitation preferences. New accounts
default to all meetings (`meeting_invite=2`); existing preferences retain their
meaning (`0=never`, `1=departmental`, `2=all`). Changing this column's schema
default requires rebuilding the user table from `admin/schema.php` on an
existing installation; the normal schema upgrade does not change it.

---

## 3. SOAP endpoint smoke test — `doctis-soap-test.sh`

Raw curl envelopes, the base64 double-encoding rule and the *Procedure not
present* checklist are in [api/SOAP_DIAGNOSTICS.md](api/SOAP_DIAGNOSTICS.md).

**What it covers:** all 13 Doctis-specific SOAP operations end-to-end against
a *live* instance: status enum, document fetch, primary-file lifecycle
(upload → metadata → download → delete), attachment lifecycle. This is the
fastest way to confirm the whole PHP → SOAP → git/DB stack is wired correctly
after a change, without a browser.

**Properties:** non-fatal (later steps run even if earlier ones fail so you
get a full picture), idempotent (cleans up leftover state from a prior run at
the start). The target `dwg_id` is required and must be a **throwaway
document** in a real project: the test deletes its primary file at the start
and again in step 7. The schema's seed row (`dwg` id 1) has `project_id=0`
and fails from step 4.

**Setup:** create a scratch top-level project and a document in it (no file
needed). Turn email notifications off while the test runs: `manager` has a
real address and `$g_email_receive_own` is ON.

**Run:**
```bash
bash /var/www/html/doctis/admin/tools/doctis-soap-test.sh \
  http://10.0.0.109/doctis manager '' <dwg_id>
#  host                    user    pw  throwaway document
```

**Clean up:** the upload creates a repository for the scratch project. Delete
the document, the `{repository}` and `{project_repository}` rows, the project,
and `/var/git/doctis/<slug>-r<id>.git` plus its worktree.

Run 2026-10-13 on the native VM, against a scratch project removed afterwards:
13 of 13 passed.

Full endpoint reference, raw-curl SOAP templates, and base64Binary
double-encoding notes: CLAUDE.md §"SOAP API Testing and Diagnostics".

---

## 4. Git storage integration tests

Two complementary scripts — deliberately layered, so a failure immediately
tells you whether the fault is in raw git mechanics or in the Doctis mapping
layer on top of them (see
[doc/git/GIT_SOLUTION_SPACE.md](git/GIT_SOLUTION_SPACE.md) for why the two
layers are architecturally separate).

### 4a. `admin/test-git-php.php` — pure git mechanics

**What it covers:** the czproject/git-php integration itself, with no
Doctis core bootstrap: init, clone, add, commit, push, retrieve-by-SHA, HEAD
retrieve, SHA256 integrity, soft-delete, history retention, and
**pre-receive hook enforcement** (force-push rejection, ref-delete rejection,
`refs/doctis/*` client-write rejection). Self-contained — creates and tears
down its own temporary bare repo.

```bash
sudo -u www-data php /var/www/html/doctis/admin/test-git-php.php
```

Must pass before enabling git storage on any new server. Run 2026-10-13 on
the native VM: 20 of 20 passed.

### 4b. `admin/test-git-doctis.php` — the Doctis mapping layer

**What it covers:** everything `core/repository_api.php` and the
path-as-data model in `core/file_dwg_api.php` add on top of raw git — 93
checks (2026-10-13): path sanitiser, repository-entity CRUD, project→
repository resolution (explicit link → hierarchy inheritance → create at
top-level project), on-disk materialisation, primary upload with the default
and a `{category}/{filename}` template, same-filename vs. new-filename
replacement (directory-sticky, HEAD stays single-copy), register-by-reference
(`file_dwg_primary_register()`), cross-project path-collision rejection,
dangling-path detection (`file_dwg_git_head_info()` after an external
delete), sync-to-HEAD promotion, repository adoption (`repository_adopt()`
— full history, remotes stripped), moving a document to a project with
another repository (step 12b: the primary file follows, the source keeps its
history, a document with a Draft is refused), and rename relocation.

Steps 14 and 15 (2026-10-25) cover **source repository release records** —
registering the repository root as a document, the tree marker and zero
filesize, the approved pin, `git archive` download, the refusal of an upload
onto a release, a push raising a Draft while On Record stays pinned,
promotion cutting the next release, exclusion from publishing and from the
move path — and the **per-repository push policy**, including a real
force-push and branch deletion through the hook under each policy, that
`refs/doctis/*` stay unpushable under both, and that an approved release
survives a force-push past it followed by `git gc --prune=now`. See
[doc/git/SOURCE_REPOSITORIES.md](git/SOURCE_REPOSITORIES.md).

Step 19 (2026-10-26) covers **git LFS**: oid validation, pointer parsing
(including that an ordinary document and a lookalike without the spec URL are
both refused, and that a large file is never scanned), the object-store path
fan-out, and then the behaviour that matters — a document whose blob is a
pointer records the *file's* size rather than the pointer's, reading it
resolves to the stored object, and a pointer whose object is absent reads as a
missing file instead of serving the pointer text. The pointer is written with
`git hash-object`, so no `git-lfs` client is needed to run the suite. See
[doc/git/GIT_LFS.md](git/GIT_LFS.md); the client-side round trip is recorded
there in §9.

Step 20 (2026-10-28) covers the **unowned repository** lifecycle: that a
repository in use is refused and nothing is touched, that deleting a project
leaves its repository row, bare repository, worktree and LFS objects behind
(the defect), that the Git Store then reports it as `unowned` and that a
dangling `{project_repository}` row does not count as use, and that removing
it clears the rows and all three directories while an unrelated repository is
untouched.

Step 21 (2026-10-28) covers **registering a file pushed from a clone**: that
`doc_id` becomes the document *number* and never the reference (which Doctis
owns as the on-record SHA), that a file is pinned to the commit that last
changed it even after HEAD has moved past it, that only a text file with a
frontmatter title qualifies for bulk registration while a binary never does,
and that a binary registers one at a time with its real size.

Step 22 (2026-11-01) covers what bulk registration takes: never a file under a
registered repository record, and only Markdown -- a text file carrying the
same block, and Markdown without one, stay unregistered.

Bootstraps the full core, creates and tears down its own
projects/documents/repositories.

```bash
sudo -u www-data php /var/www/html/doctis/admin/test-git-doctis.php
```

Run 2026-10-13 on the native VM: 93 passed, 0 failed; the existing projects
and repositories were untouched. Run 2026-10-16 with step 12b: 102 passed,
0 failed. Run 2026-10-25 with steps 14-15: 137 passed, 0 failed.

Architecture reference: [doc/git/GIT_ARCHITECTURE.md](git/GIT_ARCHITECTURE.md).

---

## 5. Repository import — `admin/import-git-repo.php`

**What it covers:** adopting an existing git repository as a Doctis project
(optionally with sub-projects sharing its repository) and registering its
qualifying files as documents by reference, with no commits made to the
source content. See [doc/git/GIT_IMPORTER.md](git/GIT_IMPORTER.md) for the
full design (`.doctis` manifest format, metadata-gleaning rules, use-case
walkthroughs) and [doc/git/GIT_TODO.md](git/GIT_TODO.md) §6/WP7 for the
implementation record.

**Always dry-run first.** `--dry-run` performs Phase A/B discovery and
metadata gleaning and prints the full would-be result — projects, documents,
categories, status mapping, and every warning (unmapped frontmatter status,
unmatched owner account) — without writing anything to the database or
touching git.

```bash
I=/var/www/html/doctis/admin/import-git-repo.php
sudo -u www-data php $I --help

# Dry run — flat *.md tree, directory allowlist (HCRQMS-style)
sudo -u www-data php $I --source /var/git/MyDocs --name 'My Docs' \
  --directories content,system --patterns '*.md' --dry-run

# Dry run — one sub-project per top-level directory (monorepo-style)
sudo -u www-data php $I --source /var/git/MyHardware --name 'My Hardware' \
  --subprojects subdirs --patterns '*.pdf' --filename-parse yes --dry-run

# Real run (same flags, minus --dry-run); wrapper form:
bash /var/www/html/doctis/admin/tools/doctis-git-import.sh \
  --source /var/git/MyDocs --name 'My Docs' --directories content,system --patterns '*.md'

# Re-run later to pick up new commits — registers only new/unregistered
# paths, never deletes, reports any registered path missing at HEAD:
sudo -u www-data php $I --source /var/git/MyDocs --name 'My Docs' \
  --directories content,system --patterns '*.md' --update
```

The browser route is Manage → **Import Data**. It takes a ZIP upload, stages
it as a one-commit repository and runs the same importer with
`--subprojects none`. The VM's HCRQMS and LiDAR projects were loaded this way;
see [doc/git/HCRQMS_ZIP_UI_IMPORT.md](git/HCRQMS_ZIP_UI_IMPORT.md) and the
reload steps in
[admin/tools/data-scripts/README.md](../admin/tools/data-scripts/README.md).

**Source repository placement:** stage the source repo anywhere readable by
`www-data` *outside* `$g_git_storage_root` (`/var/git/doctis/` by default) —
e.g. `/var/git/<name>/` alongside it, not inside it. The importer clones
*from* that path; it never modifies the source. `doctis-git-reset.sh` (§8)
only touches `$g_git_storage_root`, so staged sources survive a clean-room
reset untouched.

**Verifying an import:** after a real run, confirm content integrity
end-to-end — this is what actually proves the registration is correct, not
just that rows were inserted:
```bash
# Compare a downloaded document against the git blob directly
curl -s -b "$C" "http://10.0.0.109/doctis/file_download.php?type=dwg_primary&id=<dwg_id>" | md5sum
git --git-dir=/var/git/doctis/<repo-basename>.git show 'HEAD:<git_path>' | md5sum
```
Both hashes must match. See §7 for the curl login/session pattern.

---

## 6. Remote clone / edit / push — external contributor simulation

**What it covers:** the Smart HTTP gateway's write path
(`$g_git_http_enabled`, API token auth, `$g_git_http_write_threshold`) from
the perspective of an actual external contributor: clone with a personal API
token, edit a file, commit, push — over the network, with no server shell
access. This is the one workflow the other test methods above don't reach,
because they all use the server's shell.

**Script:** [doc/git/doctis-remote-clone-edit-push.sh](git/doctis-remote-clone-edit-push.sh)
— it talks to the Doctis host only over HTTP(S), exactly as a real remote
user would. Run it from any machine that can reach the VM, the VM included.

**Prerequisites:**
- `$g_git_http_enabled = ON` on the target instance (it is on the VM)
- A personal API token (*My Account → API Tokens* in the Doctis UI, or
  `api_token_create()` for scripted setup — see the script's own header for
  a one-liner)
- The repository basename (`<slug>-r<id>`, e.g. `hcrqms-r1`) — shown on a
  document's "Advanced: Direct Git Repository Access" panel
  (`dwg_primary_head_warn.php`), or `ls /var/git/doctis/` on the server
- **A scratch repository.** The script commits an edit to the first `*.md`
  file it finds and pushes it, so on the VM do not point it at the imported
  `hcrqms`, `lidar` or `hcr571` repositories. Upload a Markdown document to a
  throwaway top-level project to create one, and remove it afterwards (see §3).

**Run:**
```bash
bash doc/git/doctis-remote-clone-edit-push.sh --help

bash doc/git/doctis-remote-clone-edit-push.sh \
  --host 10.0.0.109 --repo <scratch-slug>-r<id> --user manager
# prompts for the API token; edits the first *.md file found, commits, pushes
```

> **Gateway host note:** the gateway is mounted at the **server root**, *not*
> under the app path. On the VM's nginx, `location ~ ^/git/(.+)$` in
> `/etc/nginx/sites-available/doctis` runs `git_http.php`; Apache used
> `Alias /git` in `admin/tools/git-serve.conf`. So `--host` is `10.0.0.109`,
> not `10.0.0.109/doctis`, even though the web UI itself lives at
> `http://10.0.0.109/doctis/`.

**What a successful run proves:** authentication, read access, write access,
and — critically — that the push advanced only the repository **Draft**
(`HEAD`); the Doctis **On-Record** version (if any) stays pinned at its
recorded SHA until a manager explicitly promotes the new HEAD (*Sync to
HEAD* in the Primary Document panel, or `dwg_primary_file_sync_head.php`).
Check this directly:
```bash
# MYSQL_PWD set as in CLAUDE.md "Querying the database"
mysql -h 127.0.0.1 -u doctis doctis -N -e "SELECT git_sha FROM dwg_primary_file WHERE dwg_id=<id>;"
git --git-dir=/var/git/doctis/<repo-basename>.git rev-parse HEAD
# the two will now differ — that's the expected, correct outcome
```
The document's view page should show a "missing at HEAD" or "updated" badge
in the Draft row (`dwg_view_inc.php`) reflecting exactly this divergence.

**Negative-path check (auth rejection):** re-run with a bad token; expect a
clean `fatal: Authentication failed` from git and a non-zero exit — this is
what `git_http_require_auth()` is supposed to produce. Force-push and
ref-deletion rejection are already covered by §4a's hook-enforcement steps;
this script does not repeat them.

---

## 7. Curl-based testing

The mechanics — two-step login, project context, CSRF tokens, creating
documents, uploading and downloading primary files, diagnosing failures — are
in [CURL_TESTING.md](CURL_TESTING.md). This section covers what to test with
them, per feature.

**What it covers:** anything with real HTTP/session/CSRF/redirect behaviour
that the API-level tests above don't exercise — page rendering, form
submission, login flow, project-context redirects, file upload via
multipart. The closest thing to a browser test without a browser.

**Project repository browser:** run `RepositoryBrowserTest` with the `mantis`
suite. It uses temporary Git repositories and disposable private projects/users
and restores its configuration. Covers literal/Unicode paths, historical trees,
commit validation, bounded history pagination, inherited owner-project access,
project-specific write overrides and both policies' pre-receive protections.

Verified on PHP 8.4, 2026-11-14: 7 browser tests (176 assertions); the full
`mantis` suite passed before the additional long-history case (487 tests,
1 pre-existing skip). A temporary loopback PHP instance passed 43 HTTP/Git
checks: registered/unregistered files, folders and record links, escaped names
and commit messages, path history and pagination, historical downloads including
deleted files and LFS versions, exact binary/empty bytes, denied access for
unrelated/child-only/low-level users, read-only controls, empty repositories,
and a developer's actual Smart HTTP clone/push with prohibited pushes rejected.
Email was disabled; all HTTP fixture Git storage was under `/tmp`. No schema
or global nginx/PHP/Linux configuration change was needed.

**Repository file downloads:** test `dwg_repo_files_page.php` in both default
and expanded (`covered=1`) views, and follow filename links to
`dwg_repo_file_download.php`. Check exact bytes, attachment headers, empty and
binary files, Unicode/special filenames, LFS contents and missing objects.
Check anonymous denial, private repositories and inherited repositories where
access to the child alone must not grant access to the owner. Verified on
2026-11-14: 27 isolated HTTP scenarios, including a later push changing the
downloaded HEAD contents. Synthetic fixtures queued no mail; the deployed VM
database, Git store and configuration were unchanged.

**Login (two-step, cookie jar):** use the `$g_path` host, `10.0.0.109`.
Logging in at `127.0.0.1` loses the session on the first redirect.
```bash
B=http://10.0.0.109/doctis; C=<scratch dir>/doctis_cookies.txt
curl -s -c "$C" -b "$C" -X POST "$B/login_password_page.php" \
  -d "username=manager&return=index.php" -o /dev/null
curl -s -c "$C" -b "$C" -X POST "$B/login.php" \
  -d "username=manager&password=&return=index.php&secure_session=0" -o /dev/null
```

Full pattern library (CSRF token extraction, document creation, primary-file
upload/replace, download, diagnosing 0-byte/302/500 responses): CLAUDE.md
§"Curl-Based Testing".

### 7a. AI Meeting Assistant end to end — `doctis-meeting-chat.py`

**Retained conversations and diagnostics:** run `vendor/bin/phpunit --testsuite
mantis --filter AiSessionTest --do-not-cache-result` after upgrading to schema
80. These tests use disposable accounts without email recipients, make no AI
calls and clean up their audit rows. Coverage and the mocked HTTP checks are
recorded in [ai/ai-session-history.md](ai/ai-session-history.md).
The browser session contract can also be checked without a browser package:
`node tests/javascript/ai_assist_session_test.js`.

**What it covers:** the full meeting lifecycle through the real endpoints:
agenda conversation → meeting record + document On Record + agenda emails;
minutes conversation by the minute taker → Draft revision + approval
request; chair approval → record stamped `Approved Minutes`, Draft promoted,
meeting status 30.

**Prerequisites:** `$g_anthropic_api_key` and `$g_meeting_project_id` set;
sample users loaded (frodo, sam and gandalf opt in to invitations; their
passwords are blank). Each chat turn is a billed API call, and each
confirmation writes a document and commits to the meeting project's
repository, so use a sandbox instance.

**Email is sent for real** if SMTP is configured and the sender cron runs (as
on the native VM, see DEV-SETUP.md): each run emails the participants. The
LOTR sample users have undeliverable `.example` addresses; never invite the
role accounts, which have `@gmail.com` addresses. To inspect messages without
sending, queue them from PHP and read and delete the `{email}` rows in the
same run, just after a cron minute boundary.

**Knowledge base** (`tests/Mantis/AiKnowledgeTest.php`, no AI calls), with
the meeting tests below:

```bash
vendor/bin/phpunit --testsuite mantis --filter AiKnowledgeTest --testdox
```

Live check, which makes AI calls (procedure and results in `doc/ai/ai-knowledge.md`
§Verification):

```bash
T=admin/tools/doctis-meeting-chat.py; export DOCTIS_URL=http://10.0.0.109/doctis/
$T sam '' --mode help --clear "Where do i find the corporate directory?"   # → My View → Organisational Chart
$T sam '' --mode help --clear "<a question Doctis cannot know>"             # → says so, invites teaching
$T sam '' --mode help "<the answer>"                                       # → draft entry, asks to save
$T sam '' --mode help "Yes, add it."                                       # → KNOWLEDGE_ENTRY: id, unverified
# another user asks a paraphrase → answer cites KB-n as unverified; publish it on
# ai_knowledge_page.php → the warning goes; delete test entries afterwards
```

**Page check** (headless; needs `apt install node-jsdom`). Loads
`ai_assist_page.php` with its real scripts and checks that the hash tab is
shown, that no script fails, and that Send and Ctrl+Enter post the right chat
request. Requests are recorded, not sent: no AI call is made. It caught the
2026-10-02 bug where opening the page with `#tab-meeting` broke both chats.

```bash
T=admin/tools/doctis-ai-page-check.js; U=http://10.0.0.109/doctis
node $T $U administrator root '?meeting_id=<id>#tab-meeting' meeting   # Write Minutes
node $T $U administrator root '?series_of=<id>#tab-meeting' meeting    # Plan Next Meeting
node $T $U administrator root '#tab-meeting' meeting                   # Plan a Meeting
node $T $U administrator root '' help
```

**Unit/integration tests** for the meeting logic (no API calls, no git, no
email sent; throwaway users and meetings are removed afterwards):

```bash
cd /var/www/html/doctis   # needs tests/bootstrap.php (§2)
vendor/bin/phpunit --testsuite mantis --filter MeetingApiTest --testdox
```

Running the **whole** `mantis` suite also creates throwaway accounts in other
tests, which queue "Account registration" emails to `.test` addresses. On an
instance with live SMTP, delete them before the cron sender runs:
`DELETE FROM email WHERE email LIKE '%.test' AND subject = '[Doctis] Account registration'`.

**End to end** (frodo and sam are HCRQMS members; gandalf is a global manager):

```bash
export DOCTIS_URL=http://10.0.0.109/doctis/
T=admin/tools/doctis-meeting-chat.py

# 1. Chair plans the meeting (two turns: draft, then confirm)
$T administrator root --clear \
  "Agenda for Frodo, Sam and Gandalf on 20 October 2026 at 10am: weekly QMS progress review, 45 minutes." \
  "Yes, go ahead."
#    → SAVED_DOCUMENT: meeting_id, dwg_id, file_path, stored=true, emails_sent ×3

# 2. Chair reschedules: meeting page → Change Meeting (meeting_edit_page.php),
#    e.g. time 11:00. (Scripted: POST meeting_edit.php with the form token.)

# 3. Minute taker (first invitee named) writes the minutes, with actions
$T frodo '' --meeting-id <meeting_id> \
  "All attended. <notes per agenda item>. Actions: Frodo to … by 27 October; Sam to … by 30 October."
$T frodo '' --meeting-id <meeting_id> "Yes, save the minutes."
#    → stored=true, staged=true, actions=N

# 4. Chair approves → actions become issues
$T administrator root --approve <meeting_id>

# 5. Plan the next meeting in the series
$T administrator root --clear --series-of <meeting_id> "Same time next week please." 
$T administrator root --series-of <meeting_id> "Yes, go ahead."

# 6. Cancel it: meeting page → Cancel Meeting (with a reason; confirmation step)
```

**Check after each step** (database access: `doc/ai/ai-todo.md` §8):

| After | Expect |
|-------|--------|
| 1 | `{meeting}` status 10, sequence 0; invitees with user ids; document in category `meetings`, number `MIN-…`, file at `{dept path}/MIN-….md`, On Record, commit by the chair, `refs/doctis/approved/<dwg>/1`; YAML frontmatter `status: Agenda`; 3 agenda emails with `invite.ics` (METHOD:REQUEST) |
| 2 | sequence 1; record diff only in the changed lines, On Record (no draft); 3 "Meeting Updated" emails, calendar SEQUENCE:1 |
| 3 | commit by frodo; `{dwg_primary_draft}` row; file `revision: B`, `status: Draft Minutes`; attendance recorded; status 20; `{meeting_action}` rows with owner ids and due dates; draft emailed to participants except frodo (the chair's copy asks for approval); Approve Minutes shown to the chair only |
| 4 | stamping commit by the chair (`status`, `effective_date`, `**Status:**` only), promoted On Record, second approved ref, status 30; one issue per action in the meeting project, handler = owner (when allowed), `document_id` = the meeting document, `document_sha` = the approved SHA; approved minutes emailed |
| 5 | new meeting with `series_id` = the first meeting; agenda includes "Approval of previous minutes (MIN-…)" and the open actions; same invitees, time and minute taker |
| 6 | status 90, sequence 1; record `status: Cancelled`; CANCEL emails with the reason; struck through on My Meetings |

Runs: 2026-10-02 on the native VM. First run (steps 1, 3, 4) passed after three
fixes (missing frontmatter, private meeting project refusing the minute taker,
approval stamp). Second run (all six steps) passed without changes.

**Recurring meetings** (the scheduler makes one API call per occurrence and
emails the invitees):

```bash
# 7. Make a series repeat: meeting page → Repeats → Weekly (meeting_recurrence.php)
# 8. Evaluate and run the scheduler as the web server user, simulating a date
#    within $g_meeting_schedule_lead_days of the next occurrence
cd /var/www/html/doctis
sudo -u www-data php scripts/meeting_schedule.php --dry-run --now="YYYY-MM-DD HH:MM"
sudo -u www-data php scripts/meeting_schedule.php --series=<root id> --now="YYYY-MM-DD HH:MM"
sudo -u www-data php scripts/meeting_schedule.php --now="YYYY-MM-DD HH:MM"   # again: nothing due
# 9. Stop the series (Repeats → Does not repeat) so cron does not keep scheduling it
```

| After | Expect |
|-------|--------|
| 7 | `{meeting_series}` row (`recurrence`, `active=1`); meeting page shows the rule |
| 8 | dry run lists the series only once the lead window is reached; the real run creates the next meeting in the series (same invitees, minute taker, department, duration, location; next weekday occurrence), its document, agenda emails with `invite.ics`, a "Next meeting scheduled" email to the chair; the agenda approves the previous minutes and lists the open actions; `last_run` set, `last_error` empty; a second run creates nothing |
| 9 | no active `{meeting_series}` rows |

Also check visibility: a global manager who is not a participant sees nothing
under My meetings, everything under All meetings, and only Calendar on a
meeting page. A reporter who is not a participant is refused the meeting page.

Run 2026-10-02: series 27 scheduled MIN-QA-20261103 as of 31 Oct; all checks passed.

### 7b. Documentation Topics

Design and scope: [doc/topics/TOPICS_PLAN.md](topics/TOPICS_PLAN.md).

**API rules** (`tests/Mantis/TopicApiTest.php`; throwaway projects, document
rows and catalogues, removed afterwards; no git, no email):

```bash
cd /var/www/html/doctis
vendor/bin/phpunit --testsuite mantis --filter Topic --testdox
```

`TopicApiTest` (phases 1 and 1b), `TopicExpectationApiTest` (phases 2 and
3: stale writes, activity, unversioned evidence, catalogue migration, shared
documents) and `TopicSnapshotApiTest` (phase 3 snapshots) share
`TopicTestCase` (throwaway records; project deletion removes every Topic
record of the project).

Covers: the bundled STD-ENG-004 Rev A catalogue (codes as strings, 21–23
under 20); code, title and one-level parent validation; publish needs an
approved source document and freezes the catalogue; applicability starts
Undecided, needs a rationale for Not applicable and keeps history; declared
coverage with no parent/child roll-up and archived documents not counted; tag
history types; retired Topics, disabled projects and catalogue switches
refused; the feature switch; moves, document deletion and project deletion.

**Pages** (needs `$g_topics_enabled = ON`): log in with curl as in §7, then
- Manage → Topics: load the bundled catalogue, create a scratch catalogue,
  add a principal and a child Topic, edit, retire, delete, delete the
  catalogue. Duplicate codes and deleting a parent with children are refused.
- With a project selected, `topic_page.php`: enable Topics, tag documents
  from Untagged documents and from `dwg_view.php` (the Documentation Topics
  panel), record decisions on `topic_detail_page.php` (Not applicable without
  a rationale is refused), and check the document History lists "Topic
  added/changed/removed".
- Roles (sample users, blank passwords): viewer is refused the Topics page and
  sees no panel; reporter sees but cannot tag; developer tags; manager also
  decides; only administrators reach Manage → Topics.
- Make a tagged document private: a reporter sees "Restricted documents are
  also tagged" instead of it, and the coverage is unchanged.
- Phase 1b. Document list of a Topics project: Topics column (whole tags in
  bold) and Topics filter; `dwg_search.php?project_id=<P>&topic[]=T20` lists
  documents tagged 20 or 21–23, `topic[]=-2` the untagged ones (log in at the
  server's own address so the redirect keeps the session). A project without
  Topics shows neither. Bulk **Add Topic** tags the selection and reports
  documents already tagged. The create form's Topics block tags the new
  document; an unknown Topic id is refused before anything is created.
  `topic_export.php?format=csv|print&project_id=<P>` (viewer refused).
  SOAP `mc_dwg_get` and REST `/api/rest/documents/<id>` return `topics`.
- Phase 2, in a throwaway project (not a pilot: expectations and assessments
  are engineering decisions): load the default milestones; add an
  expectation (due SRR/PDR, Approved); its page shows Not due at Planning
  and Missing at SRR/PDR; link a tagged document (Pending: assessment
  required, Draft but Approved required); assess Adequate (Pending: maturity);
  set the document to approved (Satisfied); change its revision
  (Reassessment required, "has a new version"); reassess (Satisfied).
  Decide every Topic and authorise the profile; the Topics page shows
  readiness No expectations due at Planning and Ready at SRR/PDR. Roles:
  viewer refused; reporter reads; developer links and removes evidence;
  manager edits, assesses and manages milestones. Delete the project via
  Manage → Projects: every Topic record of it goes.
- Phase 3, in throwaway projects (create and delete them from the PHP
  command line; a document needs a `{dwg_text}` row to show):
  - Snapshot: with one public and one private evidence document, take a
    snapshot from the Topics page. The administrator sees both; a reporter
    sees the public one, "not visible to you now", and the reason naming the
    private one redacted, on the snapshot page, its CSV
    (`topic_export.php?format=csv&snapshot_id=`), the live Topic page and
    REST.
  - Catalogue revision: Create Revision on a catalogue, change a Topic in the
    copy, open "Review the change" from the project's Topics page, confirm
    the move; the project and its decisions use the new revision and
    Activity records it.
  - Shared document: share another project's document from the Topics page;
    it shows "from <project>", and its own page lists "Also used by" even
    when its project has no Topics. Remove the history rows it adds to the
    shared document afterwards.
  - REST, logged in: `api/rest/topics/catalogues`, `topics/<P>`,
    `topics/<P>/snapshots`, `topics/snapshots/<id>`; a project without Topics
    and a missing snapshot give 404.

Run 2026-10-13 on the native VM (HCR571 pilot, project 29): 256 `mantis` tests
passed, including 12 `TopicApiTest`; all page and role checks passed. Phase 1b,
same day: 260 tests (16 `TopicApiTest`) and the checks above passed. Phase 2,
same day: 268 tests (16 + 8 `TopicExpectationApiTest`) and the phase 2 walk
through above passed. Phase 3, same day: 276 tests (32 Topic tests: 16 + 13 + 3)
and the phase 3 checks above passed. After the same day's database rebuild,
the pilot is project 5 and the full `mantis` suite passed again.

### 7c. Self sign-up — naming policy, approved domains, captcha exemption

**Unit tests** (`tests/Mantis/UserNamePolicyTest.php`): the username format,
reserved names (refused unless an administrator creates the account),
lowercase storage, domain matching, and the before- and after-captcha checks.

```bash
vendor/bin/phpunit --testsuite mantis --filter UserNamePolicyTest --testdox
```

**Page flow** (curl, anonymous): fetch `signup_page.php` for `signup_token`,
POST `signup.php` with `username`, `email` and `captcha`, then fetch
`signup_page.php` again. A refused sign-up redirects there, and the reason is
in `<div id="signup-message">`, with the values entered filled back in. A
captcha cannot be solved from curl, so test the captcha refusal with an
approved non-staff domain, and a successful sign-up with a domain in
`$g_signup_captcha_exempt_domains`. Set `$g_enable_email_notification = OFF`
first, and delete the test account afterwards (`user_delete()`). The page
script `js/signup.js` (lowercasing, the email-address and reserved-name
messages, hiding the captcha) has no browser test; check it in a browser.

Run 2026-10-14 on the VM: every refusal returned to the form with its
message, a staff-domain sign-up created a lowercase account without the
captcha, and the full `mantis` suite passed (295 tests on `topics` with this
work merged).

### 7d. Document publishing — Publish button, website, project settings

**Unit tests** (`tests/Mantis/DwgPublishTest.php`) cover:
- path handling, roots and target refusals (outside a root, traversal, not a
  directory, a symbolic link out of the root, overlap with the git store);
- the website URL check;
- the template partial guard;
- markers, the sidebar and the site file handling under a temporary root.

`testPublishAndWithdraw` publishes and unpublishes a real public Markdown
document into a temporary site. It runs only when `DOCTIS_PUBLISH_TEST_DWG`
names that document, because it adds two history entries.

```bash
sudo -u www-data vendor/bin/phpunit --testsuite mantis --filter DwgPublishTest --testdox
sudo -u www-data DOCTIS_PUBLISH_TEST_DWG=<id> vendor/bin/phpunit --testsuite mantis --filter DwgPublishTest
```

**Browser check:** the steps are in
[publish/PUBLISHING.md](publish/PUBLISHING.md) §8. They need
`$g_dwg_publish_roots` in `config_inc.php` and a target directory writable by
`www-data`.

Run 2026-10-15 on the VM: `DwgPublishTest` passed (17 tests, including the
end-to-end test on document 2). The full `mantis` suite passed (312 tests, 1
pre-existing skip). The page checks passed over HTTP as `manager`. Details
and the resulting VM state: [publish/PUBLISHING.md](publish/PUBLISHING.md) §8.

### 7e. Document ownership — creator, owner and assignee

**Unit tests** (`tests/Mantis/DwgOwnershipTest.php`, 14 tests): the three
person fields, owner eligibility against `$g_own_dwg_threshold`, the claim and
takeover rules, release, assignee claim, the licence requirement for owners,
the owner filter and list column, and the history label. Two of them are
regressions: that `DwgData::create()` persists `owner_id` and `handler_id`,
and that `$g_dwg_assigned_status` is a status that exists in
`$g_dwg_status_enum_string`.

```bash
vendor/bin/phpunit --testsuite mantis --filter DwgOwnershipTest --testdox
```

The tests create their own scratch project, users and documents and remove
them in `tearDown()`. The documents never get a primary file, so nothing is
written to git.

**Page flow** (curl, as the sample accounts): create a document with
`owner_id` and `handler_id` and check all three fields in `{dwg}`; fetch
`dwg_view.php` as `viewer`, `reporter`, `updater`, `developer` and `manager`
and compare the Claim Ownership / Release Ownership / Set Owner / Claim /
Release / Assign To buttons; force a takeover POST to `dwg_claim.php` as
`developer` on an owned document and confirm HTTP 403 with `owner_id`
unchanged; run bulk `SET_OWNER` through `dwg_actiongroup.php` (its token is
named `dwg_actiongroup_SET_OWNER_token`, not `dwg_actiongroup_token`); apply
the Owner filter by POSTing `view_dwg_set.php` (a URL query parameter alone
does not set it); and publish a Markdown document to check the
document-control block's **Owner** row comes from `owner_id`.

Run 2026-10-20 on the VM after a database rebuild: 14 `DwgOwnershipTest` tests
and the full `mantis` suite (357 tests, 1 pre-existing skip) passed, and all
the page checks above passed. Full record:
[dwg/OWNERSHIP.md](dwg/OWNERSHIP.md) §12.

### 7f. User lifecycle — disable, delete, and transferring responsibilities

**Unit tests** (`tests/Mantis/UserTransferTest.php`, 13 tests): holdings
counting per category, that the creator is never a holding, selective
transfer, per-row eligibility and the skip-not-fail behaviour, the `reports_to`
suggestion including climbing past disabled managers and surviving a cycle, and
that a disabled category default assignee stops auto-assigning.

```bash
vendor/bin/phpunit --testsuite mantis --filter UserTransferTest --testdox
```

**Delete threshold** (CLI, as `www-data`): call `UserDeleteCommand` after
`auth_attempt_script_login()` as `manager` and then as `administrator` on a
throwaway account — the first must raise "Access denied to delete users", the
second must succeed. Forcing the POST to `manage_user_delete.php` as a manager
only proves the CSRF check, because the button is hidden, so test the command
directly.

**Page flow** (curl, as `administrator`): disable a user who still owns a
document through `manage_user_update.php` — omit `enabled` entirely, as an
unticked checkbox does — and confirm the redirect goes to
`manage_user_transfer_page.php?user_id=N` rather than back to the edit page.
Then POST `manage_user_transfer.php` with `to_user_id` and `categories[]`, and
check the `moved` / `skipped` counts on the redirect, that `creator_id` is
untouched, and that the history row is attributed to the administrator. Repeat
with a successor below `$g_own_dwg_threshold` to confirm `moved=0` and that the
documents keep their existing owner.

Run 2026-10-20 on the VM: all of the above passed, and the full `mantis` suite
passed (370 tests, 1 pre-existing skip). Full record:
[dwg/USER_LIFECYCLE.md](dwg/USER_LIFECYCLE.md) §5.

### 7g. Project owner and inheritance

**Unit tests** (`tests/Mantis/ProjectOwnerTest.php`, 10 tests): the create
round-trip, no owner anywhere in a chain, two-level inheritance, a sub-project
overriding it, clearing an owner to restore inheritance, a disabled owner
reporting as none, an update that omits owner and classification leaving them
alone, the cycle guard, and the two consumers — the document-owner fallback and
the successor suggestion.

```bash
vendor/bin/phpunit --testsuite mantis --filter ProjectOwnerTest --testdox
```

**Note:** `project_hierarchy_cache()` builds once per process and returns
early afterwards. The hierarchy mutators now call
`project_hierarchy_clear_cache()` themselves, so this is handled — but a test
that writes `{project_hierarchy}` with raw SQL still has to call it, or
inheritance silently resolves to no owner.

Adding the column is an in-place edit to `{project}`, so **the VM must be
rebuilt** before these tests pass.

**Import behaviour.** After importing `HCRQMS-dev.zip` (Manage → Import Data,
project `HCRQMS`, directories `content,system`, patterns `*.md`, visibility
**public** — the field takes the words `private`/`public`, not an enum id),
expect `101 imported, 0 skipped, 0 failed, 18 warning(s)`, with **100
documents unowned** and one owned by `robert`: the only frontmatter owner that
names a real person, "Robert Dickenson", matched through the importer's
realname fallback. Documents owned by the importing administrator instead
means the `default_owner` opt-out has regressed. Check with:

```sql
SELECT CASE WHEN owner_id=0 THEN 'unowned' ELSE 'owned' END s, COUNT(*)
  FROM dwg WHERE id>1 GROUP BY s;
```

Run 2026-10-23 on the VM: 10 tests / 33 assertions, and the full `mantis` suite
(380 tests, 1 pre-existing skip). Record:
[dwg/PROJECT_OWNERSHIP.md](dwg/PROJECT_OWNERSHIP.md) §8.

---

## 8. Clean-room database and git-store reset

**What it covers:** returning to a known-empty state before a test session
that must start clean — required before re-running any suite above if a
prior session left ad hoc test data behind.

**Always reset both stores together** — they reference each other. On the
VM a reset also deletes the imported projects, the HCR571 pilot and any
meetings. **No backup is needed** (owner decision 2026-10-20): the VM is a
scratchpad and clean testing is expected to start from a rebuild. Reload only
what a test needs, following
[admin/tools/data-scripts/README.md](../admin/tools/data-scripts/README.md).
The scripts run as root, which reaches MariaDB through its unix socket.

```bash
# Either: one command, with sample data (example project, licences, test users)
sudo bash /var/www/html/doctis/admin/tools/doctis-reset-native-test.sh --preview
sudo bash /var/www/html/doctis/admin/tools/doctis-reset-native-test.sh --execute

# Or: step by step
# 1. Wipe the git document store (bare repos + worktrees)
sudo bash /var/www/html/doctis/admin/tools/doctis-git-reset.sh <<< yes
# 2. Drop, recreate, and install the database from admin/schema.php
#    (installer reached over loopback; the password argument is unused)
sudo bash /var/www/html/doctis/admin/tools/doctis-drop-and-create-new-database.sh doctis not-used 127.0.0.1 <<< yes
# 3. (optional) the standard example project/licences/test users
sudo bash /var/www/html/doctis/admin/tools/doctis-load-sample-data.sh <<< yes
```

Verify: `sudo mysql doctis -e 'SELECT id, name FROM project; SELECT username FROM user;'`
shows no projects and only `administrator` (no sample data), or the example
project and test users (sample data loaded);
`ls /var/git/doctis/ /var/www/doctis/worktrees/` is empty. Full procedure and
rationale: CLAUDE.md §"Resetting to a Clean Slate for Testing".

**After a schema change:** a new table needs only `php admin/upgrade_unattended.php`
in the running clone. A changed table needs a rebuild (steps 1–2 above) before
running §4 or §5 — a stale schema is the most common cause of confusing
failures in both. See CLAUDE.md §"Database Schema Changes".

---

## 9. Suggested full regression sweep

Run in this order after a change that touches the git/document storage
layer — each step's failure mode points cleanly at the layer above it:

```bash
# 0. Optional clean rebuild (§8). On the VM this deletes the imported data:
#    back up and reload afterwards, or skip it. Steps 1-2 create and remove
#    their own state, and steps 3-4 use throwaway projects.

# 1. Git mechanics (§4a)
sudo -u www-data php /var/www/html/doctis/admin/test-git-php.php

# 2. Mapping layer (§4b)
sudo -u www-data php /var/www/html/doctis/admin/test-git-doctis.php

# 3. SOAP lifecycle against a throwaway document (§3)
bash /var/www/html/doctis/admin/tools/doctis-soap-test.sh http://10.0.0.109/doctis manager '' <dwg_id>

# 4. Gateway, against a scratch repository (§6)
bash doc/git/doctis-remote-clone-edit-push.sh --host 10.0.0.109 --repo <scratch-repo-basename> --user manager

# 5. PHPUnit (§2), if core API surface changed
cd /var/www/html/doctis && sudo -u www-data vendor/bin/phpunit --testsuite mantis
```

All must be green (or, for step 4, produce the expected Draft/On-Record
divergence) before considering the change verified.


### Managed submodules

For the comprehensive remote development campaign, follow
[Project repository association and submodule test plan](git/PROJECT_REPOSITORY_TEST_PLAN.md).
It covers destructive tests on the dedicated testbed, real HTTP/Git/LFS
workflows, deterministic failure support, evidence and completion criteria.
No precautionary backup of that disposable testbed is required.

`RepositorySubmoduleTest` uses disposable project/repository rows and temporary
Git stores. Run it with the isolated database setup above; it must not use an
operational dataset. It covers recursive checkout, pinned versus explicitly
refreshed commits, shared-store relationships, unlinking, empty children,
repository cycles, manual entries, collision refusal, rename stability, an
actual racing parent ref update, exact reviewed selections, database rollback,
retention repair/source-history garbage collection, and real document upload
after a first composition commit. It does not send mail.

For browser evaluation, use the owning project's Repository panel → Review
submodules / refresh references. Verify CSRF and owner-manager access checks,
stale-preview refusal, and Smart HTTP first-push reconciliation. Ordinary child
pushes must not advance established parent pins. Native filesystem cloning
needs sibling `repo-r<ID>.git` aliases for the generated relative URLs; production
uses the existing Git gateway's immutable-ID routing.


Verified on 29 November 2026 in the working clone with an isolated, freshly
installed database (83 schema steps), disabled mail and temporary Git/LFS stores:

- Core PHPUnit: **563 tests, 2,181 assertions, one existing skip**. This includes
  **13 submodule cases / 77 assertions**.
- Git/document mapping: **231 passed, zero failures**.
- Git mechanics, with temporary storage roots: **20 / 20 passed**.
- Localhost HTTP and Git gateway: **15 checks passed**, covering owner-manager
  controls, shared-project/developer denial, CSRF, stale previews, explicit
  refresh versus retry, Hindi rendering, first and subsequent pushes, recursive
  HTTP clone with relative URLs, and no queued mail.

The temporary PHP server, database/account, configuration/bootstrap and dependency
links were removed after testing. Operational VM and remote application code,
databases and Git stores were not modified. Target-server deployment and its
credential-helper configuration remain to be evaluated separately.
