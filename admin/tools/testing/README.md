# Repository campaign support

This directory supports the remote campaign in
[the test plan](../../../doc/git/PROJECT_REPOSITORY_TEST_PLAN.md). The driver
contains separate phases for preflight, baseline, the first working path,
association, composition, versioning, security, failures, integration, recovery
and scale/browser checks. The 83-case matrix includes independent human
acceptance, which automation cannot supply. Results describe actual operations
and retain failed/blocked attempts when a case is repeated.

Keep credentials, manifests, database dumps, client clones and raw responses
outside Git. `admin/tools/data-scripts/` is an ignored private workspace. The
driver expects an existing `results.json` there, keyed by the plan's case IDs.
Credentials are read from a protected environment-format file containing
`DOCTIS_TEST_USER` and `DOCTIS_TEST_PASSWORD`. Never put credentials in a URL.

Example preflight, using placeholder values:

```sh
python3 admin/tools/testing/repository_campaign.py \
  --base-url https://dev.example.com/doctis/ \
  --allow-host dev.example.com \
  --credentials /private/path/test-account.env \
  --evidence admin/tools/data-scripts/repository-campaign \
  preflight
```

HTTP redirects are checked before following them. Git uses process-local
configuration, origin-scoped authentication, disabled redirects and an unusable
proxy for other origins. Recursive initialisation validates each recorded
module URL before fetching it. Ordinary Git transfers skip LFS smudging; the
separate LFS tests still require explicit endpoint/action validation and payload
hash checks. LFS batch action URLs are validated before transfer. Local
rehearsals use an internal localhost-only mode and write
their reports into their private evidence directory, without updating remote
case results.

The bounded PHP helper at `manage_repository_test_page.php` returns 404 unless
`repository_testing_enabled` is explicitly enabled. It then requires a
reauthenticated global administrator and CSRF-protected POSTs. Runs expire after
24 hours. Mutation operations require registered synthetic fixture projects;
read-only diagnostics can inspect existing associations. One-shot fault points
also require the run header and matching administrator, expire after 60 seconds,
and limit delays to 15 seconds. Ordinary requests without the header do not
activate these points. Disable the setting and expire the run after testing.

Named operations currently cover snapshots, association evidence, synthetic
users/memberships, legacy association fixtures, transaction rollback, bounded
write/ref-update failures, maintenance commits, retention-ref removal,
fixture-store garbage collection, missing commit/path evidence, bounded LFS
corruption/repair and malformed `.gitmodules` fixtures. Database and Git/LFS
backup/restore use the existing supported administrator pages rather than
arbitrary helper SQL or shell commands.

Before deploying this helper, run `RepositoryTestingTest` and the core suite
against a disposable database with separate Git/LFS roots and email disabled.
Do not run that suite over remote application data. The first local rehearsal
passed the core suite, four HTTP access guards, and the first working path
through browser forms and the Git gateway. The final helper/core regression
passed 573 tests / 2,235 assertions, with one existing skip. See the
[results report](../../../doc/git/PROJECT_REPOSITORY_TEST_RESULTS.md) for remote
outcomes and remaining acceptance requirements.

Phases resume by discovering existing fixture names and skipping passed cases.
Use `--only-case CASE-ID` to select a case within its phase, and
`--repeat-case CASE-ID` when deliberately repeating a passed case. Keep
dependent fixtures coherent before continuing: a failed preparation step does
not prove an application defect. `recovery` rebuilds and restores the dedicated
test database, replaces its Git/LFS data, and includes a separate forced-removal
negative fixture. `scale` creates approximately 100 additional projects and 20
stores. Never target an operational installation with these phases.
