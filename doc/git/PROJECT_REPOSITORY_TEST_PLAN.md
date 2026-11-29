# Project repository association and submodule test plan

Date: 29 November 2026. Status: planned; execution results belong in a separate
run report. Audience: Doctis developers and software testers.

Use the dedicated remote development instance to establish that project
restructuring preserves stored documents and that Doctis produces usable,
versioned submodule compositions. Exercise real browser/HTTP operations and
Git clients against the deployed application, including destructive tests and
recovery. Local unit tests supplement this campaign; they do not replace it.

The development instance is disposable. The owner permits destructive testing
and does not require a backup before deployments or test resets. Backups made
in the recovery tests below are test inputs for proving restore behaviour.
They are not a prerequisite for starting the campaign.

## 1. Scope and test target

The campaign covers persistent project storage associations, existing-data
backfill, repository ownership, automatic `.gitmodules` and gitlinks, recursive
checkout, explicit reference refresh, child commit retention, and their effects
on document workflows. The implementation contract is in
[Project repository linkage](PROJECT_REPOSITORY_LINKAGE_PLAN.md), especially
§§9–10. The starting software baseline is `1e629bda6`; record the full deployed
commit and any subsequent fixes for each run.

Keep the actual development URL, account details, runtime IDs and evidence in
a protected run manifest. This public document uses the example target
`https://dev.example.com/doctis/`. All HTTP, Git and LFS operations must use the
development target. Do not extract data from, authenticate to, deploy to or
modify live as part of this campaign. Local Git clients may run on the tester's
machine; their remotes must point to the development testbed.

No direct container-console access is available. Use existing Doctis pages,
HTTP APIs where supported, and authenticated Git/LFS operations. No change to
global nginx, PHP, Linux or Git configuration is part of these tests. Use
per-command or fixture-repository Git configuration on test clients.

Complete recursive release archives and guaranteed release-specific LFS
payload retention are deferred features. Test the documented boundaries rather
than treating successful recursive cloning as proof those features exist.

## 2. Existing evidence and remaining coverage

The implementation baseline passed 563 local core tests with 2,181 assertions
and one existing skip, including 16 association cases and 13 submodule cases.
Git mapping passed 231 checks, mechanics passed 20 checks, and a localhost
HTTP/Git rehearsal passed 15 checks. Commands and scope are in
[Testing](../TESTING.md#managed-submodules).

Remote deployment validation passed 65 read-only checks. It did not apply
compositions, advance pins, exercise remote writes or prove remote recovery.
The association report also identified two blocked legacy projects and one
verified-ready project. Capture their current state before the first write;
names and IDs belong in the private manifest. Determine whether the blocked
evidence is missing, present in several stores, or distributed across stores.
The generic warning alone does not establish the cause.

## 3. Execution order and checkpoints

| Stage | Work | Checkpoint before continuing |
| --- | --- | --- |
| A | Record the deployed state and investigate existing association warnings. | Existing warnings have evidence and a classification; no guessed bindings. |
| B | Build a small synthetic family and complete the first working path. | Create stores, upload/push, generate modules, recursively clone, advance a child, refresh and clone the old baseline. |
| C | Expand association, ownership, topology, version and workflow tests. | Required normal and refusal paths pass through the deployed application. |
| D | Run concurrent requests, conflict tests and bounded server-side faults. | Failed operations preserve the stated invariants and can be retried. |
| E | Exercise retention, application-data restore, repeated execution and scale. | Historical selections remain usable where supported; recovery returns a usable application. |
| F | Summarise defects, repeat failed cases after fixes, and leave a browser demonstration. | The completion criteria in §9 are met or remaining gaps are explicit. |

Plan only at this stage: writing this document does not start the campaign.
Once execution starts, independent cases can continue while another case is
blocked. Do not let a damaged fixture make later results appear to be new
defects. Preserve its evidence, then repair or recreate that fixture.

### Access and reset preparation

Use synthetic content and test accounts with `example.invalid` email addresses.
Verify development notifications are suppressed and inspect the queue before
tests that might notify users. Disabling notification generation alone does not
stop a worker delivering existing queued messages. Do not dispatch messages to
real recipients as a side effect of this campaign.

Keep a usable administrator login throughout normal test phases. Start with
new fixture projects on the existing database so the legacy warnings can be
examined. A fresh database/Git reset is available if needed for reproducibility;
it is not required merely to test this feature. Before an optional reset,
inspect the current Rebuild Database/Reset Git Store operations, establish the
installer-created administrator login path and retain the existing application
configuration. Rebuild the database and regenerate the corresponding Git test
stores together; do not reconnect reset IDs to unrelated old stores.

The current full-database loader does not implement the proposed independent,
atomic user-table restore. Do not deliberately destroy the active authentication
tables to simulate an association failure. Those tests need the controlled
failure mechanism in §7, rather than losing all remote access. Catastrophic
container/host failure remains outside this campaign.

### First working path

Before the larger matrices, perform this sequence with a parent and child:

1. Create two projects and materialise their separate repositories through
   Doctis. Leave the parent empty and link the child beneath it.
2. Push a small text file to the child through the development Git gateway.
   Verify that the parent receives its first composition commit with both
   `.gitmodules` and the matching mode-160000 gitlink.
3. Clone the parent recursively through HTTPS with the tester's API token.
   Read and hash the child file; confirm the recorded child commit is checked out.
4. Upload a document into the parent through Doctis. Verify that its previously
   unborn server worktree synchronises and that the composition survives.
5. Push a second child version. Retry reconciliation and confirm the parent pin
   remains unchanged. Explicitly refresh it and confirm the new selection.
6. Clone the first parent commit in a fresh directory and initialise submodules.
   It must still obtain the first child version. Then repeat reconciliation;
   unchanged inputs must not create another parent commit.

This proves the actual Docker/PHP writer, delegated filesystem permissions,
Git routing, authentication and server worktree path before adding complexity.

## 4. Fixtures and evidence

Create each fixture through supported application operations. Resolve its IDs
and repository URLs at runtime; do not assume installer IDs or directory names.
Give each run a unique project-name prefix. Use separate fixtures for expected
failures and keep them out of the successful demonstration until repaired.

| Fixture | Initial relationship and store | Purpose |
| --- | --- | --- |
| Family A | Top level; owns RA with document push policy. | Shared document storage and parent composition. |
| Family B | Top level; owns RB with document push policy. | Additional parent and cross-family storage access. |
| Shared X | Initially under A; first upload binds it to RA. | Add B, unlink A, become top level, and retain RA. |
| Product Y | Under A; owns RY with source push policy. | Independent child versions and rewritten source branches. |
| Component Z | Under Y; owns RZ with source push policy. | At least three repository levels and recursive baselines. |
| Alias Y | Under A; explicitly uses RY. | Two projects requiring one child store; later also link under B. |
| Metadata M | Under A; never uses Git. | Pure registrations and inheritance without binding. |
| Empty E | Under B; owns a materialised empty store. | Pending first commit and first-push reconciliation. |
| Ambiguous U | Introduced only for its case; parents with different stores. | Explicit first-use selection and safe refusal. |

Add deeper shared-store descendants, disabled projects and further independent
stores as their cases require. A child referencing the same store as its parent
must not create a self-submodule. A child shared with a different family brings
its whole repository into a checkout, including files belonging to other users
of that store.

Use distinguishable content versions: Markdown with and without frontmatter,
plain text, a source directory, a binary fixture, and an LFS-tracked fixture.
Include filenames with spaces, Unicode and shell metacharacters accepted by
the existing path rules. Record exact file hashes before upload. Keep rejected
path inputs separate from valid filenames.

For every case, record its ID, application commit, preconditions, actions,
expected/actual result and evidence references. The private evidence includes:

- Project relationships, saved versus prospective storage, repository owners
  and policies, and relevant audit entries before and after the operation.
- Parent and child commit IDs, branch tips, `.gitmodules`, gitlink modes/paths,
  protected retention refs, file hashes and LFS object IDs where relevant.
- HTTP outcomes, confirmation/stale-preview behaviour, browser screenshots,
  timings and new PHP diagnostics. Compare logs against a captured starting
  position so old errors are not reported as new failures.
- A result of **pass**, **fail**, **blocked**, or **not applicable**, with the
  reason for any non-pass. A blocked server-side case is not a local-test pass.

Record Git arguments and exit status without credentials. Use credential
helpers or protected temporary authentication files; redact tokens, cookies,
passwords and session fields from evidence. Public reports contain synthetic
examples and results, not deployment inventories or document content.

### Core assertions

Hierarchy edits must preserve an established project's repository ID and the
bytes retrieved for its recorded versions. Registration IDs, Drafts and approval
refs must retain their meanings. Ordinary viewing/clone instructions must not
establish storage associations. Routine login/session changes are excluded
from comparisons intended to prove those records unchanged.

Each parent composition commit must contain the configuration and matching
gitlinks together. An ordinary push or retry must preserve existing pins; only
the explicit refresh changes their selected versions. Manual entries and
unrelated content must survive, and a racing push must never be overwritten.

Reconciliation currently visits all repositories, not just the project whose
button was pressed. Capture all affected branch tips before the first write.
Expected managed list changes in another parent are not document corruption;
unexpected file changes or advancement of another parent's existing pins are
failures. A read-only preview is not evidence that a composition was committed.

## 5. Functional test cases

Methods: **R** means existing remote UI/HTTP and Git/LFS clients; **H** means a
bounded development-only helper is needed for deterministic control or internal
evidence; **B** means interactive browser evaluation. Combined methods require
both. The helper is proposed in §7, not an existing deployed capability.

### Environment and existing data

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| PRE-01 | Record branch/full commit, runtime capabilities and checkout status. All requests and Git remotes resolve to the development target. | R |
| PRE-02 | Verify administrator access, test roles, available Git/LFS clients and notification handling. Establish a fresh-login route and record existing queue/log state. | R |
| PRE-03 | Open association, project, submodule and Git store views without applying changes. Saved bindings and composition branch tips stay unchanged. | R/H |
| PRE-04 | Classify each existing blocked association using current paths, historical commits, candidate stores and registered LFS payloads. Preserve it unless evidence supports a deliberate selection; demonstrate safe refusal for unresolved data. | R/H |
| PRE-05 | Capture the global set of prospective composition changes before one reconciliation action. After it, every changed store and parent commit is accounted for. | R |

### Persistent storage associations

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| ASS-01 | Create metadata-only projects, browse and obtain clone instructions. No binding or duplicate repository is created by those reads. | R/H |
| ASS-02 | First upload under one parent saves its store and an audit entry. Upload where no ancestor has a store creates the expected one store, not one per document. | R/H |
| ASS-03 | Bind Shared X to RA, add B and unlink A. Current/older downloads and the next upload still use RA, including navigation through B. | R |
| ASS-04 | Repeat reparenting with nested and disabled descendants, then remove the last parent. Used descendants retain their stores; unused metadata can remain unassigned. | R/H |
| ASS-05 | Add several parent paths resolving to the same store; first use is unambiguous. Add genuinely different stores; first use refuses to guess and offers explicit selection. | R |
| ASS-06 | Register an already-pushed file and a source tree without uploading bytes. Both bind the selected store and retrieve exactly the registered content. | R |
| ASS-07 | Keep On Record content, a different Draft and earlier history while reparenting. Each remains retrievable from its original commit/path and approval refs stay unchanged. | R/H |
| ASS-08 | Deliberately change an unused shared association with confirmation. Attempt the same after storage use or recorded history: refuse without redirecting content. | R |
| ASS-09 | Reassign an unused ancestor while a descendant already has content. Preserve the descendant first; only the unused project's allowed association changes. | R/H |
| ASS-10 | Apply a verified legacy report, repeat it, and submit a stale report. Correct rows and audits are saved once; stale input makes no partial change. | R/H |
| ASS-11 | Present identical legacy evidence in two repositories. Report ambiguity; a deliberate matching selection works, while a nonmatching selection is refused. | R/H |
| ASS-12 | Present missing commits, missing paths, evidence spread across stores, and missing/truncated registered LFS payloads. Refuse an unverifiable binding or hierarchy change without guessing or partial reassignment. | H |

### Ownership and access controls

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| SEC-01 | Check administrator, owning-project manager, shared-project manager, developer and read-only roles against configured thresholds. Ownership labels and available controls match actual ownership. | R |
| SEC-02 | A manager of a shared project crafts policy/refresh requests against the owner's store. Enforce owner checks server-side. An unused project may still create its own store with confirmation; that must not grant ownership of the old shared store. | R |
| SEC-03 | Attempt backfill report/apply as a non-administrator. Deny access without exposing the backfill inventory or modifying associations. | R |
| SEC-04 | Submit missing/invalid/replayed CSRF fields and unknown actions. Reject them without changing mappings, pins or policies. | R |
| SEC-05 | Use stale assignment/create confirmations and stale composition previews after another user changes topology or versions. Reject the outdated operation without clobbering the new state. | R |
| SEC-06 | Clone the parent while lacking access to a child repository. The child fails clearly; grant the configured access and retry. Revoked API tokens stop authenticated transfers. | R |
| SEC-07 | Compare otherwise identical licensed/unlicensed test users. Informational licensing introduces no additional read, Git or submodule access gate. | R |
| SEC-08 | Exercise accepted special filenames and rejected traversal/control-character inputs through browser and Git routes. Paths remain data, no commands execute, and rejected input changes no content. | R/H |

### Automatic composition and recursive checkout

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| MOD-01 | Link established independent stores. A normal parent commit contains `.gitmodules` and the correct mode-160000 child commit at the generated path. | R |
| MOD-02 | Ordinary-clone a parent, then initialise recursively; also use a fresh recursive clone. Both produce identical recorded child bytes and commit IDs. | R |
| MOD-03 | Push the first child commit while the materialised parent and server worktree are empty. A real first composition commit appears; a subsequent parent document upload succeeds. | R |
| MOD-04 | Clone A → Y → Z recursively through HTTPS. Each level checks out its recorded selection; no console-created local aliases are needed. | R |
| MOD-05 | Relate projects using one store. No self-gitlink, recursive self-clone or duplicate repository appears. | R |
| MOD-06 | Product Y and Alias Y require RY from the same parent store. Generate one module; unlink one contribution and retain it; remove the last contribution and remove only the managed entry. | R |
| MOD-07 | Link RY beneath two independent parent stores. Each parent obtains its own committed reference; refreshing one does not advance the other's pin. | R |
| MOD-08 | Reference a store shared by several projects. The checkout includes the whole store, and the UI accurately identifies the store/owner rather than promising a project-only export. | R/B |
| MOD-09 | Leave an owned child empty, then populate it through Smart HTTP. Pending becomes usable without dummy child content. A still-uncreated parent remains pending until explicitly materialised. | R |
| MOD-10 | After an initially missing child branch becomes usable, retry; separately make a controlled local maintenance write without Smart HTTP and retry. Only the latter requires helper support; no unsupported automatic trigger is claimed. | R/H |
| MOD-11 | Rename owning projects/repositories. Saved IDs and existing checkout paths remain stable; generated credential-free relative URLs still resolve through the gateway. | R |
| MOD-12 | Add/update/unlink managed entries beside manually authored modules and comments. Preserve manual sections, gitlinks and ordinary content byte-for-byte where those bytes are outside managed sections. | R |
| MOD-13 | Introduce file/directory overlap, reserved-name collision, duplicate configuration keys/paths, a changed managed path, missing managed gitlink and non-regular `.gitmodules`. Block the conflicting update and preserve the prior parent commit. | R/H |
| MOD-14 | Build an acyclic project graph that collapses into a repository cycle through shared stores. Preserve the saved project relationship, block Git composition, and succeed after removing the cycle. | R |

### Version selection and document workflows

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| VER-01 | Advance a child repeatedly by push and browser upload. Existing parent pins stay fixed through automatic list reconciliation and explicit Retry. | R |
| VER-02 | Preview and explicitly refresh a parent. Its direct children move to the displayed commits, with matching gitlinks/configuration and initiating-user attribution. | R |
| VER-03 | Change a child during the gap between validation and commit. Apply the reviewed child SHA, or report a conflict; never silently select an undisplayed newer SHA. | H |
| VER-04 | Advance Z, refresh Y, then refresh A. A fresh recursive clone yields the intended new recursive baseline; an old A commit still yields its original Y/Z selections. | R |
| VER-05 | Refresh A without first refreshing Y. Z follows the version recorded inside the selected Y commit, not today's project hierarchy or Z branch head. | R |
| VER-06 | Edit a detached child checkout by switching to a working branch, commit/push, and refresh its parent deliberately. Another clone reproduces the chosen state. | R/B |
| VER-07 | Preserve a parent release/tag while changing topology and development pins. Fetch the old parent commit in a clean clone and recover its recorded composition. | R |
| VER-08 | Compare approval/release records and approved refs before and after composition/refresh. Neither operation grants approval or creates a release, and approval does not automatically create one. | R/H |
| VER-09 | Verify ordinary document uploads, Draft creation/promotion, historic downloads and existing-file/tree registration after composition commits. The server worktree follows the parent without removing modules or recording the wrong document bytes. | R |
| VER-10 | Repeat no-change retries and refreshes. Parent commit count, audit meaning and document versions do not grow through unnecessary duplicate operations. | R/H |

## 6. Failure, integration and recovery cases

### Concurrency and interrupted operations

Use independent sessions and a recorded start barrier. Timing races without
evidence of overlap are inconclusive, even when they happen to pass.

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| FAIL-01 | Two users perform first storage use concurrently. Exactly one stable binding/store is selected; successful content remains accessible. | R/H |
| FAIL-02 | Race first use with reparenting. Each outcome follows a consistent ordering; no completed write is subsequently resolved into a different store. | R/H |
| FAIL-03 | Make a real Git push to the parent while reconciliation is between tree creation and ref update. Preserve the winning push, report conflict, then retry from its new tip. | H |
| FAIL-04 | Run two composition actions against the same parent. No malformed tree, duplicate generated section, lost ordinary file or accidental extra pin advance results. | R/H |
| FAIL-05 | Race child push, parent unlink and explicit refresh. Preserve immutable old snapshots and either apply a consistent current list or reject stale input. | R/H |
| FAIL-06 | Fail after association persistence but before a Git write. Retry uses the saved store instead of following a newly added parent. | H |
| FAIL-07 | Fail after the Git content write but before database registration. Do not allow apparently empty database evidence to redirect that storage; retry identifies the prior write and restores a usable registration. | H |
| FAIL-08 | Fail an audit/backfill database write partway through a batch. Roll back association and audit writes together; no partial backfill is presented as success. | H |
| FAIL-09 | Roll back an outer database transaction containing hierarchy/association changes. No Git composition publishes the uncommitted graph. After commit, a safe later operation or Retry performs the pending work. | H |
| FAIL-10 | Inject bounded Git command/storage-write failure on fixture stores. The saved database relationship remains visible, composition is pending/blocked, prior content survives and retry succeeds after repair. | H |
| FAIL-11 | Expire login/CSRF state, disconnect the client and retry after losing an HTTP response. Determine whether the server completed; avoid duplicate commits or registrations. Client disconnect must not be assumed to cancel PHP. | R/H |
| FAIL-12 | Delay a lock holder until another request waits or times out, then release it. Produce a useful retry outcome; subsequent unrelated work proceeds without an abandoned lock. | H |

### Integration and output boundaries

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| INT-01 | Hash LFS bytes obtained through Doctis download and a child checkout before/after reparenting and refresh. They match their expected object hashes, not pointer text. | R |
| INT-02 | Fetch LFS using generated relative/renamed repository URLs and the required user credentials. Child Git and LFS authorisation both work; no token is committed into configuration. | R |
| INT-03 | Remove/truncate a fixture LFS payload, and separately substitute incorrect bytes of the same length. Record detection at association review, Doctis download and Git LFS client separately. The current association verifier checks availability/size, not payload hashes. | H |
| INT-04 | Browse repository directories containing gitlinks. Identify modules without treating them as ordinary downloadable blobs or registering them as primary files. | R/B |
| INT-05 | Download the current single-repository source archive. Preserve normal files and recorded version; do not imply child content or LFS payloads were expanded. | R |
| INT-06 | Publish and download a normal controlled Markdown document before/after hierarchy and composition changes. Use explicit fixture publication settings. Its record, rendered content and configured PDF path still work; publication does not recursively publish modules. | R/B |
| INT-07 | Repeat relevant file/tree registrations via each supported SOAP/REST surface as applicable. They use the same storage rules; absence of an endpoint is recorded, not replaced with direct SQL. | R |
| INT-08 | Compare application schema definitions and relevant unrelated records after normal tests. No feature-triggered DDL, table rename, licence gate or host configuration change appears. Exclude expected authentication bookkeeping. | R/H |

### Retention and application-data recovery

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| REC-01 | Inspect parent-specific retention refs and attempt client update/delete under `refs/doctis/*`. Refuse client writes while ordinary permitted branch pushes still work. | R |
| REC-02 | Pin a source commit, rewrite its branch and expire/prune unreferenced objects in that fixture's server store. A fresh fetch/recursive checkout still obtains the retained commit. Running GC in a client clone does not satisfy this case. | H |
| REC-03 | Remove a fixture retention ref through the helper, then Retry. Repair the ref without creating an unnecessary parent commit; previous and new pins survive unlink/refresh. | H |
| REC-04 | Attempt normal removal of a store retained by historical composition. Refuse it. Separately delete its owning test project or explicitly force removal and demonstrate the documented potential checkout break; never substitute the latest child version. | R |
| REC-05 | After reaching a coherent synthetic baseline, generate development database and Git/LFS test archives. Rebuild/restore that synthetic dataset through existing supported operations. Re-login and verify mapping audits, gitlinks, retention refs, paths, policies, hashes and old/new recursive checkouts. | R/H |
| REC-06 | Test parent-only and incomplete restore sets in bounded fixtures. Identify unavailable child/LFS content; do not report a complete recursive release from a usable parent alone. | R/H |
| REC-07 | Restore an older synthetic database fixture lacking saved child associations, with its matching Git/LFS data. Preview/backfill again; preserve unique matches and refuse ambiguous/missing cases. | R/H |
| REC-08 | Re-run after restoring/regenerating the synthetic baseline. Runtime IDs may differ; the driver discovers them and reproduces results without accidentally using orphaned old stores. | R/H |

### Scale and human use

| Case | Action and pass criterion | Method |
| --- | --- | --- |
| UX-01 | Exercise shallow-wide and deep hierarchies, multiple shared stores and repeated parent paths. Try increasing generated datasets, initially tens then hundreds of projects where resources permit. Record latency, Git process/commit counts where observable, timeouts and accidental duplicates. | R/H |
| UX-02 | Run repeated uploads/pushes while other users browse, download and open previews. No lock hangs, new PHP failures or unbounded repeated commit creation; pending states recover. | R/H |
| UX-03 | Use English and Hindi for owned/shared/prospective labels, confirmations, pending/conflict explanations and retry/refresh controls. No missing-string errors; users can understand the next action. | R/B |
| UX-04 | Test supported desktop browsers at narrow and wide viewports, keyboard navigation and long paths/commit columns. Forms remain usable and statuses are readable. | B |
| UX-05 | Ask a content developer to obtain a recursive checkout, edit a child, push and deliberately update the parent without assistance. Record unclear detached-HEAD, access or stale-preview behaviour. Repeat on another client OS where available. | R/B |
| UX-06 | Finish with a small documented demonstration: shared-storage reparenting, three repository levels, two distinct version baselines, an LFS file and one repaired conflict. Leave usable administrator/tester access and links for evaluation. | R/B |

For the initial scale run, use approximately 10 projects/5 repositories, then
100 projects/20 repositories, with depths up to 20 and client concurrency of
1, 5 and 10. Generate these through the application; reduce the largest step
if it prevents collecting useful evidence. Measure at least 20 repeated
previews/retries per selected workload and report median/p95 latency separately
from fixture creation, Git transfer and LFS transfer.

Provisional investigation thresholds are p95 above 5 seconds for the small
preview workload or 15 seconds for the larger one, and reconciliation above
30/60 seconds respectively. These are proposed usability targets, not measured
capabilities. Any request timeout, failed lock recovery, incorrect result or
continued growth in no-change commit counts is a functional defect regardless
of the timing target. Confirm final performance acceptance limits from the
first measured run rather than masking a failure by increasing timeouts.

## 7. Automation and controlled failure support

Build a local test driver that talks only to the configured development host.
It should use fresh sessions, parse actual forms/CSRF fields, respect confirmation
steps, discover IDs, create unique synthetic fixtures and check the resulting
Git objects and downloaded bytes. Give each case prerequisites and a restartable
result record. Fail before sending credentials if a redirect, remote URL or LFS
action points outside the allowed development origin. Normal CI/local suites
remain a separate regression layer.

Existing UI/Git operations cover the first working path and most **R** cases.
They do not provide arbitrary access to server worktrees, garbage collection,
database transaction barriers or exact failure points. For **H** cases, implement
a bounded administrator-only development test helper if there is no existing
supported equivalent. Do not invent console access or call these cases passed
because their unit-test equivalents passed locally.

The helper should provide named fixture operations, rather than uploaded PHP,
arbitrary SQL or shell commands. Required capabilities are:

- Read-only project/binding/audit and commit/path diagnostics for the initial
  legacy review as well as fixtures, including why each candidate store fails
  verification. Return evidence identifiers/status rather than document bytes
  or credentials. Fault operations remain confined to synthetic fixtures.
- Request barriers and bounded delays around first binding, registration and
  the parent ref update, so two real requests can overlap deterministically.
- Controlled failure before/after Git and database write boundaries, with
  transaction rollback and automatic release of request locks.
- Inspection and scoped faults for fixture worktrees/objects, retention-ref
  repair, and expiry/GC confined to a named synthetic source repository.
- Per-case time limits, cleanup/repair commands, failure logs and a way to
  disable the helper after the campaign. A dropped browser connection must
  not leave a global failpoint or fault active for other sessions.

Keep it disabled on live. Scope fault operations by the run's recorded fixture
IDs and canonical store paths; reject unrelated paths and symlink escapes.
Restore any changed fixture permissions or temporary state in a guaranteed
cleanup path. Application-level test support must not require new global
sudo privileges or service configuration. Verify the helper on disposable
local fixtures before deploying it to development.

If a needed capability cannot be supplied safely through the application,
record the exact case as blocked with the required capability. Do not silently
replace it with a timing guess or broaden the tool into a remote console.

## 8. Defect handling and test resets

Keep failing fixtures long enough to explain the failure. A useful defect
record identifies the smallest action sequence, expected/actual store and
commit selections, relevant hashes/HTTP outcome, and whether the database or
Git half of the operation completed. Preserve evidence before a destructive
reset; it need not be a full development backup.

Separate implementation defects from unsupported behaviour, fixture errors
and pre-existing data anomalies. Known limits still need an observable result;
they must not become blanket exemptions for lost content or silent fallbacks.
In particular, existing blocked associations must be explained before the
backfill portion can pass, even if new synthetic projects work correctly.

After a fix, record/deploy the new commit, repeat the failing case and the
related cases, then run the normal core/Git regression checks. Do not run
server-local PHPUnit maintenance scripts over the persistent remote data
simply because their files are present; use an isolated test context or the
remote HTTP/Git driver. Reset or delete fixtures only when needed to make later
tests independent. Whole-environment reset remains available on this testbed.

## 9. Completion and deliverables

The first working path must pass before deeper destructive tests start.
Complete every applicable case in the matrices, including the helper cases or
an explicit record of their unresolved capability requirements. A campaign
with a blocked required case is incomplete, even when all executed cases pass.

Acceptance requires:

1. No silent storage redirection, lost recorded bytes, partial association
   backfill, overwritten concurrent push or access-control bypass.
2. Exact recursive checkout of selected and historical Git versions while
   their stores and owning projects remain available, with stable paths and
   appropriate child access checks. Deliberate destructive cases must expose
   unavailable versions rather than silently substitute another selection.
3. Correct separation between list reconciliation, explicit pin refresh,
   approval and release; unrelated document/manual content is preserved.
4. Understandable pending/conflict states and successful retry/recovery after
   controlled failures, without changing host configuration.
5. Existing legacy warnings have evidence and a supported resolution or a
   clearly demonstrated refusal; no mappings are guessed to clear the report.
6. No unexpected new PHP diagnostics during successful cases, no credentials
   in committed files/evidence, and no requests or writes to live.

Deliver a case-by-case report with counts, tested commits, defects, blocked
cases and the explicit archive/LFS/owner-deletion limitations. Include the
fixture generator/driver, any dev-only helper, private evidence manifest and
the final browser demonstration. Disable active failpoints and revoke temporary
API tokens when finished; leave useful demonstration data for the owner.

Deployment to live is a separate decision after the campaign. This plan does
not authorise a live deployment.
