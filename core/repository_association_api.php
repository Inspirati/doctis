<?php
# Doctis — persistent project storage associations, independent of hierarchy.

use Mantis\Exceptions\ClientException;
use Mantis\Exceptions\ServiceException;

/** Invalidate the request-local graph after a project, link or binding changes. */
function repository_association_clear_cache(): void {
	$GLOBALS['g_cache_repository_association_graph'] = null;
}

/** Keep association rows and their audit metadata together, including nesting. */
function repository_association_transaction( callable $p_action ) {
	global $g_db;
	$g_db->StartTrans();
	try {
		return $p_action();
	} catch( \Throwable $t_error ) {
		$g_db->FailTrans();
		config_flush_cache();
		throw $t_error;
	} finally {
		$g_db->CompleteTrans();
		repository_association_clear_cache();
	}
}

/**
 * Serialise first binding, backfill and hierarchy edits across PHP workers.
 * The named lock uses the application database connection, not a host setting.
 * Re-entrant because creation and hierarchy preservation also establish links.
 */
function repository_association_with_lock( callable $p_action ) {
	global $g_repository_association_lock_depth;
	if( !empty( $g_repository_association_lock_depth ) ) {
		return $p_action();
	}
	$t_name = 'doctis-repo-' . sha1( config_get_global( 'database_name' ) . ':' . db_get_table( 'project_repository' ) );
	db_param_push();
	$t_locked = db_result( db_query( 'SELECT GET_LOCK(' . db_param() . ', 30)', array( $t_name ) ) );
	if( (int)$t_locked !== 1 ) {
		throw new ServiceException( 'Repository associations are busy. Retry the operation.', ERROR_GENERIC );
	}
	$g_repository_association_lock_depth = 1;
	require_api( 'project_hierarchy_api.php' );
	$GLOBALS['g_cache_repository'] = array();
	project_clear_cache();
	project_hierarchy_clear_cache();
	try {
		$t_result = $p_action();
		# Git follows committed DB state. A failed Git update must not pretend
		# the already saved hierarchy was rolled back; status offers retry.
		try {
			repository_submodule_drain();
		} catch( \Throwable $t_error ) {
			error_log( 'Doctis submodule reconciliation pending: ' . $t_error->getMessage() );
		}
		return $t_result;
	} finally {
		$g_repository_association_lock_depth = 0;
		db_param_push();
		db_query( 'SELECT RELEASE_LOCK(' . db_param() . ')', array( $t_name ) );
	}
}

/** Read all parent relationships, including disabled projects, without writes. */
function repository_association_graph(): array {
	if( isset( $GLOBALS['g_cache_repository_association_graph'] ) ) {
		return $GLOBALS['g_cache_repository_association_graph'];
	}
	$t_graph = array();
	$t_result = db_query( 'SELECT p.id, pr.repository_id FROM {project} p'
		. ' LEFT JOIN {project_repository} pr ON pr.project_id=p.id' );
	while( $t_row = db_fetch_array( $t_result ) ) {
		$t_graph[(int)$t_row['id']] = array( 'repository_id' => (int)$t_row['repository_id'], 'parents' => array() );
	}
	$t_result = db_query( 'SELECT child_id, parent_id FROM {project_hierarchy} ORDER BY parent_id' );
	while( $t_row = db_fetch_array( $t_result ) ) {
		if( isset( $t_graph[(int)$t_row['child_id']] ) ) {
			$t_graph[(int)$t_row['child_id']]['parents'][] = (int)$t_row['parent_id'];
		}
	}
	$GLOBALS['g_cache_repository_association_graph'] = $t_graph;
	return $t_graph;
}

/**
 * A bound repository is authoritative. Otherwise consider every parent branch.
 * Ambiguity is represented as data so ordinary pages can offer a selection.
 * No page read or clone establishes an association.
 */
function repository_association_state( int $p_project_id ): array {
	$t_graph = repository_association_graph();
	$t_repos = $t_roots = $t_problems = array();
	$t_walk = function( int $p_id, array $p_path ) use ( &$t_walk, $t_graph, &$t_repos, &$t_roots, &$t_problems ): void {
		if( isset( $p_path[$p_id] ) || !isset( $t_graph[$p_id] ) ) {
			$t_problems[] = 'invalid_hierarchy';
			return;
		}
		$p_path[$p_id] = true;
		$t_repo = $t_graph[$p_id]['repository_id'];
		if( $t_repo > 0 ) {
			if( repository_get_row( $t_repo ) === false ) {
				$t_problems[] = 'missing_repository';
			} else {
				$t_repos[$t_repo] = $t_repo;
			}
			return;
		}
		if( !$t_graph[$p_id]['parents'] ) {
			$t_roots[$p_id] = $p_id;
		}
		foreach( $t_graph[$p_id]['parents'] as $t_parent ) {
			$t_walk( $t_parent, $p_path );
		}
	};
	$t_walk( $p_project_id, array() );
	$t_ambiguous = count( $t_repos ) + count( $t_roots ) > 1;
	return array(
		'bound_id' => $t_graph[$p_project_id]['repository_id'] ?? 0,
		'repository_id' => !$t_problems && !$t_ambiguous && count( $t_repos ) === 1 ? (int)reset( $t_repos ) : 0,
		'candidate_ids' => array_values( $t_repos ),
		'root_ids' => array_values( $t_roots ),
		'problem' => $t_problems ? $t_problems[0] : ( $t_ambiguous ? 'ambiguous' : '' ),
	);
}

/** Is this project the repository's owner, rather than merely a user of it? */
function repository_project_owns( int $p_project_id, int $p_repository_id ): bool {
	$t_row = $p_repository_id > 0 ? repository_get_row( $p_repository_id ) : false;
	return $t_row !== false && (int)$t_row['owner_project_id'] === $p_project_id;
}

/** A fresh read is essential after another worker's failed first write. */
function repository_association_used( int $p_project_id ): bool {
	db_param_push();
	$t_value = db_result( db_query( 'SELECT value FROM {config} WHERE config_id=' . db_param()
		. ' AND project_id=' . db_param() . ' AND user_id=' . db_param(),
		array( 'repository_storage_used', $p_project_id, ALL_USERS ) ) );
	return $t_value !== false && (int)$t_value === ON;
}

/**
 * Recorded file/tree and historical commit evidence for a project.
 * History is included even after the current primary has been removed.
 */
function repository_association_evidence( int $p_project_id ): array {
	$t_files = $t_commits = array();
	foreach( array( 'dwg_primary_file', 'dwg_primary_draft' ) as $t_table ) {
		db_param_push();
		$t_result = db_query( 'SELECT f.git_sha, f.git_path FROM {' . $t_table . '} f'
			. ' JOIN {dwg} d ON d.id=f.dwg_id WHERE d.project_id=' . db_param() . ' ORDER BY f.id', array( $p_project_id ) );
		while( $t_row = db_fetch_array( $t_result ) ) {
			$t_files[] = $t_row;
			$t_commits[$t_row['git_sha']] = $t_row['git_sha'];
		}
	}
	db_param_push();
	$t_result = db_query( 'SELECT h.old_value, h.new_value FROM {dwg_history} h'
		. ' JOIN {dwg} d ON d.id=h.dwg_id WHERE d.project_id=' . db_param()
		. ' AND h.field_name IN (\'primary_document\', \'primary_document_draft\') ORDER BY h.id', array( $p_project_id ) );
	while( $t_row = db_fetch_array( $t_result ) ) {
		foreach( array( 'old_value', 'new_value' ) as $t_field ) {
			if( preg_match( '/^([a-f0-9]{40})(?: |$)/D', (string)$t_row[$t_field], $t_match ) ) {
				$t_commits[$t_match[1]] = $t_match[1];
			}
		}
	}
	return array( 'files' => $t_files, 'commits' => array_values( $t_commits ) );
}

/** Verify the recorded paths and historical commits without moving anything. */
function repository_association_verify( int $p_repository_id, array $p_evidence ): bool {
	$t_bare = repository_bare_path( $p_repository_id );
	if( !is_dir( $t_bare ) ) {
		return false;
	}
	$t_specs = array();
	foreach( $p_evidence['commits'] as $t_sha ) {
		if( !preg_match( '/^[a-f0-9]{40}$/D', $t_sha ) ) {
			return false;
		}
		$t_specs[$t_sha] = array( 'commit' );
	}
	foreach( $p_evidence['files'] as $t_file ) {
		if( !preg_match( '/^[a-f0-9]{40}$/D', $t_file['git_sha'] )
			|| preg_match( '/[\x00\r\n]/', $t_file['git_path'] ) ) {
			return false;
		}
		$t_spec = $t_file['git_path'] === '' ? $t_file['git_sha'] . '^{tree}'
			: $t_file['git_sha'] . ':' . $t_file['git_path'];
		$t_specs[$t_spec] = array( 'blob', 'tree' );
	}
	if( !$t_specs ) {
		return false;
	}
	# One Git process per candidate, rather than one per historical version.
	# A pre-written input stream also avoids pipe deadlocks on large histories.
	$t_input = tmpfile();
	if( $t_input === false ) {
		throw new ServiceException( 'Cannot stage repository verification input', ERROR_GENERIC );
	}
	try {
		fwrite( $t_input, implode( "\n", array_keys( $t_specs ) ) . "\n" );
		rewind( $t_input );
		$t_process = proc_open( array( 'git', '--git-dir=' . $t_bare, 'cat-file', '--batch-check=%(objecttype) %(objectsize)' ),
			array( 0 => $t_input, 1 => array( 'pipe', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $t_pipes );
		if( !is_resource( $t_process ) ) {
			return false;
		}
		$t_output = stream_get_contents( $t_pipes[1] );
		fclose( $t_pipes[1] );
		$t_exit = proc_close( $t_process );
	} finally {
		fclose( $t_input );
	}
	$t_types = explode( "\n", rtrim( $t_output, "\n" ) );
	if( $t_exit !== 0 || count( $t_types ) !== count( $t_specs ) ) {
		return false;
	}
	foreach( array_keys( $t_specs ) as $t_index => $t_spec ) {
		$t_parts = explode( ' ', $t_types[$t_index] );
		if( count( $t_parts ) !== 2 || !ctype_digit( $t_parts[1] )
			|| !in_array( $t_parts[0], $t_specs[$t_spec], true ) ) {
			return false;
		}
		if( $t_parts[0] === 'blob' && (int)$t_parts[1] <= 1024 ) {
			require_api( 'git_lfs_api.php' );
			$t_blob = (string)shell_exec( 'git --git-dir=' . escapeshellarg( $t_bare )
				. ' cat-file blob ' . escapeshellarg( $t_spec ) . ' 2>/dev/null' );
			$t_pointer = git_lfs_parse_pointer( $t_blob );
			if( $t_pointer !== null && git_lfs_object_size( $p_repository_id, $t_pointer['oid'] ) !== $t_pointer['size'] ) {
				return false;
			}
		}
	}
	return true;
}

/**
 * Reviewable backfill item. Verify the recorded objects against all stores.
 * Multiple matches require an explicit operator selection, never parent order.
 * Never bind a metadata-only project merely because it has a parent.
 */
function repository_association_review( int $p_project_id ): array {
	$t_state = repository_association_state( $p_project_id );
	$t_evidence = repository_association_evidence( $p_project_id );
	$t_result = array( 'project_id' => $p_project_id, 'repository_id' => 0,
		'status' => 'unused', 'file_count' => count( $t_evidence['files'] ), 'matching_ids' => array() );
	if( $t_state['bound_id'] > 0 ) {
		$t_result['repository_id'] = $t_state['bound_id'];
		$t_result['status'] = !$t_state['problem'] ? 'bound' : 'blocked';
		return $t_result;
	}
	if( !$t_evidence['commits'] && !$t_evidence['files'] ) {
		if( repository_association_used( $p_project_id ) ) {
			$t_result['status'] = 'blocked';
		}
		return $t_result;
	}
	$t_candidates = array();
	$t_result_set = db_query( 'SELECT id FROM {repository} ORDER BY id' );
	while( $t_row = db_fetch_array( $t_result_set ) ) {
		$t_candidates[] = (int)$t_row['id'];
	}
	$t_matches = array();
	foreach( $t_candidates as $t_candidate ) {
		if( repository_association_verify( $t_candidate, $t_evidence ) ) {
			$t_matches[] = $t_candidate;
		}
	}
	$t_result['status'] = count( $t_matches ) === 1 ? 'ready' : 'blocked';
	$t_result['repository_id'] = count( $t_matches ) === 1 ? $t_matches[0] : 0;
	$t_result['matching_ids'] = $t_matches;
	return $t_result;
}

/** Preserve existing content throughout an affected subtree before a mutation. */
function repository_association_preserve( int $p_project_id, array $p_selections = array() ): void {
	$t_ids = array_merge( array( $p_project_id ), project_hierarchy_get_all_subprojects( $p_project_id, true ) );
	$t_plan = array();
	foreach( array_unique( $t_ids ) as $t_id ) {
		$t_state = repository_association_state( (int)$t_id );
		if( $t_state['bound_id'] > 0 && !$t_state['problem'] ) {
			continue;
		}
		$t_item = repository_association_review( (int)$t_id );
		if( isset( $p_selections[$t_id] ) && $t_item['status'] !== 'bound'
			&& in_array( $p_selections[$t_id], $t_item['matching_ids'], true ) ) {
			$t_item['status'] = 'ready';
			$t_item['repository_id'] = $p_selections[$t_id];
		}
		if( $t_item['status'] === 'blocked' ) {
			throw new ClientException( sprintf( lang_get( 'project_repository_backfill_required' ), $t_id ),
				ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		if( $t_item['status'] === 'ready' ) {
			$t_plan[] = $t_item;
		}
	}
	# Validate the whole subtree before saving any association.
	foreach( $t_plan as $t_item ) {
		repository_association_write( $t_item['project_id'], $t_item['repository_id'] );
	}
}

/** Establish storage before a content write. Keep the binding on failed writes. */
function repository_association_use_storage( int $p_project_id, bool $p_create = false ): int {
	return repository_association_with_lock( static function() use ( $p_project_id, $p_create ): int {
		repository_testing_checkpoint( 'first_use', $p_project_id );
		if( $p_create ) {
			$t_repo = repository_id_for_project_or_create( $p_project_id );
		} else {
			repository_association_preserve( $p_project_id );
			$t_state = repository_association_state( $p_project_id );
			$t_repo = $t_state['repository_id'];
			if( $t_repo === 0 || $t_state['problem'] ) {
				throw new ClientException( lang_get( 'project_repository_select_required' ), ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
			}
			repository_link_project( $p_project_id, $t_repo );
		}
		# A Git write can succeed before its registration fails. Never allow an
		# apparently empty DB project to redirect those bytes on the next retry.
		if( !repository_association_used( $p_project_id ) ) {
			config_set( 'repository_storage_used', ON, ALL_USERS, $p_project_id );
		}
		repository_submodule_schedule();
		return $t_repo;
	} );
}

/** A report is read-only and its fingerprint permits stale-preview detection. */
function repository_association_report(): array {
	$t_report = array();
	foreach( repository_association_graph() as $t_id => $t_project ) {
		$t_item = repository_association_review( (int)$t_id );
		$t_item['fingerprint'] = hash( 'sha256', json_encode( array(
			repository_association_state( (int)$t_id ), repository_association_evidence( (int)$t_id ) ) ) );
		$t_report[] = $t_item;
	}
	usort( $t_report, static fn( $a, $b ) => $a['project_id'] <=> $b['project_id'] );
	return $t_report;
}

/** Apply exactly the reviewed, verified legacy bindings; never guess blocked rows. */
function repository_association_apply_report( array $p_report ): int {
	return repository_association_with_lock( static function() use ( $p_report ): int {
		$t_current = repository_association_report();
		if( $p_report !== $t_current ) {
			throw new ClientException( lang_get( 'project_repository_review_changed' ), ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		global $g_db;
		$g_db->StartTrans();
		try {
			$t_count = 0;
			foreach( $t_current as $t_item ) {
				if( $t_item['status'] === 'ready' ) {
					repository_association_write( $t_item['project_id'], $t_item['repository_id'] );
					$t_count++;
				}
			}
		} catch( \Throwable $t_error ) {
			$g_db->FailTrans();
			throw $t_error;
		} finally {
			$g_db->CompleteTrans();
			repository_association_clear_cache();
			config_flush_cache();
		}
		return $t_count;
	} );
}
