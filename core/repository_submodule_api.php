<?php
# Doctis — versioned repository composition. Never changes a working checkout.

/** Run Git with literal arguments, isolated input/index and captured diagnostics. */
function repository_submodule_git( string $p_bare, array $p_args, string $p_input = '', array $p_env = array(), bool $p_optional = false ): string {
	$t_in = tmpfile();
	$t_out = tmpfile();
	$t_err = tmpfile();
	try {
		fwrite( $t_in, $p_input );
		rewind( $t_in );
		$t_env = getenv();
		# An inherited index/worktree must not redirect this server operation.
		foreach( array( 'GIT_INDEX_FILE', 'GIT_DIR', 'GIT_WORK_TREE', 'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES' ) as $t_key ) {
			unset( $t_env[$t_key] );
		}
		$t_process = proc_open( array_merge( array( 'git', '--git-dir=' . $p_bare ), $p_args ),
			array( $t_in, $t_out, $t_err ), $t_pipes, null, array_merge( $t_env, $p_env ) );
		if( !is_resource( $t_process ) ) {
			throw new \RuntimeException( 'Unable to start Git.' );
		}
		$t_code = proc_close( $t_process );
		rewind( $t_out );
		rewind( $t_err );
		$t_output = stream_get_contents( $t_out );
		if( $t_code !== 0 && !$p_optional ) {
			throw new \RuntimeException( 'Git ' . $p_args[0] . ': ' . trim( stream_get_contents( $t_err ) ) );
		}
		return $t_code === 0 ? $t_output : '';
	} finally {
		fclose( $t_in );
		fclose( $t_out );
		fclose( $t_err );
	}
}

/** Aggregate project edges by their effective stores; never bind a project here. */
function repository_submodule_graph(): array {
	$t_graph = array();
	$t_projects = repository_association_graph();
	foreach( $t_projects as $t_id => $t_project ) {
		$t_child = repository_association_state( $t_id )['repository_id'];
		foreach( $t_project['parents'] as $t_parent ) {
			$t_store = repository_association_state( $t_parent )['repository_id'];
			if( $t_store > 0 && $t_child !== $t_store ) {
				$t_graph[$t_store][$t_id] = $t_child;
			}
		}
	}
	return $t_graph;
}

/** Repository identity can collapse an acyclic project graph into a cycle. */
function repository_submodule_cycle( int $p_id, array $p_graph, array $p_path = array() ): bool {
	if( isset( $p_path[$p_id] ) ) {
		return true;
	}
	$p_path[$p_id] = true;
	foreach( array_unique( $p_graph[$p_id] ?? array() ) as $t_child ) {
		if( $t_child > 0 && repository_submodule_cycle( $t_child, $p_graph, $p_path ) ) {
			return true;
		}
	}
	return false;
}

/** Resolve HEAD afresh; source pushes may have changed it in this request. */
function repository_submodule_head( string $p_bare ): array {
	$t_branch = trim( repository_submodule_git( $p_bare, array( 'symbolic-ref', '-q', 'HEAD' ), '', array(), true ) );
	$t_sha = trim( repository_submodule_git( $p_bare, array( 'rev-parse', '--verify', 'HEAD^{commit}' ), '', array(), true ) );
	return array( $t_branch, $t_sha );
}

/**
 * Build/apply one store's composition. Config and index are private temporary
 * files. A compare-and-swap ref update never overwrites a concurrent push.
 * The reserved section name AND marker identify Doctis-owned entries.
 */
function repository_submodule_reconcile_store( int $p_id, array $p_graph, bool $p_refresh = false, bool $p_apply = false, ?array $p_review = null ): array {
	$t_result = array( 'repository_id' => $p_id, 'state' => 'current', 'message' => '', 'entries' => array(), 'commit' => '', 'head' => '' );
	$t_bare = repository_bare_path( $p_id );
	if( !is_dir( $t_bare ) ) {
		$t_result['state'] = empty( $p_graph[$p_id] ) ? 'current' : 'pending';
		$t_result['message'] = $t_result['state'] === 'pending' ? 'parent_uncreated' : '';
		return $t_result;
	}
	if( repository_submodule_cycle( $p_id, $p_graph ) ) {
		throw new \RuntimeException( 'repository_cycle' );
	}
	list( $t_branch, $t_head ) = repository_submodule_head( $t_bare );
	$t_result['head'] = $t_head;
	$t_result['branch'] = $t_branch;
	if( $p_review !== null && ( $p_review['head'] !== $t_head || $p_review['branch'] !== $t_branch ) ) {
		throw new \RuntimeException( 'stale_parent' );
	}
	if( strpos( $t_branch, 'refs/heads/' ) !== 0 ) {
		throw new \RuntimeException( 'parent_detached' );
	}
	$t_tree = array();
	if( $t_head !== '' ) {
		foreach( explode( "\0", repository_submodule_git( $t_bare, array( 'ls-tree', '-rz', $t_head ) ) ) as $t_line ) {
			if( preg_match( '/^([0-9]+) (blob|commit) ([a-f0-9]{40})\t(.*)$/sD', $t_line, $t_match ) ) {
				$t_tree[$t_match[4]] = array( 'mode' => $t_match[1], 'sha' => $t_match[3] );
			}
		}
	}
	$t_config = tempnam( sys_get_temp_dir(), 'doctis-modules-' );
	$t_index = tempnam( sys_get_temp_dir(), 'doctis-index-' );
	@unlink( $t_index );
	try {
		if( isset( $t_tree['.gitmodules'] ) && $t_tree['.gitmodules']['mode'] !== '100644' ) {
			throw new \RuntimeException( 'gitmodules_not_regular' );
		}
		$t_original = isset( $t_tree['.gitmodules'] )
			? repository_submodule_git( $t_bare, array( 'show', $t_head . ':.gitmodules' ) ) : '';
		file_put_contents( $t_config, $t_original );
		$t_keys = array();
		foreach( explode( "\0", repository_submodule_git( $t_bare,
			array( 'config', '--no-includes', '--file', $t_config, '-z', '--list' ) ) ) as $t_entry ) {
			if( $t_entry === '' ) {
				continue;
			}
			$t_pair = explode( "\n", $t_entry, 2 );
			if( isset( $t_keys[$t_pair[0]] ) ) {
				throw new \RuntimeException( 'duplicate_gitmodules_key' );
			}
			$t_keys[$t_pair[0]] = $t_pair[1] ?? '';
		}
		$t_managed = $t_paths = array();
		foreach( $t_keys as $t_key => $t_value ) {
			if( preg_match( '/^submodule\.(.*)\.path$/D', $t_key, $t_match ) ) {
				$t_name = $t_match[1];
				if( isset( $t_paths[$t_value] ) ) {
					throw new \RuntimeException( 'duplicate_submodule_path' );
				}
				$t_paths[$t_value] = $t_name;
				if( preg_match( '/^doctis-r([1-9][0-9]*)$/D', $t_name, $t_id )
					&& ( $t_keys['submodule.' . $t_name . '.doctis-managed'] ?? '' ) === 'true' ) {
					if( !isset( $t_tree[$t_value] ) || $t_tree[$t_value]['mode'] !== '160000' ) {
						throw new \RuntimeException( 'managed_gitlink_missing' );
					}
					$t_managed[(int)$t_id[1]] = array( 'path' => $t_value, 'sha' => $t_tree[$t_value]['sha'] );
				}
			}
		}
		$t_desired = array();
		if( in_array( 0, $p_graph[$p_id] ?? array(), true ) ) {
			# Do not remove an old pin when the replacement store is unknown.
			$t_result['state'] = 'pending';
			$t_result['message'] = 'child_unassigned';
			$t_result['entries'] = $t_managed;
			return $t_result;
		}
		foreach( array_unique( $p_graph[$p_id] ?? array() ) as $t_child ) {
			$t_child_bare = repository_bare_path( $t_child );
			list( , $t_latest ) = repository_submodule_head( $t_child_bare );
			$t_existing = $t_managed[$t_child] ?? null;
			$t_sha = $p_review !== null ? ( $p_review['pins'][$t_child] ?? ( $t_existing['sha'] ?? '' ) )
				: ( $t_existing && !$p_refresh ? $t_existing['sha'] : $t_latest );
			if( $t_sha === '' ) {
				$t_result['state'] = 'pending';
				$t_result['message'] = 'child_empty';
				continue;
			}
			$t_path = $t_existing ? $t_existing['path'] : 'projects/' . repository_basename( $t_child );
			if( !preg_match( '#^projects/[a-z0-9][a-z0-9-]*-r[1-9][0-9]*$#D', $t_path ) ) {
				throw new \RuntimeException( 'managed_path_changed' );
			}
			foreach( $t_tree as $t_path_in_tree => $t_object ) {
				if( $t_existing && $t_path_in_tree === $t_path ) {
					continue;
				}
				if( $t_path_in_tree === $t_path || strpos( $t_path_in_tree, $t_path . '/' ) === 0
					|| strpos( $t_path, $t_path_in_tree . '/' ) === 0 ) {
					throw new \RuntimeException( 'submodule_path_collision' );
				}
			}
			$t_name = 'doctis-r' . $t_child;
			foreach( $t_keys as $t_key => $t_value ) {
				if( !$t_existing && strpos( $t_key, 'submodule.' . $t_name . '.' ) === 0 ) {
					throw new \RuntimeException( 'submodule_name_collision' );
				}
			}
			foreach( $t_paths as $t_manual_path => $t_manual_name ) {
				if( $t_manual_name !== $t_name && ( $t_manual_path === $t_path
					|| strpos( $t_manual_path, $t_path . '/' ) === 0 || strpos( $t_path, $t_manual_path . '/' ) === 0 ) ) {
					throw new \RuntimeException( 'submodule_path_collision' );
				}
			}
			$t_desired[$t_child] = array( 'path' => $t_path, 'sha' => $t_sha,
				# Cosmetic slug is intentionally stable: the gateway resolves -r<ID>.
				'url' => '../repo-r' . $t_child . '.git' );
		}
		# Keep an existing pin if its default branch temporarily disappears.
		if( $t_result['state'] === 'pending' ) {
			foreach( $t_managed as $t_child => $t_entry ) {
				if( in_array( $t_child, $p_graph[$p_id] ?? array(), true ) && !isset( $t_desired[$t_child] ) ) {
					$t_desired[$t_child] = $t_entry + array( 'url' => '../repo-r' . $t_child . '.git' );
				}
			}
		}
		ksort( $t_desired );
		$t_result['entries'] = $t_desired;
		# A displayed pin must be a usable commit in its child store, even if
		# no parent update is needed. Repair missing retention refs on retry.
		foreach( array( $t_managed, $t_desired ) as $t_pins ) {
			foreach( $t_pins as $t_child => $t_entry ) {
				$t_child_bare = repository_bare_path( $t_child );
				repository_submodule_git( $t_child_bare, array( 'cat-file', '-e', $t_entry['sha'] . '^{commit}' ) );
				if( $p_apply ) {
					repository_submodule_git( $t_child_bare, array( 'update-ref',
						'refs/doctis/submodules/r' . $p_id . '/' . $t_entry['sha'], $t_entry['sha'] ) );
				}
			}
		}
		foreach( $t_managed as $t_child => $t_entry ) {
			repository_submodule_git( $t_bare, array( 'config', '--file', $t_config, '--remove-section', 'submodule.doctis-r' . $t_child ) );
		}
		foreach( $t_desired as $t_child => $t_entry ) {
			foreach( array( 'path' => $t_entry['path'], 'url' => $t_entry['url'], 'doctis-managed' => 'true' ) as $t_key => $t_value ) {
				repository_submodule_git( $t_bare, array( 'config', '--file', $t_config, 'submodule.doctis-r' . $t_child . '.' . $t_key, $t_value ) );
			}
		}
		$t_updated = file_get_contents( $t_config );
		$t_links_same = count( $t_desired ) === count( $t_managed );
		foreach( $t_desired as $t_child => $t_entry ) {
			$t_links_same = $t_links_same && isset( $t_managed[$t_child] ) && $t_entry['sha'] === $t_managed[$t_child]['sha'];
		}
		if( $t_updated === $t_original && $t_links_same ) {
			return $t_result;
		}
		if( $t_result['state'] !== 'pending' ) {
			$t_result['state'] = 'changes';
		}
		if( !$p_apply ) {
			return $t_result;
		}
		$t_env = array( 'GIT_INDEX_FILE' => $t_index );
		repository_submodule_git( $t_bare, array( 'read-tree', $t_head !== '' ? $t_head : '--empty' ), '', $t_env );
		foreach( $t_managed as $t_entry ) {
			repository_submodule_git( $t_bare, array( 'update-index', '-z', '--index-info' ),
				'0 ' . str_repeat( '0', 40 ) . "\t" . $t_entry['path'] . "\0", $t_env );
		}
		foreach( $t_desired as $t_entry ) {
			repository_submodule_git( $t_bare, array( 'update-index', '--add', '--cacheinfo', '160000,' . $t_entry['sha'] . ',' . $t_entry['path'] ), '', $t_env );
		}
		if( trim( $t_updated ) === '' ) {
			repository_submodule_git( $t_bare, array( 'update-index', '-z', '--index-info' ),
				'0 ' . str_repeat( '0', 40 ) . "\t.gitmodules\0", $t_env );
		} else {
			$t_blob = trim( repository_submodule_git( $t_bare, array( 'hash-object', '-w', '--stdin' ), $t_updated ) );
			repository_submodule_git( $t_bare, array( 'update-index', '--add', '--cacheinfo', '100644,' . $t_blob . ',.gitmodules' ), '', $t_env );
		}
		$t_new_tree = trim( repository_submodule_git( $t_bare, array( 'write-tree' ), '', $t_env ) );
		$t_user = $GLOBALS['g_repository_submodule_actor'] ?? ( auth_is_user_authenticated() ? auth_get_current_user_id() : 0 );
		$t_actor = $t_user > 0 ? user_get_username( $t_user ) : 'system';
		$t_identity = array( 'GIT_AUTHOR_NAME' => 'Doctis (' . $t_actor . ')', 'GIT_AUTHOR_EMAIL' => 'doctis@example.invalid',
			'GIT_COMMITTER_NAME' => 'Doctis', 'GIT_COMMITTER_EMAIL' => 'doctis@example.invalid' );
		$t_args = array( 'commit-tree', $t_new_tree );
		if( $t_head !== '' ) {
			$t_args = array_merge( $t_args, array( '-p', $t_head ) );
		}
		$t_new = trim( repository_submodule_git( $t_bare, $t_args, "Maintain Doctis project submodules\n", $t_identity ) );
		repository_testing_checkpoint( 'before_publish', (int)repository_get_row( $p_id )['owner_project_id'] );
		repository_submodule_git( $t_bare, array( 'update-ref', '-m', 'Doctis submodule composition', $t_branch, $t_new,
			$t_head !== '' ? $t_head : str_repeat( '0', 40 ) ) );
		$t_result['commit'] = $t_new;
		if( $t_result['state'] === 'changes' ) {
			$t_result['state'] = 'current';
		}
		return $t_result;
	} finally {
		@unlink( $t_config );
		@unlink( $t_index );
		@unlink( $t_index . '.lock' );
	}
}

/** Read-only status, or reconcile children before parents under the DB/storage locks. */
function repository_submodule_report( bool $p_apply = false, int $p_refresh_id = 0, array $p_reviews = array() ): array {
	global $g_db;
	if( $p_apply && ( $g_db->transOff > 0 || $g_db->transCnt > 0 ) ) {
		throw new \RuntimeException( 'Commit the database transaction before reconciling submodules.' );
	}
	if( $p_apply && empty( $GLOBALS['g_repository_association_lock_depth'] ) ) {
		return repository_association_with_lock( static fn() => repository_submodule_report( true, $p_refresh_id, $p_reviews ) );
	}
	$t_lock = $p_apply ? dwg_git_storage_lock() : null;
	try {
		$t_graph = repository_submodule_graph();
		$t_ids = array();
		$t_rows = db_query( 'SELECT id FROM {repository} ORDER BY id' );
		while( $t_row = db_fetch_array( $t_rows ) ) {
			$t_ids[] = (int)$t_row['id'];
		}
		$t_report = array();
		$t_visit = function( int $p_id ) use ( &$t_visit, &$t_report, $t_graph, $p_apply, $p_refresh_id, $p_reviews ): void {
			if( isset( $t_report[$p_id] ) ) {
				return;
			}
			$t_report[$p_id] = array( 'repository_id' => $p_id, 'state' => 'blocked', 'message' => 'repository_cycle',
				'entries' => array(), 'commit' => '', 'head' => '', 'branch' => '' );
			if( !repository_submodule_cycle( $p_id, $t_graph ) ) {
				foreach( array_unique( $t_graph[$p_id] ?? array() ) as $t_child ) {
					if( $t_child > 0 ) {
						$t_visit( $t_child );
					}
				}
			}
			try {
				$t_report[$p_id] = repository_submodule_reconcile_store( $p_id, $t_graph, $p_refresh_id === $p_id, $p_apply, $p_reviews[$p_id] ?? null );
			} catch( \Throwable $t_error ) {
				$t_report[$p_id]['message'] = $t_error->getMessage();
			}
		};
		foreach( $t_ids as $t_id ) {
			$t_visit( $t_id );
		}
		ksort( $t_report );
		return $t_report;
	} finally {
		dwg_git_storage_unlock( $t_lock );
	}
}

/** Schedule once; the outer association operation drains after its DB changes. */
function repository_submodule_schedule(): void {
	$GLOBALS['g_repository_submodule_pending'] = true;
}

function repository_submodule_drain(): void {
	global $g_db;
	if( empty( $GLOBALS['g_repository_submodule_pending'] ) ) {
		return;
	}
	# An enclosing importer may own a transaction outside the association API.
	# Keep the request queued until a later safe operation, or explicit retry.
	if( $g_db->transOff > 0 || $g_db->transCnt > 0 ) {
		return;
	}
	$GLOBALS['g_repository_submodule_pending'] = false;
	foreach( repository_submodule_report( true ) as $t_row ) {
		if( $t_row['state'] === 'blocked' ) {
			error_log( 'Doctis submodules r' . $t_row['repository_id'] . ': ' . $t_row['state'] . ' ' . $t_row['message'] );
		}
	}
}
