# Doctis Git Storage — Outstanding Work

This document tracks all deferred features, design decisions to be made, and
development tasks for the git storage system. See [GIT_ARCHITECTURE.md](GIT_ARCHITECTURE.md)
for the implemented baseline.

The current one-time GitHub-to-Doctis migration procedure and HCRQMS test
results are in [HCRQMS_IMPORT_REHEARSAL.md](HCRQMS_IMPORT_REHEARSAL.md).
The later administrator ZIP upload and clean-VM rehearsal are in
[HCRQMS_ZIP_UI_IMPORT.md](HCRQMS_ZIP_UI_IMPORT.md).
The identity/reference/location conflict uncovered by that trial is assessed
in [DOCUMENT_IDENTITY_AND_LOCATION.md](../DOCUMENT_IDENTITY_AND_LOCATION.md).
The 2026-09-27 repeat import now gives every imported document its Git SHA in
`documents.reference`, without creating an approved Git ref. Approval remains
a separate Doctis action. **Interim design decision:** retain this importer
behaviour and the current test data while the long-term meanings of Reference,
document number, URL, and Doctis identity are settled.

Status: ☐ todo · ◐ in progress · ⊘ explicitly deferred · ☑ done

## Repository file previews — 7 December 2026

- ☑ Render the root `README.md` on a source-tree document's view page, using
  its On Record commit and registered subtree root. Reuse the installed
  Parsedown library, with safe HTML handling, ordinary primary-content access
  and a bounded text preview. No README means no additional panel.
- ☐ Extend the project-scoped repository browser with individual file previews
  so developers can read files without downloading them. Reuse the repository
  Markdown renderer; offer rendered/source views for Markdown and escaped plain
  text for source code. Preserve project access, literal paths, immutable
  revisions, size limits and safe handling of binary files, symlinks and LFS
  pointers. Keep previews independent of administrative Git Store access.
- ☐ Add authenticated repository image delivery and resolve embedded images
  against the displayed commit, including LFS payloads where available. Until
  then README previews show image alternative text. Relative file links use
  the existing browser/download routes and require repository browsing rights;
  external HTTP(S), email and heading links are supported independently.

## Project hierarchy, repository associations and workspaces — ◐ in progress

**Raised 2026-11-26; storage associations implemented 2026-11-28 and submodule
automation implemented 2026-11-29. Both are deployed to remote development
and live. Remote testing currently records 80 passes, one minor UI failure and two
blocked cases (SOAP runtime prerequisite and independent operator acceptance).
The owner authorised live promotion with the UI and independent operator cases
deferred on 6 December 2026; the SOAP prerequisite was identified afterwards.
Recursive package export remains deferred.**
Full proposal, migration requirements, acceptance scenarios and the related
submodule/workspace options are recorded in
[Project hierarchy and repository linkage](PROJECT_REPOSITORY_LINKAGE_PLAN.md).

- ◐ Complete acceptance of the [remote development test campaign](PROJECT_REPOSITORY_TEST_PLAN.md)
  for storage associations and managed submodules: actual writes/recursive
  checkouts, legacy evidence, access controls, concurrency, bounded failures,
  retention, restore and scale. The testbed is disposable and needs no
  precautionary backup. Execution is recorded in the
  [test results](PROJECT_REPOSITORY_TEST_RESULTS.md); INT-07, UX-04 and UX-05 remain
  open. Deterministic server-side cases used a bounded development-only helper.

- ☑ Implement persistent project-to-repository associations established when
  Git storage is first used. Adding/unlinking parents must then preserve the
  selected repository, including when it belongs to a different project family.
- ☑ Separate repository ownership from an explicit association with a shared
  repository throughout the UI, resolver, repository membership and lifecycle
  code. Initialise existing associations from verified storage evidence;
  multiple-parent ambiguity is reported rather than guessed. Manage Project
  offers explicit selection; administrators can preview/apply verified legacy
  associations through **Review Storage Associations**. See the plan's
  [implementation and rollout notes](PROJECT_REPOSITORY_LINKAGE_PLAN.md#9-storage-association-implementation-and-rollout).
- ☐ Define a deliberate repository migration operation, separately from moving
  a project in the hierarchy. Preserve recorded versions, Drafts, history,
  approved refs, paths and LFS objects; the current individual-file move is
  not a complete project migration.
- ☑ Implement the owner's preferred direction: Doctis automatically maintains
  `.gitmodules` and the corresponding committed gitlinks in parent repositories
  for subprojects using separate stores. Define relationship-change triggers,
  child-version refresh policy, shared-repository deduplication, recursive
  topology, editing workflow and archive/publication behaviour. A clone script
  or dedicated workspace repository remains an alternative, not the requested
  primary workflow. See the plan's implementation notes (§10): immediate list
  reconciliation, explicit reference refresh, stable paths and retention refs.
- ☑ Support recursive submodule commit selection as a product-release
  baseline. Retain the existing distinction: development/review/approval
  establishes a releasable state; a Doctis release record references the
  selected state. Recording a release neither grants approval nor means an
  approval automatically creates a release.
- ☐ Future package export should offer **single repository** or **recursive**
  content, using recorded child commits rather than current branch heads.
  Detailed functionality requirements and implementation remain deferred.
- ☑ Document the present limit: Doctis does not guarantee controlled LFS
  payload availability, retention and inclusion for a release. Existing source
  archives contain LFS pointers; ordinary LFS storage and primary-file downloads
  are supported. A complete LFS-aware release package is separate future work.

The earlier rejection of submodules for source-release packaging remains
recorded in [Source repositories §1.2](SOURCE_REPOSITORIES.md). The new
proposal considers developer workspaces and recursive release baselines;
it does not assume the current release archive includes their contents.

## Storage history and LFS follow-up — 6 December 2026

- [ ] Provide a reviewed repair operation for projects whose current primary
  versions and recorded historical commits reside in different repositories.
  Two existing projects have this condition; their runtime IDs, filenames and
  commit locations are retained privately. Automatic association correctly
  refuses them because neither store contains all evidence. Preserve this
  refusal until complete evidence can be verified; a database-only reassignment
  does not repair historical retrieval. This is a bounded history repair,
  distinct from the broader project-storage migration proposal above.
  - Preview the affected documents, current/Draft/history commits and paths,
    source stores, proposed authoritative store and required LFS payloads.
    Rehearse the actual case on development using a coherent database/Git/LFS
    snapshot before applying any repair to production.
  - Copy the necessary original Git objects and ancestry into the authoritative
    store, preserving commit SHAs and current branch trees. Retain imported
    history under explicit history refs, separate from approval/release refs;
    copy and hash-verify any LFS payloads those versions require. Do not merge
    unrelated working trees or rewrite existing history to satisfy verification.
  - Protect the operation against concurrent writes and incomplete transfers,
    retain rollback/recovery evidence, audit the selected source/target and
    changed refs, and make retries safe. Keep a usable state after interruption.
  - Verify every affected recorded, Draft and historical download, existing
    approval refs and composition pins. Only then save the reviewed association
    through the normal verification path. A schema/database rebuild is not a
    substitute for recovering missing Git evidence. Support execution through
    a bounded administrator operation where console access is unavailable.
- [ ] Add a read-only per-repository LFS inventory to the storage-management UI:
  object count/bytes, OIDs and hashes, referenced paths and current/historical
  reachability. Distinguish stored payloads from active documents: the inspected
  backup included real CAD/library/PDF content plus an unreferenced small test
  payload. `.gitattributes` can explain LFS use even when the operator did not
  expect it. Keep deployment-specific names and the detailed inventory private.
- [ ] Investigate conservative LFS cleanup and the identified unused test
  payload. Absence from the current branch is insufficient grounds for
  deletion: inspect all branches, tags, document versions/history, approval and
  submodule-retention refs, plus transfers in progress. Preview candidates,
  distinguish genuinely unused payloads from unresolved references, and retain
  backups/recovery and an explicit administrative decision before removal.
  Continue to document that Git commit retention alone does not guarantee LFS
  release-payload retention or integrity. Existing LFS inventory is not evidence
  that cleanup has been performed.

Remote PHP-log visibility, SOAP runtime enablement and API issue-submission
rehearsal are tracked in [INSTALL-TODO.md](../INSTALL-TODO.md#remote-diagnostics-and-api-readiness--follow-up-6-december-2026).

## Remote backup and recovery

Database and Git/LFS restore through Doctis was rehearsed successfully on the
VM and remote dev on 2026-11-16, without console access. See
[Backup and Restore](../BACKUP_AND_RESTORE.md). Remaining requirements and
proposed development are assessed in
[Remote backup and recovery](../REMOTE_RECOVERY_ASSESSMENT.md):

- ☐ Recovery readiness report with component inventory and capability checks.
- ☐ First restore milestone: stage and validate `user`, then commit its
  replacement/update atomically and independently before other tables. Verify
  usable administrator credentials, retain rollback data and exclude `user`
  from subsequent rebuild/import phases. The existing full-dump loader and
  database-drop rebuild helper do not yet implement this protection.
- ☐ Persistent restore jobs, database-independent recovery authorisation,
  streaming SQL import and coordinated maintenance/rollback.
- ☐ Manifest-based backup sets including disk attachments and optional wiki/
  publication content, with explicit consistency and exclusion reporting.
- ☐ Destination-owned notification/integration suppression and completion report.
- ☐ Scoped cleanup of retained previous storage, with delegated helper only
  where existing permissions require it.

These are proposed extensions; the current procedure covers the tested
database/Git/LFS dataset. The owner explicitly excludes catastrophic server/
container recovery from this task and accepts direct console intervention for
those situations. Recovery from interrupted or failed restore operations is
in scope. Develop on the VM and remote dev; live remains extraction-only.

---

## 1. Repository Naming Stability — ☑ DONE (Option C implemented 2026-07-03)

**Implemented:** Repos are named `<slug>-<project_id>.git` (e.g. `example-1.git`).
The canonical helpers live in `core/file_dwg_api.php`:

| Helper | Purpose |
|--------|---------|
| `dwg_project_repo_basename()` | Canonical basename `<slug>-<id>`; returns the existing on-disk name when present (rename-tolerant), else computes from the current project name |
| `dwg_project_repo_basename_existing()` | On-disk lookup by immutable id suffix |
| `dwg_project_bare_repo_path()` | `<git_storage_root>/<basename>.git` |
| `dwg_project_worktree_path()` | `<git_worktree_root>/<basename>` |

All former slug-expression sites (eight by implementation time) now use these
helpers.  The Smart HTTP gateway resolves repos by the trailing `-<id>` and
serves the canonical on-disk repo, so clone URLs bookmarked before a project
rename keep working.  A name that slugifies to nothing falls back to the slug
`project` (e.g. `project-9.git`).  The live `example.git` on vaio was migrated
to `example-1.git` (bare + worktree + remote URL + stored `folder` values).

**Follow-up (2026-07-04):** renaming a project now automatically relocates its
repository so the cosmetic slug tracks the project name —
`dwg_project_repo_rename()` in `core/file_dwg_api.php`, called from
`project_update()`, serialised by an advisory storage lock shared with
`ensure_project_repo()`.  See
[GIT_ARCHITECTURE.md §Repository relocation on project rename](GIT_ARCHITECTURE.md).

**Design rationale** (why the `-<id>` suffix, the three defects of the old
name-only scheme, and the resolution/lifecycle rules) is documented in
[GIT_ARCHITECTURE.md §Why the `-<id>` suffix](GIT_ARCHITECTURE.md).  The full
historical write-up (1a rename split-brain, 1b slug collisions, 1c degenerate
slugs, 1d duplicated slug expression) is preserved in git history of this file
prior to 2026-07-03.

### Implementation tasks for Option C — all done

1. ☑ All slug expressions replaced by the shared helpers above (eight sites:
   backend class ×3, `file_dwg_api.php` ×4 including `git_touch`,
   `git_http_api.php`, `dwg_primary_head_warn.php`,
   `dwg_primary_file_tag_page.php`).
2. ☑ Repo location is derived from the immutable project id alone
   (on-disk lookup by `-<id>` suffix) — no schema change was needed; the
   per-file `folder` column is retained as before for `retrieve()`.
3. ☑ `store()`, `delete()`, `retrieve()` and the gateway all resolve through
   the same helpers; nothing recomputes a path from the mutable name.
4. ☑ Live `example.git`/worktree migrated to `example-1.git`/`example-1` on
   vaio; worktree `origin` remote updated; stored `folder` values rewritten.
5. ☑ `admin/test-git-php.php` updated (`TEST_REPO` mimics `<slug>-<id>`; hook
   enforcement steps 16–20 added).
6. ☑ CLAUDE.md and GIT_ARCHITECTURE.md descriptions updated.

---

## 2. Push (Draft Write) Support — ☑ DONE (2026-07-03)

The Smart HTTP gateway now serves `git-receive-pack` (push) to users at
`$g_git_http_write_threshold` (default `DEVELOPER`).  Pushes advance `HEAD` (the
draft) only; the registered `git_sha` and `documents.reference` change only when
promoted inside Doctis.  See [GIT_ARCHITECTURE.md §On-Record vs Draft](GIT_ARCHITECTURE.md).

**2a. Gateway receive-pack** ☑ — `core/git_http_api.php` authorises reads at
`$g_git_http_read_threshold` and writes at `$g_git_http_write_threshold`;
`http.receivepack=true` is set on every bare repo by
`GitFileStorageBackend::configure_bare_repo()`.

**2b. Force-push rejection** ☑ — a `pre-receive` hook (source of truth:
`admin/tools/git-hooks/pre-receive`) rejects non-fast-forward updates, ref
deletions, and client writes to `refs/doctis/*`.  It is installed/refreshed
automatically on every `ensure_project_repo()` call, and was installed
manually into the migrated `example-1.git`.

**2c. Worktree sync before UI-driven commits** ☑ —
`dwg_git_worktree_sync()` (`core/file_dwg_api.php`) runs
`fetch` + `reset --hard origin/<branch>` at the start of `store()`,
`delete()`, and `file_dwg_git_touch()`, so server-side commits always build on
the latest pushed state.  It also self-heals orphan commits left by a
previously failed push (such a store never created a DB row).

**2d. Approved SHAs pinned as managed refs** ☑ —
`file_dwg_git_pin_approved()` writes `refs/doctis/approved/<dwg_id>/<seq>`
on first registration in `file_dwg_primary_add()` and on promotion in
`file_dwg_primary_sync_head()`. Import registration deliberately omits the pin.
Replacement uploads remain Draft and do not create approved refs.
Approved commits therefore stay reachable regardless of branch history, and
the refs are an out-of-band approval record independent of the Doctis DB.
The hook (2b) blocks clients from touching these refs.

**2e. "Approve draft" surfaced in UI** ☑ — the *Promote Draft* button in the
Primary Document panel (`dwg_view_inc.php`, MANAGER-gated, with confirmation
step) is the promotion action.  `dwg_primary_head_warn.php` now explains the
push workflow: draft pushes for write-authorised users, promotion inside
Doctis, force-push rejection.

---

## 3. Lifecycle SHA Recording

**Current state:** The primary-file `git_sha` and `documents.reference` store
the registered Git SHA regardless of approval. An approved Git ref records
pinning separately. SHA changes are not yet fully integrated with the Doctis
workflow event log.

### 3a. Register an existing SHA without upload ☑ DONE (2026-07-12, C1 WP4)

`file_dwg_primary_register( dwg_id, user_id, git_path, sha = HEAD, … )` in
`core/file_dwg_api.php` — verifies the blob exists at `<sha>:<git_path>`,
enforces per-repository path uniqueness, writes the row, updates
`documents.reference`, and optionally pins the approved ref.  The importer
disables pinning so approval is separate. It is the single choke point
for all registrations; uploads are layered on it.  Covered by
`admin/test-git-doctis.php` steps 7–8.  **Still outstanding:** a UI form and
a SOAP endpoint (`mc_dwg_primary_register`) exposing it — currently core-API
and importer callers only.

### 3b. "Use current HEAD" action ☐

A one-click Doctis action that reads `HEAD` from the bare repo
(`git rev-parse HEAD`) and writes it as the current document SHA — useful when
a developer has pushed the final approved state directly and a Doctis user wants
to record it without knowing the SHA.

### 3c. SHA in the workflow history log ☐

At significant lifecycle transitions (submit for review, approve, incorporate),
record the current `git_sha` in the Doctis history log entry. This provides the
ISO 9001 audit record: "at the point the document moved to status X, the git
commit was Y." The history log is the bridge between Doctis's workflow and git's
commit history.

### 3d. Git tagging at approval (nicety) ☐

At the approve step, place a tag in the bare repo:

```
git tag dwg<id>/approved-<revision> <sha>
```

This is a navigational aid for operators browsing the repo directly. It is
**not** essential (the `git_sha` record is sufficient) but adds legibility to
the repo history. Implement after 3c.

---

## 4. Pandoc Pipeline Trigger

**Current state:** The automatic lifecycle trigger described below is not
implemented. Manual Markdown-to-HTML/PDF publishing is implemented; see
[Document Publishing](../publish/PUBLISHING.md).

The pandoc pipeline is triggered at the Doctis "incorporate/release" step,
sourced from the git repo at the recorded approved SHA. It is independent of the
git/Doctis integration architecture described here — its only relationship to
git is as a data source.

Outstanding decisions: input format(s), output format(s), destination for
rendered output, timeout handling, error reporting back to Doctis UI.

### 4a. Inline images and additional publication formats — ⊘ explicitly deferred

The owner deferred this work on 2026-11-03 because it may be a substantial
undertaking. Preserve the existing docs-as-code QMS and single-file browser
upload; Doctis remains a document controller/index/storage system, not an
editor. Preliminary requirements and options are recorded in
[Inline images, text diagrams and additional publication formats](../publish/INLINE_IMAGES_AND_DOCUMENT_FORMATS.md).

The note covers immediate external-image and separately registered-image
references; embedded images and text-diagram compatibility checks; Git/LFS
tradeoffs (including the current browser-upload gap); Markdown packages,
companion assets and Word conversion; and a possible publication landing
page linking the controlled primary file and a generated PDF. No development
is authorised or scheduled by this TODO entry.

---

## 5. UX and Security Hardening

### 5a. Surface clone URL in the UI ☑ DONE

`dwg_primary_head_warn.php` shows the remote clone URL
(`http://<user>@<host>/git/<slug>-<id>.git`) with API-token instructions,
gated on `$g_git_http_enabled = ON`, plus push-workflow guidance matched to
the viewer's access level.  Naming is stable (§1), so the URL survives project
renames.  The server-local clone path remains visible only in the deprecated
administrator-diagnostics table.

### 5b. TLS requirement for production ☐

API tokens travel as HTTP Basic credentials. The dev vhost on vaio is plain
HTTP (acceptable for LAN development only). Before any wider deployment:
- Configure HTTPS on the Apache vhost.
- Optionally: redirect HTTP → HTTPS for the `/git/` path.
- Document that token-based git access must not be used over plain HTTP outside
  a private network.

### 5c. Auth logging, rate limiting, lockout integration ☐

The Smart HTTP gateway does not currently log failed authentication attempts or
enforce rate limits. Consider:
- Logging failed token lookups to the Apache error log or a Doctis audit table.
- Honouring the MantisBT `$g_max_failed_login_count` lockout mechanism (or a
  parallel one for API tokens).

### 5d. Buffering vs streaming for large repos ☐

The Phase 1 gateway buffers the full `git-http-backend` response in memory
before sending it to the client (`core/git_http_api.php`). This is fine for
small document repos but will exhaust PHP memory for large repos or when
serving a `git bundle`. Implement streaming (chunked output) as a follow-up
optimisation if large-repo support becomes a requirement.

---

## 6. Repository Import and the Mapping-Layer Refactor — ☑ C1/WP7 IMPLEMENTED (2026-07-12); ◐ one-time migration validation

The repository-import requirement ([GIT_IMPORTER.md](GIT_IMPORTER.md)) forced
a clean-sheet review of the git integration:
[GIT_SOLUTION_SPACE.md](GIT_SOLUTION_SPACE.md). Its recommendation (**C1**)
was adopted and implemented — WP1–WP6 are done:

- ☑ WP1 — `{repository}` + `{project_repository}` tables;
  `core/repository_api.php` (entity, resolution with hierarchy inheritance,
  disk lifecycle, adoption, rename relocation); gateway and helpers re-keyed
  to `<slug>-r<id>`.
- ☑ WP2 — `git_path` universal in `{dwg_primary_file}` (`folder`/`content`
  dropped); backend reads the stored path only; `$g_dwg_repo_path_template`
  with sanitiser and per-repository collision enforcement; directory-sticky
  replacement (this also fixed a latent defect where a same-filename
  replacement deleted the just-stored file from HEAD).
- ☑ WP3 — primaries are git-only (`file_dwg_get_storage_backend()`
  unconditional); `$g_dwg_upload_method` now governs attachments only.
- ☑ WP4 — `file_dwg_primary_register()` (see §3a).
- ☑ WP5 — document-specific Draft detection: `file_dwg_git_head_info()`
  compares this file's Git object at On Record and repository HEAD; unrelated
  commits do not create a Draft or enable promotion. Staged uploads retain
  their recorded commit and path. A missing registered path has a separate
  "missing at HEAD" state in the view panel and `dwg_primary_head_warn.php`.
- ☑ WP6 — `admin/test-git-doctis.php` (93 checks on the native VM as of
  2026-09-28: sanitizer, entity, resolution, templates, register, collisions,
  document-specific drafts and promotion, dangling paths, adoption, relocation).
  Previously verified alongside `test-git-php.php` (20/20),
  `doctis-soap-test.sh` (13/13), gateway clone (canonical + stale-slug +
  auth-reject), and the full curl web lifecycle.
- ☑ **WP7 — the importer** (2026-07-12): `admin/import-git-repo.php`
  (+ `admin/tools/doctis-git-import.sh` wrapper).  Phase A adoption via
  `repository_create()`/`repository_adopt()`; Phase B registration via
  `file_dwg_primary_register()` in a loop.  `.doctis` INI manifest (root +
  per-subdirectory) with full CLI override; `--dry-run` and idempotent
  `--update` (skip registered paths, report paths missing at HEAD, never
  auto-delete); metadata gleaning per GIT_IMPORTER §6 — frontmatter
  (doc_id→**number**, title, revision, status→workflow map,
  classification, owner→handler when matched, effective_date/
  review_period→release/due dates) > git history (first/last commit →
  date_submitted/last_updated, author email→creator) > path/filename
  conventions (D7 path-as-category; hardware `HCR-570C-…-Rev-D` parse).
  Proven against both driving use cases: HCRQMS (33 docs, native paths,
  branch `dev`) and HCR-Hardware-Designs (parent + 7 sub-projects sharing
  one repo, 12 PDFs incl. paths with spaces).  Note: frontmatter `doc_id`
  maps to `documents.number`, not `reference` — Doctis manages `reference`
  as the registered Git SHA.

**Current acceptance scope (2026-09-27):** migrate selected GitHub-hosted
repositories once into new Doctis-owned repositories at production deployment.
The 2026-09-27 CLI rehearsal imported a one-commit snapshot containing only
HCRQMS `content/` and `system/`: 99 documents into private project ID 2 and
repository ID 1, with zero failures. The 2026-09-30 clean-VM reset and new
administrator ZIP UI imported the same 99 documents into private project ID 1.
GitHub history was intentionally omitted; 67 metadata warnings remain for
owner/status review. Production cutover remains. The importer now
defaults new projects to private, with `--project-visibility` as an explicit
override. The implemented `--update` option is not needed for this migration
and is not its retry path. See the runbook linked above. The disposable local
VM can regenerate its database and Git store together without a VM snapshot;
a populated production service cannot use a global reset to undo one failed
project import. See the ZIP UI rehearsal linked above for the current test
instance and its verification; the earlier runbook records historical CLI IDs.

The initial HCRQMS import had 59 blank References. The native paired reset was
then executed, and a repeat import confirmed all 99 `documents.reference`
values match the registered import SHA, with no approved Git refs. The schema
installer creates one projectless placeholder document, which the reset
wrapper now accounts for. See the runbook for counts and reset scope.

Follow-ups surfaced by the refactor:
- ☐ UI action to re-point a dangling `git_path` (currently: re-upload, or
  register the new location via core API).
- ☐ `admin/check` install-check for the git binary (now a prerequisite).

---

## 7. Remote Content Detection — ☐ planned

Detect files added to an owned repository by external `git push` and register
them as documents (the importer's `--update` semantics, made persistent,
surfaced in the UI, and optionally automated via a signal-only post-receive
hook).  Plan, doctrine refinement, policy rules, and work packages S1–S7:
[GIT_DETECT_CONTENT.md](GIT_DETECT_CONTENT.md).
This remains a separate future feature, not a prerequisite for one-time
repository migration.

---

## 8. Open Decisions

| Topic | Status | Notes |
|-------|--------|-------|
| **Repo naming scheme** | ☑ Decided & implemented | Option C (`<slug>-<id>.git`) — see §1 |
| **Signed commits** | Deferred | GPG-signed commits would strengthen audit properties but require key management. Out of scope until the core workflow is complete. |
| **Git LFS** | **Built** (stages 1-2, 2026-10-26, merged a6566b213) | Doctis is now the LFS server: the batch API and basic transfer on the existing `/git/` gateway, objects in `$g_git_lfs_root`, and pointers resolved wherever Doctis reads a document. Off by default (`$g_git_lfs_enabled`). Remaining: LFS-aware import, and `git archive` of a source release still emits pointers. See [GIT_LFS.md](GIT_LFS.md). |
| **Branching strategy for drafts** | Deferred | Should in-review revisions live on a branch (`review/dwg-123`) and be merged on approval? Cleaner history; adds workflow complexity. The current single-mainline model suffices until the review workflow is built. |
| **Register a repository file as a document from the UI** | **Built** 2026-10-28 | Manage → Git Store offers **Register** on any unregistered file at HEAD, flowing into the normal Create Document form with the path and (for Markdown) the frontmatter pre-filled; and **Register all N with frontmatter** for the ones that need no typing. Pinned to the commit that last changed the path, not HEAD. |
| **Git bundle / REST export** | Deferred | A REST endpoint returning a `git bundle` of the project repo would serve users who only need an offline full-history export. Does not satisfy the push requirement and would not replace the Smart HTTP gateway. |
| **SSH access (single shared account)** | Deferred | An SSH option using a single `git` system account with `AuthorizedKeysCommand` mapping SSH keys to Doctis users. Secondary to Option 1 (Smart HTTP). Useful for power users or automation. |
| **Deleting a document: its file record and approved pins** | ◐ Tentatively answered 2026-11-01 | `dwg_delete()` leaves the `{dwg_primary_file}` row and every `refs/doctis/approved/<id>/<n>` pin behind. Tentative: a document that was ever approved is not deletable; what counts as "approved" is still to be defined. See §8.1. |

### 8.1 Deleting a document: its file record and approved pins ◐

**Raised 2026-11-01.** Tentative owner answers recorded the same day. This
needs a decision on the design requirements, not just a code fix.

#### What deletion does now

- `dwg_delete()` removes the document's notes, relationships, attachments,
  Topic tags, history, revisions, `{dwg_text}` row and `{dwg}` row.
- It leaves behind:
  - the `{dwg_primary_file}` row;
  - every approved-version pin, `refs/doctis/approved/<id>/<n>`, in the bare
    repository;
  - the `{documents}` row, a separate gap recorded in
    [REST-AND-SOAP-API.md](../api/REST-AND-SOAP-API.md).
- Every query of `{dwg_primary_file}` joins `{dwg}`, so a leftover row is
  invisible. It blocks no path from being registered again.
- `refs/doctis/*` cannot be pushed, so no client can remove a leftover pin.
  Only a server-side `git update-ref -d`, run as the web server's user, can.

#### Scenarios

Each can be reproduced on any installation.

**A. A registration made in error.**
1. A developer registers a pushed file from **Repository Files**, but picks
   the wrong file.
2. Registration pins it at once, as `refs/doctis/approved/<id>/1`. The pin
   records the registration; nobody has approved anything.
3. The developer notices within the minute and deletes the document.
4. Result:
   - the pin and the `{dwg_primary_file}` row remain;
   - the document's history is gone, so nothing in Doctis says the pin was a
     mistake;
   - `git for-each-ref refs/doctis` in any clone still lists it.

**B. An approved procedure deleted instead of withdrawn.**
1. A procedure is registered and promoted twice (pins `/1`, `/2`, `/3`). Its
   status reaches *approved*.
2. Years later it is superseded, and a manager deletes it rather than
   archiving it.
3. Result: the three pins survive and still prove which content was
   approved. But the history that said who approved each version, and when,
   was deleted with the document. The evidence remains; its meaning does
   not.

**C. A source release whose commit has left its branch.**
1. A release is cut from a tracking line (pin `/1` at commit X).
2. The branch is later force-pushed, which a `source` push policy allows,
   and X drops out of its history (manual §7.6).
3. The release's pin is now the only thing keeping X reachable.
4. Result: deleting the release, and removing its pin, would let git
   garbage-collect the released code. Keeping the pin keeps it.

#### Why the requirements conflict

- **Pins are the permanent record of what was approved.** That is ISO
  9001:2015 7.5.3, as set out in
  [DOCTIS-GIT-USER-MANUAL.md](../DOCTIS-GIT-USER-MANUAL.md) §3.1.
- **Deletion is meant for mistakes.** User accounts already follow this rule
  (CLAUDE.md, *User Lifecycle*): disable, never delete.
- **Deletion also removes the history.** So scenario B keeps the evidence and
  loses its meaning, and scenario A keeps a pin that was never evidence of
  anything.

#### Questions and tentative answers (owner, 2026-11-01)

1. **Should a document that was ever approved be deletable?**
   *Tentative answer: no.* Any document, meaning any registered item, that
   was ever approved must not be deletable. Withdrawal is a lifecycle state;
   deletion stays for scenario A.

   **Sub-question before this can be built: what marks a document as "ever
   approved"?** Doctis has three candidate signals, and they disagree:
   - **Status.** The document's history shows it reached one of the statuses
     that count as approved (`$g_dwg_publish_approved_statuses`), at any
     time. But that history is exactly what deletion removes, and status is
     edited freely.
   - **Promotion.** A Draft was ever promoted to On Record (a pin `/2` or
     later), or the record was cut as a frozen release.
   - **Any pin.** This is wrong on its own, because registration pins `/1`
     (scenario A).

   **Proposed answer:** a document is "ever approved" when a positive decision
   record exists for it. See [../dwg/APPROVAL_AND_RELEASE.md](../dwg/APPROVAL_AND_RELEASE.md)
   §6.2, a proposal under discussion.

2. **If deletion stays, are pins removed with the document, or kept?**
   *Largely closed by answer 1:* an approved document cannot be deleted, and
   what remains deletable is the scenario-A case. The question stays open
   until answer 1 is implemented. It then narrows to:
   - whether a never-approved document's `/1` pin and `{dwg_primary_file}` row
     are removed with it;
   - whether any deletion leaves a tombstone (who, when, which pins), since
     the history goes.
3. **Should the rule differ by repository kind (document vs source)?**
   *Tentative answer: not likely,* but this needs deeper analysis of the
   functionality, the requirements specification and the implications.
   Scenario C is the case to analyse: a frozen release counts as approved
   under answer 1, so it would not be deletable either way.
4. **Should the `{documents}` row follow the same decision?** *TBD.*

#### Until decided

No change in behaviour. Remove a leftover pin by hand only when it holds
something that should never have existed, such as a commit fabricated for a
test.
