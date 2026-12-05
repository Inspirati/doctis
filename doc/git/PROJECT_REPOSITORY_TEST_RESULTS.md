# Project repository association and submodule test results

Updated: 6 December 2026. Status: Follow-up corrected SOAP discovery; UI finding and acceptance prerequisites remain open.

Campaign: [test plan](PROJECT_REPOSITORY_TEST_PLAN.md). Expected starting application commit: `1e629bda6`; verified remotely.

Actual remote development results are recorded below. Private manifests,
account details, deployment URLs, runtime IDs and raw traces stay outside Git.

## Progress

Blocked: **2**, Fail: **1**, Pass: **80**.

Campaign acceptance remains incomplete while failed or required blocked cases
remain. Execution results below distinguish the UI finding, independent operator
acceptance and documented storage/LFS boundaries.

Campaign support deployed at `d82b23fa7d525745d4720ad07c7732797eeb1a55`; application PHP 8.2.35 / git version 2.47.3.

## Promotion decision — 6 December 2026

The owner authorised live deployment after review of these results, deferring
the minor layout finding (UX-04/UI-01) and independent operator acceptance
(UX-05). These cases retain their recorded Fail and Blocked outcomes; the
decision does not turn them into passes. Promotion requires green CI at the
selected commit, a development smoke check, verified live backups and schema
comparison, followed by live validation.

## Follow-up correction — 6 December 2026

INT-07 previously treated HTTP 200 from the SOAP discovery URL as successful
WSDL discovery. A subsequent read-only inspection of both remote instances
found the body `PHP SOAP extension is not enabled.`; it was not WSDL. The
previous Pass was unsupported and is corrected to Blocked. REST token-based
identity, project and issue reads succeeded on both instances. No issue was
created during this follow-up. The discovery check now validates response
contents and records the missing runtime extension as a prerequisite failure.
The earlier promotion decision preceded this finding; SOAP was not established
as operational by that campaign.

The current error-log viewer reads only the configured PHP error-log file,
up to its last 2 MiB and 2,000 entries. Both selected files currently fit those
limits, but the development file's last-written date predates the campaign.
An unchanged selected file is not evidence that all PHP/FPM, container, proxy
or application-debug logs are complete or accessible. Log destination and
writability need a separate diagnostic before making that claim.

## Measured performance

Times are end-to-end seconds over the remote connection, with 20 samples per
operation/workload, sample medians and nearest-rank p95 values. Fixture creation
and transfers are excluded. Background projects/stores include the earlier
campaign cases.

| Generated projects/stores | Total projects/stores | Preview median / p95 | Retry median / p95 |
| --- | --- | --- | --- |
| 10/5 | 98/51 | 3.451 / 3.791 | 12.140 / 12.994 |
| 100/20 | 188/66 | 5.775 / 6.417 | 21.388 / 23.237 |

The plan's provisional p95 investigation thresholds are preview 5/15 seconds
and Retry 30/60 seconds for the smaller/larger workloads. Git process counts
are unavailable through HTTP; complete ref/audit snapshots detect unwanted
no-change growth. These measurements do not establish a production capacity limit.

Concurrent browse/download timings below cover one request pair per reader,
while separate sessions push, upload and preview. The small sample counts
make these a correctness/load smoke test rather than a capacity benchmark.

| Readers | Samples | Read pair median / p95 (seconds) |
| --- | --- | --- |
| 1 | 1 | 0.589 / 0.589 |
| 5 | 5 | 0.617 / 0.682 |
| 10 | 10 | 0.660 / 0.787 |

Browser checks: Firefox 140.5.0, Chromium 156.0.8078.114 on Linux at widths
1600, 1024 and 640 pixels. Table scrolling, visible controls and keyboard
Tab navigation were exercised in both. UI-01 below records the inherited
narrow-screen overflow. Hindi visual inspection used a temporary client font
because the minimal VM lacked Devanagari glyphs; no server or OS font setting
was changed. Private screenshots include the client-font gap and the legible
Hindi rendering.

## Supplemental local verification

These checks used PHP 8.4, a disposable database, separate temporary Git/LFS
roots and disabled email. They do not establish remote Docker/PHP behaviour
and do not count as passes in the remote case matrix.

| Check | Result |
| --- | --- |
| Core suite, including bounded-helper cases | 573 tests / 2235 assertions; one existing skip |
| First working path | Passed project/store creation, child gateway push, first parent composition, recursive checkout, parent upload/download, pinned retry, explicit refresh, old-baseline checkout and no-change idempotence |
| Helper HTTP guards | Four passed: anonymous denial, missing CSRF rejection, mutation outside the fixture refused, developer denied |
| Driver origin guards | Passed restricted-origin recursive checkout and URL/redirect rejection; mock foreign redirects were rejected before any follow-up request |

Harness errors were corrected and affected cases repeated. Prior attempts remain
in private evidence; a final pass describes the corrected execution.

Private evidence includes the core logs, synthetic manifest, Git clones and
`local-verification-final.json` (earlier rehearsal results are retained). Local
evidence remains separate from the remote cases.

Temporary PHP server stopped; only the disposable regression database/account was removed; temporary working-copy configuration/bootstrap and 23 vendor links were removed. The operational VM installation was not changed. Regression logs and remote evidence remain private.

## Defects and limitations

- Repository behaviour passed the executed functional cases. Corrected harness attempts (including unsupported archive metadata and a stale load-test checkout) remain in private evidence; affected cases were repeated.
- UI-01 (minor, UX-04): at 640px, the inherited theme grid can make a short page 647px wide. Content padding is 8px but Bootstrap row margins are 15px. Controls/status remain usable and the wide table scrolls internally. Both browsers were checked; align small-screen padding/grid margins in a separate layout fix, then repeat UX-04. This test campaign did not change application CSS.
- LFS integrity and retention remain limited: association checks reject missing/truncated payloads but accept same-size corruption. Doctis downloads do not verify payload hashes; the real Git LFS client rejected all injected corruption. Git retention refs do not ensure controlled LFS release content.
- Two pre-existing projects have historical evidence split across repositories. Neither store is a complete candidate. Safe refusal and preservation passed; their data was not guessed or silently remapped.
- Forced deletion intentionally breaks an old recursive checkout in a dedicated negative fixture. Ordinary deletion was refused; preservation does not protect against deliberate administrative destruction.
- Source ZIP remains single-level. A complete recursive release package was outside implementation scope; incomplete Git/LFS restore sets were rejected before Apply.
- UX-05 remains independent operator acceptance: another content developer must perform checkout, child edit/push and deliberate parent refresh without assistance. Automated browser/role checks do not satisfy this case. Browser tests used Linux; another client OS was not available.
- The exposed configured PHP log remained identical to baseline (277 lines). Outer container/proxy logs were not available through this interface.

## Final development state

Run expired; faults cleared; exact campaign tokens revoked; helper disabled and 404; normal pages healthy; mail off/queue empty.

Synthetic demonstration fixtures remain available. Their actual links and clone
commands are in the private `DEMONSTRATION.md`; use a fresh personal API token.
The forced-deletion negative fixture is intentionally unusable and is excluded
from that demonstration. No live-server request or global service-configuration
change was part of this campaign.

## Case results

| Case | Status | Result and evidence |
| --- | --- | --- |
| PRE-01 | Pass | Verified deployed implementation baseline and same-origin development-only requests. |
| PRE-02 | Pass | PHP 8.2 runtime, administrator and four synthetic roles verified; Git/LFS clients present, notifications off and queue empty. Fresh-login route tested. |
| PRE-03 | Pass | All existing project, association, submodule-owner and store views rendered; complete diagnostic snapshots matched before/after. |
| PRE-04 | Pass | Both pre-existing warnings are split-history cases: current paths exist in one store, but older required commits are in another. No complete candidate exists. Explicit assignment was safely refused; existing content preserved. |
| PRE-05 | Pass | Captured all seven store previews and heads before applying the verified-ready association report; every changed head was diffed and limited to composition paths. Split-history projects remained unassigned. |
| ASS-01 | Pass | Metadata registration and project/clone-instruction views left the saved graph, audits and store inventory unchanged. |
| ASS-02 | Pass | First use saved the selected store plus one audit; two independent documents without an ancestor reused one newly created store. Downloaded bytes matched. |
| ASS-03 | Pass | Shared X moved from A to B, retained A storage, downloaded its recorded/history bytes, and accepted a separate Draft. Access through B uses the same registration/store. |
| ASS-04 | Pass | Nested and disabled used descendants retained A after their ancestor became top level; unused metadata remained unassigned. Disabled fixture was re-enabled after checks. |
| ASS-05 | Pass | Repeated paths selected their common store. Different-store parents showed a selector and refused upload until an explicit choice was confirmed. |
| ASS-06 | Pass | Existing pushed file and source subtree were registered through the normal forms without uploading bytes; file and archive content matched and both projects bound the source store. |
| ASS-07 | Pass | On Record, separate Draft and exact revision downloads survived another reparenting; approved refs did not change. |
| ASS-08 | Pass | Confirmed reassignment worked while unused; a used project with recorded and Draft history refused redirection without changing database or Git state. |
| ASS-09 | Pass | Changing an unused ancestor preserved its used descendant first; the ancestor selected B while descendant bytes stayed in A. |
| ASS-10 | Pass | A uniquely verifiable legacy fixture was backfilled once with one audit. A stale batch was refused atomically; repeated review after application made no further writes. |
| ASS-11 | Pass | Identical commit/path evidence in two independent stores remained ambiguous. A nonmatching selection was refused; confirmed selection of a matching store retrieved the original bytes. |
| ASS-12 | Pass | Missing commits, missing paths, distributed historical evidence and registered missing/truncated LFS payloads all refused unverifiable binding. Every controlled corruption was repaired. |
| SEC-01 | Pass | Viewer/reporter were denied repository browse/Git; developer/manager could read. Only manager could open project management. Tests used four real synthetic logins and independent tokens. |
| SEC-02 | Pass | Sharing-project and non-administrator owner submissions could not relax the underlying store policy; the manager UI did not expose the policy selector. |
| SEC-03 | Pass | All four ordinary roles were denied global association/store/test administration; unauthenticated management requests were denied or directed to login. |
| SEC-04 | Pass | Missing-token POSTs to create/assignment handling, composition and backfill were refused. Complete snapshots matched before/after; expired-session behavior is tracked separately in FAIL-11. |
| SEC-05 | Pass | A saved assignment confirmation was refused after another selection, and an old composition preview was refused after topology changed. Newer state was preserved atomically. |
| SEC-06 | Pass | Parent-only membership allowed parent clone but refused the private child; granting child membership repaired recursive checkout. Revoking that synthetic account token stopped authenticated transfers. |
| SEC-07 | Pass | An informational licence was assigned to one of two otherwise equal developer-level accounts and to the document. Licensed and unlicensed users retained identical browser/Git/download access. Temporary global role change was restored. |
| SEC-08 | Pass | Spaces, Hindi and shell-metacharacter filenames were pushed/downloaded with exact bytes. Traversal, absolute and control-character inputs were refused without changing Git state. |
| MOD-01 | Pass | Normal hierarchy link produced one committed configuration/gitlink pair with the exact child SHA and relative credential-free URL. |
| MOD-02 | Pass | Ordinary clone plus validated recursive initialisation and a fresh recursive checkout produced matching commits and bytes over HTTPS. |
| MOD-03 | Pass | The earlier remote first working path started with empty materialised stores, generated the parent first commit on child push, then successfully uploaded/downloaded a parent document. |
| MOD-04 | Pass | Root → child → grandchild recursively cloned using only generated relative gateway URLs; each checkout matched its recorded gitlink. |
| MOD-05 | Pass | Two shared-store descendant levels produced neither self-gitlinks nor duplicate repositories. |
| MOD-06 | Pass | Duplicate contributions collapsed to one module; it survived the first unlink and disappeared only after the last, then was regenerated when relinked. |
| MOD-07 | Pass | Two independent parents referenced the same store. Refreshing the first advanced only its pin; the second kept its original selection. |
| MOD-08 | Pass | Shared-store checkout and UI identify the underlying store; the submodule help states whole-repository scope. Final human usability assessment remains in UX cases. |
| MOD-09 | Pass | Empty child accepted its first Smart HTTP push; its uncreated parent stayed unassigned until explicitly materialised, then composed the exact first child commit. |
| MOD-10 | Pass | A bounded server-side maintenance commit appeared as the latest tip on Retry while the chosen pin stayed fixed; explicit Refresh selected it. Empty-to-usable handling was exercised in MOD-09. |
| MOD-11 | Pass | Owner-project rename kept the saved ID/path/SHA stable. A credential-free renamed cosmetic Git URL resolved the same immutable repository ID. |
| MOD-12 | Pass | A manually authored module and leading comment survived managed removal, regeneration and refresh byte-for-byte; its independent gitlink retained its original SHA. |
| MOD-13 | Pass | Eight deliberate conflicts were refused: file/directory overlaps, reserved section name, duplicate key/path, altered managed path, missing gitlink and non-regular configuration. Each kept the pushed parent tip; source fixture restored after every variant. |
| MOD-14 | Pass | A project DAG deliberately collapsed into a repository cycle. The relationship stayed visible, Git composition reported the cycle, and unlinking the contribution restored both previews. |
| VER-01 | Pass | Child push and browser upload advanced the child head without changing the existing parent selection; Retry kept it fixed. |
| VER-02 | Pass | Previewed child SHA became the matching gitlink on explicit Refresh; commit attribution was captured for the initiating account. |
| VER-03 | Pass | A 15-second ref-update barrier overlapped a real child push with Refresh. The parent committed the reviewed SHA, not the newer undisplayed tip; timings and barrier hit recorded. |
| VER-04 | Pass | Advanced the grandchild, refreshed child then root, and recovered both the new recursive bytes and the original three-level baseline in separate fresh clones. |
| VER-05 | Pass | Refreshing root without refreshing the child retained the child commit's older grandchild selection even though the grandchild branch had advanced. |
| VER-06 | Pass | A detached child checkout was switched to a working branch, edited/pushed, fast-forwarded to default and deliberately refreshed. A second recursive clone reproduced the edit. Independent operator acceptance remains UX-05. |
| VER-07 | Pass | A parent tag survived hierarchy changes; a clean checkout of that tag recovered its recorded recursive composition. This Git tag is distinct from document approval. |
| VER-08 | Pass | Primary, Draft and history snapshots plus all approved refs matched across reconciliation/refresh. No approval or document release was created by these Git operations; approval-action separation is checked through document workflow evidence.; A later real approval action was also compared through REST: no extra release/document appeared. |
| VER-09 | Pass | Composed parent accepted initial upload and a separate Draft, retained On Record until confirmed promotion, preserved history and modules, and existing-file/tree registration coverage passed in ASS-06. |
| VER-10 | Pass | Three no-change Retry/Refresh pairs left complete graph/audit/ref snapshots and document versions/history unchanged. |
| FAIL-01 | Pass | Administrator and developer uploads overlapped at a recorded first-use barrier. One binding/audit was saved and both documents downloaded exact bytes. |
| FAIL-02 | Pass | A first upload paused after binding while an independent session added another parent. The hierarchy action waited consistently; unlinking the old parent retained the completed write/store. |
| FAIL-03 | Pass | A real parent Git push overlapped the publisher ref-update barrier. CAS reported conflict, preserved the winning file, and Retry/Refresh recovered from the new parent tip. |
| FAIL-04 | Pass | Independent sessions submitted concurrent reconciliations; both completed with a valid composition and unchanged pins. No malformed tree or duplicate section appeared. |
| FAIL-05 | Pass | Child push and unlink overlapped a delayed reviewed Refresh in three independent sessions. Final topology was unlinked and the original recursive baseline still recovered its original bytes; timings/barrier recorded. |
| FAIL-06 | Pass | Injected before_store failure reached the intended boundary. The binding survived; reparenting did not redirect retry, which produced a readable registration in the original store. |
| FAIL-07 | Pass | Injected after_store failure reached the intended boundary. The binding survived; reparenting did not redirect retry, which produced a readable registration in the original store. |
| FAIL-08 | Pass | Failure in the second backfill audit rolled back the whole batch and audits; a fresh review/retry saved both verified associations. |
| FAIL-09 | Pass | Outer transaction rollback left graph, audits and refs unchanged; committed relationship remained visible and a later Retry processed it safely. |
| FAIL-10 | Pass | One-shot ref-publication failure preserved the saved hierarchy and prior child bytes. Retry repaired the pending composition without host permission/configuration changes. |
| FAIL-11 | Pass | Client disconnected during the after-Git barrier. After reconnect, completed server work was verified instead of blindly re-uploaded; only absent registration requires resubmission. One primary, no duplicate Draft and no extra Git commit remained. Consumed CSRF and logged-out session requests were refused. |
| FAIL-12 | Pass | Recorded 15-second lock-holder cases forced independent requests to wait, then complete. A subsequent unrelated project upload/download succeeded without abandoned locks; timeout limit was not changed. |
| INT-01 | Pass | Doctis download and a real git-lfs fetch returned identical SHA-256-verified bytes before/after reparenting and refresh, rather than pointer text. |
| INT-02 | Pass | Generated relative child URL and renamed cosmetic gateway alias both served authenticated Git/LFS data; module configuration contained no credentials. |
| INT-03 | Pass | Missing/truncated/same-size-corrupt payloads were tested and repaired. Association verification rejects absence/size mismatch but accepts same-size corruption; Doctis download does not verify payload hashes. Real Git LFS rejected all three faults. This is a documented integrity boundary, not ensured release retention. |
| INT-04 | Pass | Repository browser and direct route refused treating a gitlink as a downloadable/registrable blob. Visual presentation is retained for browser evaluation. |
| INT-05 | Pass | Current source ZIP retained the parent tree/configuration and normal files while excluding recursive child payloads; it was not presented as a complete recursive release package. |
| INT-06 | Pass | A dedicated fixture site published approved controlled Markdown to HTML and PDF, before/after hierarchy and composition changes. Exact source bytes and page/PDF URLs remained stable; approval created no separate release record. |
| INT-07 | Blocked | Corrected on 6 December: REST reads work, but the SOAP URL returns HTTP 200 with `PHP SOAP extension is not enabled.`, not WSDL. The original discovery assertion was insufficient. SOAP transport verification awaits the runtime extension. Source inspection found no existing-file/tree registration operation; no direct SQL substitute was used. |
| INT-08 | Pass | Relevant schema definitions remained unchanged. Established pre-existing bindings survived; only deliberately verified legacy backfill changed an original mapping. No host configuration or licensing gate was introduced. |
| REC-01 | Pass | Real client update/delete of protected Doctis refs was refused while an ordinary branch push succeeded; retained child refs were visible. |
| REC-02 | Pass | Rewrote the child default branch to unrelated history, expired server reflogs and pruned the actual fixture store. A fresh recursive clone still recovered the old parent-retained bytes. |
| REC-03 | Pass | Removed a real fixture retention ref, repaired it with Retry without a parent commit, then unlinked/relinked/refreshed and verified retention of both old/new child selections. |
| REC-04 | Pass | Normal API removal refused the retained child. Explicit forced removal of this dedicated negative fixture made the old recursive checkout fail visibly; no latest-version substitution occurred. This fixture is intentionally destructive and separate from the demonstration. |
| REC-05 | Pass | Exported development database and Git/LFS test archives, validated them, rebuilt via the supported UI, reloaded through the installer administrator, restored Git/LFS and re-authenticated. Graph/audits/refs/policies/heads/schema matched; registered LFS hash and old/current recursive checkouts passed. No live access or host configuration change. |
| REC-06 | Pass | Derived two incomplete inputs from the verified backup: the selected fixture parent without its child store, and a missing LFS payload. Supported restore inspection refused both before Apply and identified the missing dependency; installed state remained unchanged. Other stores were carried only to keep the whole-database validator meaningful. |
| REC-07 | Pass | Reloaded a real data-only association snapshot through Load Data as an older fixture lacking three mappings/audits, with matching Git data retained. Backfill restored the unique match, refused copied/missing evidence, and deliberate selection/repair restored readable registrations. Unrelated associations were preserved transactionally. |
| REC-08 | Pass | After restore, a newly generated independent family discovered new runtime IDs/URLs and reproduced initial pinning, explicit refresh and both byte versions without relying on prior fixture IDs or orphaned stores. |
| UX-01 | Pass | Generated 10/5 then 100/20 project/store fixtures with populated Git trees, a depth-20 spine, wide branches, shared stores and repeated DAG paths. Each workload has 20 preview/Retry pairs, median/p95 timings, creation time and actual background totals in private evidence; no duplicate refs/audits or timeouts occurred. Git process counts are not exposed by HTTP.; Final independent graph inspection confirmed exactly 100 scale projects and maximum depth 20. |
| UX-02 | Pass | Client concurrency 1, 5 and 10 browsed/downloaded while real pushes, Draft uploads and previews used independent sessions on the same fixture. Recorded bytes stayed stable and requests completed without abandoned locks; timings captured separately from fixture creation.; Each load level encountered one ordinary non-fast-forward race; fetch/rebase/retry preserved both Draft bytes and the Git writer edit. The configured PHP log remained identical to baseline. |
| UX-03 | Pass | Owned/shared/prospective panels rendered in English/Hindi without missing strings. Retry/Refresh labels, assignment confirmation, pending-child guidance and a deliberately faulted/repaired conflict had specific Hindi text. Original language preference restored.; Supplemental Firefox visual review confirmed legible Devanagari after supplying a temporary font to the isolated browser page. Original preference restored and helper remained disabled; no server or OS font change. |
| UX-04 | Fail | Firefox and temporarily extracted Chromium exercised widths 1600/1024/640, contained long tables and keyboard Tab from Retry to Refresh. Private screenshots/capabilities captured; portable packages/profile settings did not change global browser or Linux configuration.; Inherited narrow-screen grid overflow: Firefox 640px: document width 647px; Chromium 640px: document width 647px. Actions/status remain visible. The theme uses 8px content padding with 15px grid margins; no application styling was changed during this test campaign.; Execution stopped; private trace contains the failing step.; Representative Firefox/Chromium screenshots were inspected. Controls, statuses and internal table scrolling remained usable; the 7px inherited document overflow remains a failed UI criterion. |
| UX-05 | Blocked | Execution stopped; private trace contains the failing step.; Requires an independent content developer to perform the documented checkout/edit/push/refresh task without assistance, plus another client OS where available. Automated role/browser tests cannot provide that human result. |
| UX-06 | Pass | Left a documented browser demonstration with shared-storage reparenting, three repository levels, old/new baselines, a registered LFS object and a repaired conflict. Existing administrator and synthetic tester access retained; real links/clone instructions are in the private demonstration guide. |
