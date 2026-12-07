<?php
# Small, read-only previews of immutable repository content. Callers must
# authorise the document/project before reading; these helpers grant no access.
require_api( 'git_store_api.php' );
require_once( __DIR__ . '/classes/RepositoryMarkdown.class.php' );

/** Read only a regular root README.md (also accepting case variants).
 * The root may be a registered subtree. Never search children or follow links.
 * Check the Git object's size before reading it into PHP memory.
 */
function repository_preview_readme( array $p_repo, string $p_commit, string $p_root = '' ): array {
	$t_result = array( 'status' => 'unavailable', 'path' => '', 'content' => '' );
	if( empty( $p_repo['bare'] ) || !is_dir( $p_repo['bare'] )
		|| !preg_match( '/\A[0-9a-f]{40}\z/', $p_commit )
		|| strpos( $p_root, "\0" ) !== false
		|| preg_match( '~(?:\A/|/\z|(?:\A|/)\.\.?(?:/|\z))~', $p_root ) ) {
		return $t_result;
	}
	$t_tree = git_store_run( $p_repo['bare'], true,
		'ls-tree -l -z ' . escapeshellarg( $p_commit . ':' . $p_root ), $t_rc );
	if( $t_rc !== 0 ) {
		return $t_result;
	}
	$t_result['status'] = 'missing';
	$t_candidates = array();
	foreach( explode( "\0", $t_tree ) as $t_entry ) {
		if( preg_match( '/\A(\d+) (\w+) ([0-9a-f]{40})\s+(-|\d+)\t(.+)\z/s', $t_entry, $t_match )
			&& strcasecmp( $t_match[5], 'README.md' ) === 0 ) {
			$t_candidates[$t_match[5]] = $t_match;
		}
	}
	if( !$t_candidates ) {
		return $t_result;
	}
	ksort( $t_candidates, SORT_STRING );
	$t_entry = $t_candidates['README.md'] ?? reset( $t_candidates );
	$t_result['path'] = ( $p_root === '' ? '' : $p_root . '/' ) . $t_entry[5];
	$t_result['status'] = 'unavailable';
	if( $t_entry[2] !== 'blob' || !in_array( $t_entry[1], array( '100644', '100755' ), true ) ) {
		return $t_result;
	}
	if( (int)$t_entry[4] > 262144 ) {
		$t_result['status'] = 'too_large';
		return $t_result;
	}
	$t_content = git_store_run( $p_repo['bare'], true, 'cat-file blob ' . escapeshellarg( $t_entry[3] ), $t_rc );
	if( $t_rc !== 0 ) {
		return $t_result;
	}
	if( strpos( $t_content, "\0" ) !== false || !mb_check_encoding( $t_content, 'UTF-8' ) ) {
		$t_result['status'] = 'binary';
		return $t_result;
	}
	# An LFS pointer is metadata, not the document it refers to. LFS-backed
	# previews can share the future authenticated asset-delivery mechanism.
	if( preg_match( '~\Aversion https://git-lfs.github.com/spec/v1\r?\n~', $t_content ) ) {
		$t_result['status'] = 'unavailable';
		return $t_result;
	}
	$t_result['status'] = 'ok';
	$t_result['content'] = $t_content;
	return $t_result;
}

/** Resolve a Markdown link without granting repository browsing rights.
 * Relative links stay at the displayed commit and within the registered root.
 * File links use the existing download route until file previews are added.
 */
function repository_preview_link( string $p_url, int $p_project_id, string $p_commit,
	string $p_root, bool $p_can_browse ): ?string {
	$t_url = trim( html_entity_decode( $p_url, ENT_QUOTES, 'UTF-8' ) );
	if( preg_match( '/[\x00-\x20\x7f\\\\]/', $t_url ) ) {
		return null;
	}
	if( strpos( $t_url, '#' ) === 0 ) {
		return '#repository-readme-' . substr( $t_url, 1 );
	}
	if( preg_match( '/\A(?:https?:\/\/|mailto:)/i', $t_url ) ) {
		return $t_url;
	}
	if( !$p_can_browse || $t_url === '' || strpos( $t_url, '//' ) === 0
		|| preg_match( '/\A[^\/]*:/', $t_url ) ) {
		return null;
	}
	$t_path = parse_url( $t_url, PHP_URL_PATH );
	if( !is_string( $t_path ) || $t_path === '' ) {
		return null;
	}
	$t_path = rawurldecode( $t_path );
	if( preg_match( '/[\x00-\x1f\x7f\\\\]/', $t_path ) ) {
		return null;
	}
	$t_parts = $t_path[0] === '/' || $p_root === '' ? array() : explode( '/', $p_root );
	foreach( explode( '/', $t_path ) as $t_part ) {
		if( $t_part === '' || $t_part === '.' ) {
			continue;
		}
		if( $t_part === '..' ) {
			if( !$t_parts ) {
				return null;
			}
			array_pop( $t_parts );
		} else {
			$t_parts[] = $t_part;
		}
	}
	$t_path = implode( '/', $t_parts );
	if( $p_root !== '' && $t_path !== $p_root && strpos( $t_path, $p_root . '/' ) !== 0 ) {
		return null;
	}
	$t_directory = $t_path === '' || substr( $t_url, -1 ) === '/';
	return ( $t_directory ? 'dwg_repo_files_page.php' : 'dwg_repo_file_download.php' ) . '?'
		. http_build_query( array( 'project_id' => $p_project_id, 'rev' => $p_commit,
			( $t_directory ? 'dir' : 'path' ) => $t_path ), '', '&', PHP_QUERY_RFC3986 );
}

/** Render repository Markdown independently of user text-formatting settings. */
function repository_preview_markdown( string $p_content, int $p_project_id, string $p_commit,
	string $p_root, bool $p_can_browse ): string {
	$t_parser = new RepositoryMarkdown( static function( string $p_url ) use (
		$p_project_id, $p_commit, $p_root, $p_can_browse ) {
		return repository_preview_link( $p_url, $p_project_id, $p_commit, $p_root, $p_can_browse );
	}, 'repository-readme-' );
	return $t_parser->text( $p_content );
}
