# Project hierarchy, repository associations and optional workspaces

Raised: 26 November 2026. Updated: 6 December 2026.
Status: **Option A and managed submodules (B2) implemented and deployed to the
remote development and live instances. Remote testing currently records
80 passes, one minor UI
failure and two blocked cases (SOAP runtime prerequisite and independent
operator acceptance); see the
[test results](PROJECT_REPOSITORY_TEST_RESULTS.md). The owner authorised live
promotion with the UI and independent operator cases deferred; the SOAP
prerequisite was identified in a later correction. Recursive package-export extensions remain deferred.**
Tracked in [GIT_TODO.md](GIT_TODO.md).

This document records two related proposals: preserving a project's repository
when its organisational relationships change, and making separate repositories
convenient to obtain together or reference as a recursive release baseline.
The Option A implementation and rollout are described in §9, and automatic
submodules in §10. The [remote development test plan](PROJECT_REPOSITORY_TEST_PLAN.md)
defines the executed validation campaign. Examples use generic project names
and illustrative repository identifiers, not deployment data.

## 1. Problem and intended separation

Doctis inherits a project hierarchy that allows an existing project to be linked
beneath more than one parent. This flexibility is useful and should be retained.
The same project can appear under different families without copying its
registrations, issues or other records.

The previous repository inheritance assumed a single ancestry chain. A project
without an explicit repository association followed the first parent returned
by the hierarchy lookup. Adding or removing a relationship could therefore
change which repository was used for existing document paths and commits.
The relationship operation did not move content between repositories. The
persistent associations in §9 address this mismatch.

Three separate concepts need explicit treatment:

| Concept | Meaning |
| --- | --- |
| Project relationship | Where the project appears in the organisational/navigation hierarchy; multiple parents are allowed. |
| Storage association | The repository that holds the project's Git-backed primary content. Several projects may use one repository. |
| Workspace composition | The repositories a developer chooses to obtain together, and optionally the versions forming a reproducible baseline. |

A change to one concept should not silently redefine either of the others.
The purpose is predictable location and usable workflows. This proposal does
not introduce a new classification or compartmentalisation scheme.

## 2. Baseline evidence before this change

Source inspection used commit `155e62119`. These are code findings, not a
statement about the current contents of every deployed server. They explain
the defect addressed by the subsequent Option A implementation.

- [Project creation](../../manage_proj_create.php) creates the project and
  then adds its parent relationship. Parent-specific repository data is not
  copied into the child.
- [Hierarchy add/remove](../../core/project_hierarchy_api.php) changes
  `{project_hierarchy}` records. The actions neither migrate stored content
  nor guard against a changed effective repository.
- `project_hierarchy_get_parent()` returns the first parent encountered. It
  stores no original-parent preference and takes no navigation context.
- [Repository resolution](../../core/repository_api.php) uses an explicit
  `{project_repository}` association first, otherwise follows that parent
  chain. On demand, a repository is created at the selected top-level ancestor.
- [Primary-file storage](../../core/classes/GitFileStorageBackend.class.php)
  resolves a repository for both uploads and retrieval. Primary-file rows hold
  the commit, path and branch, but no independent repository identifier.
- [Manage Project's repository panel](../../manage_proj_repo_inc.php) currently
  treats an explicit association as an own-repository indication. That is
  insufficient when an explicit association points to another project's store.
- `repository_project_ids()` includes explicit associations and inferred
  descendants. Its membership rules must be reconciled with persistent
  associations, including intermediate projects using a different repository.

Document registrations remain attached to their unchanged project ID when a
parent link changes. Externally held documents and physical references do not
require Git relocation. Other inherited behaviour, including project owner,
publishing target and categories, is a separate consideration: this storage
proposal does not freeze those settings.

## 3. Option A: persist the selected repository — implemented

Retain shared repositories and arbitrary project relationships, but record a
project's actual storage association explicitly once it uses Git storage.

| State/event | Proposed behaviour |
| --- | --- |
| Metadata-only project that has never used Git storage | May remain unassigned; linking/unlinking parents does not require creating a repository. |
| First Git-backed upload or registration of an existing repository file/tree | Select the appropriate repository and persist the project association before establishing content that depends on it. |
| Parent already has a suitable repository | Store that repository ID as the child's explicit association; do not create a duplicate store. |
| No suitable repository exists | Preserve the chosen lazy-creation policy, then associate both its owner and the project using it. |
| Later upload, read, publication or repository browse | Use the persisted association. Do not replace it because a parent has changed. |
| Additional parent, unlink, rename or becoming top-level | Preserve the repository association. |
| Project deliberately created with a separate repository | Persist that repository association directly. |
| Operator wants different storage after use | Require a separate, deliberate migration; hierarchy editing is not that migration. |

Illustration: Product P first stores content in Family A's repository R10.
Later it is linked beneath Family B and unlinked from Family A. Product P
continues using R10, including when reached through Family B. Its registrations
and content are the same. Family B's own repository R20 remains independent.

The existing `{project_repository}` table already represents one project using
one repository, with multiple projects able to share it. No new association
table is inherently required. Implementation still needs an audit of the schema
and all callers; this is not a schema-change specification.

### 3.1 Repository use is distinct from ownership

An explicit association with R10 does not make Product P its owner. Ownership
continues to be identified by `{repository}.owner_project_id`.

The UI should distinguish **unassigned**, **using a shared repository**, and
**owning a repository**, naming the actual repository and owner. Repository
policy, rename, deletion, sharer counts and creation/split controls must use
the appropriate distinction. Existing repository-level authorisation also
needs to remain consistent with repository ownership.

Do not use a displayed “inherited” status to imply that a persisted association
will keep following subsequent hierarchy edits. Optional provenance such as
“selected from Family A on first use” could be explanatory metadata; whether
to store it is an open decision, not a requirement for another table.

### 3.2 First-use rules and concurrent actions

First use includes browser uploads, file/tree registration after an external
push, repository adoption/import and any other supported operation that creates
an association-dependent record. Binding only the upload path would miss
documents registered without uploading bytes.

Keep ordinary read-only lookups free of hidden configuration writes. The UI
may show a prospective repository for an unassigned project, but must distinguish
it from an established association. Decide separately whether an explicit
Clone/Create Repository action counts as first use; do not let an incidental
page visit make that decision.

Resolve an unassigned project with multiple candidate parent stores explicitly:
ask for a selection at the relevant action or apply an agreed, visible default.
Do not continue relying on cache order as the storage policy.

Repository creation, first binding and concurrent hierarchy edits require
coordinated locking/validation. Two requests must not bind one project to
different stores. Database and Git writes are not one atomic transaction;
specify failure and retry behaviour so that a successful content write cannot
be left pointing at another repository after a partial failure. Audit initial
binding and subsequent deliberate changes.

## 4. Existing-data transition and future migration

Before changing resolution rules, inventory existing project associations and
the primary files, source trees, Drafts, approved refs and revision history that
depend on them. Include descendants with inherited content and disabled projects.

Produce a reviewable mapping report. For unambiguous cases, preserve the store
already in use. For multiple-parent cases, verify storage using registered
commit/path evidence and the relevant history; do not blindly persist whichever
parent the current lookup happens to return. Report missing objects, conflicting
evidence or content spread across stores for explicit resolution. A SHA alone
may exist in several repositories and does not prove the intended association.

Backfill associations before hierarchy edits can change their meaning. Verify
downloads and recorded versions against the chosen stores; retain the previous
mapping/report for rollback. Define what happens when restoring an older backup
without persistent child associations. No live migration is authorised by this
planning document.

A future repository move requires its own scope and review. It must account
for On Record and historical versions, Drafts, approved refs, source-tree
records, branches, path collisions, LFS objects, concurrent writes, audit and
recovery. It should cover the affected descendant projects too.

The existing `file_dwg_primary_move_prepare()` helper moves an individual
On Record file when a document changes projects, refuses outstanding Drafts,
and leaves earlier history in the source store. It is not a complete project
or repository migration, and should not be presented as one.

## 5. Separate repositories and ordinary cloning

Before the implementation in §10, Doctis did not generate submodule entries
from project relationships. Managed composition now commits `.gitmodules` and
gitlinks for separately stored children. An ordinary clone still leaves their
content unpopulated; use recursive clone or initialise the recorded modules.
Independent child clones remain supported. Uncreated or empty child stores
stay pending until they can provide a usable commit.

Shared-repository projects are different: their files are already in the same
clone at the repository paths. They do not need separate clones or submodules.
Doctis project names do not necessarily correspond to directories in that clone.

## 6. Options for obtaining related repositories together

These options are independent of Option A. Stable storage associations do not
require submodules, nor do submodules repair changing storage associations.

| Option | What the user obtains | Benefits | Costs and limitations |
| --- | --- | --- | --- |
| B1. Repository list and clone manifest/script | Independent clones in one local workspace | Relatively small addition; no changes to content repositories; can deduplicate shared stores and select only needed repositories. | Requires a helper or a series of clone commands; not native `git submodule update`. A reproducible baseline needs explicit commit IDs as well as URLs. |
| B2. Submodules in the existing parent content repository | Nested independent repositories referenced by that parent's commits | Gives the requested standard recursive-clone workflow and a versioned composition. | Adding/removing/updating a child reference creates parent commits. Requires paths, a reference-update policy and compatible publishing/archive behaviour. |
| B3. Dedicated workspace repository with submodules | A small composition repository containing instructions and references to the actual content repositories | Same native Git workflow; composition can evolve independently of controlled content and is explicitly versioned. | Another repository must be maintained. Cloning the original content repository alone still does not obtain the whole workspace. |
| B4. Git subtree integration | Child content copied into a directory in the parent repository | Ordinary clones and archives contain those copied files; no separate initialisation step. | Duplicates stored content, requires explicit synchronisation/merges, and complicates which copy Doctis treats as authoritative. Does not preserve the simple separate-store model. |

**Owner clarification, 26 November 2026:** the desired direction is automatic
Doctis maintenance of `.gitmodules`, so the primary option to explore is B2.
That includes the corresponding committed gitlinks, not just generating the
configuration file. B1 and B3 remain alternatives for comparison, rather than
replacements for the requested parent-clone workflow. Implementation and the
initial update policy are recorded in §10 below.

### 6.1 What native submodules provide

A submodule remains a separate Git repository. The parent stores its URL/path
in `.gitmodules` and a Git tree entry, a **gitlink**, recording a specific child
commit. The configuration file alone is insufficient: the gitlink must also
be committed. See [Git's submodule model](https://git-scm.com/docs/gitsubmodules)
and [`.gitmodules`](https://git-scm.com/docs/gitmodules).

Once Doctis or a maintainer has created and pushed those entries, a user can run:

```bash
git clone https://git.example.org/git/family-r10.git family
cd family
git submodule update --init --recursive
```

Or obtain the same initial workspace with:

```bash
git clone --recurse-submodules https://git.example.org/git/family-r10.git family
```

The child repositories appear at their configured directories. These are
illustrative commands, not instructions to run against a deployment. See
[Git clone options](https://git-scm.com/docs/git-clone).

The requested update command checks out the child commits recorded by the
parent. It does not mean “fetch the latest state of every Doctis subproject”.
Ordinary child pushes do not advance the parent's reference. Latest-branch
selection is a separate operation using `--remote`; keeping that choice for
other users requires a subsequent parent commit. A `.gitmodules` branch setting
does not change ordinary pinned-update semantics. Default initialisation checks
out a detached HEAD, so an editing workflow must explain switching to a working
branch, committing/pushing in the child, then recording the new reference in the
parent when desired. See [Git submodule commands](https://git-scm.com/docs/git-submodule).

The same mechanism can serve development workspaces and product-release
baselines. A parent release commit records the selected child commits, each of
which records its own nested selections. This recursively identifies the
composition of the repositories explicitly included in that release; it does
not automatically include every relationship in the current Doctis database.
Define whether a development workspace selects current development commits or
an intentionally chosen baseline. Release export must follow recorded commits.
Release and approval remain distinct as described in §6.5.

### 6.2 Repository topology differs from project topology

Automatic generation cannot simply make every project relationship a submodule:

- Several projects can use the same repository. Represent that store once in
  a workspace, with a mapping back to the projects that use it.
- A child using the parent's store needs no submodule to that same store.
- A project that remains associated with another family's shared repository
  brings that whole repository into a normal submodule checkout, not just the
  files registered to that one project. A project-only view would require
  additional selection/tooling or a different storage arrangement.
- One child repository can be referenced by several parents, at independently
  selected commits. Separate checkouts do not share uncommitted edits.
- Even an acyclic project hierarchy can collapse into cyclic repository
  relationships when projects share stores. Reject self-links and cycles;
  a flat, deduplicated workspace can avoid reproducing this recursive shape.
- A project without a repository, or an empty repository without a commit,
  cannot supply a usable pinned child version. Report it as pending rather
  than inventing content merely to populate a submodule list.

Choose stable local paths based on repository identity, with readable names.
Do not overwrite existing directories or rename developer workspaces silently
when a project name changes. Relative URLs may ease deployment portability,
but their resolution must be checked against the clone URL; never store tokens
in `.gitmodules` or generated manifests.

### 6.3 Generation and updating policy

The requested feature would make Doctis maintain the submodule definitions
without requiring operators to edit `.gitmodules` or run `git submodule add`
manually. Its responsibilities would include:

1. When a project relationship introduces a different established repository,
   create or reconcile the relevant `.gitmodules` entry and gitlink at a stable
   local path. Shared-store children require no self-submodule. For a child
   without a usable commit, retain a pending relationship for later reconciliation.
2. When a relationship is unlinked, remove a managed entry only if no remaining
   relationship requires it. Preserve the child repository, its registrations
   and its storage association. The parent commit records the composition change.
3. Reconcile newly established repositories, supported repository URL changes
   and multiple parents, applying the deduplication and cycle rules in §6.2.
   A shared parent store has one `.gitmodules` file, so generation must consider
   all participating projects rather than overwrite another project's entries.
4. Commit both the configuration and the child-commit references consistently
   in the parent repository, with attribution and concurrency/failure handling.
   Reconciliation must be idempotent and preserve unrelated manually authored
   entries and ordinary content.

Automatically maintaining the list of repositories and automatically advancing
their selected commits are separate choices. The former is the clarified goal;
the latter still needs a policy: keep a chosen baseline, refresh on an explicit
Doctis action, or advance references through a defined automatic process.
Do not assume that a child push immediately creates a parent commit.

The implementation policy in §10 defines whether relationship changes commit these updates
immediately or schedule a visible reconciliation operation. Define the initial
child commit selection and how composition changes participate in the existing
development/review/approval workflow, without equating release with approval.
If Git reconciliation fails after a database relationship change, the UI must
report the pending state and support retry rather than claim both are complete.
Preview/status should identify the affected stores, paths, commits and changes;
it need not require users to maintain Git configuration by hand.

### 6.4 Archive, publication and retention implications

The existing [source-repository design](SOURCE_REPOSITORIES.md) rejected
submodules as a way to make a complete source-release archive. That remains
valid for the current implementation: its `git archive` path does not include
the files from child repositories. Direct registration of a submodule gitlink
is also unsupported by the current blob/tree registration checks. Ordinary
publication and repository browsing do not gain recursive content handling
just because Git clients can initialise a submodule.

The archive limitation does not rule out submodules for developer workspaces
or recursive release baselines. It is a packaging limitation of the current
exporter, not a defect in Git's ability to identify a composition.

**Owner direction, 27 November 2026:** future release-package access should
offer these two modes. Detailed functionality requirements and implementation
are deferred for later work.

| Package mode | Intended content | Current position |
| --- | --- | --- |
| Single repository | The selected repository/tree at the recorded release commit, without expanding submodule repositories. Ordinary directories within that tree remain intact; “single level” does not mean flattening files. | The current archive path has this repository scope, with the LFS limitation below. |
| Recursive | The selected repository/tree plus the referenced child repositories at their recorded commits, recursively, placed at their submodule paths. | Not implemented; requires a separate recursive exporter. |

Both modes describe package scope, not approval status. Recursive export must
use the stored release composition, not today's hierarchy or latest child
branch heads. Inclusion reporting, path/cycle handling and failure behaviour
are topics for the later requirements work; no complete package is promised
by successful submodule initialisation alone.

**Current LFS release limitation:** Doctis does not currently provide an
end-to-end guarantee of controlled LFS payload availability, retention and
inclusion for a release. A recorded Git pointer identifies particular bytes
by object hash, but the payload remains in the separate LFS store. Existing
source-release archives contain the pointers rather than those payloads.
Supported LFS upload/download and individual primary-file retrieval do not
constitute a complete, verified LFS release package. This is a limit of the
present Doctis release/export implementation, not a claim that LFS cannot
identify versions or can never support controlled releases. See
[Git LFS release limitations](GIT_LFS.md#release-control-and-package-limitation).

Pinning a parent commit does not by itself retain child objects in a separate
repository. Reproducible historical workspaces need child retention as well,
particularly for source repositories whose branches may be rewritten. Backups
must include all referenced repositories and relevant LFS stores, not just the
parent or its archive. The child repositories remain the content authorities.

The earlier [solution-space rejection](GIT_SOLUTION_SPACE.md) also concerned
forcing imported monorepos into separate repositories. This proposal does not
require splitting monorepos or requiring all users to adopt submodule workflows.

For subtree mechanics, see the [Git project's subtree documentation](https://github.com/git/git/blob/master/contrib/subtree/git-subtree.adoc).
Its content-copying model should be evaluated separately from submodule linking.

### 6.5 Release references and approval are distinct

**Owner clarification, 27 November 2026:** Doctis already treats release and
approval as separate concepts. Development, review and approval are the process
by which a releasable state is reached. A release identifies a chosen state,
and Doctis records/references that release. This is not a bidirectional
equivalence: recording or accessing a release does not confer approval, and an
approval does not automatically create a release.

Automatic submodule maintenance must preserve this model. A composition commit
records selected repository versions; it does not approve child records or
change their workflow states. A package request selects the scope of exported
content; it does not perform an approval transition. This proposal introduces
no reciprocal release/approval action and no new approval-gating requirement.

The release composition identifies Git content. It does not by itself snapshot
Doctis database metadata, discussions or workflow history; packaging those would
be a separate future requirement.

## 7. Decisions and validation before implementation

| Decision | Needed outcome |
| --- | --- |
| First binding | Define which actions establish storage, and how multiple candidate repositories are presented. |
| Existing data | Approve the verified association report and ambiguous-case handling before changing resolution. |
| Ownership versus use | Agree UI labels and correct all code that confuses explicit association with repository ownership. |
| Workspace purpose | Support the distinction between development access and a recursive release baseline; decide when development references advance. |
| Workspace form | Compare B1, B2 and B3 using a small representative developer workflow; retain B4 as a distinct content-copying alternative. |
| Updates | Decide who changes references and when; keep navigation edits and content changes predictable. |
| Export scope | Retain the future single-repository/recursive package choice; return to detailed exporter requirements later. Document current LFS release limitations. |
| Migration | Define the separate repository-move operation; never silently infer one from a hierarchy edit. |

Future acceptance scenarios should include:

1. Bind Product P to Family A's store, add Family B as another parent, then
   unlink A. Downloads, uploads, Drafts, history and recorded versions still
   use the original store through either navigation route.
2. Repeat with nested descendants, a top-level unlink, an independently owned
   repository, externally held registrations and a project with no Git use.
3. Register already-pushed files and source trees without uploading them;
   verify association persistence and shared-repository path uniqueness.
4. Exercise simultaneous first use and hierarchy changes, failures/retries,
   backfill, backup/restore and mapping rollback.
5. For a workspace prototype, compare ordinary and recursive clones, pinned
   and latest selection, nested modules, duplicate stores, cycles, empty stores,
   child editing/push, parent-reference updates and source-history retention.
6. When package export is developed, verify both single-repository and
   recursive modes against recorded commits. Check the LFS limitation is
   explicit, and never infer a complete release from a successful developer
   checkout. Package download and release registration must not change approval
   status, nor should approval automatically generate a release.

## 8. Checks performed for this discussion

An isolated synthetic fixture under `/tmp` used Git 2.47.3 on 26 November 2026.
It confirmed that ordinary cloning leaves submodule content unpopulated;
`update --init --recursive` obtains the recorded child commit on detached HEAD
even after the child advances; `update --remote --recursive` selects the newer
remote branch commit; the tree entry is `160000 commit`; and a parent
`git archive` omits the child's file even when a submodule working copy exists.

This was a Git mechanics check with local disposable repositories, not a Doctis
integration, recursive-export or LFS test. It changed no global Git settings,
application code, database, operational repository or server configuration.
No feature was deployed as part of that mechanics check. The subsequent
application implementation is described below.

## 9. Storage-association implementation and rollout

Implemented on 28 November 2026 and deployed to remote development on
29 November 2026. No schema rebuild or DDL
change is required: the existing `project_repository` and `config` tables hold
the associations and their initial-use/audit metadata. Deployment validation
previewed the report without applying legacy backfill.

### 9.1 Implemented behaviour and provisional policy defaults

The owner was asked about the following choices. While feedback is pending,
the implementation uses the recommended defaults stated during development:

- A project with conflicting prospective stores must select a repository in
  **Manage Project → Repository**. No first-parent or automatic separate-store
  guess is made. Several parent paths to the same repository are unambiguous.
  Several unassigned top-level ancestors also require a choice rather than
  creating a repository under an arbitrary ancestor.
- First content upload, file/tree registration or explicit assignment saves
  the repository association. Ordinary viewing and clone instructions do not.
- An explicit association may be changed by confirmation while it is unused.
  A project that owns its repository, has recorded/history evidence of Git
  content, or has started a storage operation cannot be redirected through
  this form. A deliberate content migration remains unimplemented.

Before an unused parent's association changes, descendants with existing
content have their old associations preserved. Their stored content remains
in place even if the unused parent selects a different store.

Git creation/first binding, hierarchy edits, explicit assignments and repository
removal share a database advisory lock. Content-registration operations also
hold this lock while their binding and records are established; concurrent
operations queue and receive a retryable error if the lock cannot be acquired.
This uses the supported MySQL/MariaDB application connection, not a global
Linux or database-server setting. Association/audit writes and a reviewed
backfill batch use database transactions. No atomic transaction across Git
and MariaDB is claimed.

A storage attempt retains its association if the Git write or later recording
fails. Retrying uses that store; the UI cannot redirect apparently empty records
whose Git write may already have succeeded. Invalid file/tree registration
inputs are checked before storage use is marked. The private per-project config
records `repository_storage_used` and `repository_association_history` retain
the usage guard and timestamped actor/old/new association audit. Include the
configuration table in normal backups and restores.

The association is independent of repository ownership. The repository panel
shows owned, saved shared, or prospective storage accurately; policy controls
remain at the repository's owner project. Existing-data protection covers
disabled projects, descendants, Drafts, tree registrations and historical
primary-file commits still associated with document records. Membership and
path-collision checks use the actual resolved association, including projects
now reached through a different family.

### 9.2 Existing installations and restored older backups

1. For an installation whose data must be preserved, take a coordinated
   database and Git/LFS backup. The dedicated disposable development testbed
   needs no precautionary backup. Do not rebuild a database merely to enable
   this feature.
2. Deploy/test through the normal VM, remote dev, then authorised live sequence.
   Avoid concurrent project restructuring during the initial review.
3. As an administrator, open **Manage Project → Repository → Review Storage
   Associations** (`manage_repo_associations_page.php`). Viewing is read-only.
4. Review the report: **already saved**, **unused**, **verified/ready**, or
   **blocked**. For legacy content without an association, recorded file/tree
   paths and historical commits are checked against existing repositories.
   Registered LFS pointer files also require their payload to be present at
   the recorded size. Matching only a commit ID is insufficient.
5. **Save Verified Associations** saves the reviewed ready entries and audit
   metadata, without moving Git content or changing release/approval state.
   Stale previews are rejected; a failed batch rolls back its association and
   audit writes. Repeating a completed report is a no-op.
6. Investigate blocked entries. A copied repository can match the same Git
   evidence in multiple stores. An administrator may choose the intended store
   through that project's Repository panel; selection still requires matching
   recorded content evidence. Missing content must be recovered before it can
   be verified. The system does not guess a destination or perform a migration.
7. Verify representative downloads, Drafts, recorded versions and sharing
   labels, then resume restructuring. Repeat this review after restoring an
   older backup that lacks child associations.

Hierarchy and repository-assignment mutations also preserve verified existing
content before changing the graph. This protects a legacy descendant even if
the operator has not yet applied the full report. An unverifiable affected
project blocks the mutation instead of silently changing its storage lookup.
Other already-bound projects keep their existing association; the report is
not a general repair utility for a corrupt explicit association.

Backfill verifies recorded Git objects and the availability/size of LFS payloads
for registered pointer files. It is not a complete audit of every historical
LFS object within source trees, a release-retention guarantee or a recursive
release exporter. The limitation in §6.4 remains in force.

Rollback to earlier software requires care: the saved associations themselves
are compatible, but the earlier UI confused explicit association with ownership.
Retain the backup and association audit; do not discard saved bindings merely
to make the old UI resemble its earlier display.

### 9.3 Preparation for automatic submodules

The implementation preserves repository identity and owner identity separately,
and exposes the actual association through the repository API. The module
generator in §10 maps parent/child project relationships to these stable repository
IDs, group contributions to a shared parent store, omit self-links, deduplicate
shared child stores and detect repository cycles. It must not derive storage
from whichever project navigation route was used.

The storage-association change alone generates no `.gitmodules` file or gitlink. No child version
is advanced and no release is created or approved. Relationship-trigger timing,
initial commit selection, child-reference refresh, historical child retention,
and single-repository/recursive package export remain separate decisions and
work packages from §§6–7.

### 9.4 Validation

Validation uses a fresh disposable database, disabled mail and Git/LFS fixtures
under `/tmp`, including real storage/retrieval, concurrent first use, failure
retry, registration without upload, legacy evidence, ambiguous copied stores,
rollback and HTTP confirmation/access checks. The operational VM is not the
fixture database. Its initial read-only preflight found six projects: two with
explicit associations and four without recorded Git content; no blocked legacy
associations were reported. No operational mapping was changed by that check.

See [Testing](../TESTING.md) for the final regression results and commands.


## 10. Managed submodule implementation — 29 November 2026

Implemented and deployed to remote development on 29 November 2026; live
deployment remains separate. No schema change or rebuild is required. The
initial policy follows the recommendation presented to the owner: automatic
repository-list updates, with explicit refresh of existing version selections. No child push advances
an existing parent pin.

### Operator workflow

1. Establish project storage associations as in §9. A separately stored child
   must have a repository and at least one default-branch commit. An unresolved
   association or empty child remains visibly pending. Reconciliation does not
   create repositories or dummy child commits. A materialised empty parent may
   receive its first real composition commit when a usable child exists.
2. Doctis reconciles after hierarchy changes, association changes and Git-backed
   content operations. Smart HTTP pushes also retry pending composition after
   Git finishes; this can add a newly populated child, but keeps existing pins.
   Direct filesystem/SSH pushes do not trigger PHP reconciliation: use retry.
3. The owning project's **Repository** panel shows composition status and links
   to **Review submodules / refresh references**. The page displays proposed
   paths, selected commits and the commits an explicit refresh would choose.
   Only managers of the repository's owning project may use this page. Users
   of a shared store must use its owner's controls.
4. **Retry composition update** reconciles the list and keeps established pins.
   **Refresh references to displayed commits** selects the default-branch heads
   for this parent's direct managed children. Both are CSRF protected POSTs;
   stale parent/child/hierarchy previews are refused. Refresh is deliberately
   direct, rather than implicitly refreshing every descendant's chosen baseline.
   Refresh children before parents when selecting a new recursive baseline.
5. Clone normally, then run `git submodule update --init --recursive`, or use
   `git clone --recurse-submodules`. Each child authenticates using ordinary Git
   credential handling and that repository owner's access checks. Users may
   need access to several repositories. To edit a detached child checkout,
   switch to a branch there, commit/push it, then deliberately refresh its
   parent's pin. Neither action approves documents or creates a release record.

### Stored representation and preservation

`core/repository_submodule_api.php` aggregates all project relationships that
cross effective repository boundaries. Repeated references to one child store
become one entry. Same-store relationships need no gitlink. The generated
repository graph must be acyclic, even if the project hierarchy itself is valid.
A cycle blocks Git reconciliation and remains visible for correction; the
project relationship stays saved.

Generated sections are named `submodule "doctis-r<ID>"` and carry
`doctis-managed = true`. Both identify managed entries. Doctis owns those
sections and gitlinks; maintainers should put independent submodules in other
sections/paths. Unrelated sections, comments, files and manual gitlinks are
preserved. Invalid configuration, duplicate keys/paths, reserved-name collisions,
missing managed gitlinks and content/path collisions block the operation rather
than overwrite existing material. Arbitrary manual submodules remain the
maintainer's responsibility; Doctis does not validate external repository graphs.

The initial path is `projects/<repository-basename>`, including the immutable
repository ID. Later project/repository renames preserve the recorded local
path. The URL is `../repo-r<ID>.git`, with no credentials or deployment hostname.
Git resolves this beside the superproject remote; the existing HTTP gateway
resolves the immutable suffix to the canonical store, including after rename.
This requires the normal sibling `/git/` gateway layout. A direct filesystem
clone needs equivalent sibling aliases or locally overridden submodule URLs.
A restored dev instance therefore uses its own gateway rather than the source
server's hostname. Normal Git credential helpers supply authentication; Doctis
never writes API tokens into `.gitmodules`.

A private temporary Git index builds the parent tree and commit without touching
the server worktree, staging index or user checkouts. Updates compare the old
branch tip atomically; a concurrent push wins and reconciliation reports a
conflict for retry. Attribution records the initiating user (including the API
user for pushes), with Doctis as committer. The database association lock and
existing Git storage lock serialise Doctis operations. They do not lock external
Git clients. An enclosing database transaction defers Git changes until a safe
subsequent operation or retry, so a rollback cannot publish an uncommitted graph.

Database and Git updates are not a distributed transaction. Hierarchy changes
can succeed while composition is pending/blocked. The Repository panel and
review page recompute the required changes/conflicts; logs record automatic
failures. Retry after resolving missing commits, cycles, configuration conflicts
or concurrent updates. Reconciliation visits children before parents and is
idempotent. It does not force-push or silently move existing pins.

Before publishing a changed composition, selected child commits are retained
in each child store as `refs/doctis/submodules/r<PARENT-ID>/<CHILD-SHA>`, including
previous pins when removing entries. Existing hooks prohibit client writes to
`refs/doctis/*`. These refs are storage retention, not approval. They are retained
indefinitely in this version; normal repository deletion refuses retained
stores. Deleting a repository's owning project, forced repository deletion or
external removal can still break historical checkouts; retaining Git objects
does not make project ownership metadata immutable. Backups must include every
referenced repository; parent-only backups are insufficient. No LFS payload-retention guarantee is introduced.

### Scope and verification

Ordinary browsing recognises gitlinks as submodules rather than download links.
The archive and publication paths remain non-recursive. A parent release commit
identifies its recorded composition, but complete recursive packages and
controlled LFS release payloads remain deferred as in §6.4. This feature does
not alter document registrations, approval refs or release records.

Integration coverage in `tests/Mantis/RepositorySubmoduleTest.php` uses disposable
databases and temporary stores: recursive clone, stable pins and explicit
refresh, shared-store deduplication/unlink, empty children, repository cycles,
manual modules, path collisions, stable rename paths, concurrent parent updates,
exact reviewed selections, database rollback, real document uploads, and
retention repair/source-history garbage collection. A localhost Smart HTTP
rehearsal also exercised authentication and recursive clone through the Git
gateway. Deployment evaluation should additionally use the target server's
credential helpers and sibling Git routing.
