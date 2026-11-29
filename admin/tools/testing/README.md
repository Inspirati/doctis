# Repository campaign support

This directory supports the remote campaign in
[the test plan](../../../doc/git/PROJECT_REPOSITORY_TEST_PLAN.md). The driver
currently implements the initial read-only preflight and reusable UI/Git
operations. It does **not** yet automate the entire 83-case matrix. Case results
must describe the operations actually performed, including manual checks.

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
hash checks. Local rehearsals use an internal localhost-only mode and write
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
write/ref-update failures, maintenance commits, retention-ref removal and
fixture-store garbage collection. Additional corruption/restore controls in the
plan remain to be implemented and verified before their cases can run.

Before deploying this helper, run `RepositoryTestingTest` and the core suite
against a disposable database with separate Git/LFS roots and email disabled.
Do not run that suite over remote application data. The first local rehearsal
passed 569 core tests / 2,199 assertions (one existing skip), four HTTP access
guards, and the first working path through browser forms and the Git gateway.
