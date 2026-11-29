<?php
# Doctis - Document Issue Tracking System

# MantisBT is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 2 of the License, or
# (at your option) any later version.
#
# MantisBT is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with MantisBT.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Repository API — first-class git repository entity (Doctis-specific).
 *
 * A {repository} row represents one bare git repository under
 * $g_git_storage_root, the storage and clone/push unit for primary
 * documents.  Projects map to repositories through {project_repository}:
 * a project with an explicit link uses that repository; a project without
 * one may prospectively inherit from its parents. First storage use saves an
 * explicit association, which survives all later hierarchy changes. With no
 * repository yet, one is created on demand at an unambiguous top-level project.
 * A repository is therefore shared by a whole project tree unless a
 * sub-project is explicitly linked to a repository of its own.
 *
 * On-disk layout (basename "<slug>-r<id>", e.g. "example-r1"):
 *   <git_storage_root>/<slug>-r<id>.git    bare repo (authoritative store)
 *   <git_worktree_root>/<slug>-r<id>       server worktree (write staging)
 *
 * The immutable "-r<id>" suffix is what all lookup resolves by; the slug is
 * cosmetic, follows the owner project's name, and is refreshed on project
 * rename (repository_rename_for_owner_project()).  The stored slug column is
 * authoritative for the on-disk name — nothing scans the storage root.
 *
 * @package CoreAPI
 * @subpackage RepositoryAPI
 *
 * @uses config_api.php
 * @uses constant_inc.php
 * @uses database_api.php
 * @uses project_api.php
 * @uses project_hierarchy_api.php
 * @uses utility_api.php
 */

require_api( 'config_api.php' );
require_api( 'constant_inc.php' );
require_api( 'database_api.php' );
require_api( 'project_api.php' );
require_api( 'project_hierarchy_api.php' );
require_api( 'access_api.php' );
require_api( 'utility_api.php' );
require_api( 'repository_association_api.php' );
require_api( 'repository_submodule_api.php' );
require_api( 'repository_testing_api.php' );

use Mantis\Exceptions\ServiceException;
use Mantis\Exceptions\ClientException;

$g_cache_repository = array();

# =============================================================================
# Advisory storage lock
# =============================================================================

/**
 * Take the advisory git-storage lock (blocking).
 *
 * Serialises repository relocation (repository_rename_for_owner_project)
 * against repository creation/adoption (repository_ensure_on_disk,
 * repository_adopt) so neither can observe the other mid-operation.  Read
 * paths deliberately do not take the lock: the bare-repo rename is a single
 * atomic rename(2), so resolvers see the old name or the new one, never
 * neither.
 *
 * @return resource|null  Lock handle for dwg_git_storage_unlock(), or null
 *                        when the storage root is not configured/present
 *                        (callers proceed unlocked — single-writer setups).
 */
function dwg_git_storage_lock() {
	$t_root = config_get_global( 'git_storage_root' );
	if( is_blank( $t_root ) || !is_dir( $t_root ) ) {
		return null;
	}
	$t_fp = @fopen( $t_root . '/.doctis-lock', 'c' );
	if( $t_fp === false ) {
		return null;
	}
	flock( $t_fp, LOCK_EX );
	return $t_fp;
}

/**
 * Release the advisory git-storage lock.
 *
 * @param resource|null $p_lock  Handle from dwg_git_storage_lock().
 * @return void
 */
function dwg_git_storage_unlock( $p_lock ): void {
	if( is_resource( $p_lock ) ) {
		flock( $p_lock, LOCK_UN );
		fclose( $p_lock );
	}
}

# =============================================================================
# Entity access
# =============================================================================

/**
 * Return the {repository} row for an id, or false if it does not exist.
 *
 * @param int $p_repository_id
 * @return array|false
 */
function repository_get_row( int $p_repository_id ) {
	global $g_cache_repository;
	if( isset( $g_cache_repository[$p_repository_id] ) ) {
		return $g_cache_repository[$p_repository_id];
	}
	db_param_push();
	$t_result = db_query( 'SELECT * FROM {repository} WHERE id=' . db_param(), array( $p_repository_id ) );
	$t_row = db_fetch_array( $t_result );
	if( $t_row ) {
		$g_cache_repository[$p_repository_id] = $t_row;
	}
	return $t_row ? $t_row : false;
}

/**
 * Compute the cosmetic slug for a repository name.  A name that slugifies to
 * nothing (all punctuation / non-ASCII) falls back to "repo".
 *
 * @param string $p_name
 * @return string  e.g. "example", "hcr-hardware-designs"
 */
function repository_slug( string $p_name ): string {
	$t_slug = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( $p_name ) ) ), '-' );
	if( $t_slug === '' ) {
		$t_slug = 'repo';
	}
	return $t_slug;
}

/**
 * Create a {repository} row and link its owner project to it.
 * Does NOT materialise anything on disk — see repository_ensure_on_disk().
 *
 * @param string $p_name             Display name (normally the owner project name).
 * @param int    $p_owner_project_id Project that owns the repository (authz unit
 *                                   for the Smart HTTP gateway).
 * @param string $p_adopted_from     Source URL/path when imported; '' when created empty.
 * @param string $p_default_branch
 * @return int  New repository id.
 */
function repository_create( string $p_name, int $p_owner_project_id, string $p_adopted_from = '', string $p_default_branch = 'main' ): int {
	return repository_association_with_lock( static function() use ( $p_name, $p_owner_project_id, $p_adopted_from, $p_default_branch ): int {
		project_ensure_exists( $p_owner_project_id );
		repository_association_preserve( $p_owner_project_id );
		$t_existing = repository_id_linked_to_project( $p_owner_project_id );
		if( repository_project_owns( $p_owner_project_id, $t_existing ) ) {
			return $t_existing;
		}
		$t_evidence = repository_association_evidence( $p_owner_project_id );
		if( $t_evidence['files'] || $t_evidence['commits']
			|| repository_association_used( $p_owner_project_id ) ) {
			throw new ClientException( lang_get( 'project_repository_change_refused' ), ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		return repository_association_transaction( static function() use ( $p_name, $p_owner_project_id, $p_adopted_from, $p_default_branch ): int {
			db_param_push();
			db_query(
				'INSERT INTO {repository} ( name, slug, default_branch, owner_project_id, adopted_from, date_created )'
				. ' VALUES ( ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ' )',
				array( $p_name, repository_slug( $p_name ), $p_default_branch, $p_owner_project_id, $p_adopted_from, db_now() )
			);
			$t_id = (int)db_insert_id( db_get_table( 'repository' ) );
			repository_association_write( $p_owner_project_id, $t_id );
			return $t_id;
		} );
	} );
}

/**
 * Explicit assignment. Existing content and inherited descendants are protected.
 * No content is moved; only unused projects may change an established binding.
 */
function repository_link_project( int $p_project_id, int $p_repository_id ): void {
	repository_association_with_lock( static function() use ( $p_project_id, $p_repository_id ): void {
		project_ensure_exists( $p_project_id );
		if( repository_get_row( $p_repository_id ) === false ) {
			throw new ClientException( 'Unknown repository', ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		if( repository_id_linked_to_project( $p_project_id ) === $p_repository_id ) {
			return;
		}
		# An operator may resolve ambiguous legacy evidence explicitly, provided
		# the chosen store really contains all recorded paths/history.
		repository_association_preserve( $p_project_id, array( $p_project_id => $p_repository_id ) );
		$t_current = repository_id_linked_to_project( $p_project_id );
		$t_evidence = repository_association_evidence( $p_project_id );
		if( $t_current !== $p_repository_id && ( $t_evidence['files'] || $t_evidence['commits']
			|| repository_project_owns( $p_project_id, $t_current )
			|| repository_association_used( $p_project_id ) ) ) {
			throw new ClientException( lang_get( 'project_repository_change_refused' ), ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		repository_association_write( $p_project_id, $p_repository_id );
	} );
}

/** Persist a validated assignment with a single atomic upsert and audit entry. */
function repository_association_write( int $p_project_id, int $p_repository_id ): void {
	$t_previous = repository_id_linked_to_project( $p_project_id );
	if( $t_previous === $p_repository_id ) {
		return;
	}
	db_param_push();
	$t_saved = db_result( db_query( 'SELECT value FROM {config} WHERE config_id=' . db_param()
		. ' AND project_id=' . db_param() . ' AND user_id=' . db_param(),
		array( 'repository_association_history', $p_project_id, ALL_USERS ) ) );
	$t_audit = $t_saved === false ? array() : json_decode( $t_saved, true );
	if( !is_array( $t_audit ) ) {
		throw new ServiceException( 'Repository association history is invalid', ERROR_GENERIC );
	}
	repository_association_transaction( static function() use ( $p_project_id, $p_repository_id, $t_previous, $t_audit ): void {
		db_param_push();
		db_query( 'INSERT INTO {project_repository} (project_id, repository_id) VALUES (' . db_param() . ', ' . db_param() . ')'
			. ' ON DUPLICATE KEY UPDATE repository_id=' . db_param(), array( $p_project_id, $p_repository_id, $p_repository_id ) );
		repository_association_clear_cache();
		$t_audit[] = array( 'time' => time(), 'user_id' => auth_is_user_authenticated() ? auth_get_current_user_id() : 0,
			'old_repository_id' => $t_previous, 'repository_id' => $p_repository_id );
		repository_testing_checkpoint( 'audit', $p_project_id );
		config_set( 'repository_association_history', $t_audit, ALL_USERS, $p_project_id );
	} );
	repository_submodule_schedule();
}

/**
 * Repository id a project is explicitly linked to, or 0 when unlinked.
 *
 * @param int $p_project_id
 * @return int
 */
function repository_id_linked_to_project( int $p_project_id ): int {
	db_param_push();
	$t_result = db_query(
		'SELECT repository_id FROM {project_repository} WHERE project_id=' . db_param(),
		array( $p_project_id )
	);
	$t_id = db_result( $t_result );
	return $t_id === false ? 0 : (int)$t_id;
}

# =============================================================================
# Project → repository resolution
# =============================================================================

/**
 * Resolve saved storage, otherwise the unique prospective ancestor choice.
 * Returns 0 for no store, conflicting parent stores or an invalid association.
 * This read never establishes an association or chooses an arbitrary parent.
 *
 * @param int $p_project_id
 * @return int  Repository id, or 0.
 */
function repository_id_for_project( int $p_project_id ): int {
	return repository_association_state( $p_project_id )['repository_id'];
}

/** Establish a permanent association on first storage use, creating if needed. */
function repository_id_for_project_or_create( int $p_project_id ): int {
	return repository_association_with_lock( static function() use ( $p_project_id ): int {
		project_ensure_exists( $p_project_id );
		repository_association_preserve( $p_project_id );
		$t_state = repository_association_state( $p_project_id );
		if( $t_state['problem'] ) {
			throw new ClientException( lang_get( 'project_repository_select_required' ), ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		$t_repo = $t_state['repository_id'];
		if( $t_repo === 0 ) {
			$t_owner = (int)reset( $t_state['root_ids'] );
			$t_repo = repository_create( (string)project_get_field( $t_owner, 'name' ), $t_owner );
		}
		repository_link_project( $p_project_id, $t_repo );
		return $t_repo;
	} );
}

/** Exactly those existing projects whose current association resolves here. */
function repository_project_ids( int $p_repository_id ): array {
	if( $p_repository_id <= 0 ) {
		return array();
	}
	$t_ids = array();
	foreach( repository_association_graph() as $t_id => $t_project ) {
		if( repository_id_for_project( (int)$t_id ) === $p_repository_id ) {
			$t_ids[] = (int)$t_id;
		}
	}
	return $t_ids;
}

# =============================================================================
# On-disk layout
# =============================================================================

/**
 * Canonical on-disk basename "<slug>-r<id>" (no ".git").
 *
 * @param int $p_repository_id
 * @return string  e.g. "example-r1"
 * @throws ServiceException when the repository row does not exist.
 */
function repository_basename( int $p_repository_id ): string {
	$t_row = repository_get_row( $p_repository_id );
	if( $t_row === false ) {
		throw new ServiceException( 'Unknown repository id ' . $p_repository_id, ERROR_GENERIC );
	}
	$t_slug = $t_row['slug'] !== '' ? $t_row['slug'] : 'repo';
	return $t_slug . '-r' . $p_repository_id;
}

/**
 * Absolute path to the bare repository.
 *
 * @param int $p_repository_id
 * @return string  e.g. "/var/git/doctis/example-r1.git"
 */
function repository_bare_path( int $p_repository_id ): string {
	return config_get_global( 'git_storage_root' ) . '/' . repository_basename( $p_repository_id ) . '.git';
}

/**
 * Absolute path to the server working tree.
 *
 * @param int $p_repository_id
 * @return string  e.g. "/var/www/doctis/worktrees/example-r1"
 */
function repository_worktree_path( int $p_repository_id ): string {
	return config_get_global( 'git_worktree_root' ) . '/' . repository_basename( $p_repository_id );
}

/**
 * The push policy in force on a bare repository, read from its own git config
 * (doctis.pushpolicy).  An unset or unrecognised value means DOCUMENT, so a
 * repository created before the setting existed keeps the strict behaviour.
 *
 * The policy lives on disk rather than in {repository} because the hook can
 * only read its own repository; it sits beside http.receivepack, which Doctis
 * already manages there.  See doc/git/SOURCE_REPOSITORIES.md.
 *
 * @param string $p_bare  Absolute path to the bare repository.
 * @return string  DWG_PUSH_POLICY_DOCUMENT or DWG_PUSH_POLICY_SOURCE.
 */
function repository_get_push_policy( string $p_bare ): string {
	$t_policy = trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $p_bare ) . ' config --get doctis.pushpolicy 2>/dev/null'
	) );
	return $t_policy === DWG_PUSH_POLICY_SOURCE
		? DWG_PUSH_POLICY_SOURCE
		: DWG_PUSH_POLICY_DOCUMENT;
}

/**
 * Set the push policy on a bare repository.  The hook reads it on every push,
 * so the change takes effect immediately and no hook reinstall is needed.
 *
 * @param string $p_bare    Absolute path to the bare repository.
 * @param string $p_policy  DWG_PUSH_POLICY_DOCUMENT or DWG_PUSH_POLICY_SOURCE.
 * @return void
 * @throws ClientException on an unrecognised policy.
 */
function repository_set_push_policy( string $p_bare, string $p_policy ): void {
	if( $p_policy !== DWG_PUSH_POLICY_DOCUMENT && $p_policy !== DWG_PUSH_POLICY_SOURCE ) {
		throw new ClientException( 'Unknown push policy: ' . $p_policy,
			ERROR_INVALID_FIELD_VALUE, array( 'push_policy' ) );
	}
	exec( 'git --git-dir=' . escapeshellarg( $p_bare )
		. ' config doctis.pushpolicy ' . escapeshellarg( $p_policy ) . ' 2>&1' );
}

/**
 * The Smart HTTP URL a developer clones a repository from.
 *
 * Built from $g_path, so it follows however Doctis is reached.  The gateway
 * is mounted at the server root, not under the Doctis directory: the route
 * is /git/<slug>-r<id>.git (see admin/tools/templates/nginx-doctis.conf).
 *
 * Credentials are included only when the caller passes them — the URL on
 * screen carries none unless a token has just been minted for it.
 *
 * @param string $p_basename  Repository basename, e.g. "example-r1".
 * @param string $p_username  Optional username to embed.
 * @param string $p_token      Optional API token to embed as the password.
 * @return string  '' when $g_path cannot be parsed.
 */
function repository_clone_url( string $p_basename, string $p_username = '', string $p_token = '' ): string {
	$t_url = parse_url( (string)config_get_global( 'path' ) );
	if( !isset( $t_url['scheme'], $t_url['host'] ) ) {
		return '';
	}
	$t_credentials = '';
	if( $p_username !== '' && $p_token !== '' ) {
		$t_credentials = rawurlencode( $p_username ) . ':' . rawurlencode( $p_token ) . '@';
	}
	return $t_url['scheme'] . '://' . $t_credentials . $t_url['host']
		. ( isset( $t_url['port'] ) ? ':' . $t_url['port'] : '' )
		. '/git/' . $p_basename . '.git';
}

/**
 * Whether a user may clone the repository a project's documents live in.
 *
 * Cloning is reading the repository over the Smart HTTP gateway, so the test
 * is the gateway's own: remote git access enabled, a repository that exists
 * on disk, and $g_git_http_read_threshold on the repository's *owner*
 * project — which is not necessarily the project asked about, since a tree
 * shares one repository.
 *
 * Shared by everything that offers a Clone button, so a button is never
 * shown to someone the clone page would then refuse.
 *
 * @param int      $p_project_id
 * @param int|null $p_user_id  Defaults to the current user.
 * @return bool
 */
function repository_user_can_clone( int $p_project_id, ?int $p_user_id = null ): bool {
	if( OFF == config_get_global( 'git_http_enabled', OFF ) ) {
		return false;
	}
	$t_repository_id = repository_id_for_project( $p_project_id );
	if( $t_repository_id === 0 || !is_dir( repository_bare_path( $t_repository_id ) ) ) {
		return false;
	}
	$t_row = repository_get_row( $t_repository_id );
	if( !$t_row ) {
		return false;
	}
	$t_user_id = $p_user_id === null ? auth_get_current_user_id() : $p_user_id;
	$t_owner_project_id = (int)$t_row['owner_project_id'];

	return access_has_project_level(
		config_get( 'git_http_read_threshold', null, $t_user_id, $t_owner_project_id ),
		$t_owner_project_id, $t_user_id );
}

/**
 * Whether a user may push to the repository a project uses.
 *
 * The gateway's own write test: $g_git_http_write_threshold on the
 * repository's owner project.  Reading is repository_user_can_clone().
 *
 * @param int      $p_project_id
 * @param int|null $p_user_id  Defaults to the current user.
 * @return bool
 */
function repository_user_can_push( int $p_project_id, ?int $p_user_id = null ): bool {
	if( !repository_user_can_clone( $p_project_id, $p_user_id ) ) {
		return false;
	}
	$t_user_id = $p_user_id === null ? auth_get_current_user_id() : $p_user_id;
	$t_owner_project_id = (int)repository_get_row( repository_id_for_project( $p_project_id ) )['owner_project_id'];
	return access_has_project_level(
		config_get( 'git_http_write_threshold', null, $t_user_id, $t_owner_project_id ),
		$t_owner_project_id, $t_user_id );
}

/**
 * A user's API tokens made for one repository's git access.
 *
 * Tokens minted by the Clone and Push pages are named "git: <basename>", so
 * a user can tell on My Account -> API Tokens what each one is for.
 *
 * @param string $p_basename Repository basename, e.g. "example-r1".
 * @param int    $p_user_id
 * @return array Token rows.
 */
function repository_git_tokens( string $p_basename, int $p_user_id ): array {
	require_api( 'api_token_api.php' );
	return api_token_get_by_prefix( 'git: ' . $p_basename, $p_user_id );
}

/**
 * Mint an API token for one repository's git access, and return its value.
 *
 * The value is stored only as a hash, so this is the one moment it can be
 * shown.  A new token never revokes older ones unless asked: an older token
 * is still saved wherever it was used -- a clone's .git/config, most likely --
 * and revoking it silently breaks that clone's fetches and pushes.
 *
 * @param string $p_basename        Repository basename.
 * @param int    $p_user_id
 * @param bool   $p_revoke_existing Also revoke the user's earlier tokens for it.
 * @return string The new token's value.
 */
function repository_git_token_create( string $p_basename, int $p_user_id, bool $p_revoke_existing = false ): string {
	require_api( 'api_token_api.php' );
	if( $p_revoke_existing ) {
		foreach( repository_git_tokens( $p_basename, $p_user_id ) as $t_old ) {
			api_token_revoke( (int)$t_old['id'], $p_user_id );
		}
	}
	$t_base = 'git: ' . $p_basename;
	return api_token_create( api_token_name_available( $t_base, $p_user_id ), $p_user_id );
}

/**
 * A repository's branches, most recently changed first.
 *
 * @param int $p_repository_id
 * @return array List of array( 'name', 'sha', 'time', 'subject' ).
 */
function repository_branches( int $p_repository_id ): array {
	$t_bare = $p_repository_id > 0 ? repository_bare_path( $p_repository_id ) : '';
	if( $t_bare === '' || !is_dir( $t_bare ) ) {
		return array();
	}
	$t_out = (string)shell_exec( 'git --git-dir=' . escapeshellarg( $t_bare )
		. ' for-each-ref --sort=-committerdate '
		. escapeshellarg( '--format=%(refname:short)%09%(objectname)%09%(committerdate:unix)%09%(contents:subject)' )
		. ' refs/heads 2>/dev/null' );
	$t_branches = array();
	foreach( explode( "\n", trim( $t_out ) ) as $t_line ) {
		$t_f = explode( "\t", $t_line, 4 );
		if( count( $t_f ) === 4 ) {
			$t_branches[] = array( 'name' => $t_f[0], 'sha' => $t_f[1], 'time' => (int)$t_f[2], 'subject' => $t_f[3] );
		}
	}
	return $t_branches;
}

/**
 * A repository's default branch, reconciled with the bare repo on disk.
 *
 * The row records what the branch was when the repository was created or
 * adopted, and a client may since have pushed a differently-named default —
 * Doctis creates repositories with `main` while the project's own branch may
 * be `dev`.  The post-receive hook repairs the bare repo's HEAD; this brings
 * the row back into line with it, lazily, the first time anyone asks.
 *
 * @param int $p_repository_id
 * @return string  The branch name, or '' when the repository has no HEAD.
 */
function repository_default_branch( int $p_repository_id ): string {
	static $s_cache = array();
	if( isset( $s_cache[$p_repository_id] ) ) {
		return $s_cache[$p_repository_id];
	}
	$t_row  = repository_get_row( $p_repository_id );
	$t_said = $t_row ? (string)$t_row['default_branch'] : '';
	$t_bare = $p_repository_id > 0 ? repository_bare_path( $p_repository_id ) : '';

	$t_actual = ( $t_bare !== '' && is_dir( $t_bare ) ) ? trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $t_bare ) . ' symbolic-ref --short HEAD 2>/dev/null'
	) ) : '';

	if( $t_actual !== '' && $t_actual !== $t_said ) {
		db_param_push();
		db_query( 'UPDATE {repository} SET default_branch=' . db_param() . ' WHERE id=' . db_param(),
			array( $t_actual, $p_repository_id ) );
		unset( $GLOBALS['g_cache_repository'][$p_repository_id] );
	}

	$s_cache[$p_repository_id] = $t_actual !== '' ? $t_actual : $t_said;
	return $s_cache[$p_repository_id];
}

/**
 * Whether a repository has no branches yet: created in Doctis, never pushed to.
 *
 * Such a repository is waiting for its first push, typically of a repository
 * someone already has on their own machine, so the pages offer "push an
 * existing repository" rather than "clone".  A repository that is not on
 * disk counts as empty too.
 *
 * @param int $p_repository_id Repository id.
 * @return bool
 */
function repository_is_empty( int $p_repository_id ): bool {
	return repository_branches( $p_repository_id ) === array();
}

/**
 * The push policy of a repository by id, cached for the request.
 *
 * Reading it shells out to `git config`, and a project list resolves many
 * projects to the same few repositories, so the cache is keyed on the
 * repository rather than the project.
 *
 * @param int $p_repository_id
 * @return string  DWG_PUSH_POLICY_DOCUMENT or DWG_PUSH_POLICY_SOURCE, or ''
 *                 when the repository has no bare directory on disk.
 */
function repository_push_policy( int $p_repository_id ): string {
	static $s_cache = array();
	if( !isset( $s_cache[$p_repository_id] ) ) {
		$t_bare = $p_repository_id > 0 ? repository_bare_path( $p_repository_id ) : '';
		$s_cache[$p_repository_id] = ( $t_bare !== '' && is_dir( $t_bare ) )
			? repository_get_push_policy( $t_bare ) : '';
	}
	return $s_cache[$p_repository_id];
}

/**
 * Install/refresh the Doctis server-side configuration on a bare repo: the
 * pre-receive hook (what it enforces depends on the push policy), the
 * post-receive hook (repairs a dangling HEAD) and http.receivepack (allows
 * authenticated push through the Smart HTTP gateway).  Idempotent.  Hook
 * source of truth: admin/tools/git-hooks/.
 *
 * The push policy is seeded to DOCUMENT only when it has never been set:
 * refreshing the configuration of a source repository must not silently
 * re-impose document control on it.
 *
 * @param string $p_bare  Absolute path to the bare repository.
 * @return void
 */
function repository_configure_bare( string $p_bare ): void {
	foreach( array( 'pre-receive', 'post-receive' ) as $t_hook ) {
		$t_hook_src = config_get_global( 'absolute_path' ) . 'admin/tools/git-hooks/' . $t_hook;
		$t_hook_dst = $p_bare . '/hooks/' . $t_hook;

		if( is_file( $t_hook_src ) ) {
			$t_content = file_get_contents( $t_hook_src );
			if( $t_content !== false
			 && ( !is_file( $t_hook_dst ) || file_get_contents( $t_hook_dst ) !== $t_content ) ) {
				file_put_contents( $t_hook_dst, $t_content );
				chmod( $t_hook_dst, 0755 );
			}
		}
	}

	exec( 'git --git-dir=' . escapeshellarg( $p_bare ) . ' config http.receivepack true 2>&1' );

	$t_existing = trim( (string)shell_exec(
		'git --git-dir=' . escapeshellarg( $p_bare ) . ' config --get doctis.pushpolicy 2>/dev/null'
	) );
	if( $t_existing === '' ) {
		repository_set_push_policy( $p_bare, DWG_PUSH_POLICY_DOCUMENT );
	}
}

/**
 * Ensure the bare repository and server worktree exist on disk, creating
 * them when absent, and refresh the bare-repo configuration.  Serialised
 * against repository relocation by the advisory storage lock.
 *
 * @param int $p_repository_id
 * @return array{bare: string, worktree: string}
 * @throws ServiceException on git failure.
 */
function repository_ensure_on_disk( int $p_repository_id ): array {
	$t_lock = dwg_git_storage_lock();
	try {
		$t_bare     = repository_bare_path( $p_repository_id );
		$t_worktree = repository_worktree_path( $p_repository_id );

		if( !is_dir( $t_bare ) ) {
			exec( 'git init --bare ' . escapeshellarg( $t_bare ) . ' 2>&1', $t_out, $t_rc );
			if( $t_rc !== 0 ) {
				throw new ServiceException(
					'git init --bare failed for repository ' . $p_repository_id . ': ' . implode( ' ', $t_out ),
					ERROR_GENERIC
				);
			}
		}

		repository_configure_bare( $t_bare );

		if( !is_dir( $t_worktree ) ) {
			exec(
				'git clone ' . escapeshellarg( $t_bare ) . ' ' . escapeshellarg( $t_worktree ) . ' 2>&1',
				$t_out, $t_rc
			);
			if( $t_rc !== 0 ) {
				throw new ServiceException(
					'git clone failed for repository ' . $p_repository_id . ': ' . implode( ' ', $t_out ),
					ERROR_GENERIC
				);
			}
		}
	} finally {
		dwg_git_storage_unlock( $t_lock );
	}

	return array( 'bare' => $t_bare, 'worktree' => $t_worktree );
}

/**
 * Adopt an existing git repository as a Doctis repository: clone --bare from
 * the source into the storage root under the canonical name, strip inherited
 * remotes (Doctis becomes the authoritative home), install the pre-receive
 * hook, and create the server worktree.  The {repository} row must already
 * exist (repository_create() with adopted_from set).
 *
 * @param int    $p_repository_id
 * @param string $p_source  Local path or URL of the repository to adopt.
 * @return array{bare: string, worktree: string}
 * @throws ServiceException on git failure or when the bare path already exists.
 */
function repository_adopt( int $p_repository_id, string $p_source ): array {
	$t_lock = dwg_git_storage_lock();
	try {
		$t_bare     = repository_bare_path( $p_repository_id );
		$t_worktree = repository_worktree_path( $p_repository_id );

		if( is_dir( $t_bare ) ) {
			throw new ServiceException(
				'Repository already exists on disk: ' . $t_bare, ERROR_GENERIC
			);
		}

		exec(
			'git clone --bare ' . escapeshellarg( $p_source ) . ' ' . escapeshellarg( $t_bare ) . ' 2>&1',
			$t_out, $t_rc
		);
		if( $t_rc !== 0 ) {
			throw new ServiceException(
				'git clone --bare failed for repository ' . $p_repository_id . ': ' . implode( ' ', $t_out ),
				ERROR_GENERIC
			);
		}

		# Doctis is now the authoritative home; a leftover origin would invite
		# accidental two-way sync (rejected — see doc/git/GIT_SOLUTION_SPACE.md D3).
		$t_remotes = trim( (string)shell_exec(
			'git --git-dir=' . escapeshellarg( $t_bare ) . ' remote 2>/dev/null'
		) );
		foreach( array_filter( explode( "\n", $t_remotes ) ) as $t_remote ) {
			exec(
				'git --git-dir=' . escapeshellarg( $t_bare ) .
				' remote remove ' . escapeshellarg( trim( $t_remote ) ) . ' 2>&1'
			);
		}

		repository_configure_bare( $t_bare );

		# Record the adopted default branch on the entity.
		$t_branch = trim( (string)shell_exec(
			'git --git-dir=' . escapeshellarg( $t_bare ) . ' symbolic-ref --short HEAD 2>/dev/null'
		) );
		if( $t_branch !== '' ) {
			db_param_push();
			db_query(
				'UPDATE {repository} SET default_branch=' . db_param() . ' WHERE id=' . db_param(),
				array( $t_branch, $p_repository_id )
			);
			global $g_cache_repository;
			unset( $g_cache_repository[$p_repository_id] );
		}

		exec(
			'git clone ' . escapeshellarg( $t_bare ) . ' ' . escapeshellarg( $t_worktree ) . ' 2>&1',
			$t_out, $t_rc
		);
		if( $t_rc !== 0 ) {
			throw new ServiceException(
				'git clone (worktree) failed for repository ' . $p_repository_id . ': ' . implode( ' ', $t_out ),
				ERROR_GENERIC
			);
		}
	} finally {
		dwg_git_storage_unlock( $t_lock );
	}

	return array( 'bare' => $t_bare, 'worktree' => $t_worktree );
}

/**
 * Refresh the cosmetic slug of every repository owned by a project after the
 * project is renamed, relocating the on-disk bare repo to match.  Correctness
 * never depends on this — all lookup is by the immutable "-r<id>" suffix and
 * the stored slug — it keeps the storage root legible for operators.
 *
 * Sequence per repository, under the storage lock:
 *   1. rename(2) the bare repository — the atomic pivot;
 *   2. update the stored slug (the authoritative name source);
 *   3. delete the server worktree — a disposable staging cache whose origin
 *      URL embeds the old bare path; repository_ensure_on_disk() re-clones
 *      it on the next store.
 *
 * @param int $p_project_id  The renamed project.
 * @return void
 */
function repository_rename_for_owner_project( int $p_project_id ): void {
	$t_root = config_get_global( 'git_storage_root' );
	if( is_blank( $t_root ) || !is_dir( $t_root ) ) {
		return;
	}

	db_param_push();
	$t_result = db_query(
		'SELECT id FROM {repository} WHERE owner_project_id=' . db_param(),
		array( $p_project_id )
	);
	$t_repo_ids = array();
	while( ( $t_row = db_fetch_array( $t_result ) ) !== false ) {
		$t_repo_ids[] = (int)$t_row['id'];
	}
	if( empty( $t_repo_ids ) ) {
		return;
	}

	$t_new_slug = repository_slug( (string)project_get_field( $p_project_id, 'name' ) );

	global $g_cache_repository;
	foreach( $t_repo_ids as $t_repo_id ) {
		$t_repo = repository_get_row( $t_repo_id );
		if( $t_repo === false || $t_repo['slug'] === $t_new_slug ) {
			continue;
		}

		$t_lock = dwg_git_storage_lock();

		$t_old_base = repository_basename( $t_repo_id );
		$t_new_base = $t_new_slug . '-r' . $t_repo_id;
		$t_old_bare = $t_root . '/' . $t_old_base . '.git';
		$t_new_bare = $t_root . '/' . $t_new_base . '.git';

		if( !is_dir( $t_old_bare ) ) {
			# Nothing materialised yet — just refresh the slug.
			db_param_push();
			db_query( 'UPDATE {repository} SET slug=' . db_param() . ' WHERE id=' . db_param(),
				array( $t_new_slug, $t_repo_id ) );
			unset( $g_cache_repository[$t_repo_id] );
			dwg_git_storage_unlock( $t_lock );
			continue;
		}

		if( file_exists( $t_new_bare ) ) {
			# Never clobber a directory that might be a repository; the old
			# name keeps working (lookup is by stored slug).
			error_log( 'repository_rename_for_owner_project: target ' . $t_new_bare . ' already exists; rename skipped' );
			dwg_git_storage_unlock( $t_lock );
			continue;
		}

		if( !rename( $t_old_bare, $t_new_bare ) ) {
			error_log( 'repository_rename_for_owner_project: rename ' . $t_old_bare . ' -> ' . $t_new_bare . ' failed' );
			dwg_git_storage_unlock( $t_lock );
			continue;
		}

		db_param_push();
		db_query( 'UPDATE {repository} SET slug=' . db_param() . ' WHERE id=' . db_param(),
			array( $t_new_slug, $t_repo_id ) );
		unset( $g_cache_repository[$t_repo_id] );

		# The LFS object store is named after the repository too, so it moves
		# with it.  Unlike the worktree it cannot be discarded and rebuilt:
		# it is the only copy of every large file.
		$t_lfs_root = rtrim( (string)config_get_global( 'git_lfs_root', '' ), '/' );
		if( $t_lfs_root !== '' && is_dir( $t_lfs_root . '/' . $t_old_base )
			&& !file_exists( $t_lfs_root . '/' . $t_new_base ) ) {
			if( !rename( $t_lfs_root . '/' . $t_old_base, $t_lfs_root . '/' . $t_new_base ) ) {
				error_log( 'repository_rename_for_owner_project: LFS store rename '
					. $t_old_base . ' -> ' . $t_new_base . ' failed' );
			}
		}

		# Remove the stale worktree (and any leftover at the new name) so the
		# lazy re-clone starts clean.
		$t_wt_root = config_get_global( 'git_worktree_root' );
		if( !is_blank( $t_wt_root ) && is_dir( $t_wt_root ) ) {
			foreach( array( $t_old_base, $t_new_base ) as $t_base ) {
				$t_worktree = $t_wt_root . '/' . $t_base;
				if( is_dir( $t_worktree ) && !is_link( $t_worktree ) ) {
					exec( 'rm -rf ' . escapeshellarg( $t_worktree ) );
				}
			}
		}

		dwg_git_storage_unlock( $t_lock );
	}
}

/**
 * Permanently remove one repository: its rows, its bare repository, its
 * worktree and its git-LFS objects.
 *
 * There was no way to remove a repository at all before this.  project_delete()
 * never touched them, so deleting a project left the {repository} row, the
 * {project_repository} links, the bare repository, the worktree and the LFS
 * objects behind, with nothing reporting them -- the Git Store's "orphan"
 * status means the opposite case, on disk with no row.  Nothing prunes LFS
 * objects, so a repository of large binaries goes on costing its full size
 * for ever.
 *
 * This is deliberately NOT called from project_delete().  Deleting a project
 * already deletes its documents, which makes the bare repository the only
 * remaining record of their content and history; destroying that as a side
 * effect of deleting a project would be irreversible and unasked for.  An
 * administrator removes it explicitly instead, from Manage -> Git Store.
 *
 * Refuses while any project still links to the repository, or while the
 * project that owns it exists: those are repositories in use.
 *
 * @param int  $p_repository_id
 * @param bool $p_force  Skip the in-use check (for a caller that has already
 *                       established the repository is unreachable).
 * @return array{removed: array, failed: array, refused: string}
 */
function repository_remove( int $p_repository_id, bool $p_force = false ): array {
	return repository_association_with_lock( static fn() => repository_remove_locked( $p_repository_id, $p_force ) );
}

/** @internal Keep repository removal serialised with new project associations. */
function repository_remove_locked( int $p_repository_id, bool $p_force = false ): array {
	$t_result = array( 'removed' => array(), 'failed' => array(), 'refused' => '' );

	$t_row = repository_get_row( $p_repository_id );
	if( $t_row === false ) {
		$t_result['refused'] = 'no such repository';
		return $t_result;
	}

	if( !$p_force ) {
		$t_bare = repository_bare_path( $p_repository_id );
		if( is_dir( $t_bare ) && trim( repository_submodule_git( $t_bare,
			array( 'for-each-ref', '--format=%(refname)', 'refs/doctis/submodules/' ) ) ) !== '' ) {
			$t_result['refused'] = 'retained by historical submodule compositions; forced deletion breaks those checkouts';
			return $t_result;
		}
		# A link row to a project that no longer exists is garbage, not use:
		# project_delete() leaves those behind as well, and counting them
		# would make a dead repository permanently unremovable.
		$t_projects = array_values( array_filter(
			repository_project_ids( $p_repository_id ),
			static fn( $p_id ) => project_exists( (int)$p_id ) ) );
		if( $t_projects ) {
			$t_result['refused'] = 'still used by project(s) '
				. implode( ', ', array_map( 'intval', $t_projects ) );
			return $t_result;
		}
		if( project_exists( (int)$t_row['owner_project_id'] ) ) {
			$t_result['refused'] = 'its owner project still exists';
			return $t_result;
		}
	}

	$t_basename = repository_basename( $p_repository_id );
	$t_lfs_root = rtrim( (string)config_get_global( 'git_lfs_root', '' ), '/' );

	$t_targets = array(
		repository_bare_path( $p_repository_id ),
		repository_worktree_path( $p_repository_id ),
	);
	if( $t_lfs_root !== '' && $t_basename !== '' ) {
		$t_targets[] = $t_lfs_root . '/' . $t_basename;
	}

	$t_lock = dwg_git_storage_lock();
	try {
		foreach( $t_targets as $t_path ) {
			# Never follow a symbolic link out of the storage roots, and never
			# act on a path that did not come from the configured roots.
			if( $t_path === '' || !is_dir( $t_path ) || is_link( $t_path ) ) {
				continue;
			}
			exec( 'rm -rf -- ' . escapeshellarg( $t_path ) . ' 2>&1', $t_out, $t_rc );
			clearstatcache( true, $t_path );
			if( file_exists( $t_path ) ) {
				$t_result['failed'][$t_path] = implode( "\n", $t_out );
			} else {
				$t_result['removed'][] = $t_path;
			}
		}

		# The rows go last: while they exist the repository is still findable,
		# so a failure half way through leaves something to retry rather than
		# directories nothing refers to.
		db_param_push();
		db_query( 'DELETE FROM {project_repository} WHERE repository_id=' . db_param(),
			array( $p_repository_id ) );
		db_param_push();
		db_query( 'DELETE FROM {repository} WHERE id=' . db_param(), array( $p_repository_id ) );

		global $g_cache_repository;
		unset( $g_cache_repository[$p_repository_id] );
	} finally {
		dwg_git_storage_unlock( $t_lock );
	}

	return $t_result;
}

/**
 * Number of {repository} rows.
 *
 * @return int
 */
function repository_count(): int {
	return (int)db_result( db_query( 'SELECT COUNT(*) FROM {repository}' ) );
}

/**
 * Entries under the git storage and worktree roots, excluding the storage
 * lock file: everything repository_reset_storage() removes.
 *
 * @return array Absolute paths.
 */
function repository_storage_entries(): array {
	$t_entries = array();
	# The LFS object store is part of the git document store even though it
	# sits outside the bare repositories: a reset that left it behind would
	# leave orphaned large files no repository refers to.
	foreach( array( 'git_storage_root', 'git_worktree_root', 'git_lfs_root' ) as $t_option ) {
		$t_root = rtrim( (string)config_get_global( $t_option ), '/' );
		if( is_blank( $t_root ) || !is_dir( $t_root ) || realpath( $t_root ) === '/' ) {
			continue;
		}
		foreach( scandir( $t_root ) ?: array() as $t_name ) {
			if( $t_name !== '.' && $t_name !== '..' && $t_name !== '.doctis-lock' ) {
				$t_entries[] = $t_root . '/' . $t_name;
			}
		}
	}
	return $t_entries;
}

/**
 * Empty the git document store: remove every bare repository and server
 * worktree, keeping both root directories (with their ownership and mode)
 * and the storage lock file.  The web equivalent of doctis-git-reset.sh.
 *
 * Callers must first ensure no {repository} rows remain; otherwise the
 * database references repositories that no longer exist.
 *
 * @return array{removed: array, failed: array} Absolute paths; failures map path to error output.
 */
function repository_reset_storage(): array {
	$t_result = array( 'removed' => array(), 'failed' => array() );
	$t_lock = dwg_git_storage_lock();
	try {
		foreach( repository_storage_entries() as $t_path ) {
			$t_out = array();
			exec( 'rm -rf -- ' . escapeshellarg( $t_path ) . ' 2>&1', $t_out, $t_rc );
			clearstatcache( true, $t_path );
			if( file_exists( $t_path ) || is_link( $t_path ) ) {
				$t_result['failed'][$t_path] = implode( "\n", $t_out );
			} else {
				$t_result['removed'][] = $t_path;
			}
		}
	} finally {
		dwg_git_storage_unlock( $t_lock );
	}
	return $t_result;
}
