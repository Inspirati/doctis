<?php
# Included only inside the primary-content access check on the document view.
if( !defined( 'DWG_VIEW_INC_ALLOW' ) || !$t_is_source_release ) {
	return;
}
require_api( 'repository_preview_api.php' );
$t_readme_project = (int)dwg_get_field( $f_dwg_id, 'project_id' );
$t_readme = repository_preview_readme(
	array( 'bare' => dwg_project_bare_repo_path( $t_readme_project ) ),
	$t_primary_file['git_sha'], $t_primary_file['git_path'] );
if( $t_readme['status'] === 'missing' ) {
	return;
}
?>
<div class="col-md-12 col-xs-12">
	<div class="space-10"></div>
	<div id="repository_readme" class="widget-box widget-color-blue2">
		<div class="widget-header widget-header-small">
			<h4 class="widget-title lighter">
				<?php print_icon( 'fa-file-text-o', 'ace-icon' ); ?> README.md
			</h4>
			<div class="widget-toolbar">
				<a data-action="collapse" href="#"><?php print_icon( 'fa-chevron-up', '1 ace-icon bigger-125' ); ?></a>
			</div>
		</div>
		<div class="widget-body">
			<div class="widget-main">
				<p class="small grey"><?php echo sprintf( lang_get( 'repository_readme_revision' ),
					'<code>' . string_display_line( substr( $t_primary_file['git_sha'], 0, 8 ) ) . '</code>' ); ?></p>
<?php if( $t_readme['status'] === 'ok' ): ?>
				<div class="repository-markdown"><?php echo repository_preview_markdown(
					$t_readme['content'], $t_readme_project, $t_primary_file['git_sha'],
					$t_primary_file['git_path'], $t_can_clone ); ?></div>
<?php else: ?>
				<p class="grey"><?php echo lang_get( 'repository_readme_' . $t_readme['status'] ); ?></p>
<?php endif; ?>
			</div>
		</div>
	</div>
</div>
