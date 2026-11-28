<?php
/**
 * Doctis git mapping-layer integration test (C1 model).
 *
 * Bootstraps the full MantisBT/Doctis core and exercises the repository
 * entity, project→repository resolution, path-as-data storage, the
 * register-by-reference primitive, collision enforcement, dangling-path
 * detection, repository adoption, and rename relocation.
 *
 * Complements admin/test-git-php.php (pure git mechanics, no core).
 * Creates its own projects/documents/repositories and tears everything
 * down.  Run on the server (the native development VM) as www-data:
 *
 *   sudo -u www-data php /var/www/html/doctis/admin/test-git-doctis.php
 */

$t_mantis_dir = dirname( __DIR__ ) . '/';
require_once( $t_mantis_dir . 'core.php' );
require_api( 'authentication_api.php' );
require_api( 'category_api.php' );
require_api( 'config_api.php' );
require_api( 'dwg_api.php' );
require_api( 'dwg_publish_api.php' );
require_api( 'file_dwg_api.php' );
require_api( 'git_store_api.php' );
require_api( 'project_api.php' );
require_api( 'project_hierarchy_api.php' );
require_api( 'repository_api.php' );

use Mantis\Exceptions\ClientException;

auth_attempt_script_login( 'administrator' );

$g_pass = 0;
$g_fail = 0;

function ok( string $p_label ): void {
	global $g_pass;
	$g_pass++;
	echo "  $p_label ... OK\n";
}

function fail( string $p_label, string $p_detail = '' ): void {
	global $g_fail;
	$g_fail++;
	echo "  $p_label ... FAILED" . ( $p_detail !== '' ? ": $p_detail" : '' ) . "\n";
}

function check( bool $p_cond, string $p_label, string $p_detail = '' ): void {
	$p_cond ? ok( $p_label ) : fail( $p_label, $p_detail );
}

function bare_git( string $p_bare, string $p_args ): string {
	return trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $p_bare ) . ' ' . $p_args . ' 2>/dev/null'
	) );
}

/** Insert a minimal {documents} + {dwg} pair and return the dwg id. */
function make_dwg( int $p_project_id, int $p_category_id, string $p_summary ): int {
	db_param_push();
	db_query( 'INSERT INTO {documents} ( title ) VALUES ( ' . db_param() . ' )', array( $p_summary ) );
	$t_document_id = db_insert_id( db_get_table( 'documents' ) );
	db_param_push();
	db_query(
		'INSERT INTO {dwg_text} ( description, steps_to_reproduce, additional_information )'
		. ' VALUES ( ' . db_param() . ', ' . db_param() . ', ' . db_param() . ' )',
		array( '', '', '' )
	);
	$t_text_id = db_insert_id( db_get_table( 'dwg_text' ) );
	db_param_push();
	db_query(
		'INSERT INTO {dwg} ( project_id, creator_id, category_id, document_id, dwg_text_id, summary )
		 VALUES ( ' . db_param() . ', 1, ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ' )',
		array( $p_project_id, $p_category_id, $t_document_id, $t_text_id, $p_summary )
	);
	return db_insert_id( db_get_table( 'dwg' ) );
}

function write_tmp( string $p_content ): string {
	$t_tmp = tempnam( sys_get_temp_dir(), 'dwgtest' );
	file_put_contents( $t_tmp, $p_content );
	return $t_tmp;
}

# State recorded for teardown.
$t_cleanup = array(
	'projects'     => array(),
	'dwg_ids'      => array(),
	'repo_ids'     => array(),
	'disk'         => array(),
	'tmp'          => array(),
	'category_ids' => array(),
);

$t_storage_root  = config_get_global( 'git_storage_root' );
$t_worktree_root = config_get_global( 'git_worktree_root' );
if( is_blank( $t_storage_root ) || !is_dir( $t_storage_root ) ) {
	echo "SKIP: git_storage_root is not configured/present.\n";
	exit( 1 );
}

echo "── Doctis git mapping-layer test ────────────────────────────────────────\n";

try {

# ── Step 1: path sanitizer ──────────────────────────────────────────────────
echo "Step 1: path sanitizer\n";
check( file_dwg_git_path_sanitize( 'a/b/c.md' ) === 'a/b/c.md', 'valid path accepted' );
check( file_dwg_git_path_sanitize( '/lead/slash.md' ) === 'lead/slash.md', 'leading slash stripped' );
check( file_dwg_git_path_sanitize( './dot/rel.md' ) === 'dot/rel.md', 'leading ./ stripped' );
check( file_dwg_git_path_sanitize( 'a//b.md' ) === 'a/b.md', 'duplicate slashes collapsed' );
check( file_dwg_git_path_sanitize( 'a/../b.md' ) === false, 'traversal rejected' );
check( file_dwg_git_path_sanitize( '' ) === false, 'empty rejected' );
check( file_dwg_git_path_sanitize( 'dir/' ) === false, 'trailing slash rejected' );
check( file_dwg_git_path_sanitize( "bad\x01.md" ) === false, 'control chars rejected' );
check( file_dwg_git_path_sanitize( 'back\\slash.md' ) === 'back/slash.md', 'backslash normalised' );

# ── Step 2: projects and resolution ─────────────────────────────────────────
echo "Step 2: repository entity and project resolution\n";
$t_parent = project_create( 'GitTest Parent ' . getmypid(), 'test', 10 );
$t_child  = project_create( 'GitTest Child ' . getmypid(), 'test', 10 );
$t_cleanup['projects'][] = $t_parent;
$t_cleanup['projects'][] = $t_child;
project_hierarchy_add( $t_child, $t_parent );

check( repository_id_for_project( $t_parent ) === 0, 'no repository before first need' );

# Creation resolves at the top of the tree even when triggered from the child.
$t_repo_id = repository_id_for_project_or_create( $t_child );
$t_cleanup['repo_ids'][] = $t_repo_id;
check( $t_repo_id > 0, 'repository created on demand' );
$t_repo_row = repository_get_row( $t_repo_id );
check( $t_repo_row !== false && (int)$t_repo_row['owner_project_id'] === $t_parent,
	'repository owned by top-level project', 'owner=' . ( $t_repo_row['owner_project_id'] ?? '?' ) );
check( preg_match( '/^[a-z0-9\-]+-r' . $t_repo_id . '$/', repository_basename( $t_repo_id ) ) === 1,
	'basename is <slug>-r<id>', repository_basename( $t_repo_id ) );
check( repository_id_for_project( $t_parent ) === $t_repo_id, 'parent resolves to repository' );
check( repository_id_for_project( $t_child ) === $t_repo_id, 'child saves its first-use repository association' );

# ── Step 3: on-disk materialisation ─────────────────────────────────────────
echo "Step 3: on-disk materialisation\n";
$t_paths = repository_ensure_on_disk( $t_repo_id );
$t_bare  = $t_paths['bare'];
$t_cleanup['disk'][] = $t_paths['bare'];
$t_cleanup['disk'][] = $t_paths['worktree'];
check( is_dir( $t_bare ), 'bare repository exists', $t_bare );
check( is_dir( $t_paths['worktree'] ), 'server worktree exists' );
check( is_file( $t_bare . '/hooks/pre-receive' ), 'pre-receive hook installed' );
check( bare_git( $t_bare, 'config http.receivepack' ) === 'true', 'http.receivepack enabled' );

# Sub-project with its own explicit repository wins over inheritance.
$t_own_repo = repository_create( 'GitTest Own ' . getmypid(), $t_child );
$t_cleanup['repo_ids'][] = $t_own_repo;
check( repository_id_for_project( $t_child ) === $t_own_repo, 'explicit link overrides inheritance' );
db_param_push();
db_query( 'DELETE FROM {project_repository} WHERE project_id=' . db_param(), array( $t_child ) );
repository_association_clear_cache();
check( repository_id_for_project( $t_child ) === $t_repo_id, 'an unused project without an association can resolve prospectively' );

# ── Step 4: upload → register (default template) ────────────────────────────
echo "Step 4: primary upload with default {dwg_id}/{filename} template\n";
$t_dwg1 = make_dwg( $t_parent, 1, 'GitTest doc 1' );
$t_dwg2 = make_dwg( $t_child, 1, 'GitTest doc 2 (child project)' );
$t_cleanup['dwg_ids'][] = $t_dwg1;
$t_cleanup['dwg_ids'][] = $t_dwg2;

# Regression: dwg_move() must use the document attachment API. Calling the
# issue attachment API raises ERROR_BUG_NOT_FOUND when no issue shares the ID.
dwg_move( $t_dwg2, $t_parent );
check( (int)dwg_get_field( $t_dwg2, 'project_id' ) === $t_parent,
	'document moves between projects without issue lookup' );

$t_tmp = write_tmp( "content v1\n" );
file_dwg_primary_add( $t_dwg1, 1, $t_tmp, 'spec.md', 11, 'text/markdown', 'initial' );
$t_row = file_dwg_primary_get( $t_dwg1 );
check( $t_row !== null, 'primary row created' );
check( $t_row['git_path'] === $t_dwg1 . '/spec.md', 'git_path from default template', $t_row['git_path'] );
check( preg_match( '/^[0-9a-f]{40}$/', $t_row['git_sha'] ) === 1, 'git_sha recorded' );
check( bare_git( $t_bare, 'cat-file -e HEAD:' . escapeshellarg( $t_row['git_path'] ) . '; echo $?' ) === '0'
	|| bare_git( $t_bare, 'ls-tree --name-only HEAD ' . escapeshellarg( $t_row['git_path'] ) ) === $t_row['git_path'],
	'file present at HEAD' );
check( bare_git( $t_bare, 'for-each-ref refs/doctis/approved/' . $t_dwg1 ) !== '', 'approved ref pinned' );

$t_content = file_dwg_primary_get_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "content v1\n", 'retrieve round-trip' );
$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && !$t_head['has_draft'], 'initial registration has no Draft' );

# ── Step 5: replace with SAME filename (regression: file must stay at HEAD) ─
echo "Step 5: replace with same filename\n";
$t_tmp = write_tmp( "content v2\n" );
file_dwg_primary_add( $t_dwg1, 1, $t_tmp, 'spec.md', 11, 'text/markdown', 'revised' );
$t_row = file_dwg_primary_get( $t_dwg1 );
$t_draft = file_dwg_primary_draft_get( $t_dwg1 );
check( bare_git( $t_bare, 'ls-tree --name-only HEAD ' . escapeshellarg( $t_row['git_path'] ) ) === $t_row['git_path'],
	'file still present at HEAD after same-name replace' );
$t_content = file_dwg_primary_get_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "content v1\n", 'On Record content remains original' );
$t_content = file_dwg_primary_get_head_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "content v2\n", 'Draft serves new content' );
check( $t_draft !== null && $t_draft['filename'] === 'spec.md' && $t_draft['git_sha'] !== $t_row['git_sha'],
	'Draft metadata differs from On Record' );
$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && $t_head['has_draft'] && $t_head['sha'] === $t_draft['git_sha'],
	'panel revision is staged commit, not repository HEAD' );
db_param_push();
$t_revision_count = (int)db_result( db_query(
	'SELECT COUNT(*) FROM {dwg_history} WHERE dwg_id=' . db_param() . ' AND field_name=\'primary_document_draft\'',
	array( $t_dwg1 )
) );
check( $t_revision_count === 1, 'same-name replacement appears as Draft in document history' );

# ── Step 6: replace with NEW filename (sticky directory) ────────────────────
echo "Step 6: replace with new filename\n";
$t_tmp = write_tmp( "content v3\n" );
file_dwg_primary_add( $t_dwg1, 1, $t_tmp, 'spec-rev-b.md', 11, 'text/markdown', 'renamed' );
$t_row = file_dwg_primary_get( $t_dwg1 );
$t_draft = file_dwg_primary_draft_get( $t_dwg1 );
check( $t_row['git_path'] === $t_dwg1 . '/spec.md' && $t_row['filename'] === 'spec.md',
	'On Record keeps original path and filename' );
check( $t_draft['git_path'] === $t_dwg1 . '/spec-rev-b.md', 'Draft adopts new basename', $t_draft['git_path'] );
check( bare_git( $t_bare, 'ls-tree --name-only HEAD ' . escapeshellarg( $t_dwg1 . '/spec.md' ) ) === '',
	'old path removed from HEAD' );
check( bare_git( $t_bare, 'ls-tree --name-only HEAD ' . escapeshellarg( $t_draft['git_path'] ) ) === $t_draft['git_path'],
	'new path present at HEAD' );

check( $t_draft['git_sha'] === bare_git( $t_bare, 'rev-parse HEAD' ),
	'renamed replacement records final HEAD commit' );
$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && $t_head['has_draft'] && !$t_head['stale'] && $t_head['filename'] === 'spec-rev-b.md',
	'renamed Draft is document-specific and current' );
$t_content = file_dwg_primary_get_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "content v1\n", 'On Record still serves original content' );
$t_content = file_dwg_primary_get_head_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "content v3\n", 'renamed Draft serves new content' );
check( file_dwg_primary_get_head_content( $t_dwg1, str_repeat( '0', 40 ) ) === false,
	'Draft download rejects an outdated requested SHA' );
db_param_push();
$t_revision_count = (int)db_result( db_query(
	'SELECT COUNT(*) FROM {dwg_history} WHERE dwg_id=' . db_param() . ' AND field_name=\'primary_document_draft\'',
	array( $t_dwg1 )
) );
check( $t_revision_count === 2, 'renamed replacement appears as Draft in document history' );

# ── Step 7: register-by-reference ────────────────────────────────────────────
echo "Step 7: register-by-reference (no upload)\n";
# Commit a file into the shared repo outside the Doctis upload path.
$t_worktree = $t_paths['worktree'];
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' pull --quiet origin 2>&1' );
mkdir( $t_worktree . '/manual', 0775, true );
file_put_contents( $t_worktree . '/manual/adopted.md', "manually committed\n" );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' add manual/adopted.md 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' -c user.name=tester -c user.email=t@t commit -q -m "manual" 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' push -q origin HEAD 2>&1' );

$t_reg = file_dwg_primary_register( $t_dwg2, 1, 'manual/adopted.md', '', '', false );
check( preg_match( '/^[0-9a-f]{40}$/', $t_reg['git_sha'] ) === 1, 'HEAD sha registered' );
check( $t_reg['filename'] === 'adopted.md', 'filename derived from path' );
$t_row2 = file_dwg_primary_get( $t_dwg2 );
check( $t_row2 !== null && $t_row2['git_path'] === 'manual/adopted.md', 'row registered with native path' );
$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && $t_head['sha'] === $t_draft['git_sha'] && !$t_head['stale'],
	'unrelated Git commit does not change staged Draft' );
check( (int)$t_row2['filesize'] === strlen( "manually committed\n" ), 'filesize from git object', (string)$t_row2['filesize'] );
$t_content = file_dwg_primary_get_content( $t_dwg2 );
check( $t_content !== false && $t_content['content'] === "manually committed\n", 'registered content retrievable' );
db_param_push();
$t_reference = db_result( db_query(
	'SELECT d.reference FROM {documents} d INNER JOIN {dwg} w ON w.document_id=d.id'
		. ' WHERE w.id=' . db_param(), array( $t_dwg2 )
) );
check( $t_reference === $t_reg['git_sha'], 'registration records SHA without approval' );
check( bare_git( $t_bare, 'for-each-ref refs/doctis/approved/' . $t_dwg2 ) === '',
	'unapproved registration has no approved ref' );
file_dwg_primary_register( $t_dwg2, 1, 'manual/adopted.md' );
check( bare_git( $t_bare, 'for-each-ref refs/doctis/approved/' . $t_dwg2 ) !== '', 'registration pinned approved ref' );

try {
	file_dwg_primary_register( $t_dwg2, 1, 'does/not/exist.md' );
	fail( 'nonexistent path rejected' );
} catch( ClientException $e ) {
	ok( 'nonexistent path rejected' );
}

# ── Step 8: collision enforcement across projects sharing the repo ──────────
echo "Step 8: per-repository path collision\n";
try {
	file_dwg_primary_register( $t_dwg1, 1, 'manual/adopted.md' );
	fail( 'collision rejected (register)' );
} catch( ClientException $e ) {
	ok( 'collision rejected (register)' );
}
# dwg1's row must be intact after the rejected registration attempt.
$t_row = file_dwg_primary_get( $t_dwg1 );
check( $t_row !== null && $t_row['git_path'] === $t_dwg1 . '/spec.md', 'holder row untouched by rejected attempt' );

# ── Step 9: head info and dangling-path detection ────────────────────────────
echo "Step 9: HEAD info and dangling path\n";
$t_head = file_dwg_git_head_info( $t_dwg2 );
check( $t_head !== null && $t_head['filename'] === 'adopted.md', 'head_info sees registered path' );

# Externally remove dwg2's file (simulates a rename/delete pushed from outside).
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' rm -q manual/adopted.md 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' -c user.name=tester -c user.email=t@t commit -q -m "external rm" 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' push -q origin HEAD 2>&1' );
$t_head = file_dwg_git_head_info( $t_dwg2 );
check( $t_head !== null && $t_head['filename'] === null, 'dangling path detected (filename null)' );
check( $t_head !== null && $t_head['missing'] && !$t_head['has_draft'],
	'deleted path is not a promotable Draft' );
# The pinned on-record version must remain retrievable.
$t_content = file_dwg_primary_get_content( $t_dwg2 );
check( $t_content !== false && $t_content['content'] === "manually committed\n",
	'on-record version still retrievable after external delete' );

# ── Step 10: staged and external Draft promotion ────────────────────────────
echo "Step 10: document-specific Draft promotion\n";
# An external edit after an upload makes that staged Draft stale.
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' pull -q origin 2>&1' );
file_put_contents( $t_worktree . '/' . $t_dwg1 . '/spec-rev-b.md', "draft v4\n" );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' add ' . escapeshellarg( $t_dwg1 . '/spec-rev-b.md' ) . ' 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' -c user.name=tester -c user.email=t@t commit -q -m "draft" 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' push -q origin HEAD 2>&1' );

$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && $t_head['has_draft'] && $t_head['stale']
	&& $t_head['sha'] === $t_draft['git_sha'], 'later Git edit does not silently replace staged Draft' );
try {
	file_dwg_primary_sync_head( $t_dwg1, 1 );
	fail( 'stale Draft promotion rejected' );
} catch( ClientException $e ) {
	ok( 'stale Draft promotion rejected' );
}
$t_content = file_dwg_primary_get_head_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "content v3\n", 'staged Draft still downloads exact uploaded content' );

$t_tmp = write_tmp( "draft v5\n" );
file_dwg_primary_add( $t_dwg1, 1, $t_tmp, 'spec-rev-b.md', 9, 'text/markdown', 'restaged' );
$t_staged = file_dwg_primary_draft_get( $t_dwg1 );
$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && $t_head['has_draft'] && !$t_head['stale']
	&& $t_head['sha'] === $t_staged['git_sha'], 're-upload refreshes staged Draft' );
try {
	file_dwg_primary_sync_head( $t_dwg1, 1, str_repeat( '0', 40 ) );
	fail( 'outdated approval SHA rejected' );
} catch( ClientException $e ) {
	ok( 'outdated approval SHA rejected' );
}

$t_before = file_dwg_primary_get( $t_dwg1 );
file_dwg_primary_sync_head( $t_dwg1, 1, $t_staged['git_sha'] );
$t_after = file_dwg_primary_get( $t_dwg1 );
check( $t_after['git_sha'] === $t_staged['git_sha'] && $t_after['git_sha'] !== $t_before['git_sha'],
	'promotion records exact staged SHA' );
check( $t_after['git_path'] === $t_dwg1 . '/spec-rev-b.md' && $t_after['filename'] === 'spec-rev-b.md',
	'promotion adopts Draft path and filename' );
check( file_dwg_primary_draft_get( $t_dwg1 ) === null, 'Draft cleared after promotion' );
$t_content = file_dwg_primary_get_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "draft v5\n", 'promoted staged content served' );

# A direct Git edit at the registered path also creates a Draft for this
# document; promote the last commit affecting that path.
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' pull -q origin 2>&1' );
file_put_contents( $t_worktree . '/' . $t_dwg1 . '/spec-rev-b.md', "external v6\n" );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' add ' . escapeshellarg( $t_dwg1 . '/spec-rev-b.md' ) . ' 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' -c user.name=tester -c user.email=t@t commit -q -m "external edit" 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_worktree ) . ' push -q origin HEAD 2>&1' );
$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && $t_head['has_draft'] && !$t_head['stale']
	&& $t_head['sha'] === bare_git( $t_bare, 'rev-parse HEAD' ), 'direct Git edit detected for this path' );
file_dwg_primary_sync_head( $t_dwg1, 1, $t_head['sha'] );
$t_content = file_dwg_primary_get_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "external v6\n", 'promoted direct Git edit served' );

# ── Step 11: category path template ──────────────────────────────────────────
echo "Step 11: {category}/{filename} template\n";
$t_category_id = category_add( $t_parent, 'guidance' );
$t_cleanup['category_ids'][] = $t_category_id;
config_set( 'dwg_repo_path_template', '{category}/{filename}', ALL_USERS, $t_parent );
$t_dwg3 = make_dwg( $t_parent, $t_category_id, 'GitTest doc 3' );
$t_cleanup['dwg_ids'][] = $t_dwg3;
$t_tmp = write_tmp( "categorised\n" );
file_dwg_primary_add( $t_dwg3, 1, $t_tmp, 'policy.md', 12, 'text/markdown', '' );
$t_row3 = file_dwg_primary_get( $t_dwg3 );
check( $t_row3 !== null && $t_row3['git_path'] === 'guidance/policy.md', 'template path applied', $t_row3['git_path'] ?? 'null' );
$t_head = file_dwg_git_head_info( $t_dwg1 );
check( $t_head !== null && !$t_head['has_draft'] && $t_head['sha'] === file_dwg_primary_get( $t_dwg1 )['git_sha'],
	'unrelated document commit does not create Draft' );
try {
	file_dwg_primary_sync_head( $t_dwg1, 1 );
	fail( 'unchanged document promotion rejected' );
} catch( ClientException $e ) {
	ok( 'unchanged document promotion rejected' );
}

# A URL is metadata on the document, not a replacement for its Git reference.
check( dwg_link_url_is_valid( 'https://intranet.example/documents/3' ), 'HTTP document URL accepted' );
check( !dwg_link_url_is_valid( 'javascript:alert(1)' ), 'unsafe document URL rejected' );
$t_link_dwg = dwg_get( $t_dwg3, true );
$t_link_dwg->link_url = 'https://intranet.example/documents/3';
$t_link_dwg->update( false, true );
$t_link_dwg = dwg_get( $t_dwg3 );
db_param_push();
$t_doc_link = db_result( db_query( 'SELECT link_url FROM {documents} WHERE id=' . db_param(), array( $t_link_dwg->document_id ) ) );
check( $t_link_dwg->link_url === $t_doc_link && $t_doc_link === 'https://intranet.example/documents/3',
	'document URL saved in both metadata rows' );
$t_link_dwg->link_url = '';
$t_link_dwg->update( false, true );
db_param_push();
$t_doc_link = db_result( db_query( 'SELECT link_url FROM {documents} WHERE id=' . db_param(), array( $t_link_dwg->document_id ) ) );
check( dwg_get( $t_dwg3 )->link_url === '' && $t_doc_link === '', 'document URL can be cleared' );

# Same template, same category, same filename → collision at upload time.
$t_dwg4 = make_dwg( $t_parent, $t_category_id, 'GitTest doc 4' );
$t_cleanup['dwg_ids'][] = $t_dwg4;
$t_tmp = write_tmp( "collide\n" );
try {
	file_dwg_primary_add( $t_dwg4, 1, $t_tmp, 'policy.md', 8, 'text/markdown', '' );
	fail( 'upload collision rejected' );
} catch( ClientException $e ) {
	ok( 'upload collision rejected' );
	@unlink( $t_tmp );
}
config_delete( 'dwg_repo_path_template', ALL_USERS, $t_parent );

# ── Step 12: repository adoption ─────────────────────────────────────────────
echo "Step 12: repository adoption\n";
$t_src = sys_get_temp_dir() . '/gittest-src-' . getmypid();
$t_cleanup['tmp'][] = $t_src;
exec( 'git init -q -b main ' . escapeshellarg( $t_src ) . ' 2>&1' );
file_put_contents( $t_src . '/README.md', "adopted repo\n" );
mkdir( $t_src . '/docs' );
file_put_contents( $t_src . '/docs/spec.md', "adopted spec\n" );
exec( 'git -C ' . escapeshellarg( $t_src ) . ' add -A 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_src ) . ' -c user.name=src -c user.email=s@s commit -q -m "first" 2>&1' );
file_put_contents( $t_src . '/docs/spec.md', "adopted spec v2\n" );
exec( 'git -C ' . escapeshellarg( $t_src ) . ' -c user.name=src -c user.email=s@s commit -q -am "second" 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_src ) . ' remote add origin https://example.invalid/old.git 2>&1' );

$t_adopt_project = project_create( 'GitTest Adopt ' . getmypid(), 'test', 10 );
$t_cleanup['projects'][] = $t_adopt_project;
$t_adopt_repo = repository_create( 'GitTest Adopt ' . getmypid(), $t_adopt_project, $t_src );
$t_cleanup['repo_ids'][] = $t_adopt_repo;
$t_adopt_paths = repository_adopt( $t_adopt_repo, $t_src );
$t_cleanup['disk'][] = $t_adopt_paths['bare'];
$t_cleanup['disk'][] = $t_adopt_paths['worktree'];

check( is_dir( $t_adopt_paths['bare'] ), 'adopted bare repo exists' );
check( bare_git( $t_adopt_paths['bare'], 'rev-list --count HEAD' ) === '2', 'full history adopted' );
check( bare_git( $t_adopt_paths['bare'], 'remote' ) === '', 'inherited remotes stripped' );
check( is_file( $t_adopt_paths['bare'] . '/hooks/pre-receive' ), 'hook installed on adopted repo' );
$t_adopt_row = repository_get_row( $t_adopt_repo );
check( $t_adopt_row['default_branch'] === 'main', 'default branch recorded' );

# Register a native-path file from the adopted history.
$t_dwg5 = make_dwg( $t_adopt_project, 1, 'GitTest adopted doc' );
$t_cleanup['dwg_ids'][] = $t_dwg5;
$t_reg5 = file_dwg_primary_register( $t_dwg5, 1, 'docs/spec.md' );
$t_content = file_dwg_primary_get_content( $t_dwg5 );
check( $t_content !== false && $t_content['content'] === "adopted spec v2\n", 'adopted content registered and retrievable' );

# Import-like case: two documents share one registration commit. Editing one
# file must not create a Draft for the other.
$t_dwg6 = make_dwg( $t_adopt_project, 1, 'GitTest adopted README' );
$t_cleanup['dwg_ids'][] = $t_dwg6;
$t_reg6 = file_dwg_primary_register( $t_dwg6, 1, 'README.md', $t_reg5['git_sha'], '', false );
check( $t_reg5['git_sha'] === $t_reg6['git_sha'], 'two documents share import commit' );
$t_adopt_worktree = $t_adopt_paths['worktree'];
file_put_contents( $t_adopt_worktree . '/docs/spec.md', "adopted spec v3\n" );
exec( 'git -C ' . escapeshellarg( $t_adopt_worktree ) . ' add docs/spec.md 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_adopt_worktree ) . ' -c user.name=src -c user.email=s@s commit -q -m "edit one imported document" 2>&1' );
exec( 'git -C ' . escapeshellarg( $t_adopt_worktree ) . ' push -q origin HEAD 2>&1' );
$t_changed = file_dwg_git_head_info( $t_dwg5 );
$t_unchanged = file_dwg_git_head_info( $t_dwg6 );
check( $t_changed !== null && $t_changed['has_draft'], 'edited imported document has Draft' );
check( $t_unchanged !== null && !$t_unchanged['has_draft']
	&& $t_unchanged['sha'] === $t_reg6['git_sha'], 'untouched document with same import SHA has no Draft' );

# ── Step 12b: move to a project with another repository ─────────────────────
echo "Step 12b: document move carries the primary file\n";
$t_dwg7 = make_dwg( $t_parent, 1, 'GitTest moved document' );
$t_cleanup['dwg_ids'][] = $t_dwg7;
$t_tmp = write_tmp( "moved content\n" );
file_dwg_primary_add( $t_dwg7, 1, $t_tmp, 'moved.md', 14, 'text/markdown', 'before move' );
$t_before = file_dwg_primary_get( $t_dwg7 );
dwg_move( $t_dwg7, $t_adopt_project );
$t_after = file_dwg_primary_get( $t_dwg7 );
$t_adopt_bare = $t_adopt_paths['bare'];
check( (int)dwg_get_field( $t_dwg7, 'project_id' ) === $t_adopt_project, 'document moved to the other project' );
check( $t_after['git_path'] === $t_before['git_path'], 'path kept when free in the target', $t_after['git_path'] );
check( $t_after['git_sha'] !== $t_before['git_sha']
	&& bare_git( $t_adopt_bare, 'cat-file -t ' . escapeshellarg( $t_after['git_sha'] ) ) === 'commit',
	'On Record commit is in the target repository' );
check( bare_git( $t_adopt_bare, 'cat-file -e ' . escapeshellarg( 'HEAD:' . $t_after['git_path'] ) . ' 2>/dev/null; echo $?' ) === '0',
	'file present at target HEAD' );
check( bare_git( $t_bare, 'cat-file -e ' . escapeshellarg( 'HEAD:' . $t_before['git_path'] ) . ' 2>/dev/null; echo $?' ) !== '0',
	'file removed from source HEAD' );
check( bare_git( $t_bare, 'cat-file -e ' . escapeshellarg( $t_before['git_sha'] . ':' . $t_before['git_path'] ) . ' 2>/dev/null; echo $?' ) === '0',
	'source history keeps the file' );
$t_content = file_dwg_primary_get_content( $t_dwg7 );
check( $t_content !== false && $t_content['content'] === "moved content\n", 'moved file retrievable' );
check( dwg_get_field( $t_dwg7, 'reference' ) === $t_after['git_sha'], 'Reference follows the new commit' );

# A document with a Draft is refused and stays where it is.
try {
	dwg_move( $t_dwg5, $t_parent );
	fail( 'document with a Draft refused' );
} catch( Mantis\Exceptions\ClientException $e ) {
	check( (int)dwg_get_field( $t_dwg5, 'project_id' ) === $t_adopt_project, 'document with a Draft refused and not moved' );
}

# ── Step 13: rename relocation ───────────────────────────────────────────────
echo "Step 13: rename relocation\n";
$t_old_bare = repository_bare_path( $t_repo_id );
db_param_push();
db_query( 'UPDATE {project} SET name=' . db_param() . ' WHERE id=' . db_param(),
	array( 'GitTest Renamed ' . getmypid(), $t_parent ) );
project_clear_cache( $t_parent );
repository_rename_for_owner_project( $t_parent );
$t_new_bare = repository_bare_path( $t_repo_id );
$t_cleanup['disk'][] = $t_new_bare;
$t_cleanup['disk'][] = repository_worktree_path( $t_repo_id );
check( $t_new_bare !== $t_old_bare, 'bare path changed', $t_new_bare );
check( is_dir( $t_new_bare ) && !is_dir( $t_old_bare ), 'bare repo relocated on disk' );
check( strpos( basename( $t_new_bare ), 'gittest-renamed-' ) === 0, 'slug follows new name', basename( $t_new_bare ) );
# Content still retrievable through the relocated repo (worktree is lazily re-cloned).
$t_content = file_dwg_primary_get_content( $t_dwg1 );
check( $t_content !== false && $t_content['content'] === "external v6\n", 'retrieve works after relocation' );

# ── Step 14: source release records ─────────────────────────────────────────
# A document whose git_path names a TREE records a release of a repository
# rather than a single file.  See doc/git/SOURCE_REPOSITORIES.md.
echo "Step 14: source release records\n";
check( file_dwg_git_path_sanitize( '', true ) === '', 'repository root accepted with allow_root' );
check( file_dwg_git_path_sanitize( '', false ) === false, 'repository root still refused by default' );
check( file_dwg_git_path_sanitize( 'a/../b.md', true ) === false, 'allow_root does not relax traversal' );
check( file_dwg_git_tree_ish( str_repeat( 'a', 40 ), '' ) === str_repeat( 'a', 40 ) . ':',
	'tree-ish for the repository root is "<sha>:"' );

$t_bare14 = repository_bare_path( $t_repo_id );
$t_head14 = bare_git( $t_bare14, 'rev-parse HEAD' );
check( file_dwg_git_object_type( $t_bare14, $t_head14, '' ) === 'tree', 'root resolves to a tree' );
check( file_dwg_git_object_type( $t_bare14, $t_head14, 'no/such/path' ) === '', 'absent path has no type' );

$t_dwg_src = make_dwg( $t_parent, 1, 'GitTest source release' );
$t_cleanup['dwg_ids'][] = $t_dwg_src;

# A tree is refused unless the caller asks for a source release.
try {
	file_dwg_primary_register( $t_dwg_src, 1, '', $t_head14 );
	fail( 'tree refused without allow_tree' );
} catch( ClientException $e ) {
	ok( 'tree refused without allow_tree' );
}

$t_rel = file_dwg_primary_register( $t_dwg_src, 1, '', $t_head14, 'release 1', true, '',
	array( 'allow_tree' => true ) );
$t_src_row = file_dwg_primary_get( $t_dwg_src );
check( $t_src_row !== null && $t_src_row['git_path'] === '', 'registered at the repository root' );
check( file_dwg_primary_is_tree( $t_src_row ), 'row marked as a tree' );
check( (int)$t_src_row['filesize'] === 0, 'filesize is 0, not the tree object size',
	(string)$t_src_row['filesize'] );
check( $t_src_row['git_sha'] === $t_head14, 'on record at the release commit' );
check( bare_git( $t_bare14, 'for-each-ref refs/doctis/approved/' . $t_dwg_src ) !== '',
	'approved ref pinned for the release' );

# Download is an archive of the tree, not `git show` of a directory listing.
check( file_dwg_get_storage_backend()->retrieve( $t_src_row, $t_parent ) === false,
	'backend refuses to retrieve a tree as content' );
$t_zip = (int)trim( (string)shell_exec( 'git --git-dir=' . escapeshellarg( $t_bare14 )
	. ' archive --format=zip ' . escapeshellarg( $t_head14 . ':' ) . ' 2>/dev/null | wc -c' ) );
check( $t_zip > 100, 'git archive produces a zip of the tree', $t_zip . ' bytes' );

# An upload cannot overwrite a release: its content arrives by push.
try {
	$t_tmp14 = write_tmp( "stray\n" );
	file_dwg_primary_add( $t_dwg_src, 1, $t_tmp14, 'stray.md', 6, 'text/markdown', '' );
	fail( 'upload onto a source release refused' );
} catch( ClientException $e ) {
	ok( 'upload onto a source release refused' );
}

# A commit to the repository raises a Draft; promoting it cuts the next release.
$t_paths14 = repository_ensure_on_disk( $t_repo_id );
$t_wt14 = $t_paths14['worktree'];
dwg_git_worktree_sync( $t_wt14 );
file_put_contents( $t_wt14 . '/RELEASE-NOTES.txt', "r2\n" );
exec( 'cd ' . escapeshellarg( $t_wt14 ) . ' && git add -A && git -c user.name=T -c user.email=t@e.invalid'
	. ' commit -q -m "next release" && git push -q origin HEAD 2>&1' );
$t_head14b = bare_git( $t_bare14, 'rev-parse HEAD' );
check( $t_head14b !== $t_head14, 'repository advanced', substr( $t_head14b, 0, 8 ) );

$t_info14 = file_dwg_git_head_info( $t_dwg_src );
check( $t_info14 !== null && $t_info14['has_draft'], 'push raises a Draft on the release record' );
check( $t_info14 !== null && $t_info14['sha'] === $t_head14b, 'Draft is the new commit' );
check( file_dwg_primary_get( $t_dwg_src )['git_sha'] === $t_head14,
	'On Record stays pinned until promoted' );

file_dwg_primary_sync_head( $t_dwg_src, 1, $t_head14b );
$t_src_row2 = file_dwg_primary_get( $t_dwg_src );
check( $t_src_row2['git_sha'] === $t_head14b, 'promotion cuts the next release' );
check( file_dwg_primary_is_tree( $t_src_row2 ), 'promoted row is still a tree' );
check( $t_src_row2['git_path'] === '', 'promoted row is still rooted at the repository' );
check( count( explode( "\n", bare_git( $t_bare14, 'for-each-ref refs/doctis/approved/' . $t_dwg_src ) ) ) === 2,
	'both releases are pinned' );

# Path uniqueness guards writes, so it does not apply to releases: several
# documents may record the same tree (successive releases of one component,
# or two release lines of one subtree).  A file document is still protected.
$t_dwg_rel2 = make_dwg( $t_parent, 1, 'GitTest second release of the same tree' );
$t_cleanup['dwg_ids'][] = $t_dwg_rel2;
file_dwg_primary_register( $t_dwg_rel2, 1, '', $t_head14b, 'release 2 as its own document',
	true, '', array( 'allow_tree' => true ) );
check( file_dwg_primary_get( $t_dwg_rel2 ) !== null,
	'a second document may record the same tree' );
check( file_dwg_primary_get( $t_dwg_src )['git_path'] === ''
	&& file_dwg_primary_get( $t_dwg_rel2 )['git_path'] === '',
	'both releases keep the same path' );
check( bare_git( $t_bare14, 'for-each-ref refs/doctis/approved/' . $t_dwg_rel2 ) !== '',
	'the second release gets its own pin' );
try {
	$t_dwg_clash = make_dwg( $t_parent, 1, 'GitTest file path clash' );
	$t_cleanup['dwg_ids'][] = $t_dwg_clash;
	file_dwg_primary_register( $t_dwg_clash, 1, $t_dwg1 . '/spec.md' );
	fail( 'a file path is still protected from a second document' );
} catch( ClientException $e ) {
	ok( 'a file path is still protected from a second document' );
}

# A release is not a page, and is refused by publishing for that stated reason.
check( strpos( dwg_publish_refusal( $t_dwg_src ), 'source release' ) !== false,
	'publishing refuses a source release by name', dwg_publish_refusal( $t_dwg_src ) );

# It is also excluded from the move path, which is a file operation.
check( file_dwg_primary_move_prepare( $t_dwg_src, $t_child, 1 ) === null,
	'source release excluded from the move path' );

# ── Step 15: per-repository push policy ─────────────────────────────────────
echo "Step 15: per-repository push policy\n";
check( is_file( $t_bare14 . '/hooks/post-receive' ), 'post-receive hook installed' );
check( repository_get_push_policy( $t_bare14 ) === DWG_PUSH_POLICY_DOCUMENT,
	'repositories default to the document policy' );
repository_set_push_policy( $t_bare14, DWG_PUSH_POLICY_SOURCE );
check( repository_get_push_policy( $t_bare14 ) === DWG_PUSH_POLICY_SOURCE, 'policy set to source' );
repository_configure_bare( $t_bare14 );
check( repository_get_push_policy( $t_bare14 ) === DWG_PUSH_POLICY_SOURCE,
	'refreshing the configuration does not re-impose document control' );
try {
	repository_set_push_policy( $t_bare14, 'nonsense' );
	fail( 'unknown policy refused' );
} catch( ClientException $e ) {
	ok( 'unknown policy refused' );
}
repository_set_push_policy( $t_bare14, DWG_PUSH_POLICY_DOCUMENT );

# The hook must enforce whichever policy is in force, for a real push.
$t_hookwt = sys_get_temp_dir() . '/doctis-hooktest-' . getmypid();
$t_cleanup['tmp'][] = $t_hookwt;
exec( 'git clone -q ' . escapeshellarg( $t_bare14 ) . ' ' . escapeshellarg( $t_hookwt ) . ' 2>&1' );
$t_force = 'cd ' . escapeshellarg( $t_hookwt ) . ' && git push --force origin HEAD~1:refs/heads/policytest 2>&1';
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git push -q origin HEAD:refs/heads/policytest 2>&1' );
exec( $t_force, $t_out15, $t_rc15 );
check( $t_rc15 !== 0 && strpos( implode( ' ', $t_out15 ), 'non-fast-forward' ) !== false,
	'document policy rejects a force-push', implode( ' ', $t_out15 ) );

repository_set_push_policy( $t_bare14, DWG_PUSH_POLICY_SOURCE );
unset( $t_out15 );
exec( $t_force, $t_out15, $t_rc15 );
check( $t_rc15 === 0, 'source policy permits a force-push', implode( ' ', (array)$t_out15 ) );
unset( $t_out15 );
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git push origin --delete policytest 2>&1', $t_out15, $t_rc15 );
check( $t_rc15 === 0, 'source policy permits a branch deletion', implode( ' ', (array)$t_out15 ) );
unset( $t_out15 );
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git push origin HEAD:refs/doctis/approved/1/1 2>&1', $t_out15, $t_rc15 );
check( $t_rc15 !== 0 && strpos( implode( ' ', $t_out15 ), 'server-managed' ) !== false,
	'refs/doctis/* stay unpushable under the source policy', implode( ' ', (array)$t_out15 ) );

# The approved pin is what makes that safe: the released commit survives a
# force-push past it, and a prune.
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git push -q --force origin '
	. escapeshellarg( $t_head14 ) . ':' . bare_git( $t_bare14, 'symbolic-ref HEAD' ) . ' 2>&1' );
exec( 'git --git-dir=' . escapeshellarg( $t_bare14 ) . ' gc --prune=now --quiet 2>&1' );
check( bare_git( $t_bare14, 'cat-file -t ' . escapeshellarg( $t_head14b ) ) === 'commit',
	'an approved release survives a force-push past it, and a prune' );

# ── Step 16: permanent branches as release lines ────────────────────────────
# A repository may host long-lived branches, not only feature branches
# pending a merge; each can be a document of its own.
echo "Step 16: permanent branches as release lines\n";
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git fetch -q origin && git checkout -q -B maint-9.x'
	. ' && git push -q origin maint-9.x 2>&1' );
check( file_dwg_git_branch_exists( $t_bare14, 'maint-9.x' ), 'a permanent branch is created' );
check( !file_dwg_git_branch_exists( $t_bare14, 'no-such-branch' ), 'an absent branch is reported absent' );

$t_maint_sha = bare_git( $t_bare14, 'rev-parse refs/heads/maint-9.x' );
$t_dwg_line = make_dwg( $t_parent, 1, 'GitTest maintenance line' );
$t_cleanup['dwg_ids'][] = $t_dwg_line;
file_dwg_primary_register( $t_dwg_line, 1, '', $t_maint_sha, 'maintenance line', true, '',
	array( 'allow_tree' => true, 'branch' => 'maint-9.x' ) );
check( file_dwg_primary_get( $t_dwg_line )['git_branch'] === 'maint-9.x',
	'the document records the branch it was registered on' );

# A commit on the maintenance line raises a Draft there and nowhere else.
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && echo maint > line.txt && git add -A'
	. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "maint work"'
	. ' && git push -q origin maint-9.x 2>&1' );
$t_line_info = file_dwg_git_head_info( $t_dwg_line );
$t_root_info = file_dwg_git_head_info( $t_dwg_src );
check( $t_line_info !== null && $t_line_info['has_draft'], 'a commit on the line raises its Draft' );
check( $t_line_info !== null && $t_line_info['sha'] === bare_git( $t_bare14, 'rev-parse refs/heads/maint-9.x' ),
	'the Draft is the line tip, not the repository HEAD' );
check( $t_root_info === null || $t_root_info['sha'] !== $t_line_info['sha'],
	'the other line is unaffected' );

# Deleting the branch must strand the record, not silently re-point it.
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git push -q origin --delete maint-9.x 2>&1' );
check( !file_dwg_git_branch_exists( $t_bare14, 'maint-9.x' ), 'the branch is deleted' );
$t_gone = file_dwg_git_head_info( $t_dwg_line );
check( $t_gone !== null && !empty( $t_gone['branch_missing'] ), 'the record reports its branch gone' );
check( $t_gone !== null && !$t_gone['has_draft'], 'a stranded record offers no Draft' );
check( file_dwg_primary_get( $t_dwg_line )['git_sha'] === $t_maint_sha,
	'the version on record is unaffected' );
try {
	file_dwg_primary_sync_head( $t_dwg_line, 1 );
	fail( 'a stranded record cannot be promoted' );
} catch( ClientException $e ) {
	ok( 'a stranded record cannot be promoted' );
}

# ── Step 17: kind and frozen ────────────────────────────────────────────────
# {dwg}.kind says what a record is; {dwg}.frozen distinguishes a *line*,
# which follows its branch, from a *release*, pinned at its commit.
echo "Step 17: kind and frozen\n";
check( dwg_get_kind( $t_dwg1 ) === DWG_KIND_DOCUMENT, 'a file document is DWG_KIND_DOCUMENT' );
check( !dwg_is_source( $t_dwg1 ), 'a file document is not a source record' );
check( dwg_is_source( $t_dwg_src ), 'a tree registration sets DWG_KIND_SOURCE' );
check( !dwg_is_frozen( $t_dwg_src ), 'a source record defaults to a tracking line' );

# frozen means the same for both kinds (owner, 2026-10-26): a released
# document is pinned too, so a later edit in git offers it no Draft.
# Edit the document's own file so it genuinely has a Draft to suppress.
$t_doc_path = file_dwg_primary_get( $t_dwg1 )['git_path'];
$t_paths17 = repository_ensure_on_disk( $t_repo_id );
dwg_git_worktree_sync( $t_paths17['worktree'] );
file_put_contents( $t_paths17['worktree'] . '/' . $t_doc_path, "frozen test v1\n" );
exec( 'cd ' . escapeshellarg( $t_paths17['worktree'] ) . ' && git add -A'
	. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "edit the document"'
	. ' && git push -q origin HEAD 2>&1' );
$t_doc_head_before = file_dwg_git_head_info( $t_dwg1 );
check( $t_doc_head_before !== null && $t_doc_head_before['has_draft'],
	'the file document has a Draft to begin with' );
dwg_set_frozen( $t_dwg1, true );
check( dwg_is_frozen( $t_dwg1 ), 'a document can be frozen' );
check( !dwg_is_source( $t_dwg1 ), 'freezing does not change its kind' );
$t_doc_head_after = file_dwg_git_head_info( $t_dwg1 );
check( $t_doc_head_after !== null && !$t_doc_head_after['has_draft'] && !empty( $t_doc_head_after['frozen'] ),
	'a frozen document offers no Draft' );
try {
	file_dwg_primary_sync_head( $t_dwg1, 1 );
	fail( 'a frozen document cannot be promoted' );
} catch( ClientException $e ) {
	ok( 'a frozen document cannot be promoted' );
}
dwg_set_frozen( $t_dwg1, false );
check( file_dwg_git_head_info( $t_dwg1 )['has_draft'], 'unfreezing restores its Draft' );

# A frozen release ignores later work on its line.
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git fetch -q origin && git checkout -q -B rel-line'
	. ' && git push -q origin rel-line 2>&1' );
$t_rel_sha = bare_git( $t_bare14, 'rev-parse refs/heads/rel-line' );
$t_dwg_frozen = make_dwg( $t_parent, 1, 'GitTest frozen release' );
$t_cleanup['dwg_ids'][] = $t_dwg_frozen;
file_dwg_primary_register( $t_dwg_frozen, 1, '', $t_rel_sha, 'v2.0', true, '',
	array( 'allow_tree' => true, 'branch' => 'rel-line', 'frozen' => true ) );
check( dwg_is_frozen( $t_dwg_frozen ), 'a release registers frozen' );

$t_dwg_tracks = make_dwg( $t_parent, 1, 'GitTest tracking line' );
$t_cleanup['dwg_ids'][] = $t_dwg_tracks;
file_dwg_primary_register( $t_dwg_tracks, 1, '', $t_rel_sha, 'the line', true, '',
	array( 'allow_tree' => true, 'branch' => 'rel-line' ) );
check( !dwg_is_frozen( $t_dwg_tracks ), 'the line registers unfrozen' );

exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && echo more > after.txt && git add -A'
	. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "work after the release"'
	. ' && git push -q origin rel-line 2>&1' );
$t_fi = file_dwg_git_head_info( $t_dwg_frozen );
$t_ti = file_dwg_git_head_info( $t_dwg_tracks );
check( $t_fi !== null && !$t_fi['has_draft'] && !empty( $t_fi['frozen'] ),
	'a frozen release offers no Draft after later work' );
check( $t_ti !== null && $t_ti['has_draft'], 'the line on the same branch does offer one' );
check( file_dwg_primary_get( $t_dwg_frozen )['git_sha'] === $t_rel_sha,
	'the release stays pinned at its commit' );
try {
	file_dwg_primary_sync_head( $t_dwg_frozen, 1 );
	fail( 'a frozen release cannot be promoted' );
} catch( ClientException $e ) {
	ok( 'a frozen release cannot be promoted' );
}

# Promotion must not quietly unfreeze or re-kind a record.
file_dwg_primary_sync_head( $t_dwg_tracks, 1, $t_ti['sha'] );
check( dwg_is_source( $t_dwg_tracks ) && !dwg_is_frozen( $t_dwg_tracks ),
	'promoting a line keeps it a line' );

# ── Step 18: several releases of one line ───────────────────────────────────
# What a *Cut release* action produces: a document per release at one path,
# each frozen at its own commit, with the line still tracking.
echo "Step 18: several releases of one line\n";
$t_rel_ids = array();
for( $t_n = 1; $t_n <= 3; $t_n++ ) {
	exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && echo r' . $t_n . ' > rel.txt && git add -A'
		. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "work ' . $t_n . '"'
		. ' && git push -q origin rel-line 2>&1' );
	$t_at = bare_git( $t_bare14, 'rev-parse refs/heads/rel-line' );
	$t_r = make_dwg( $t_parent, 1, 'GitTest release v3.' . $t_n );
	$t_cleanup['dwg_ids'][] = $t_r;
	file_dwg_primary_register( $t_r, 1, '', $t_at, 'v3.' . $t_n, true, '',
		array( 'allow_tree' => true, 'branch' => 'rel-line', 'frozen' => true ) );
	$t_rel_ids[$t_r] = $t_at;
}
check( count( $t_rel_ids ) === 3, 'three releases of one line coexist' );
$t_distinct = count( array_unique( array_values( $t_rel_ids ) ) );
check( $t_distinct === 3, 'each is pinned at its own commit', (string)$t_distinct );
$t_all_frozen = true;
foreach( $t_rel_ids as $t_r => $t_at ) {
	if( !dwg_is_frozen( $t_r ) || file_dwg_primary_get( $t_r )['git_sha'] !== $t_at
	 || bare_git( $t_bare14, 'for-each-ref refs/doctis/approved/' . $t_r ) === '' ) {
		$t_all_frozen = false;
	}
}
check( $t_all_frozen, 'each stays frozen at its commit with its own pin' );
check( file_dwg_git_head_info( $t_dwg_tracks )['has_draft'],
	'the line still tracks after the releases' );

# The Git Store Documents tab must list them all, not collapse them by path.
$t_repos18 = git_store_repositories();
$t_entry18 = $t_repos18[basename( $t_bare14, '.git' )] ?? null;
if( $t_entry18 === null ) {
	fail( 'repository visible to the Git Store' );
} else {
	ok( 'repository visible to the Git Store' );
	$t_tree18 = git_store_tree( $t_entry18 );
	$t_listed = git_store_documents_list( $t_entry18, $t_tree18 );
	$t_mapped = git_store_documents( $t_entry18, $t_tree18 );
	$t_root_rows = 0;
	foreach( $t_listed as $t_l ) {
		if( $t_l['path'] === '' ) {
			$t_root_rows++;
		}
	}
	check( $t_root_rows >= 4, 'the flat list keeps every record rooted at the repository',
		(string)$t_root_rows );
	check( count( $t_listed ) > count( $t_mapped ),
		'the path-keyed map collapses them, which is why the list exists',
		count( $t_listed ) . ' listed vs ' . count( $t_mapped ) . ' mapped' );

	# A file inside them all is credited to a line, not to whichever release
	# happens to be newest.
	$t_cov18 = git_store_covered_paths( $t_entry18, $t_tree18, array( 'rel.txt' ) );
	$t_by18  = (int)( $t_cov18['rel.txt']['dwg_id'] ?? 0 );
	check( $t_by18 !== 0 && !dwg_is_frozen( $t_by18 ) && !isset( $t_rel_ids[$t_by18] ),
		'a covered file is credited to a tracking line, not a release', 'dwg ' . $t_by18 );
}

# A record of a line is pinned only at a commit in that line's history.  A
# commit outside it -- here written with commit-tree, so no branch has it --
# would make "release of the rel-line line" untrue.
$t_tip18 = bare_git( $t_bare14, 'rev-parse refs/heads/rel-line' );
$t_off18 = bare_git( $t_bare14, '-c user.name=T -c user.email=t@e.invalid commit-tree -p '
	. $t_tip18 . ' -m off-branch ' . $t_tip18 . '^{tree}' );
check( file_dwg_git_commit_on_branch( $t_bare14, $t_tip18, 'rel-line' ), 'the tip is on its branch' );
check( file_dwg_git_commit_on_branch( $t_bare14, $t_rel_sha, 'rel-line' ), 'an ancestor is on its branch' );
check( preg_match( '/^[0-9a-f]{40}$/', $t_off18 ) && !file_dwg_git_commit_on_branch( $t_bare14, $t_off18, 'rel-line' ),
	'a commit on no branch is not', $t_off18 );
check( !file_dwg_git_commit_on_branch( $t_bare14, $t_tip18, 'no-such-branch' ), 'nor is anything on a missing branch' );
$t_off_dwg = make_dwg( $t_parent, 1, 'GitTest off-branch release' );
$t_cleanup['dwg_ids'][] = $t_off_dwg;
try {
	file_dwg_primary_register( $t_off_dwg, 1, '', $t_off18, 'off', true, '',
		array( 'allow_tree' => true, 'branch' => 'rel-line', 'frozen' => true ) );
	fail( 'a release at a commit off its branch is refused' );
} catch( ClientException $e ) {
	ok( 'a release at a commit off its branch is refused' );
}
check( file_dwg_primary_get( $t_off_dwg ) === null, 'and nothing is registered' );
check( bare_git( $t_bare14, 'for-each-ref refs/doctis/approved/' . $t_off_dwg ) === '', 'or pinned' );

# ── Step 19: git-LFS ────────────────────────────────────────────────────────
# A document whose blob is an LFS pointer must behave as the file it points
# at: the recorded size is the file's, and reading it resolves to the object
# in the LFS store rather than handing back the pointer text.
#
# The pointer is written directly with git hash-object, so the suite needs no
# git-lfs client installed -- the format is what is under test, not the client.
echo "Step 19: git-LFS\n";

# Pure checks first: these hold whether or not LFS is configured.
check( git_lfs_oid_valid( str_repeat( 'a', 64 ) ), 'a 64-hex oid is valid' );
check( !git_lfs_oid_valid( str_repeat( 'A', 64 ) ), 'an uppercase oid is refused' );
check( !git_lfs_oid_valid( '../../etc/passwd' ), 'a path is not an oid' );
check( !git_lfs_oid_valid( str_repeat( 'a', 63 ) ), 'a short oid is refused' );

$t_lfs_oid  = hash( 'sha256', 'lfs test content' );
$t_lfs_ptr  = git_lfs_pointer( $t_lfs_oid, 16 );
$t_lfs_back = git_lfs_parse_pointer( $t_lfs_ptr );
check( $t_lfs_back !== null && $t_lfs_back['oid'] === $t_lfs_oid && $t_lfs_back['size'] === 16,
	'a composed pointer parses back to its oid and size' );
check( git_lfs_parse_pointer( "# Heading\n\nSome markdown.\n" ) === null,
	'an ordinary document is not read as a pointer' );
check( git_lfs_parse_pointer( "version 1.0\noid sha256:nope\nsize 3\n" ) === null,
	'a lookalike without the spec URL is not a pointer' );
check( git_lfs_parse_pointer( str_repeat( 'x', 4096 ) ) === null,
	'a large file is never scanned for a pointer' );

$t_lfs_root = rtrim( (string)config_get_global( 'git_lfs_root', '' ), '/' );
if( $t_lfs_root === '' || !is_dir( $t_lfs_root ) ) {
	echo "  (skipped the LFS store checks: \$g_git_lfs_root is not configured)\n";
} else {
	$t_lfs_repo_id = repository_id_for_project( $t_parent );
	$t_lfs_dir     = git_lfs_repo_root( $t_lfs_repo_id );
	$t_cleanup['disk'][] = $t_lfs_dir;

	$t_lfs_body = str_repeat( 'binary-ish payload ', 1000 );
	$t_lfs_oid2 = hash( 'sha256', $t_lfs_body );
	$t_lfs_path = git_lfs_object_path( $t_lfs_repo_id, $t_lfs_oid2 );
	check( strpos( $t_lfs_path, $t_lfs_dir . '/' . substr( $t_lfs_oid2, 0, 2 ) . '/'
		. substr( $t_lfs_oid2, 2, 2 ) . '/' . $t_lfs_oid2 ) === 0,
		'an object path fans out by the first four hex digits' );

	@mkdir( dirname( $t_lfs_path ), 0770, true );
	file_put_contents( $t_lfs_path, $t_lfs_body );
	check( git_lfs_object_size( $t_lfs_repo_id, $t_lfs_oid2 ) === strlen( $t_lfs_body ),
		'a stored object reports its size' );

	# Commit the pointer, not the content -- which is the whole point.
	$t_ptr_text = git_lfs_pointer( $t_lfs_oid2, strlen( $t_lfs_body ) );
	file_put_contents( $t_hookwt . '/big.bin', $t_ptr_text );
	exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git add -A'
		. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "add an LFS pointer"'
		. ' && git push -q origin rel-line 2>&1' );
	$t_lfs_sha = bare_git( $t_bare14, 'rev-parse refs/heads/rel-line' );
	check( strlen( trim( (string)bare_git( $t_bare14, 'cat-file -s '
		. escapeshellarg( $t_lfs_sha . ':big.bin' ) ) ) ) > 0, 'the pointer blob is in the repository' );

	$t_lfs_dwg = make_dwg( $t_parent, 1, 'GitTest LFS document' );
	$t_cleanup['dwg_ids'][] = $t_lfs_dwg;
	file_dwg_primary_register( $t_lfs_dwg, 1, 'big.bin', $t_lfs_sha, 'lfs' );
	$t_lfs_row = file_dwg_primary_get( $t_lfs_dwg );
	check( (int)$t_lfs_row['filesize'] === strlen( $t_lfs_body ),
		'the recorded size is the file\'s, not the pointer\'s',
		$t_lfs_row['filesize'] . ' vs ' . strlen( $t_lfs_body ) );

	$t_lfs_got = file_dwg_primary_get_content( $t_lfs_dwg );
	check( is_array( $t_lfs_got ) && isset( $t_lfs_got['file'] ),
		'reading the document resolves the pointer to the stored object' );
	if( is_array( $t_lfs_got ) && isset( $t_lfs_got['file'] ) ) {
		check( (string)file_get_contents( $t_lfs_got['file'] ) === $t_lfs_body,
			'and the object is the content that was stored' );
	}

	# An object store that was not restored with its repository must fail as a
	# missing file, never by serving the pointer as if it were the document.
	rename( $t_lfs_path, $t_lfs_path . '.hidden' );
	check( file_dwg_primary_get_content( $t_lfs_dwg ) === false,
		'a pointer whose object is absent reads as a missing file' );
	rename( $t_lfs_path . '.hidden', $t_lfs_path );
}

# ── Step 20: an unowned repository is surfaced and removable ────────────────
# Deleting a project never removed its repository, so the row, the link rows,
# the bare repository, the worktree and -- the expensive part -- the LFS
# objects were all left behind with nothing reporting them.  The Git Store's
# existing "orphan" status is the opposite case (on disk, no row), so this one
# was invisible.
echo "Step 20: an unowned repository is surfaced and removable\n";

$t_un_proj = project_create( 'GitTest Unowned ' . getmypid(), 'test', 10 );
$t_cleanup['projects'][] = $t_un_proj;
$t_un_rid = repository_id_for_project_or_create( $t_un_proj );
repository_ensure_on_disk( $t_un_rid );
$t_un_base = repository_basename( $t_un_rid );
$t_cleanup['disk'][] = repository_bare_path( $t_un_rid );
$t_cleanup['disk'][] = repository_worktree_path( $t_un_rid );

# An LFS object, as a push would leave.
$t_un_lfs = git_lfs_repo_root( $t_un_rid );
if( $t_un_lfs !== '' ) {
	$t_cleanup['disk'][] = $t_un_lfs;
	$t_un_oid = hash( 'sha256', 'unowned ' . getmypid() );
	$t_un_obj = git_lfs_object_path( $t_un_rid, $t_un_oid );
	@mkdir( dirname( $t_un_obj ), 0770, true );
	file_put_contents( $t_un_obj, 'payload' );
}

# In use, so removal must be refused and nothing may be touched.
$t_un_refused = repository_remove( $t_un_rid );
check( $t_un_refused['refused'] !== '' && !$t_un_refused['removed'],
	'a repository in use is refused, and nothing is removed', $t_un_refused['refused'] );
check( is_dir( repository_bare_path( $t_un_rid ) ),
	'the refused repository is still on disk' );

$t_un_state = git_store_repositories()[$t_un_base] ?? null;
check( $t_un_state !== null && $t_un_state['status'] === 'ok',
	'while its project exists it reads as ok', (string)( $t_un_state['status'] ?? 'absent' ) );

# Delete the project: everything should survive, and be reported.
project_delete( $t_un_proj );
$t_cleanup['projects'] = array_values( array_diff( $t_cleanup['projects'], array( $t_un_proj ) ) );

check( repository_get_row( $t_un_rid ) !== false,
	'deleting the project leaves the repository row behind (the defect)' );
$t_un_state = git_store_repositories()[$t_un_base] ?? null;
check( $t_un_state !== null && $t_un_state['status'] === 'unowned',
	'and the Git Store now reports it as unowned',
	(string)( $t_un_state['status'] ?? 'absent' ) );
check( $t_un_state !== null && $t_un_state['projects'] === array(),
	'a dangling link row does not count as use' );
if( $t_un_lfs !== '' ) {
	check( $t_un_state !== null && $t_un_state['lfs_exists'],
		'its LFS objects are reported too' );
}

# Now it may be removed, and everything goes together.  The paths are taken
# first: once the row is gone, repository_bare_path() can no longer derive
# them -- repository_basename() throws for an unknown id, which is right.
$t_un_bare = repository_bare_path( $t_un_rid );
$t_un_wt   = repository_worktree_path( $t_un_rid );
$t_un_done = repository_remove( $t_un_rid );
check( $t_un_done['refused'] === '', 'an unowned repository may be removed',
	$t_un_done['refused'] );
check( repository_get_row( $t_un_rid ) === false, 'the {repository} row is gone' );
check( !is_dir( $t_un_bare ), 'the bare repository is gone' );
check( !is_dir( $t_un_wt ), 'the worktree is gone' );
if( $t_un_lfs !== '' ) {
	check( !is_dir( $t_un_lfs ), 'the LFS objects are gone' );
}
check( repository_get_row( repository_id_for_project( $t_parent ) ) !== false,
	'an unrelated repository is untouched' );

# ── Step 21: registering a file that arrived through a clone ───────────────
# A developer who pushes a file from an external clone needs to turn it into
# a document from the Doctis UI.  Files whose frontmatter supplies a title
# can be registered in bulk; everything else -- any file type, including
# binaries that cannot carry frontmatter at all -- goes one at a time.
echo "Step 21: registering a file pushed from a clone\n";
require_api( 'dwg_frontmatter_api.php' );

$t_reg_front = dwg_frontmatter_parse(
	"---\ndoc_id: REG-TEST-001\ntitle: Registered Guide\nrevision: C\nstatus: In Review\n---\n\n# Body\n" );
check( dwg_frontmatter_sufficient( $t_reg_front ), 'a block with a title is enough to register' );
check( !dwg_frontmatter_sufficient( dwg_frontmatter_parse( "# No block\n" ) ),
	'a file with no block is not' );
$t_reg_fields = dwg_frontmatter_fields( $t_reg_front );
check( ( $t_reg_fields['dwg_number'] ?? '' ) === 'REG-TEST-001',
	'doc_id becomes the document number, not the reference',
	(string)( $t_reg_fields['dwg_number'] ?? '' ) );
check( !isset( $t_reg_fields['dwg_reference'] ),
	'frontmatter never sets the reference, which Doctis owns as the commit SHA' );
check( dwg_frontmatter_status( 'In Review' ) === 160, 'the status word maps' );

# Two files in the worktree: one with frontmatter, one binary.  They go on
# the branch the bare repository's HEAD points at, because the Git Store
# browses HEAD -- git_store_tree() lists it, so that is what can be
# registered, and a developer's clone pushes there by default.
$t_reg_branch = trim( bare_git( $t_bare14, 'symbolic-ref --short HEAD' ) );
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git fetch -q origin && git checkout -q -B '
	. escapeshellarg( $t_reg_branch ) . ' origin/' . escapeshellarg( $t_reg_branch ) . ' 2>&1' );
file_put_contents( $t_hookwt . '/reg-guide.md',
	"---\ndoc_id: REG-TEST-002\ntitle: Pushed Guide\nrevision: A\n---\n\n# Pushed\n" );
file_put_contents( $t_hookwt . '/reg-model.bin', random_bytes( 2048 ) );
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git add -A'
	. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "files from a clone"'
	. ' && git push -q origin ' . escapeshellarg( $t_reg_branch ) . ' 2>&1' );
$t_reg_at = bare_git( $t_bare14, 'rev-parse refs/heads/' . $t_reg_branch );

# A later unrelated commit must not move where a file is pinned.
file_put_contents( $t_hookwt . '/unrelated.txt', "later\n" );
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git add -A'
	. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "later"'
	. ' && git push -q origin ' . escapeshellarg( $t_reg_branch ) . ' 2>&1' );
$t_reg_head = bare_git( $t_bare14, 'rev-parse refs/heads/' . $t_reg_branch );
check( $t_reg_head !== $t_reg_at, 'HEAD has moved past the commit that added the files' );

$t_reg_repo = git_store_repositories()[basename( $t_bare14, '.git' )] ?? null;
if( $t_reg_repo === null ) {
	fail( 'the repository is visible to the Git Store' );
} else {
	ok( 'the repository is visible to the Git Store' );
	check( git_store_last_commit_sha( $t_reg_repo, 'reg-guide.md' ) === $t_reg_at,
		'a file is pinned to the commit that last changed it, not HEAD' );

	$t_reg_ready = git_store_frontmatter_ready( $t_reg_repo,
		array( 'reg-guide.md', 'reg-model.bin' ) );
	check( isset( $t_reg_ready['reg-guide.md'] ), 'the file with frontmatter qualifies for bulk' );
	check( !isset( $t_reg_ready['reg-model.bin'] ), 'a binary file never does' );

	$t_reg_id = git_store_register_document( $t_reg_repo, $t_parent, 'reg-guide.md',
		$t_reg_ready['reg-guide.md'], 1 );
	$t_cleanup['dwg_ids'][] = $t_reg_id;
	$t_reg_row = file_dwg_primary_get( $t_reg_id );
	check( $t_reg_row !== null && $t_reg_row['git_path'] === 'reg-guide.md',
		'bulk registration records the path' );
	check( $t_reg_row !== null && $t_reg_row['git_sha'] === $t_reg_at,
		'and pins it to the commit that added it' );
	check( (string)dwg_get_field( $t_reg_id, 'summary' ) === 'Pushed Guide',
		'the title comes from the frontmatter',
		(string)dwg_get_field( $t_reg_id, 'summary' ) );

	# Any file type: the binary registers too, it just needs its metadata given.
	$t_bin_id = make_dwg( $t_parent, 1, 'GitTest binary from a clone' );
	$t_cleanup['dwg_ids'][] = $t_bin_id;
	file_dwg_primary_register( $t_bin_id, 1, 'reg-model.bin',
		git_store_last_commit_sha( $t_reg_repo, 'reg-model.bin' ), 'from a clone' );
	$t_bin_row = file_dwg_primary_get( $t_bin_id );
	check( $t_bin_row !== null && (int)$t_bin_row['filesize'] === 2048,
		'a binary file registers with its real size',
		(string)( $t_bin_row['filesize'] ?? '?' ) );
}

# ── Step 22: bulk registration takes only what needs no decision ───────────
# "Register all with frontmatter" must leave alone a file inside a registered
# repository record -- registering one makes it a document in a source
# repository, a deliberate act -- and it reads only Markdown, because
# frontmatter is a Markdown convention and reading every blob of a source
# tree cost seconds per page view.
echo "Step 22: bulk registration takes only what needs no decision\n";

# 1. In the main test repository every file is covered by the root source
#    record from step 14, so a frontmatter file there must not be taken.
file_put_contents( $t_hookwt . '/covered-guide.md',
	"---\ntitle: Covered Guide\n---\n\n# Covered\n" );
exec( 'cd ' . escapeshellarg( $t_hookwt ) . ' && git add -A'
	. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "a covered file"'
	. ' && git push -q origin ' . escapeshellarg( $t_reg_branch ) . ' 2>&1' );
$t_cov_repo = git_store_repositories()[basename( $t_bare14, '.git' )] ?? null;
if( $t_cov_repo !== null ) {
	$t_cov_tree = git_store_tree( $t_cov_repo );
	check( isset( git_store_covered_paths( $t_cov_repo, $t_cov_tree, array( 'covered-guide.md' ) )['covered-guide.md'] ),
		'a file under a registered repository record is reported as covered' );
	$t_cov_bulk = git_store_register_frontmatter_all( $t_cov_repo, $t_parent, 1 );
	check( $t_cov_bulk['registered'] === 0, 'bulk registration leaves covered files alone',
		(string)$t_cov_bulk['registered'] );
}

# 2. A repository with no source record: Markdown with a title is taken, a
#    text file carrying the same block is not, nor is Markdown without one.
$t_bulk_proj = project_create( 'GitTest Bulk ' . getmypid(), 'test', 10 );
$t_cleanup['projects'][] = $t_bulk_proj;
$t_bulk_rid = repository_id_for_project_or_create( $t_bulk_proj );
repository_ensure_on_disk( $t_bulk_rid );
$t_cleanup['repo_ids'][] = $t_bulk_rid;
$t_cleanup['disk'][] = repository_bare_path( $t_bulk_rid );
$t_cleanup['disk'][] = repository_worktree_path( $t_bulk_rid );
$t_bulk_wt = sys_get_temp_dir() . '/doctis-bulktest-' . getmypid();
$t_cleanup['tmp'][] = $t_bulk_wt;
exec( 'git clone -q ' . escapeshellarg( repository_bare_path( $t_bulk_rid ) ) . ' '
	. escapeshellarg( $t_bulk_wt ) . ' 2>&1' );
file_put_contents( $t_bulk_wt . '/with-title.md', "---\ntitle: Has A Title\n---\n\n# Body\n" );
file_put_contents( $t_bulk_wt . '/not-markdown.txt', "---\ntitle: Looks Like Frontmatter\n---\n" );
file_put_contents( $t_bulk_wt . '/no-block.md', "# Just a heading\n" );
exec( 'cd ' . escapeshellarg( $t_bulk_wt ) . ' && git add -A'
	. ' && git -c user.name=T -c user.email=t@e.invalid commit -q -m "three files"'
	. ' && git push -q origin HEAD 2>&1' );
$t_bulk_repo = git_store_repositories()[repository_basename( $t_bulk_rid )] ?? null;
if( $t_bulk_repo === null ) {
	fail( 'the fresh repository is visible to the Git Store' );
} else {
	$t_bulk_ready = git_store_frontmatter_ready( $t_bulk_repo,
		array( 'with-title.md', 'not-markdown.txt', 'no-block.md' ) );
	check( array_keys( $t_bulk_ready ) === array( 'with-title.md' ),
		'only Markdown with a title qualifies', implode( ',', array_keys( $t_bulk_ready ) ) );
	$t_bulk = git_store_register_frontmatter_all( $t_bulk_repo, $t_bulk_proj, 1 );
	check( $t_bulk['registered'] === 1 && !$t_bulk['failed'],
		'bulk registration registers exactly that one', (string)$t_bulk['registered'] );
	$t_bulk_docs = git_store_documents( $t_bulk_repo, git_store_tree( $t_bulk_repo ) );
	check( isset( $t_bulk_docs['with-title.md'] ) && !isset( $t_bulk_docs['not-markdown.txt'] ),
		'and the others stay unregistered' );
}

} catch( Throwable $e ) {
	fail( 'unexpected exception', get_class( $e ) . ': ' . $e->getMessage()
		. ' @ ' . $e->getFile() . ':' . $e->getLine() );
}

# ── Teardown ─────────────────────────────────────────────────────────────────
echo "── Teardown ─────────────────────────────────────────────────────────────\n";
# Include records created indirectly by bulk registration, not just named fixtures.
foreach( $t_cleanup['projects'] as $t_project_id ) {
	db_param_push();
	$t_rows = db_query( 'SELECT id FROM {dwg} WHERE project_id=' . db_param(), array( $t_project_id ) );
	while( $t_row = db_fetch_array( $t_rows ) ) {
		$t_cleanup['dwg_ids'][] = (int)$t_row['id'];
	}
}
$t_cleanup['dwg_ids'] = array_unique( $t_cleanup['dwg_ids'] );
foreach( $t_cleanup['dwg_ids'] as $t_id ) {
	db_param_push();
	$t_text_id = db_result( db_query( 'SELECT dwg_text_id FROM {dwg} WHERE id=' . db_param(), array( $t_id ) ) );
	db_param_push();
	db_query( 'DELETE FROM {dwg_history} WHERE dwg_id=' . db_param(), array( $t_id ) );
	db_param_push();
	db_query( 'DELETE d, doc FROM {dwg} d LEFT JOIN {documents} doc ON doc.id=d.document_id WHERE d.id=' . db_param(), array( $t_id ) );
	db_param_push();
	db_query( 'DELETE FROM {dwg_primary_file} WHERE dwg_id=' . db_param(), array( $t_id ) );
	db_param_push();
	db_query( 'DELETE FROM {dwg_primary_draft} WHERE dwg_id=' . db_param(), array( $t_id ) );
	if( $t_text_id > 0 ) {
		db_param_push();
		db_query( 'DELETE FROM {dwg_text} WHERE id=' . db_param(), array( $t_text_id ) );
	}
}
# Delete project metadata while its repository rows are still available.
foreach( array_reverse( $t_cleanup['projects'] ) as $t_id ) {
	project_delete( $t_id );
}
foreach( $t_cleanup['repo_ids'] as $t_id ) {
	db_param_push();
	db_query( 'DELETE FROM {repository} WHERE id=' . db_param(), array( $t_id ) );
	db_param_push();
	db_query( 'DELETE FROM {project_repository} WHERE repository_id=' . db_param(), array( $t_id ) );
}
foreach( array_unique( $t_cleanup['disk'] ) as $t_path ) {
	# The LFS object store is a third root the suite may have written into.
	$t_lfs_root_td = rtrim( (string)config_get_global( 'git_lfs_root', '' ), '/' );
	if( $t_path !== '' && is_dir( $t_path )
	 && ( strpos( $t_path, $t_storage_root ) === 0 || strpos( $t_path, (string)$t_worktree_root ) === 0
	   || ( $t_lfs_root_td !== '' && strpos( $t_path, $t_lfs_root_td ) === 0 ) ) ) {
		exec( 'rm -rf ' . escapeshellarg( $t_path ) );
	}
}
foreach( $t_cleanup['tmp'] as $t_path ) {
	if( is_dir( $t_path ) && strpos( $t_path, sys_get_temp_dir() ) === 0 ) {
		exec( 'rm -rf ' . escapeshellarg( $t_path ) );
	}
}
echo "Removed test projects, documents, repositories, and disk state.\n";

echo "\n── Result: {$g_pass} passed, {$g_fail} failed ──────────────────────────\n";
exit( $g_fail === 0 ? 0 : 1 );
