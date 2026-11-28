<?php
# Doctis — preview/retry repository composition and explicitly refresh pins.
require_once( 'core.php' );
require_api( 'repository_api.php' );
require_api( 'form_api.php' );
require_api( 'html_api.php' );
require_api( 'print_api.php' );

use Mantis\Exceptions\ClientException;

auth_reauthenticate();
$f_project_id = gpc_get_int( 'project_id' );
project_ensure_exists( $f_project_id );
$g_project_override = $f_project_id;
access_ensure_project_level( config_get( 'manage_project_threshold' ), $f_project_id );
$t_repository_id = repository_id_for_project( $f_project_id );
if( !repository_project_owns( $f_project_id, $t_repository_id ) ) {
	access_denied();
}

/** A confirmation covers both topology and the exact parent/child versions. */
function repository_submodule_preview( int $p_id ): array {
	return array( repository_submodule_graph(), repository_submodule_report()[$p_id],
		repository_submodule_report( false, $p_id )[$p_id] );
}

/** Explain known recoverable states; retain Git diagnostics for the manager. */
$t_reason = static function( string $p_message ): string {
	$t_known = array( 'parent_uncreated', 'child_unassigned', 'child_empty', 'repository_cycle',
		'parent_detached', 'gitmodules_not_regular', 'duplicate_gitmodules_key', 'duplicate_submodule_path',
		'managed_gitlink_missing', 'managed_path_changed', 'submodule_path_collision', 'submodule_name_collision', 'stale_parent' );
	return in_array( $p_message, $t_known, true ) ? lang_get( 'repository_submodules_reason_' . $p_message ) : $p_message;
};

$t_applied = null;
if( $_SERVER['REQUEST_METHOD'] === 'POST' ) {
	form_security_validate( 'repository_submodules' );
	$f_action = gpc_get_string( 'action' );
	if( !in_array( $f_action, array( 'reconcile', 'refresh' ), true ) ) {
		throw new ClientException( 'Unknown submodule action', ERROR_INVALID_FIELD_VALUE, array( 'action' ) );
	}
	$f_fingerprint = gpc_get_string( 'fingerprint' );
	$t_applied = repository_association_with_lock( static function() use ( $t_repository_id, $f_project_id, $f_action, $f_fingerprint ): array {
		$t_review = repository_submodule_preview( $t_repository_id );
		if( !repository_project_owns( $f_project_id, repository_id_for_project( $f_project_id ) )
			|| repository_id_for_project( $f_project_id ) !== $t_repository_id
			|| !hash_equals( hash( 'sha256', json_encode( $t_review ) ), $f_fingerprint ) ) {
			throw new ClientException( lang_get( 'project_repository_review_changed' ), ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		$t_chosen = $t_review[$f_action === 'refresh' ? 2 : 1];
		$t_selection = array( 'head' => $t_chosen['head'], 'branch' => $t_chosen['branch'] ?? '',
			'pins' => array_map( static fn( $p_entry ) => $p_entry['sha'], $t_chosen['entries'] ) );
		return repository_submodule_report( true, $f_action === 'refresh' ? $t_repository_id : 0,
			array( $t_repository_id => $t_selection ) )[$t_repository_id];
	} );
	form_security_purge( 'repository_submodules' );
}
$t_preview = repository_submodule_preview( $t_repository_id );
$t_status = $t_preview[1];
$t_latest = $t_preview[2];
layout_page_header( lang_get( 'repository_submodules' ) );
layout_page_begin( 'manage_overview_page.php' );
print_manage_menu();
?>
<div class="col-md-12 col-xs-12">
	<h3><?php echo lang_get( 'repository_submodules' ), ': ', string_display_line( repository_basename( $t_repository_id ) ) ?></h3>
	<p><?php echo lang_get( 'repository_submodules_help' ) ?></p>
	<p><?php echo lang_get( 'repository_submodules_limits' ) ?></p>
<?php if( $t_applied !== null ): ?>
	<div class="alert alert-info"><?php echo lang_get( 'repository_submodules_' . $t_applied['state'] );
		if( $t_applied['message'] !== '' ) { echo ': ', string_display_line( $t_reason( $t_applied['message'] ) ); } ?></div>
<?php endif; ?>
	<p><strong><?php echo lang_get( 'status' ) ?>:</strong> <?php echo lang_get( 'repository_submodules_' . $t_status['state'] );
		if( $t_status['message'] !== '' ) { echo ': ', string_display_line( $t_reason( $t_status['message'] ) ); } ?></p>
	<div class="table-responsive"><table class="table table-bordered table-striped">
		<thead><tr><th><?php echo lang_get( 'project_repository' ) ?></th><th><?php echo lang_get( 'repository_submodules_path' ) ?></th>
			<th><?php echo lang_get( 'repository_submodules_selected' ) ?></th><th><?php echo lang_get( 'repository_submodules_latest' ) ?></th></tr></thead>
		<tbody>
<?php foreach( $t_status['entries'] as $t_id => $t_entry ): ?>
		<tr><td><?php echo string_display_line( repository_basename( $t_id ) ) ?></td>
			<td><code><?php echo string_display_line( $t_entry['path'] ) ?></code></td>
			<td><code><?php echo $t_entry['sha'] ?></code></td>
			<td><code><?php echo string_display_line( $t_latest['entries'][$t_id]['sha'] ?? '' ) ?></code></td></tr>
<?php endforeach; ?>
		</tbody>
	</table></div>
	<form method="post" action="manage_repo_submodules_page.php">
		<?php echo form_security_field( 'repository_submodules' ) ?>
		<input type="hidden" name="project_id" value="<?php echo $f_project_id ?>" />
		<input type="hidden" name="fingerprint" value="<?php echo hash( 'sha256', json_encode( $t_preview ) ) ?>" />
		<button name="action" value="reconcile" class="btn btn-primary"><?php echo lang_get( 'repository_submodules_reconcile' ) ?></button>
		<button name="action" value="refresh" class="btn btn-default"><?php echo lang_get( 'repository_submodules_refresh' ) ?></button>
	</form>
	<p><code>git submodule update --init --recursive</code></p>
	<p><?php echo lang_get( 'repository_submodules_edit_help' ) ?></p>
	<a href="manage_proj_edit_page.php?project_id=<?php echo $f_project_id ?>#repository"><?php echo lang_get( 'back_link' ) ?></a>
</div>
<?php layout_page_end();
