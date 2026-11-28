<?php
namespace Mantis\tests\Mantis;

require_api( 'repository_api.php' );
require_api( 'file_dwg_api.php' );

/** Behavioural storage tests; only disposable projects and temporary Git stores. */
class RepositoryAssociationTest extends MantisCoreBase {
	private $root;
	private $projects = array();
	private $repositories = array();
	private $documents = array();
	private $saved = array();
	private $environment = array();

	protected function setUp(): void {
		parent::setUp();
		self::login();
		$this->root = sys_get_temp_dir() . '/doctis-associations-' . bin2hex( random_bytes( 8 ) );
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

	private function document( int $p_project ): int {
		$t_dwg = new \DwgData();
		$t_dwg->project_id = $p_project;
		$t_dwg->creator_id = auth_get_current_user_id();
		$t_dwg->category_id = 0;
		$t_dwg->summary = $t_dwg->title = 'Repository association test';
		$t_dwg->description = 'Synthetic content';
		$t_dwg->revision_date = $t_dwg->release_date = $t_dwg->due_date = 1;
		$t_id = (int)$t_dwg->create();
		$this->documents[] = $t_id;
		return $t_id;
	}

	private function upload( int $p_document, string $p_content = 'first' ): array {
		$t_tmp = $this->root . '/upload.txt';
		file_put_contents( $t_tmp, $p_content );
		return file_dwg_primary_add( $p_document, auth_get_current_user_id(), $t_tmp,
			'file.txt', strlen( $p_content ), 'text/plain', '', 'content/' . $p_document . '.txt' );
	}

	/** Simulate a pre-feature backup: keep files/history, remove only the binding. */
	private function legacy( int $p_project ): void {
		db_query( 'DELETE FROM {project_repository} WHERE project_id=' . db_param(), array( $p_project ) );
		config_delete( 'repository_storage_used', ALL_USERS, $p_project );
		config_delete( 'repository_association_history', ALL_USERS, $p_project );
		repository_association_clear_cache();
	}

	public function testReadingAndMetadataOnlyReparentingDoNotBindOrCreateStorage(): void {
		$a = $this->project(); $b = $this->project(); $child = $this->project( $a );
		$repo = $this->repository( $a );
		$this->document( $child );
		$this->assertSame( $repo, repository_id_for_project( $child ) );
		$this->assertFalse( repository_user_can_clone( $child ) );
		$this->assertSame( 0, repository_id_linked_to_project( $child ) );
		project_hierarchy_add( $child, $b );
		project_hierarchy_remove( $child, $a );
		$this->assertSame( 0, repository_id_for_project( $child ) );
		$this->assertSame( 0, repository_id_linked_to_project( $child ) );
	}

	public function testUploadAndDraftRemainInOriginalStoreAfterAddingAndUnlinkingParents(): void {
		$a = $this->project(); $b = $this->project(); $child = $this->project( $a );
		$repo = $this->repository( $a ); $other = $this->repository( $b );
		$doc = $this->document( $child );
		$first = $this->upload( $doc );
		$this->assertSame( $repo, repository_id_linked_to_project( $child ) );
		$this->assertFalse( repository_project_owns( $child, $repo ) );
		project_hierarchy_add( $child, $b );
		project_hierarchy_remove( $child, $a );
		$this->assertSame( $repo, repository_id_for_project( $child ) );
		$this->assertSame( 'first', file_dwg_primary_get_content( $doc )['content'] );
		$draft = $this->upload( $doc, 'second' );
		$this->assertNotSame( $first['git_sha'], $draft['git_sha'] );
		$this->assertSame( $first['git_sha'], file_dwg_primary_get( $doc )['git_sha'] );
		$this->assertSame( $draft['git_sha'], file_dwg_primary_draft_get( $doc )['git_sha'] );
		$this->assertFileDoesNotExist( repository_bare_path( $other ) );
		$this->assertSame( $repo, config_get( 'repository_association_history', array(), ALL_USERS, $child )[0]['repository_id'] );
	}

	public function testRegistrationWithoutUploadBindsExistingContentAndTree(): void {
		$a = $this->project(); $child = $this->project( $a ); $tree_project = $this->project( $a );
		$repo = $this->repository( $a );
		$source_doc = $this->document( $a ); $file = $this->upload( $source_doc );
		# A second registration uses a distinct existing file path.
		$paths = repository_ensure_on_disk( $repo );
		file_put_contents( $paths['worktree'] . '/pushed.txt', 'pushed' );
		exec( 'git -C ' . escapeshellarg( $paths['worktree'] ) . ' add pushed.txt' );
		exec( 'git -C ' . escapeshellarg( $paths['worktree'] ) . ' commit -qm pushed' );
		exec( 'git -C ' . escapeshellarg( $paths['worktree'] ) . ' push -q origin HEAD' );
		$doc = $this->document( $child );
		file_dwg_primary_register( $doc, auth_get_current_user_id(), 'pushed.txt' );
		$this->assertSame( $repo, repository_id_linked_to_project( $child ) );
		$this->assertSame( 'pushed', file_dwg_primary_get_content( $doc )['content'] );
		$tree = $this->document( $tree_project );
		file_dwg_primary_register( $tree, auth_get_current_user_id(), '', $file['git_sha'], '', true, '', array( 'allow_tree' => true, 'frozen' => true ) );
		$this->assertSame( $repo, repository_id_linked_to_project( $tree_project ) );
		$this->assertTrue( file_dwg_primary_is_tree( file_dwg_primary_get( $tree ) ) );
	}

	public function testLegacyDescendantsArePreservedBeforeAnAncestorChangesParent(): void {
		$a = $this->project(); $b = $this->project(); $mid = $this->project( $a ); $child = $this->project( $mid );
		$repo = $this->repository( $a ); $this->repository( $b );
		$doc = $this->document( $child ); $this->upload( $doc ); $this->upload( $doc, 'draft' );
		$this->legacy( $child );
		project_hierarchy_add( $mid, $b );
		project_hierarchy_remove( $mid, $a );
		$this->assertSame( $repo, repository_id_linked_to_project( $child ) );
		$this->assertSame( 0, repository_id_linked_to_project( $mid ) );
		$this->assertSame( 'first', file_dwg_primary_get_content( $doc )['content'] );
	}

	public function testConflictingParentStoresRequireSelectionButRepeatedSameStoreDoesNot(): void {
		$a = $this->project(); $b = $this->project(); $child = $this->project( $a );
		$repo = $this->repository( $a ); $other = $this->repository( $b );
		project_hierarchy_add( $child, $b );
		$this->assertSame( 'ambiguous', repository_association_state( $child )['problem'] );
		$this->assertSame( 0, repository_id_for_project( $child ) );
		try {
			repository_id_for_project_or_create( $child );
			$this->fail( 'Ambiguous first use must not pick a parent.' );
		} catch( \Mantis\Exceptions\ClientException $e ) {
			$this->assertSame( 0, repository_id_linked_to_project( $child ) );
		}
		repository_link_project( $child, $repo );
		$this->assertSame( $repo, repository_id_for_project( $child ) );
		$alias = $this->project(); repository_link_project( $alias, $repo );
		$shared = $this->project( $a ); project_hierarchy_add( $shared, $alias );
		$this->assertSame( '', repository_association_state( $shared )['problem'] );
		$this->assertSame( $repo, repository_id_for_project( $shared ) );
	}

	public function testRepositoryMembershipStopsAtDifferentStoreAndIncludesCrossFamilyBindings(): void {
		$a = $this->project(); $mid = $this->project( $a ); $child = $this->project( $mid );
		$repo = $this->repository( $a ); $other = $this->repository( $mid );
		$this->assertNotContains( $child, repository_project_ids( $repo ) );
		$this->assertContains( $child, repository_project_ids( $other ) );
		repository_link_project( $child, $repo );
		$this->assertContains( $child, repository_project_ids( $repo ) );
		$this->assertNotContains( $child, repository_project_ids( $other ) );
	}

	public function testBackfillIsReadOnlyReviewableAndRejectsStalePreview(): void {
		$a = $this->project(); $child = $this->project( $a ); $repo = $this->repository( $a );
		$doc = $this->document( $child ); $this->upload( $doc ); $this->legacy( $child );
		$report = repository_association_report();
		$this->assertSame( 0, repository_id_linked_to_project( $child ) );
		$item = array_values( array_filter( $report, static fn( $x ) => $x['project_id'] === $child ) )[0];
		$this->assertSame( 'ready', $item['status'] );
		$this->assertSame( $repo, $item['repository_id'] );
		$this->assertSame( 1, repository_association_apply_report( $report ) );
		$this->assertSame( 0, repository_association_apply_report( repository_association_report() ) );
		$this->expectException( \Mantis\Exceptions\ClientException::class );
		repository_association_apply_report( $report );
	}

	public function testMissingLegacyContentBlocksHierarchyEditWithoutChangingLinks(): void {
		$a = $this->project(); $child = $this->project( $a ); $b = $this->project();
		$this->repository( $a ); $doc = $this->document( $child ); $this->upload( $doc ); $this->legacy( $child );
		db_query( 'UPDATE {dwg_primary_file} SET git_sha=' . db_param() . ' WHERE dwg_id=' . db_param(), array( str_repeat( 'a', 40 ), $doc ) );
		$this->assertSame( 'blocked', repository_association_review( $child )['status'] );
		try {
			project_hierarchy_add( $child, $b ); $this->fail( 'Missing objects must block the edit.' );
		} catch( \Mantis\Exceptions\ClientException $e ) {
			$this->assertNotContains( $child, project_hierarchy_get_subprojects( $b, true ) );
			$this->assertContains( $child, project_hierarchy_get_subprojects( $a, true ) );
		}
	}

	public function testContentAssociationCannotBeChangedAndHistoricalCommitsRemainEvidence(): void {
		$a = $this->project(); $child = $this->project( $a ); $b = $this->project();
		$repo = $this->repository( $a ); $other = $this->repository( $b );
		$doc = $this->document( $child ); $this->upload( $doc );
		db_query( 'DELETE FROM {dwg_primary_file} WHERE dwg_id=' . db_param(), array( $doc ) );
		$this->legacy( $child );
		$this->assertSame( 'ready', repository_association_review( $child )['status'] );
		try {
			repository_link_project( $child, $other ); $this->fail( 'Historical content cannot be redirected.' );
		} catch( \Mantis\Exceptions\ClientException $e ) {
			$this->assertSame( $repo, repository_id_linked_to_project( $child ) );
		}
	}

	public function testLfsPayloadRemainsAccessibleAfterReparenting(): void {
		$a = $this->project(); $b = $this->project(); $child = $this->project( $a );
		$repo = $this->repository( $a ); $this->repository( $b );
		$bytes = 'synthetic LFS payload'; $oid = hash( 'sha256', $bytes );
		$doc = $this->document( $child ); $this->upload( $doc, git_lfs_pointer( $oid, strlen( $bytes ) ) );
		$path = git_lfs_object_path( $repo, $oid ); mkdir( dirname( $path ), 0700, true ); file_put_contents( $path, $bytes );
		project_hierarchy_add( $child, $b ); project_hierarchy_remove( $child, $a );
		$content = file_dwg_primary_get_content( $doc );
		$this->assertSame( $path, $content['file'] );
		$this->assertSame( $bytes, file_get_contents( $content['file'] ) );
	}

	public function testConcurrentFirstUseCreatesOneRepositoryAndOneStableBinding(): void {
		$parent = $this->project(); $child = $this->project( $parent );
		$script = $this->root . '/first-use.php';
		file_put_contents( $script, '<?php require ' . var_export( dirname( __DIR__, 2 ) . '/core.php', true )
			. '; require_api("repository_api.php"); echo repository_id_for_project_or_create(' . $child . ');' );
		$processes = array();
		for( $i = 0; $i < 2; $i++ ) {
			$proc = proc_open( array( PHP_BINARY, $script ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			$this->assertIsResource( $proc );
			$processes[] = array( $proc, $pipes );
		}
		$ids = array();
		foreach( $processes as list( $proc, $pipes ) ) {
			$output = stream_get_contents( $pipes[1] ); $errors = stream_get_contents( $pipes[2] );
			fclose( $pipes[1] ); fclose( $pipes[2] );
			$this->assertSame( 0, proc_close( $proc ), $errors . $output );
			$ids[] = (int)$output;
		}
		$this->repositories[] = $ids[0];
		$this->assertGreaterThan( 0, $ids[0] );
		$this->assertSame( $ids[0], $ids[1] );
		repository_association_clear_cache();
		$this->assertSame( $ids[0], repository_id_linked_to_project( $child ) );
		$this->assertSame( 1, (int)db_result( db_query( 'SELECT COUNT(*) FROM {repository} WHERE owner_project_id=' . db_param(), array( $parent ) ) ) );
	}

	public function testFailedWriteKeepsItsBindingForRetryInsteadOfFollowingANewParent(): void {
		$a = $this->project(); $b = $this->project(); $child = $this->project( $a );
		$repo = $this->repository( $a ); $this->repository( $b ); $doc = $this->document( $child );
		$bad_root = $this->root . '/not-a-directory'; file_put_contents( $bad_root, 'fixture' );
		config_set_global( 'git_storage_root', $bad_root );
		try {
			$this->upload( $doc ); $this->fail( 'The fixture must prevent a Git write.' );
		} catch( \Mantis\Exceptions\ServiceException $e ) {
			$this->assertSame( $repo, repository_id_linked_to_project( $child ) );
		}
		config_set_global( 'git_storage_root', $this->root . '/store' );
		project_hierarchy_add( $child, $b ); project_hierarchy_remove( $child, $a );
		$this->upload( $doc, 'retry' );
		$this->assertSame( $repo, repository_id_for_project( $child ) );
		$this->assertSame( 'retry', file_dwg_primary_get_content( $doc )['content'] );
	}

	public function testBackfillFindsTheActualStoreAfterAnOldHierarchyOnlyMove(): void {
		$a = $this->project(); $b = $this->project(); $child = $this->project( $a );
		$repo = $this->repository( $a ); $this->repository( $b );
		$doc = $this->document( $child ); $this->upload( $doc ); $this->legacy( $child );
		# Simulate an old-version reparenting, which did not preserve storage.
		db_query( 'UPDATE {project_hierarchy} SET parent_id=' . db_param() . ' WHERE child_id=' . db_param(), array( $b, $child ) );
		project_hierarchy_clear_cache();
		$this->assertNotSame( $repo, repository_id_for_project( $child ) );
		$this->assertSame( $repo, repository_association_review( $child )['repository_id'] );
		repository_association_apply_report( repository_association_report() );
		$this->assertSame( 'first', file_dwg_primary_get_content( $doc )['content'] );
	}

	public function testCopiedRepositoriesRequireExplicitLegacySelection(): void {
		$a = $this->project(); $b = $this->project(); $child = $this->project( $a );
		$repo = $this->repository( $a ); $copy = $this->repository( $b );
		$doc = $this->document( $child ); $this->upload( $doc );
		repository_adopt( $copy, repository_bare_path( $repo ) ); $this->legacy( $child );
		db_query( 'INSERT INTO {project_hierarchy} (child_id,parent_id,inherit_parent) VALUES (' . db_param() . ',' . db_param() . ',1)', array( $child, $b ) );
		project_hierarchy_clear_cache();
		$this->assertSame( 'blocked', repository_association_review( $child )['status'] );
		$this->assertSame( 0, repository_association_apply_report( repository_association_report() ) );
		$this->assertSame( 0, repository_id_linked_to_project( $child ) );
		repository_link_project( $child, $repo );
		$this->assertSame( $repo, repository_id_linked_to_project( $child ) );
		$this->assertSame( 'first', file_dwg_primary_get_content( $doc )['content'] );
	}

	public function testBackfillRollsBackAllAssignmentsIfAnAuditWriteCannotBeMade(): void {
		$a = $this->project(); $first = $this->project( $a ); $second = $this->project( $a );
		$this->repository( $a );
		foreach( array( $first, $second ) as $t_project ) {
			$this->upload( $this->document( $t_project ) ); $this->legacy( $t_project );
		}
		$report = repository_association_report();
		config_set( 'repository_association_history', 'invalid-audit-data', ALL_USERS, $second );
		try {
			repository_association_apply_report( $report ); $this->fail( 'Invalid audit data must prevent saving.' );
		} catch( \Mantis\Exceptions\ServiceException $e ) {
			$this->assertSame( 0, repository_id_linked_to_project( $first ) );
			$this->assertSame( 0, repository_id_linked_to_project( $second ) );
		}
		config_delete( 'repository_association_history', ALL_USERS, $second );
	}

	public function testLegacyLfsAssociationRequiresTheRegisteredPayloadToBePresent(): void {
		$a = $this->project(); $child = $this->project( $a ); $repo = $this->repository( $a );
		$bytes = 'legacy payload'; $oid = hash( 'sha256', $bytes );
		$this->upload( $this->document( $child ), git_lfs_pointer( $oid, strlen( $bytes ) ) );
		$this->legacy( $child );
		$this->assertSame( 'blocked', repository_association_review( $child )['status'] );
		$path = git_lfs_object_path( $repo, $oid ); mkdir( dirname( $path ), 0700, true );
		file_put_contents( $path, $bytes );
		$this->assertSame( 'ready', repository_association_review( $child )['status'] );
		repository_association_apply_report( repository_association_report() );
		$this->assertSame( $repo, repository_id_linked_to_project( $child ) );
	}
}
