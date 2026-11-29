<?php
# MantisBT - A PHP based bugtracking system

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

use CzProject\GitPhp\Git;
use CzProject\GitPhp\GitException;
use Mantis\Exceptions\ClientException;
use Mantis\Exceptions\ServiceException;

/**
 * GIT storage backend — the sole store for PRIMARY registered documents.
 *
 * Stores each document file as a git commit in the repository the owning
 * project resolves to (core/repository_api.php; repositories may be shared
 * by a project tree).  {dwg_primary_file}.git_sha holds the registered
 * commit SHA; {dwg_primary_file}.git_path holds the repo-relative file path
 * (path-as-data — chosen from $g_dwg_repo_path_template at creation, or
 * verbatim for imported repositories; this class never computes a path).
 *
 * Repository layout (naming owned by repository_api.php):
 *   <git_storage_root>/<slug>-r<repository_id>.git   — bare repo (authoritative store)
 *   <git_worktree_root>/<slug>-r<repository_id>      — working tree (write staging area)
 *
 * Config keys (config_defaults_inc.php):
 *   $g_git_storage_root   — absolute path to bare repo root
 *   $g_git_worktree_root  — absolute path to working tree root
 */
class GitFileStorageBackend implements FileStorageBackendInterface {

	# ── Private helpers ────────────────────────────────────────────────────────

	/**
	 * Ensure HOME is set so that git can locate the www-data global gitconfig,
	 * and set GIT_AUTHOR_* / GIT_COMMITTER_* from that config as a fallback.
	 *
	 * Apache does not set HOME for the www-data worker process, so git cannot
	 * find /var/www/.gitconfig.  We always force HOME to the value from
	 * /etc/passwd rather than trusting whatever Apache may have set.
	 *
	 * Additionally we propagate GIT_AUTHOR_NAME / EMAIL and their COMMITTER
	 * counterparts so that git commit never fails with "Author identity
	 * unknown" even when the HOME trick is insufficient (e.g. running under
	 * an unusual Apache configuration).
	 */
	private function ensure_git_home(): void {
		$t_www_data_home = posix_getpwuid( posix_getuid() )['dir'] ?? '/var/www';
		putenv( 'HOME=' . $t_www_data_home );

		# Read name/email from the gitconfig so we don't hard-code them here.
		# These become the fallback identity; set_git_author() overrides them
		# with the actual Doctis user's details for each operation.
		$t_gitconfig = $t_www_data_home . '/.gitconfig';
		$t_name  = trim( (string)shell_exec( 'git config --file ' . escapeshellarg( $t_gitconfig ) . ' user.name 2>/dev/null' ) );
		$t_email = trim( (string)shell_exec( 'git config --file ' . escapeshellarg( $t_gitconfig ) . ' user.email 2>/dev/null' ) );

		if( $t_name !== '' ) {
			putenv( 'GIT_AUTHOR_NAME='    . $t_name );
			putenv( 'GIT_COMMITTER_NAME=' . $t_name );
		}
		if( $t_email !== '' ) {
			putenv( 'GIT_AUTHOR_EMAIL='    . $t_email );
			putenv( 'GIT_COMMITTER_EMAIL=' . $t_email );
		}
	}

	/**
	 * Override GIT_AUTHOR_* / GIT_COMMITTER_* with the identity of the
	 * Doctis user performing the operation, so each git commit is attributed
	 * to the actual uploader rather than the generic www-data system account.
	 *
	 * Call this after ensure_git_home() — the gitconfig values set there
	 * act as a safe fallback; this method overrides only what it can resolve.
	 *
	 * Name: uses realname when set, otherwise the login username.
	 * Email: uses the address stored in the user table; if blank (the account
	 * has no email address) the gitconfig fallback is left unchanged.
	 *
	 * @param int $p_user_id  Doctis user id.
	 */
	private function set_git_author( int $p_user_id ): void {
		# user_get_name() returns realname ?? username, matching the display
		# convention used elsewhere in Doctis.
		$t_name  = user_get_name( $p_user_id );
		$t_email = user_get_email( $p_user_id );

		if( !is_blank( $t_name ) ) {
			putenv( 'GIT_AUTHOR_NAME='    . $t_name );
			putenv( 'GIT_COMMITTER_NAME=' . $t_name );
		}
		if( !is_blank( $t_email ) ) {
			putenv( 'GIT_AUTHOR_EMAIL='    . $t_email );
			putenv( 'GIT_COMMITTER_EMAIL=' . $t_email );
		}
	}

	/**
	 * Resolve the project to its repository (creating one at the top of the
	 * project tree on first need) and ensure bare repo + worktree exist on
	 * disk.
	 *
	 * @param int $p_project_id
	 * @return array{bare: string, worktree: string}
	 * @throws ServiceException
	 */
	private function ensure_project_repo( int $p_project_id ): array {
		$t_repository_id = repository_association_use_storage( $p_project_id, true );
		return repository_ensure_on_disk( $t_repository_id );
	}

	# ── Interface implementation ───────────────────────────────────────────────

	/**
	 * @inheritDoc
	 *
	 * Writes the uploaded file into the repository working tree at the
	 * caller-supplied repo-relative path (metadata['git_path']), commits it,
	 * and pushes to the bare repo.  Returns the commit SHA as the diskfile
	 * identifier and the bare repo path as the folder.
	 */
	public function store(
		string $p_tmp_file,
		int    $p_file_size,
		string $p_unique_name,
		string $p_file_path,
		bool   $p_browser_upload,
		array  $p_metadata = []
	): array {
		$this->ensure_git_home();

		$t_project_id = (int)$p_metadata['project_id'];
		$t_dwg_id     = (int)$p_metadata['dwg_id'];
		$t_user_id    = (int)$p_metadata['user_id'];
		$t_rel_path   = $p_metadata['git_path'] ?? '';

		if( $t_rel_path === '' ) {
			throw new ServiceException(
				'GitFileStorageBackend::store() requires metadata[git_path]',
				ERROR_GENERIC
			);
		}

		$this->set_git_author( $t_user_id );

		$t_paths    = $this->ensure_project_repo( $t_project_id );
		$t_bare     = $t_paths['bare'];
		$t_worktree = $t_paths['worktree'];
		repository_testing_checkpoint( 'before_store', $t_project_id );

		# Remote pushes advance the bare repo independently of this worktree;
		# sync before staging so our commit fast-forwards from origin HEAD.
		dwg_git_worktree_sync( $t_worktree );

		# Create the file's directory within the working tree if needed.
		$t_abs_file = $t_worktree . '/' . $t_rel_path;
		$t_abs_dir  = dirname( $t_abs_file );
		if( !is_dir( $t_abs_dir ) ) {
			if( !mkdir( $t_abs_dir, 0775, true ) ) {
				throw new ServiceException(
					'Unable to create directory ' . $t_abs_dir,
					ERROR_GENERIC
				);
			}
		}

		if( $p_browser_upload ) {
			if( !move_uploaded_file( $p_tmp_file, $t_abs_file ) ) {
				throw new ServiceException(
					'Unable to move uploaded file into git working tree',
					ERROR_FILE_MOVE_FAILED
				);
			}
		} else {
			if( !copy( $p_tmp_file, $t_abs_file ) || !unlink( $p_tmp_file ) ) {
				throw new ServiceException(
					'Unable to copy uploaded file into git working tree',
					ERROR_FILE_MOVE_FAILED
				);
			}
		}

		# Commit and push via czproject/git-php
		try {
			$t_git  = new Git;
			$t_repo = $t_git->open( $t_worktree );
			$t_repo->addFile( $t_rel_path );

			$t_username   = user_get_name( $t_user_id );
			$t_commit_msg = 'dwg_id=' . $t_dwg_id . ' by ' . $t_username;

			try {
				$t_repo->commit( $t_commit_msg );
			} catch( GitException $e ) {
				# Exit code 1 means "nothing to commit" — the file content is
				# already present in the tree.  Treat it as a successful store
				# and return the current HEAD SHA.
				if( $e->getCode() !== 1 ) {
					throw $e;
				}
			}
			$t_branch = $t_repo->getCurrentBranchName();
			$t_repo->push( [ 'origin', $t_branch ] );
			$t_sha = (string)$t_repo->getLastCommitId();
		} catch( GitException $e ) {
			$t_result = $e->getRunnerResult();
			$t_stderr = $t_result ? implode( "\n", $t_result->getErrorOutput() ) : '(no result)';
			throw new ServiceException(
				'Git operation failed during store: ' . $e->getMessage() . ' | stderr: ' . $t_stderr,
				ERROR_GENERIC
			);
		}

		repository_testing_checkpoint( 'after_store', $t_project_id );
		return array(
			'diskfile' => $t_sha,
			'folder'   => $t_bare,
			'content'  => '',
		);
	}

	/**
	 * @inheritDoc
	 *
	 * Retrieves file content directly from the bare repository using the
	 * stored commit SHA and repo-relative git_path, without touching the
	 * working tree.
	 */
	public function retrieve( array $p_row, int $p_project_id ) {
		$t_bare = dwg_project_bare_repo_path( $p_project_id );
		if( $t_bare === '' || !is_dir( $t_bare ) ) {
			return false;
		}
		$t_sha      = $p_row['git_sha'] ?? $p_row['diskfile'];
		$t_rel_path = $p_row['git_path'] ?? '';

		# A source release record names a tree, not a blob: `git show` would
		# emit a directory listing rather than content.  Those documents are
		# downloaded as an archive instead (file_dwg_source_release_stream()).
		if( $t_rel_path === '' || file_dwg_primary_is_tree( $p_row ) ) {
			return false;
		}

		$t_content = shell_exec(
			'git --git-dir=' . escapeshellarg( $t_bare ) .
			' show ' . escapeshellarg( $t_sha . ':' . $t_rel_path )
		);

		if( $t_content === null ) {
			return false;
		}

		# The blob may be a git-LFS pointer rather than the file itself, in
		# which case the bytes are in the LFS object store and this is a few
		# lines of text naming them.  Serving the pointer would hand the user
		# 130 bytes of metadata labelled as their CAD drawing, so resolve it.
		#
		# The object is returned as a path rather than content: these are
		# exactly the files that were too large to keep in the repository, so
		# the caller streams it.  See doc/git/GIT_LFS.md.
		$t_pointer = git_lfs_parse_pointer( $t_content );
		if( $t_pointer !== null ) {
			$t_repository_id = repository_id_for_project( $p_project_id );
			$t_object = $t_repository_id === 0
				? '' : git_lfs_object_path( $t_repository_id, $t_pointer['oid'] );
			if( $t_object === '' || !is_file( $t_object ) ) {
				# The commit refers to content this server does not hold.  Not
				# a corrupt repository — an LFS object store that was not
				# restored with it, or a push whose objects never arrived.
				error_log( 'GitFileStorageBackend::retrieve(): LFS object '
					. $t_pointer['oid'] . ' for ' . $t_rel_path
					. ' is not in the object store' );
				return false;
			}
			return array(
				'type'    => $p_row['file_type'],
				'content' => '',
				'file'    => $t_object,
				'lfs_oid' => $t_pointer['oid'],
			);
		}

		return array(
			'type'    => $p_row['file_type'],
			'content' => $t_content,
		);
	}

	/**
	 * @inheritDoc
	 *
	 * Performs a soft-delete: removes the file at metadata['git_path'] from
	 * the working tree, commits the removal, and pushes.  The file disappears
	 * from HEAD but the full commit history — including all previous content —
	 * is retained in the bare repository.
	 */
	public function delete( string $p_diskfile, int $p_project_id, array $p_metadata = [] ): void {
		$this->ensure_git_home();

		$t_dwg_id   = (int)$p_metadata['dwg_id'];
		$t_user_id  = (int)$p_metadata['user_id'];
		$t_rel_path = $p_metadata['git_path'] ?? '';

		if( $t_rel_path === '' ) {
			throw new ServiceException(
				'GitFileStorageBackend::delete() requires metadata[git_path]',
				ERROR_GENERIC
			);
		}

		$this->set_git_author( $t_user_id );

		$t_paths    = $this->ensure_project_repo( $p_project_id );
		$t_worktree = $t_paths['worktree'];

		dwg_git_worktree_sync( $t_worktree );

		try {
			$t_git  = new Git;
			$t_repo = $t_git->open( $t_worktree );
			$t_repo->removeFile( $t_rel_path );

			$t_username   = user_get_name( $t_user_id );
			$t_commit_msg = 'dwg_id=' . $t_dwg_id . ' FILE_DELETED by ' . $t_username;

			$t_repo->commit( $t_commit_msg );
			$t_branch = $t_repo->getCurrentBranchName();
			$t_repo->push( [ 'origin', $t_branch ] );
		} catch( GitException $e ) {
			throw new ServiceException(
				'Git operation failed during delete: ' . $e->getMessage(),
				ERROR_GENERIC
			);
		}
	}
}
