<?php
# Explicitly enabled development diagnostics and bounded repository fault points.
# No effect on ordinary requests; disabled by default on every installation.

function repository_testing_enabled(): bool {
	return (int)config_get( 'repository_testing_enabled', OFF, ALL_USERS, ALL_PROJECTS ) === ON;
}

/** Private run state is independent of any user-supplied filesystem path. */
function repository_testing_root(): string {
	$t_key = hash( 'sha256', config_get_global( 'database_name' ) . ':' . config_get_global( 'crypto_master_salt' ) );
	$t_root = sys_get_temp_dir() . '/doctis-repository-tests-' . substr( $t_key, 0, 24 );
	if( !is_dir( $t_root ) && !mkdir( $t_root, 0700 ) && !is_dir( $t_root ) ) {
		throw new \RuntimeException( 'Cannot create private test state.' );
	}
	if( is_link( $t_root ) || fileowner( $t_root ) !== posix_geteuid() ) {
		throw new \RuntimeException( 'Unsafe test state directory.' );
	}
	return $t_root;
}

function repository_testing_state( string $p_id ): array {
	if( !preg_match( '/^[a-f0-9]{32}$/D', $p_id ) ) {
		throw new \RuntimeException( 'Invalid run identifier.' );
	}
	$t_path = repository_testing_root() . '/' . $p_id . '.json';
	$t_state = is_file( $t_path ) && !is_link( $t_path ) ? json_decode( file_get_contents( $t_path ), true ) : null;
	if( !is_array( $t_state ) || $t_state['expires'] < time() ) {
		throw new \RuntimeException( 'Test run is missing or expired.' );
	}
	return $t_state;
}

function repository_testing_save( array $p_state ): void {
	$t_path = repository_testing_root() . '/' . $p_state['id'] . '.json';
	$t_temp = tempnam( repository_testing_root(), 'state-' );
	try {
		if( file_put_contents( $t_temp, json_encode( $p_state, JSON_THROW_ON_ERROR ) ) === false || !rename( $t_temp, $t_path ) ) {
			throw new \RuntimeException( 'Cannot save test state.' );
		}
	} finally {
		if( is_file( $t_temp ) ) { unlink( $t_temp ); }
	}
}

function repository_testing_project( array $p_state, int $p_project ): void {
	if( !in_array( $p_project, $p_state['projects'], true ) || !project_exists( $p_project )
		|| strpos( project_get_name( $p_project ), $p_state['prefix'] ) !== 0 ) {
		throw new \RuntimeException( 'Operation is outside the synthetic fixture.' );
	}
}

function repository_testing_store( array $p_state, int $p_repository ): string {
	$t_row = repository_get_row( $p_repository );
	if( !$t_row ) { throw new \RuntimeException( 'Fixture store does not exist.' ); }
	repository_testing_project( $p_state, (int)$t_row['owner_project_id'] );
	$t_bare = repository_bare_path( $p_repository );
	$t_root = realpath( config_get_global( 'git_storage_root' ) );
	if( !$t_root || is_link( $t_bare ) || realpath( $t_bare ) !== $t_bare
		|| strpos( $t_bare, $t_root . '/' ) !== 0 ) {
		throw new \RuntimeException( 'Fixture store path is not canonical.' );
	}
	return $t_bare;
}

/** One-shot, bounded failpoints require a run header and administrator identity. */
function repository_testing_checkpoint( string $p_point, int $p_project ): void {
	$t_run = $_SERVER['HTTP_X_DOCTIS_TEST_RUN'] ?? '';
	if( $t_run === '' || !repository_testing_enabled() ) { return; }
	$t_user = $GLOBALS['g_repository_submodule_actor'] ?? ( auth_is_user_authenticated() ? auth_get_current_user_id() : 0 );
	if( !$t_user || !access_has_global_level( ADMINISTRATOR, $t_user ) ) { return; }
	$t_state = repository_testing_state( $t_run );
	if( (int)$t_state['user'] !== (int)$t_user ) { throw new \RuntimeException( 'Test run belongs to another administrator.' ); }
	if( !in_array( $p_project, $t_state['projects'], true ) ) { return; }
	repository_testing_project( $t_state, $p_project );
	$t_path = repository_testing_root() . '/' . $t_run . '.fault';
	$t_handle = @fopen( $t_path, 'r+' );
	if( $t_handle === false ) { return; }
	try {
		flock( $t_handle, LOCK_EX );
		$t_fault = json_decode( stream_get_contents( $t_handle ), true );
		if( !is_array( $t_fault ) || $t_fault['expires'] < time() || $t_fault['point'] !== $p_point
			|| (int)$t_fault['project'] !== $p_project || empty( $t_fault['armed'] ) ) { return; }
		$t_fault['armed'] = false;
		$t_fault['hit'] = microtime( true );
		ftruncate( $t_handle, 0 ); rewind( $t_handle );
		fwrite( $t_handle, json_encode( $t_fault ) ); fflush( $t_handle );
		flock( $t_handle, LOCK_UN );
		if( $t_fault['mode'] === 'throw' ) {
			throw new \RuntimeException( 'Injected repository test failure at ' . $p_point );
		}
		usleep( (int)$t_fault['milliseconds'] * 1000 );
	} finally {
		fclose( $t_handle );
	}
}

/** Detailed read-only evidence; never returns document or LFS payload bytes. */
function repository_testing_diagnose( int $p_project ): array {
	$t_evidence = repository_association_evidence( $p_project );
	$t_candidates = array();
	$t_rows = db_query( 'SELECT id FROM {repository} ORDER BY id' );
	while( $t_row = db_fetch_array( $t_rows ) ) {
		$t_id = (int)$t_row['id'];
		$t_bare = repository_bare_path( $t_id );
		$t_missing = array();
		foreach( $t_evidence['commits'] as $t_sha ) {
			if( !preg_match( '/^[a-f0-9]{40}$/D', $t_sha ) || trim( repository_submodule_git( $t_bare,
				array( 'cat-file', '-t', $t_sha ), '', array(), true ) ) !== 'commit' ) { $t_missing[] = $t_sha; }
		}
		$t_paths = array();
		foreach( $t_evidence['files'] as $t_file ) {
			$t_spec = $t_file['git_sha'] . ( $t_file['git_path'] === '' ? '^{tree}' : ':' . $t_file['git_path'] );
			$t_type = repository_submodule_git( $t_bare, array( 'cat-file', '-t', $t_spec ), '', array(), true );
			if( !in_array( trim( $t_type ), array( 'blob', 'tree' ), true ) ) { $t_paths[] = $t_file; }
		}
		$t_candidates[] = array( 'id' => $t_id, 'exists' => is_dir( $t_bare ),
			'matches' => repository_association_verify( $t_id, $t_evidence ), 'missing_commits' => $t_missing, 'missing_paths' => $t_paths );
	}
	return array( 'project' => $p_project, 'state' => repository_association_state( $p_project ),
		'evidence' => $t_evidence, 'candidates' => $t_candidates );
}

function repository_testing_snapshot(): array {
	$t_projects = array();
	foreach( repository_association_graph() as $t_id => $t_item ) {
		$t_projects[$t_id] = $t_item + array( 'name' => project_get_name( $t_id ),
			'audit' => config_get( 'repository_association_history', array(), ALL_USERS, $t_id ),
			'used' => repository_association_used( $t_id ) );
	}
	$t_stores = array();
	$t_rows = db_query( 'SELECT id, owner_project_id FROM {repository} ORDER BY id' );
	while( $t_row = db_fetch_array( $t_rows ) ) {
		$t_id = (int)$t_row['id']; $t_bare = repository_bare_path( $t_id );
		$t_stores[$t_id] = $t_row + array( 'head' => repository_submodule_head( $t_bare ),
			'refs' => repository_submodule_git( $t_bare, array( 'for-each-ref', '--format=%(refname) %(objectname)' ), '', array(), true ),
			'policy' => is_dir( $t_bare ) ? repository_get_push_policy( $t_bare ) : '' );
	}
	return array( 'projects' => $t_projects, 'repositories' => $t_stores,
		'notifications' => config_get( 'enable_email_notification' ),
		'queued_mail' => (int)db_result( db_query( 'SELECT COUNT(*) FROM {email}' ) ),
		'php' => PHP_VERSION, 'git' => trim( (string)shell_exec( 'git --version' ) ) );
}

/** Only named operations on run-owned records/stores are supported. */
function repository_testing_action( string $p_action, array $p_args ): array {
	if( $p_action === 'start' ) {
		$t_id = bin2hex( random_bytes( 16 ) );
		$t_state = array( 'id' => $t_id, 'prefix' => 'RT' . substr( $t_id, 0, 8 ), 'user' => auth_get_current_user_id(),
			'expires' => time() + 86400, 'projects' => array(), 'users' => array(), 'saved' => array() );
		repository_testing_save( $t_state );
		return $t_state;
	}
	$t_state = repository_testing_state( (string)( $p_args['run'] ?? '' ) );
	if( (int)$t_state['user'] !== auth_get_current_user_id() ) { throw new \RuntimeException( 'Run belongs to another user.' ); }
	if( $p_action === 'snapshot' ) { return repository_testing_snapshot(); }
	if( $p_action === 'schema' ) {
		$t_tables = array();
		foreach( array( 'project', 'project_hierarchy', 'project_repository', 'repository', 'dwg', 'documents', 'dwg_primary_file',
			'dwg_primary_draft', 'dwg_history', 'user', 'company', 'license', 'config' ) as $t_name ) {
			$t_query = db_query( 'SHOW CREATE TABLE ' . db_get_table( $t_name ) );
			$t_result = db_fetch_array( $t_query );
			$t_definition = array_values( $t_result )[1];
			$t_tables[$t_name] = hash( 'sha256', preg_replace( '/ AUTO_INCREMENT=\d+/', '', $t_definition ) );
		}
		return $t_tables;
	}
	if( $p_action === 'diagnose' ) { return repository_testing_diagnose( (int)$p_args['project'] ); }
	if( $p_action === 'register' ) {
		foreach( $p_args['projects'] as $t_id ) {
			$t_id = (int)$t_id;
			if( !project_exists( $t_id ) || strpos( project_get_name( $t_id ), $t_state['prefix'] ) !== 0 ) {
				throw new \RuntimeException( 'Project does not belong to this test prefix.' );
			}
			$t_state['projects'][] = $t_id;
		}
		$t_state['projects'] = array_values( array_unique( $t_state['projects'] ) );
		repository_testing_save( $t_state ); return $t_state;
	}
	if( $p_action === 'user' ) {
		$t_roles = array( 'viewer' => VIEWER, 'reporter' => REPORTER, 'developer' => DEVELOPER, 'manager' => MANAGER );
		if( !isset( $t_roles[$p_args['role']] ) || strlen( (string)$p_args['password'] ) < 12 ) { throw new \RuntimeException( 'Invalid synthetic role/password.' ); }
		$t_name = strtolower( $t_state['prefix'] ) . '-' . substr( $p_args['role'], 0, 3 );
		if( user_get_id_by_name( $t_name ) !== false ) { throw new \RuntimeException( 'Synthetic user already exists.' ); }
		$t_cookie = user_create( $t_name, $p_args['password'], '', $t_roles[$p_args['role']] );
		$t_user = (int)user_get_id_by_cookie( $t_cookie );
		$t_state['users'][] = $t_user; repository_testing_save( $t_state );
		return array( 'id' => $t_user, 'username' => $t_name );
	}
	if( $p_action === 'language' ) {
		if( !in_array( $p_args['language'], array( 'english', 'hindi' ), true ) ) { throw new \RuntimeException( 'Unknown test language.' ); }
		user_pref_set_pref( auth_get_current_user_id(), 'language', $p_args['language'], ALL_PROJECTS, false );
		return array( 'language' => $p_args['language'] );
	}
	if( $p_action === 'fault_status' ) {
		$t_path = repository_testing_root() . '/' . $t_state['id'] . '.fault';
		$t_handle = @fopen( $t_path, 'r' );
		if( $t_handle === false ) { return array(); }
		try {
			flock( $t_handle, LOCK_SH );
			$t_fault = json_decode( stream_get_contents( $t_handle ), true );
			return is_array( $t_fault ) ? $t_fault : array();
		} finally {
			fclose( $t_handle );
		}
	}
	if( $p_action === 'fault_clear' || $p_action === 'finish' ) {
		@unlink( repository_testing_root() . '/' . $t_state['id'] . '.fault' );
		if( $p_action === 'finish' ) {
			$t_state['expires'] = time() - 1; repository_testing_save( $t_state );
		}
		return array( 'cleared' => true );
	}
	$t_project = (int)( $p_args['project'] ?? 0 );
	repository_testing_project( $t_state, $t_project );
	if( $p_action === 'details' ) {
		$t_out = array();
		foreach( array( 'dwg_primary_file', 'dwg_primary_draft', 'dwg_history' ) as $t_table ) {
			db_param_push();
			$t_result = db_query( 'SELECT f.* FROM {' . $t_table . '} f JOIN {dwg} d ON d.id=f.dwg_id WHERE d.project_id=' . db_param() . ' ORDER BY f.id', array( $t_project ) );
			$t_out[$t_table] = array();
			while( $t_row = db_fetch_array( $t_result ) ) { $t_out[$t_table][] = $t_row; }
		}
		return $t_out;
	}
	if( $p_action === 'corrupt_primary' || $p_action === 'repair_primary' ) {
		$t_document = (int)$p_args['document'];
		if( (int)dwg_get_field( $t_document, 'project_id' ) !== $t_project ) { throw new \RuntimeException( 'Document is outside the fixture.' ); }
		$t_key = 'primary-' . $t_document;
		if( $p_action === 'corrupt_primary' ) {
			if( isset( $t_state['saved'][$t_key] ) ) { throw new \RuntimeException( 'Repair existing primary fault first.' ); }
			db_param_push();
			$t_query = db_query( 'SELECT id, git_sha, git_path FROM {dwg_primary_file} WHERE dwg_id=' . db_param(), array( $t_document ) );
			$t_row = db_fetch_array( $t_query );
			if( !$t_row ) { throw new \RuntimeException( 'No primary to fault.' ); }
			if( !in_array( $p_args['mode'], array( 'missing_commit', 'missing_path' ), true ) ) { throw new \RuntimeException( 'Unknown primary fault.' ); }
			$t_state['saved'][$t_key] = $t_row; repository_testing_save( $t_state );
			$t_new = $t_row;
			if( $p_args['mode'] === 'missing_commit' ) { $t_new['git_sha'] = str_repeat( 'f', 40 ); }
			else { $t_new['git_path'] = '__repository_test_missing_path__'; }
		} else {
			$t_new = $t_state['saved'][$t_key] ?? null;
			if( !$t_new ) { throw new \RuntimeException( 'No saved primary fault.' ); }
		}
		db_param_push();
		db_query( 'UPDATE {dwg_primary_file} SET git_sha=' . db_param() . ', git_path=' . db_param() . ' WHERE id=' . db_param(),
			array( $t_new['git_sha'], $t_new['git_path'], (int)$t_new['id'] ) );
		if( $p_action === 'repair_primary' ) { unset( $t_state['saved'][$t_key] ); repository_testing_save( $t_state ); }
		return array( 'repaired' => $p_action === 'repair_primary' );
	}
	if( $p_action === 'membership' ) {
		$t_user = (int)$p_args['user'];
		if( !in_array( $t_user, $t_state['users'], true ) ) { throw new \RuntimeException( 'Not a test user.' ); }
		if( !in_array( (int)$p_args['level'], array( VIEWER, REPORTER, DEVELOPER, MANAGER ), true ) ) { throw new \RuntimeException( 'Invalid access level.' ); }
		project_add_user( $t_project, $t_user, (int)$p_args['level'] ); return array( 'added' => true );
	}
	if( $p_action === 'fault' ) {
		if( !in_array( $p_args['point'], array( 'first_use', 'audit', 'before_store', 'after_store', 'before_publish' ), true )
			|| !in_array( $p_args['mode'], array( 'throw', 'delay' ), true ) ) { throw new \RuntimeException( 'Unknown fault.' ); }
		$t_fault = array( 'point' => $p_args['point'], 'mode' => $p_args['mode'], 'project' => $t_project,
			'milliseconds' => max( 0, min( 15000, (int)( $p_args['milliseconds'] ?? 0 ) ) ), 'armed' => true, 'expires' => time() + 60 );
		$t_path = repository_testing_root() . '/' . $t_state['id'] . '.fault';
		file_put_contents( $t_path, json_encode( $t_fault ), LOCK_EX ); chmod( $t_path, 0600 ); return $t_fault;
	}
	if( $p_action === 'legacy' ) {
		db_param_push(); db_query( 'DELETE FROM {project_repository} WHERE project_id=' . db_param(), array( $t_project ) );
		config_delete( 'repository_storage_used', ALL_USERS, $t_project );
		config_delete( 'repository_association_history', ALL_USERS, $t_project );
		repository_association_clear_cache(); return repository_testing_diagnose( $t_project );
	}
	if( $p_action === 'transaction' ) {
		$t_parent = (int)$p_args['parent']; repository_testing_project( $t_state, $t_parent );
		global $g_db;
		$t_before = repository_testing_snapshot();
		$g_db->StartTrans();
		try { project_hierarchy_add( $t_project, $t_parent ); }
		finally {
			if( empty( $p_args['commit'] ) ) { $g_db->FailTrans(); }
			$g_db->CompleteTrans(); project_hierarchy_clear_cache();
		}
		return array( 'before' => $t_before, 'after' => repository_testing_snapshot() );
	}
	$t_id = repository_id_for_project( $t_project );
	$t_bare = repository_testing_store( $t_state, $t_id );
	if( $p_action === 'nonregular_modules' ) {
		list( $t_branch, $t_head ) = repository_submodule_head( $t_bare );
		$t_entries = repository_submodule_git( $t_bare, array( 'ls-tree', '-z', $t_head ) );
		$t_entries = array_filter( explode( "\0", $t_entries ), static fn( $p_entry ) => $p_entry !== '' && substr( $p_entry, -12 ) !== "\t.gitmodules" );
		$t_blob = trim( repository_submodule_git( $t_bare, array( 'hash-object', '-w', '--stdin' ), '__synthetic_target__' ) );
		$t_entries[] = '120000 blob ' . $t_blob . "\t.gitmodules";
		$t_tree = trim( repository_submodule_git( $t_bare, array( 'mktree', '-z' ), implode( "\0", $t_entries ) . "\0" ) );
		$t_env = array( 'GIT_AUTHOR_NAME' => 'Repository test', 'GIT_COMMITTER_NAME' => 'Repository test',
			'GIT_AUTHOR_EMAIL' => 'repository-test@example.invalid', 'GIT_COMMITTER_EMAIL' => 'repository-test@example.invalid' );
		$t_sha = trim( repository_submodule_git( $t_bare, array( 'commit-tree', $t_tree, '-p', $t_head ), 'Synthetic invalid modules type', $t_env ) );
		repository_submodule_git( $t_bare, array( 'update-ref', $t_branch, $t_sha, $t_head ) );
		return array( 'before' => $t_head, 'sha' => $t_sha );
	}
	if( $p_action === 'remove_store' ) { return repository_remove( $t_id, !empty( $p_args['force'] ) ); }
	if( $p_action === 'lfs_fault' || $p_action === 'lfs_repair' ) {
		require_api( 'git_lfs_api.php' );
		$t_oid = (string)$p_args['oid'];
		if( !git_lfs_oid_valid( $t_oid ) ) { throw new \RuntimeException( 'Invalid object identifier.' ); }
		$t_path = git_lfs_object_path( $t_id, $t_oid );
		$t_root = realpath( git_lfs_repo_root( $t_id ) );
		$t_parent = realpath( dirname( $t_path ) );
		if( !$t_root || !$t_parent || strpos( $t_parent, $t_root . '/' ) !== 0 || is_link( $t_path ) ) { throw new \RuntimeException( 'Unsafe fixture object path.' ); }
		$t_key = 'lfs-' . $t_id . '-' . $t_oid;
		$t_backup = repository_testing_root() . '/' . $t_state['id'] . '-' . $t_key;
		if( $p_action === 'lfs_fault' ) {
			if( isset( $t_state['saved'][$t_key] ) || !is_file( $t_path ) || filesize( $t_path ) > 2097152 ) { throw new \RuntimeException( 'Object missing, too large or already faulted.' ); }
			if( !in_array( $p_args['mode'], array( 'missing', 'truncate', 'same_size' ), true ) ) { throw new \RuntimeException( 'Unknown object fault.' ); }
			if( !copy( $t_path, $t_backup ) ) { throw new \RuntimeException( 'Cannot save fixture object.' ); }
			chmod( $t_backup, 0600 );
			$t_state['saved'][$t_key] = true; repository_testing_save( $t_state );
			if( $p_args['mode'] === 'missing' ) { unlink( $t_path ); }
			else {
				$t_size = filesize( $t_path );
				file_put_contents( $t_path, $p_args['mode'] === 'truncate' ? '' : str_repeat( "\0", $t_size ) );
			}
		} else {
			if( empty( $t_state['saved'][$t_key] ) || !is_file( $t_backup ) || !copy( $t_backup, $t_path ) ) { throw new \RuntimeException( 'Cannot restore fixture object.' ); }
			unlink( $t_backup ); unset( $t_state['saved'][$t_key] ); repository_testing_save( $t_state );
		}
		clearstatcache( true, $t_path );
		return array( 'exists' => is_file( $t_path ), 'size' => is_file( $t_path ) ? filesize( $t_path ) : null );
	}
	if( $p_action === 'maintenance_commit' ) {
		list( $t_branch, $t_head ) = repository_submodule_head( $t_bare );
		$t_tree = trim( repository_submodule_git( $t_bare, array( 'rev-parse', $t_head . '^{tree}' ) ) );
		$t_env = array( 'GIT_AUTHOR_NAME' => 'Repository test', 'GIT_COMMITTER_NAME' => 'Repository test',
			'GIT_AUTHOR_EMAIL' => 'repository-test@example.invalid', 'GIT_COMMITTER_EMAIL' => 'repository-test@example.invalid' );
		$t_sha = trim( repository_submodule_git( $t_bare, array( 'commit-tree', $t_tree, '-p', $t_head ), 'Synthetic maintenance commit', $t_env ) );
		repository_submodule_git( $t_bare, array( 'update-ref', $t_branch, $t_sha, $t_head ) );
		return array( 'sha' => $t_sha );
	}
	if( $p_action === 'gc' ) {
		repository_submodule_git( $t_bare, array( 'reflog', 'expire', '--expire=now', '--all' ) );
		repository_submodule_git( $t_bare, array( 'gc', '--prune=now' ) ); return array( 'complete' => true );
	}
	if( $p_action === 'remove_retention' ) {
		$t_parent = (int)$p_args['parent']; repository_testing_project( $t_state, $t_parent );
		$t_refs = repository_submodule_git( $t_bare, array( 'for-each-ref', '--format=%(refname)',
			'refs/doctis/submodules/r' . repository_id_for_project( $t_parent ) . '/' ) );
		foreach( array_filter( explode( "\n", trim( $t_refs ) ) ) as $t_ref ) {
			repository_submodule_git( $t_bare, array( 'update-ref', '-d', $t_ref ) );
		}
		return array( 'removed' => count( array_filter( explode( "\n", trim( $t_refs ) ) ) ) );
	}
	throw new \RuntimeException( 'Unknown named test operation.' );
}
