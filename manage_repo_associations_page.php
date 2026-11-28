<?php
# Doctis — preview and save verified existing repository associations.
require_once( 'core.php' );
require_api( 'repository_api.php' );
require_api( 'form_api.php' );
require_api( 'html_api.php' );
require_api( 'print_api.php' );

use Mantis\Exceptions\ClientException;

auth_reauthenticate();
access_ensure_global_level( ADMINISTRATOR );
$t_saved = null;
if( $_SERVER['REQUEST_METHOD'] === 'POST' ) {
	form_security_validate( 'repository_associations' );
	$f_fingerprint = gpc_get_string( 'report_fingerprint' );
	$t_saved = repository_association_with_lock( static function() use ( $f_fingerprint ): int {
		$t_report = repository_association_report();
		if( !hash_equals( hash( 'sha256', json_encode( $t_report ) ), $f_fingerprint ) ) {
			throw new ClientException( lang_get( 'project_repository_review_changed' ), ERROR_INVALID_FIELD_VALUE, array( 'repository_id' ) );
		}
		return repository_association_apply_report( $t_report );
	} );
	form_security_purge( 'repository_associations' );
}
$t_report = repository_association_report();
$t_ready = count( array_filter( $t_report, static fn( $p_item ) => $p_item['status'] === 'ready' ) );
layout_page_header( lang_get( 'project_repository_review' ) );
layout_page_begin( 'manage_overview_page.php' );
print_manage_menu();
?>
<div class="col-md-12 col-xs-12">
	<h3><?php echo lang_get( 'project_repository_review' ) ?></h3>
	<p><?php echo lang_get( 'project_repository_review_help' ) ?></p>
<?php if( $t_saved !== null ): ?>
	<div class="alert alert-success"><?php printf( lang_get( 'project_repository_review_saved' ), $t_saved ) ?></div>
<?php endif; ?>
	<div class="table-responsive">
	<table class="table table-bordered table-striped">
		<thead><tr>
			<th><?php echo lang_get( 'project' ) ?></th>
			<th><?php echo lang_get( 'project_repository' ) ?></th>
			<th><?php echo lang_get( 'project_repository_review_files' ) ?></th>
			<th><?php echo lang_get( 'status' ) ?></th>
		</tr></thead>
		<tbody>
<?php foreach( $t_report as $t_item ): ?>
			<tr>
				<td><a href="manage_proj_edit_page.php?project_id=<?php echo $t_item['project_id'] ?>#repository"><?php
					echo string_display_line( project_get_name( $t_item['project_id'] ) ) ?></a></td>
				<td><?php echo $t_item['repository_id'] > 0
					? string_display_line( repository_get_row( $t_item['repository_id'] ) !== false
						? repository_basename( $t_item['repository_id'] ) : (string)$t_item['repository_id'] )
					: '—' ?></td>
				<td><?php echo $t_item['file_count'] ?></td>
				<td><?php echo lang_get( 'project_repository_review_' . $t_item['status'] ) ?></td>
			</tr>
<?php endforeach; ?>
		</tbody>
	</table>
	</div>
<?php if( $t_ready > 0 ): ?>
	<form method="post" action="manage_repo_associations_page.php">
		<?php echo form_security_field( 'repository_associations' ) ?>
		<input type="hidden" name="report_fingerprint" value="<?php echo hash( 'sha256', json_encode( $t_report ) ) ?>" />
		<button type="submit" class="btn btn-primary"><?php echo lang_get( 'project_repository_review_apply' ) ?></button>
	</form>
<?php endif; ?>
</div>
<?php layout_page_end();
