<?php
namespace Mantis\tests\Mantis;

require_api( 'repository_api.php' );
require_api( 'file_dwg_api.php' );

/** Behavioural storage tests; only disposable projects and temporary Git stores. */
class RepositorySubmoduleTest extends MantisCoreBase {
	private $root;
	private $projects = array();
	private $repositories = array();
	private $documents = array();
	private $saved = array();
	private $environment = array();

	protected function setUp(): void {
		parent::setUp();
		self::login();
		$this->root = sys_get_temp_dir() . '/doctis-submodules-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->root, 0700 );
		foreach( array( 'git_storage_root', 'git_worktree_root', 'git_lfs_root', 'enable_email_notification' ) as $t_key ) {
			$this->saved[$t_key] = config_get_global( $t_key );
		}
		foreach( array( 'git_storage_root' => 'store', 'git_worktree_root' => 'work', 'git_lfs_root' => 'lfs' ) as $t_key => $t_dir ) {
			mkdir( $this->root . '/' . $t_dir );
			config_set_global( $t_key, $this->root . '/' . $t_dir );
		}
		config_set_global( 'enable_email_notification', OFF );
		foreach( array( 'HOME', 'GIT_AUTHOR_NAME', 'GIT_COMMITTER_NAME', 'GIT_AUTHOR_EMAIL', 'GIT_COMMITTER_EMAIL' ) as $t_key ) {
			$this->environment[$t_key] = getenv( $t_key );
		}
		repository_association_clear_cache();
	}

	protected function tearDown(): void {
		foreach( $this->documents as $t_id ) {
			$t_document_id = (int)dwg_get_field( $t_id, 'document_id' );
			foreach( array( 'dwg_primary_file', 'dwg_primary_draft' ) as $t_table ) {
				db_param_push();
				db_query( 'DELETE FROM {' . $t_table . '} WHERE dwg_id=' . db_param(), array( $t_id ) );
			}
			dwg_delete( $t_id );
			db_query( 'DELETE FROM {documents} WHERE id=' . db_param(), array( $t_document_id ) );
		}
		foreach( array_reverse( $this->projects ) as $t_id ) {
			db_query( 'DELETE FROM {project_hierarchy} WHERE child_id=' . db_param() . ' OR parent_id=' . db_param(), array( $t_id, $t_id ) );
			db_query( 'DELETE FROM {project_repository} WHERE project_id=' . db_param(), array( $t_id ) );
			config_delete( 'repository_storage_used', ALL_USERS, $t_id );
			project_hierarchy_clear_cache();
			project_delete( $t_id );
		}
		foreach( array_unique( $this->repositories ) as $t_id ) {
			db_query( 'DELETE FROM {project_repository} WHERE repository_id=' . db_param(), array( $t_id ) );
			db_query( 'DELETE FROM {repository} WHERE id=' . db_param(), array( $t_id ) );
			unset( $GLOBALS['g_cache_repository'][$t_id] );
		}
		foreach( $this->saved as $t_key => $t_value ) {
			config_set_global( $t_key, $t_value );
		}
		foreach( $this->environment as $t_key => $t_value ) {
			putenv( $t_value === false ? $t_key : $t_key . '=' . $t_value );
		}
		$t_iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root,
			\FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach( $t_iterator as $t_file ) {
			$t_file->isDir() && !$t_file->isLink() ? rmdir( $t_file->getPathname() ) : unlink( $t_file->getPathname() );
		}
		rmdir( $this->root );
		repository_association_clear_cache();
		parent::tearDown();
	}

	private function project( int $p_parent = 0 ): int {
		$t_id = (int)project_create( 'association-' . bin2hex( random_bytes( 6 ) ), '', 10 );
		$this->projects[] = $t_id;
		if( $p_parent ) {
			project_hierarchy_add( $t_id, $p_parent );
		}
		return $t_id;
	}

	private function repository( int $p_project ): int {
		$t_id = repository_create( 'Association fixture', $p_project );
		$this->repositories[] = $t_id;
		return $t_id;
	}

	private function seed( int $p_id, string $p_content = 'content', array $p_files = array(), array $p_links = array() ): string {
		repository_ensure_on_disk( $p_id );
		$t_bare = repository_bare_path( $p_id );
		list( $t_branch, $t_head ) = repository_submodule_head( $t_bare );
		$t_index = $this->root . '/seed-index';
		@unlink( $t_index );
		$t_env = array( 'GIT_INDEX_FILE' => $t_index, 'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
			'GIT_COMMITTER_NAME' => 'Fixture', 'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid' );
		repository_submodule_git( $t_bare, array( 'read-tree', $t_head !== '' ? $t_head : '--empty' ), '', $t_env );
		$t_blob = trim( repository_submodule_git( $t_bare, array( 'hash-object', '-w', '--stdin' ), $p_content ) );
		repository_submodule_git( $t_bare, array( 'update-index', '--add', '--cacheinfo', '100644,' . $t_blob . ',README.txt' ), '', $t_env );
		foreach( $p_files as $t_path => $t_contents ) {
			$t_blob = trim( repository_submodule_git( $t_bare, array( 'hash-object', '-w', '--stdin' ), $t_contents ) );
			repository_submodule_git( $t_bare, array( 'update-index', '--add', '--cacheinfo', '100644,' . $t_blob . ',' . $t_path ), '', $t_env );
		}
		foreach( $p_links as $t_path => $t_sha ) {
			repository_submodule_git( $t_bare, array( 'update-index', '--add', '--cacheinfo', '160000,' . $t_sha . ',' . $t_path ), '', $t_env );
		}
		$t_tree = trim( repository_submodule_git( $t_bare, array( 'write-tree' ), '', $t_env ) );
		$t_commit = trim( repository_submodule_git( $t_bare, array_merge( array( 'commit-tree', $t_tree ),
			$t_head !== '' ? array( '-p', $t_head ) : array() ), 'Fixture content', $t_env ) );
		repository_submodule_git( $t_bare, array( 'update-ref', $t_branch, $t_commit ) );
		@unlink( $t_index );
		return $t_commit;
	}

	public function testAutomaticTopologyPinnedVersionsAndExplicitRefresh(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$this->seed( $ra, 'parent' );
		$first = $this->seed( $rb, 'child one' );
		project_hierarchy_add( $b, $a );
		$report = repository_submodule_report();
		$this->assertSame( 'current', $report[$ra]['state'] );
		$this->assertSame( $first, $report[$ra]['entries'][$rb]['sha'] );
		$parent = $report[$ra]['head'];
		$this->assertStringContainsString( '160000 commit ' . $first,
			repository_submodule_git( repository_bare_path( $ra ), array( 'ls-tree', '-r', 'HEAD' ) ) );
		$this->assertSame( 'parent', repository_submodule_git( repository_bare_path( $ra ), array( 'show', 'HEAD:README.txt' ) ) );
		$next = $this->seed( $rb, 'child two' );
		repository_submodule_report( true );
		$this->assertSame( $first, repository_submodule_report()[$ra]['entries'][$rb]['sha'] );
		$this->assertSame( $parent, repository_submodule_report()[$ra]['head'] );
		repository_submodule_report( true, $ra );
		$this->assertSame( $next, repository_submodule_report()[$ra]['entries'][$rb]['sha'] );
		$new_parent = repository_submodule_report()[$ra]['head'];
		repository_submodule_report( true, $ra );
		$this->assertSame( $new_parent, repository_submodule_report()[$ra]['head'] );
		$this->assertStringContainsString( $first, repository_submodule_git( repository_bare_path( $rb ),
			array( 'for-each-ref', '--format=%(objectname)', 'refs/doctis/submodules/' ) ) );
		$this->assertSame( '', repository_submodule_git( repository_bare_path( $rb ), array( 'for-each-ref', '--format=%(refname)', 'refs/doctis/approved/' ) ) );
		project_hierarchy_remove( $b, $a );
		$this->assertSame( array(), repository_submodule_report()[$ra]['entries'] );
		$this->assertSame( $rb, repository_id_for_project( $b ) );
		$this->assertStringContainsString( $first, repository_submodule_git( repository_bare_path( $ra ), array( 'ls-tree', '-r', $parent ) ) );
		$this->assertStringContainsString( $next, repository_submodule_git( repository_bare_path( $rb ),
			array( 'for-each-ref', '--format=%(objectname)', 'refs/doctis/submodules/' ) ) );
	}

	public function testRecursiveCheckoutUsesRecordedChildAndGrandchildVersions(): void {
		$a = $this->project(); $b = $this->project(); $c = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b ); $rc = $this->repository( $c );
		$this->seed( $ra, 'parent' ); $this->seed( $rb, 'child' ); $this->seed( $rc, 'grandchild' );
		project_hierarchy_add( $c, $b );
		project_hierarchy_add( $b, $a );
		foreach( array( $rb, $rc ) as $id ) {
			symlink( repository_bare_path( $id ), $this->root . '/store/repo-r' . $id . '.git' );
		}
		$t_clone = $this->root . '/checkout';
		$t_command = 'git -c protocol.file.allow=always clone --recurse-submodules '
			. escapeshellarg( repository_bare_path( $ra ) ) . ' ' . escapeshellarg( $t_clone ) . ' 2>&1';
		exec( $t_command, $t_output, $t_code );
		$this->assertSame( 0, $t_code, implode( "\n", $t_output ) );
		$t_child_path = $t_clone . '/' . repository_submodule_report()[$ra]['entries'][$rb]['path'];
		$t_grandchild_path = $t_child_path . '/' . repository_submodule_report()[$rb]['entries'][$rc]['path'];
		$this->assertSame( 'child', file_get_contents( $t_child_path . '/README.txt' ) );
		$this->assertSame( 'grandchild', file_get_contents( $t_grandchild_path . '/README.txt' ) );
		$this->seed( $rc, 'later grandchild' );
		repository_submodule_git( repository_bare_path( $rc ), array( 'gc', '--prune=now' ) );
		$this->assertSame( 'grandchild', file_get_contents( $t_grandchild_path . '/README.txt' ) );
	}

	public function testSharedStoresDeduplicateEdgesAndKeepRemainingParents(): void {
		$a = $this->project(); $b = $this->project(); $a2 = $this->project(); $b2 = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		repository_link_project( $a2, $ra ); repository_link_project( $b2, $rb );
		$this->seed( $ra ); $this->seed( $rb );
		project_hierarchy_add( $b, $a ); project_hierarchy_add( $b2, $a2 );
		$this->assertCount( 1, repository_submodule_report()[$ra]['entries'] );
		project_hierarchy_remove( $b, $a );
		$this->assertCount( 1, repository_submodule_report()[$ra]['entries'] );
		project_hierarchy_remove( $b2, $a2 );
		$this->assertCount( 0, repository_submodule_report()[$ra]['entries'] );
		project_hierarchy_add( $a2, $a );
		$this->assertSame( 'current', repository_submodule_report()[$ra]['state'] );
		$this->assertCount( 0, repository_submodule_report()[$ra]['entries'] );
	}

	public function testEmptyChildWaitsThenRetryAddsItWithoutCreatingDummyContent(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$original = $this->seed( $ra );
		project_hierarchy_add( $b, $a );
		$this->assertSame( 'pending', repository_submodule_report()[$ra]['state'] );
		$this->assertSame( $original, repository_submodule_report()[$ra]['head'] );
		$this->assertFalse( is_dir( repository_bare_path( $rb ) ) );
		$this->seed( $rb );
		repository_submodule_report( true );
		$this->assertSame( 'current', repository_submodule_report()[$ra]['state'] );
		$this->assertCount( 1, repository_submodule_report()[$ra]['entries'] );
	}

	public function testRepositoryCycleBlocksGitWithoutRejectingProjectHierarchy(): void {
		$a = $this->project(); $b = $this->project(); $c = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		repository_link_project( $c, $ra );
		$this->seed( $ra ); $this->seed( $rb );
		project_hierarchy_add( $b, $a );
		$before = repository_submodule_report()[$ra]['head'];
		project_hierarchy_add( $c, $b );
		$this->assertSame( 'blocked', repository_submodule_report()[$ra]['state'] );
		$this->assertSame( 'blocked', repository_submodule_report()[$rb]['state'] );
		$this->assertSame( $before, repository_submodule_head( repository_bare_path( $ra ) )[1] );
		$this->assertContains( $c, project_hierarchy_get_subprojects( $b, true ) );
	}

	public function testManualSubmoduleSurvivesManagedAddAndUnlink(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$child = $this->seed( $rb );
		$manual = "# Maintainer notes\n[submodule \"manual\"]\n\tpath = vendor/manual\n\turl = https://example.invalid/manual.git\n";
		$this->seed( $ra, 'parent', array( '.gitmodules' => $manual ), array( 'vendor/manual' => $child ) );
		project_hierarchy_add( $b, $a );
		$this->assertSame( 'current', repository_submodule_report()[$ra]['state'] );
		$this->assertStringContainsString( 'Maintainer notes', repository_submodule_git( repository_bare_path( $ra ), array( 'show', 'HEAD:.gitmodules' ) ) );
		$head = repository_submodule_head( repository_bare_path( $ra ) )[1];
		repository_submodule_report( true );
		$this->assertSame( $head, repository_submodule_head( repository_bare_path( $ra ) )[1] );
		project_hierarchy_remove( $b, $a );
		$config = repository_submodule_git( repository_bare_path( $ra ), array( 'show', 'HEAD:.gitmodules' ) );
		$this->assertStringContainsString( 'https://example.invalid/manual.git', $config );
		$this->assertStringNotContainsString( 'doctis-r', $config );
		$this->assertStringContainsString( '160000 commit ' . $child, repository_submodule_git( repository_bare_path( $ra ), array( 'ls-tree', '-r', 'HEAD' ) ) );
	}

	public function testExistingContentCollisionBlocksInsteadOfOverwriting(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$this->seed( $rb );
		$path = 'projects/' . repository_basename( $rb ) . '/existing.txt';
		$head = $this->seed( $ra, 'parent', array( $path => 'preserve me' ) );
		project_hierarchy_add( $b, $a );
		$status = repository_submodule_report()[$ra];
		$this->assertSame( 'blocked', $status['state'] );
		$this->assertSame( 'submodule_path_collision', $status['message'] );
		$this->assertSame( $head, repository_submodule_head( repository_bare_path( $ra ) )[1] );
		$this->assertSame( 'preserve me', repository_submodule_git( repository_bare_path( $ra ), array( 'show', 'HEAD:' . $path ) ) );
	}

	public function testRenameKeepsCheckoutPathAndCredentialFreeIdentityUrl(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$this->seed( $ra ); $this->seed( $rb ); project_hierarchy_add( $b, $a );
		$old = repository_submodule_report()[$ra]['entries'][$rb];
		project_update( $b, 'Renamed child ' . $b, '', 10, 10, '', true, 0, false );
		repository_submodule_report( true );
		$this->assertSame( $old, repository_submodule_report()[$ra]['entries'][$rb] );
		$this->assertSame( '../repo-r' . $rb . '.git', $old['url'] );
	}

	public function testConcurrentParentPushIsPreservedAndRetrySucceeds(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$this->seed( $ra ); $this->seed( $rb ); project_hierarchy_add( $b, $a );
		$this->seed( $rb, 'new version' );
		$bin = $this->root . '/bin'; mkdir( $bin );
		$wrapper = <<<'SH'
#!/bin/sh
if [ "$1" = "--git-dir=$DOCTIS_RACE_BARE" ] && [ "$2" = update-ref ] && [ "$3" = -m ] && [ ! -e "$DOCTIS_RACE_FLAG" ]; then
    touch "$DOCTIS_RACE_FLAG"
    old=$(/usr/bin/git "$1" rev-parse HEAD)
    tree=$(/usr/bin/git "$1" rev-parse 'HEAD^{tree}')
    new=$(printf 'Concurrent operator commit\n' | GIT_AUTHOR_NAME=Operator GIT_AUTHOR_EMAIL=operator@example.invalid GIT_COMMITTER_NAME=Operator GIT_COMMITTER_EMAIL=operator@example.invalid /usr/bin/git "$1" commit-tree "$tree" -p "$old")
    /usr/bin/git "$1" update-ref HEAD "$new" "$old"
fi
exec /usr/bin/git "$@"
SH;
		file_put_contents( $bin . '/git', $wrapper ); chmod( $bin . '/git', 0700 );
		$path = getenv( 'PATH' );
		putenv( 'DOCTIS_RACE_BARE=' . repository_bare_path( $ra ) );
		putenv( 'DOCTIS_RACE_FLAG=' . $this->root . '/raced' );
		putenv( 'PATH=' . $bin . ':' . $path );
		try {
			$result = repository_submodule_report( true, $ra );
		} finally {
			putenv( 'PATH=' . $path ); putenv( 'DOCTIS_RACE_BARE' ); putenv( 'DOCTIS_RACE_FLAG' );
		}
		$this->assertSame( 'blocked', $result[$ra]['state'] );
		$this->assertStringContainsString( 'Concurrent operator commit', repository_submodule_git( repository_bare_path( $ra ), array( 'log', '-1', '--format=%s' ) ) );
		$operator = repository_submodule_head( repository_bare_path( $ra ) )[1];
		$result = repository_submodule_report( true, $ra );
		$this->assertSame( 'current', $result[$ra]['state'] );
		$this->assertSame( $operator, trim( repository_submodule_git( repository_bare_path( $ra ), array( 'rev-parse', 'HEAD^' ) ) ) );
	}

	public function testRolledBackHierarchyDoesNotWriteGit(): void {
		global $g_db;
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$head = $this->seed( $ra ); $this->seed( $rb );
		$g_db->StartTrans();
		try {
			project_hierarchy_add( $b, $a );
			$this->assertSame( $head, repository_submodule_head( repository_bare_path( $ra ) )[1] );
		} finally {
			$g_db->FailTrans(); $g_db->CompleteTrans(); project_hierarchy_clear_cache();
		}
		repository_submodule_report( true );
		$this->assertSame( $head, repository_submodule_head( repository_bare_path( $ra ) )[1] );
		$this->assertCount( 0, repository_submodule_report()[$ra]['entries'] );
	}

	public function testRetainedPinSurvivesSourceHistoryRewriteAndGarbageCollection(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$this->seed( $ra ); $first = $this->seed( $rb, 'historical child' );
		project_hierarchy_add( $b, $a );
		$bare = repository_bare_path( $rb );
		$parent = repository_submodule_head( repository_bare_path( $ra ) )[1];
		$ref = 'refs/doctis/submodules/r' . $ra . '/' . $first;
		repository_submodule_git( $bare, array( 'update-ref', '-d', $ref ) );
		repository_submodule_report( true );
		$this->assertSame( $first, trim( repository_submodule_git( $bare, array( 'rev-parse', $ref ) ) ) );
		$this->assertSame( $parent, repository_submodule_head( repository_bare_path( $ra ) )[1] );
		$tree = trim( repository_submodule_git( $bare, array( 'mktree' ) ) );
		$identity = array( 'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid',
			'GIT_COMMITTER_NAME' => 'Fixture', 'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid' );
		$orphan = trim( repository_submodule_git( $bare, array( 'commit-tree', $tree ), 'Replacement history', $identity ) );
		repository_submodule_git( $bare, array( 'update-ref', 'HEAD', $orphan ) );
		repository_submodule_git( $bare, array( 'reflog', 'expire', '--expire=now', '--all' ) );
		repository_submodule_git( $bare, array( 'gc', '--prune=now' ) );
		$this->assertSame( 'historical child', repository_submodule_git( $bare, array( 'show', $first . ':README.txt' ) ) );
		$this->assertSame( $first, repository_submodule_report()[$ra]['entries'][$rb]['sha'] );
		$this->assertStringContainsString( 'retained', repository_remove( $rb )['refused'] );
	}

	public function testReviewedPinsAreFrozenDuringApplyAndParentChangesAreRefused(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		$this->seed( $ra ); $this->seed( $rb ); project_hierarchy_add( $b, $a );
		$chosen = $this->seed( $rb, 'reviewed child' );
		$preview = repository_submodule_report( false, $ra )[$ra];
		$selection = array( 'head' => $preview['head'], 'branch' => $preview['branch'],
			'pins' => array_map( static fn( $p_entry ) => $p_entry['sha'], $preview['entries'] ) );
		$this->seed( $rb, 'later concurrent child' );
		$result = repository_submodule_report( true, $ra, array( $ra => $selection ) );
		$this->assertSame( 'current', $result[$ra]['state'] );
		$this->assertSame( $chosen, repository_submodule_report()[$ra]['entries'][$rb]['sha'] );
		$preview = repository_submodule_report( false, $ra )[$ra];
		$selection['head'] = $preview['head'];
		$this->seed( $ra, 'concurrent parent' );
		$result = repository_submodule_report( true, $ra, array( $ra => $selection ) );
		$this->assertSame( 'blocked', $result[$ra]['state'] );
		$this->assertSame( 'stale_parent', $result[$ra]['message'] );
	}

	public function testDocumentUploadPreservesExistingCompositionAndServerWorktree(): void {
		$a = $this->project(); $b = $this->project();
		$ra = $this->repository( $a ); $rb = $this->repository( $b );
		repository_ensure_on_disk( $ra );
		$child = $this->seed( $rb ); project_hierarchy_add( $b, $a );
		$document = new \DwgData();
		$document->project_id = $a; $document->creator_id = auth_get_current_user_id();
		$document->category_id = 0; $document->summary = $document->title = 'Submodule upload fixture';
		$document->description = 'Synthetic';
		$document->revision_date = $document->release_date = $document->due_date = 1;
		$id = (int)$document->create(); $this->documents[] = $id;
		$tmp = $this->root . '/upload.txt'; file_put_contents( $tmp, 'uploaded content' );
		file_dwg_primary_add( $id, auth_get_current_user_id(), $tmp, 'upload.txt', 16, 'text/plain', '', 'content/upload.txt' );
		$this->assertSame( 'uploaded content', repository_submodule_git( repository_bare_path( $ra ), array( 'show', 'HEAD:content/upload.txt' ) ) );
		$this->assertSame( $child, repository_submodule_report()[$ra]['entries'][$rb]['sha'] );
		$this->assertSame( 'current', repository_submodule_report()[$ra]['state'] );
		$this->assertFileExists( repository_worktree_path( $ra ) . '/.gitmodules' );
	}
}
