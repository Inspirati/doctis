<?php
namespace Mantis\tests\Mantis;
require_api( 'repository_api.php' );

/** Guards and fault lifetime, using isolated synthetic database records. */
class RepositoryTestingTest extends MantisCoreBase {
	private $run;
	private $projects = array();
	private $enabled;

	protected function setUp(): void {
		parent::setUp(); self::login();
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
}
