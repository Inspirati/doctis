<?php
namespace Mantis\tests\Mantis;
require_api( 'repository_api.php' );

/** Guards and fault lifetime, using isolated synthetic database records. */
class RepositoryTestingTest extends MantisCoreBase {
	private $run;
	private $projects = array();
	private $enabled;
	private $root;
	private $saved = array();

	protected function setUp(): void {
		parent::setUp(); self::login();
		$this->root = sys_get_temp_dir() . '/doctis-test-controls-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->root, 0700 );
		foreach( array( 'git_storage_root' => 'store', 'git_worktree_root' => 'work', 'git_lfs_root' => 'lfs' ) as $t_option => $t_subdir ) {
			$this->saved[$t_option] = config_get_global( $t_option );
			mkdir( $this->root . '/' . $t_subdir, 0700 );
			config_set_global( $t_option, $this->root . '/' . $t_subdir );
		}
		repository_association_clear_cache();
		$this->enabled = config_get_global( 'repository_testing_enabled' );
		config_set_global( 'repository_testing_enabled', ON );
		$this->run = repository_testing_action( 'start', array() );
		$_SERVER['HTTP_X_DOCTIS_TEST_RUN'] = $this->run['id'];
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_X_DOCTIS_TEST_RUN'] );
		foreach( $this->projects as $t_id ) {
			project_delete( $t_id );
			db_param_push(); db_query( 'DELETE FROM {repository} WHERE owner_project_id=' . db_param(), array( $t_id ) );
		}
		foreach( array( '.json', '.fault' ) as $t_suffix ) { @unlink( repository_testing_root() . '/' . $this->run['id'] . $t_suffix ); }
		config_set_global( 'repository_testing_enabled', $this->enabled );
		foreach( $this->saved as $t_option => $t_value ) { config_set_global( $t_option, $t_value ); }
		$t_items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach( $t_items as $t_item ) {
			$t_item->isDir() && !$t_item->isLink() ? rmdir( $t_item->getPathname() ) : unlink( $t_item->getPathname() );
		}
		rmdir( $this->root ); repository_association_clear_cache();
		parent::tearDown();
	}

	private function project(): int {
		$t_id = (int)project_create( $this->run['prefix'] . '-' . bin2hex( random_bytes( 4 ) ), '', VS_PUBLIC );
		$this->projects[] = $t_id;
		repository_testing_action( 'register', array( 'run' => $this->run['id'], 'projects' => array( $t_id ) ) );
		return $t_id;
	}

	public function testDisabledFlagIgnoresEvenMalformedRunHeaders(): void {
		config_set_global( 'repository_testing_enabled', OFF );
		$_SERVER['HTTP_X_DOCTIS_TEST_RUN'] = '../../invalid';
		repository_testing_checkpoint( 'audit', 1 );
		$this->assertFalse( repository_testing_enabled() );
	}

	public function testUnregisteredProjectCannotBeMutated(): void {
		$this->expectException( \RuntimeException::class );
		repository_testing_action( 'legacy', array( 'run' => $this->run['id'], 'project' => ALL_PROJECTS ) );
	}

	public function testForeignRunCannotBeRead(): void {
		$this->expectException( \RuntimeException::class );
		repository_testing_state( '../../invalid' );
	}

	public function testOneShotAuditFailureRollsBackRepositoryAndBinding(): void {
		$t_project = $this->project();
		repository_testing_action( 'fault', array( 'run' => $this->run['id'], 'project' => $t_project, 'point' => 'audit', 'mode' => 'throw' ) );
		try {
			repository_create( 'Synthetic fault fixture', $t_project );
			$this->fail( 'Injected audit failure was not reached' );
		} catch( \RuntimeException $t_error ) {
			$this->assertStringContainsString( 'Injected', $t_error->getMessage() );
		}
		$this->assertSame( 0, repository_id_linked_to_project( $t_project ) );
		db_param_push();
		$this->assertSame( 0, (int)db_result( db_query( 'SELECT COUNT(*) FROM {repository} WHERE owner_project_id=' . db_param(), array( $t_project ) ) ) );
		$t_repository = repository_create( 'Synthetic retry fixture', $t_project );
		$this->assertGreaterThan( 0, $t_repository );
		$this->assertSame( $t_repository, repository_id_linked_to_project( $t_project ) );
	}

	public function testDelaysAreBoundedAndFinishExpiresTheRun(): void {
		$t_project = $this->project();
		$t_fault = repository_testing_action( 'fault', array( 'run' => $this->run['id'], 'project' => $t_project,
			'point' => 'before_store', 'mode' => 'delay', 'milliseconds' => 999999 ) );
		$this->assertSame( 15000, $t_fault['milliseconds'] );
		repository_testing_action( 'finish', array( 'run' => $this->run['id'] ) );
		$this->assertFileDoesNotExist( repository_testing_root() . '/' . $this->run['id'] . '.fault' );
		$this->expectException( \RuntimeException::class );
		repository_testing_state( $this->run['id'] );
	}

	public function testUnrelatedProjectsDoNotTriggerTheFixtureFault(): void {
		$t_project = $this->project();
		repository_testing_action( 'fault', array( 'run' => $this->run['id'], 'project' => $t_project, 'point' => 'audit', 'mode' => 'throw' ) );
		repository_testing_checkpoint( 'audit', ALL_PROJECTS );
		$t_status = repository_testing_action( 'fault_status', array( 'run' => $this->run['id'] ) );
		$this->assertTrue( $t_status['armed'] );
	}

	public function testObjectFaultModesRestoreExactBytes(): void {
		require_api( 'git_lfs_api.php' );
		$t_project = $this->project();
		$t_repository = repository_create( 'Synthetic object fault', $t_project );
		repository_ensure_on_disk( $t_repository );
		$t_bytes = 'Synthetic binary object ' . random_bytes( 32 );
		$t_oid = hash( 'sha256', $t_bytes );
		$t_path = git_lfs_object_path( $t_repository, $t_oid );
		mkdir( dirname( $t_path ), 0700, true ); file_put_contents( $t_path, $t_bytes );
		$t_args = array( 'run' => $this->run['id'], 'project' => $t_project, 'oid' => $t_oid );
		foreach( array( 'missing', 'truncate', 'same_size' ) as $t_mode ) {
			try {
				$t_result = repository_testing_action( 'lfs_fault', $t_args + array( 'mode' => $t_mode ) );
				if( $t_mode === 'missing' ) { $this->assertFalse( $t_result['exists'] ); }
				else {
					$this->assertSame( $t_mode === 'truncate' ? 0 : strlen( $t_bytes ), $t_result['size'] );
					$this->assertNotSame( $t_bytes, file_get_contents( $t_path ) );
				}
			} finally {
				repository_testing_action( 'lfs_repair', $t_args );
			}
			$this->assertSame( $t_bytes, file_get_contents( $t_path ) );
		}
		unlink( $t_path );
	}

	public function testPrimaryEvidenceFaultCanBeRepairedWithoutLosingRegistration(): void {
		require_api( 'file_dwg_api.php' );
		$t_project = $this->project();
		$t_document = new \DwgData();
		$t_document->project_id = $t_project;
		$t_document->creator_id = auth_get_current_user_id();
		$t_document->category_id = 0;
		$t_document->title = $t_document->summary = 'Synthetic primary fault';
		$t_document->description = 'Synthetic fixture';
		$t_document->revision_date = $t_document->release_date = $t_document->due_date = 1;
		$t_id = (int)$t_document->create();
		$t_tmp = tempnam( sys_get_temp_dir(), 'fixture-' ); file_put_contents( $t_tmp, 'Synthetic primary bytes' );
		try {
			file_dwg_primary_add( $t_id, auth_get_current_user_id(), $t_tmp, 'file.txt', filesize( $t_tmp ), 'text/plain' );
			$t_original = file_dwg_primary_get( $t_id );
			$t_args = array( 'run' => $this->run['id'], 'project' => $t_project, 'document' => $t_id );
			foreach( array( 'missing_commit', 'missing_path' ) as $t_mode ) {
				try {
					repository_testing_action( 'corrupt_primary', $t_args + array( 'mode' => $t_mode ) );
					$this->assertFalse( repository_association_verify( repository_id_for_project( $t_project ), repository_association_evidence( $t_project ) ) );
				} finally {
					repository_testing_action( 'repair_primary', $t_args );
				}
				$this->assertEquals( $t_original, file_dwg_primary_get( $t_id ) );
				$this->assertSame( 'Synthetic primary bytes', file_dwg_primary_get_content( $t_id )['content'] );
			}
		} finally {
			@unlink( $t_tmp );
			dwg_delete( $t_id );
		}
	}

	public function testSchemaEvidenceReturnsOnlyDigests(): void {
		$t_result = repository_testing_action( 'schema', array( 'run' => $this->run['id'] ) );
		$this->assertCount( 13, $t_result );
		foreach( $t_result as $t_digest ) { $this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/D', $t_digest ); }
	}

	public function testNonRegularModulesFaultPreservesTheOriginalTree(): void {
		$t_project = $this->project();
		$t_repository = repository_create( 'Synthetic modules fault', $t_project );
		repository_ensure_on_disk( $t_repository );
		$t_bare = repository_bare_path( $t_repository );
		$t_blob = trim( repository_submodule_git( $t_bare, array( 'hash-object', '-w', '--stdin' ), 'ordinary fixture file' ) );
		$t_tree = trim( repository_submodule_git( $t_bare, array( 'mktree' ), '100644 blob ' . $t_blob . "\tREADME.txt\n" ) );
		$t_env = array( 'GIT_AUTHOR_NAME' => 'Fixture', 'GIT_COMMITTER_NAME' => 'Fixture',
			'GIT_AUTHOR_EMAIL' => 'fixture@example.invalid', 'GIT_COMMITTER_EMAIL' => 'fixture@example.invalid' );
		$t_head = trim( repository_submodule_git( $t_bare, array( 'commit-tree', $t_tree ), 'Initial fixture', $t_env ) );
		list( $t_branch ) = repository_submodule_head( $t_bare );
		repository_submodule_git( $t_bare, array( 'update-ref', $t_branch, $t_head ) );
		try {
			$t_fault = repository_testing_action( 'nonregular_modules', array( 'run' => $this->run['id'], 'project' => $t_project ) );
			$this->assertSame( $t_head, $t_fault['before'] );
			$this->assertSame( 'ordinary fixture file', repository_submodule_git( $t_bare, array( 'show', 'HEAD:README.txt' ) ) );
			$this->assertStringStartsWith( '120000 blob ', repository_submodule_git( $t_bare, array( 'ls-tree', 'HEAD', '.gitmodules' ) ) );
			$this->expectExceptionMessage( 'gitmodules_not_regular' );
			repository_submodule_reconcile_store( $t_repository, array(), false, true );
		} finally {
			repository_submodule_git( $t_bare, array( 'update-ref', $t_branch, $t_head ) );
		}
	}
}
