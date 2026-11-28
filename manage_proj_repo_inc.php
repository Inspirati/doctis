<?php
# Doctis — "Repository" block of the Manage Project page
# (doc/git/SOURCE_REPOSITORIES.md, doc/git/GIT_ARCHITECTURE.md).
# Included from manage_proj_edit_page.php.
#
# One place for everything that decides what kind of project this is:
#   - which git repository its documents live in, its own or inherited;
#   - that repository's push policy, document control or source;
#   - whether source release records may be registered in this project.
#
# The first two are per *repository* and the third is per project, which is
# why they are shown together: a repository cannot be append-only for
# document control and rewritable for source development at the same time, so
# a source project needs its own repository.  §1.2 of SOURCE_REPOSITORIES.md.
#
# Expects: $f_project_id.

require_api( 'repository_api.php' );
require_api( 'file_dwg_api.php' );

$t_repo_id        = repository_id_for_project( $f_project_id );
$t_repo_state     = repository_association_state( (int)$f_project_id );
$t_repo_own       = repository_project_owns( (int)$f_project_id, $t_repo_id );
$t_repo_row       = $t_repo_id > 0 ? repository_get_row( $t_repo_id ) : false;
$t_repo_owner     = $t_repo_row ? (int)$t_repo_row['owner_project_id'] : 0;
$t_repo_bare      = $t_repo_id > 0 ? repository_bare_path( $t_repo_id ) : '';
$t_repo_on_disk   = $t_repo_bare !== '' && is_dir( $t_repo_bare );
$t_repo_policy    = $t_repo_on_disk ? repository_push_policy( $t_repo_id ) : '';
$t_repo_sharers   = $t_repo_id > 0 ? count( repository_project_ids( $t_repo_id ) ) : 0;
$t_repo_releases  = file_dwg_source_release_enabled( $f_project_id );

# Relaxing history protection is an administrator's call, as it is on Manage
# → Git Store; enabling release records in a project is the project manager's.
$t_repo_can_policy = $t_repo_own && $t_repo_on_disk && access_has_global_level( ADMINISTRATOR );

# A project may be given its own repository only while nothing of its own is
# stored in the one it currently uses: moving existing documents between
# repositories is a separate operation (file_dwg_primary_move_prepare()).
db_param_push();
$t_repo_doc_count = (int)db_result( db_query(
	'SELECT COUNT(*) FROM {dwg_primary_file} f INNER JOIN {dwg} d ON d.id = f.dwg_id'
	. ' WHERE d.project_id=' . db_param(), array( (int)$f_project_id ) ) );
$t_repo_used = config_get( 'repository_storage_used', OFF, ALL_USERS, $f_project_id );
$t_repo_can_split = !$t_repo_own && $t_repo_doc_count === 0 && !$t_repo_used;
?>
<div class="col-md-12 col-xs-12">
	<div class="space-10"></div>
	<div id="repository" class="form-container">
	<form method="post" action="manage_proj_repo_update.php">
		<?php echo form_security_field( 'manage_proj_repo_update' ) ?>
		<input type="hidden" name="project_id" value="<?php echo (int)$f_project_id ?>" />
		<input type="hidden" name="expected_repository_id" value="<?php echo (int)$t_repo_state['bound_id'] ?>" />
		<div class="widget-box widget-color-blue2">
			<div class="widget-header widget-header-small">
				<h4 class="widget-title lighter">
					<?php print_icon( 'fa-archive', 'ace-icon' ); ?>
					<?php echo lang_get( 'project_repository_section' ) ?>
				</h4>
			</div>
			<div class="widget-body">
			<div class="widget-main no-padding">
			<div class="table-responsive">
			<table class="table table-bordered table-condensed table-striped">
				<tr>
					<th class="category width-30"><?php echo lang_get( 'project_repository' ) ?></th>
					<td>
<?php if( $t_repo_id === 0 ): ?>
						<span class="grey"><?php echo lang_get( $t_repo_state['problem']
							? 'project_repository_select_required' : 'project_repository_none' ) ?></span>
<?php else: ?>
						<a href="manage_git_store_page.php?repo=<?php echo urlencode( repository_basename( $t_repo_id ) ) ?>"><code><?php
							echo string_display_line( repository_basename( $t_repo_id ) ) ?></code></a>
<?php	if( $t_repo_own ): ?>
						&nbsp;<span class="label label-success"><?php echo lang_get( 'project_repository_own' ) ?></span>
<?php	else: ?>
						&nbsp;<span class="label label-default"><?php echo lang_get( $t_repo_state['bound_id'] > 0
							? 'project_repository_shared' : 'project_repository_prospective' ) ?></span>
						<span class="small">&nbsp;<?php echo sprintf( lang_get( 'project_repository_from' ),
							'<a href="manage_proj_edit_page.php?project_id=' . $t_repo_owner . '">'
							. string_display_line( project_get_name( $t_repo_owner ) ) . '</a>' ) ?></span>
<?php	endif; ?>
<?php	if( $t_repo_sharers > 1 ): ?>
						<br /><span class="small"><?php echo sprintf(
							lang_get( 'project_repository_shared_by' ), $t_repo_sharers ) ?></span>
<?php	endif; ?>
<?php	# A repository nobody has pushed to yet is waiting for its first push:
		# say so.  Clone and Push sit side by side; Push leads to a page that
		# walks through putting an existing repository here.
		$t_repo_empty = repository_is_empty( $t_repo_id ); ?>
<?php	if( $t_repo_empty ): ?>
						&nbsp;<span class="label label-warning"><?php echo lang_get( 'project_repository_empty' ) ?></span>
<?php	endif; ?>
<?php	if( repository_user_can_clone( $f_project_id ) ): ?>
						<br /><a href="dwg_repo_clone_page.php?project_id=<?php echo (int)$f_project_id ?>"
							class="btn btn-primary btn-sm btn-white btn-round" style="margin-top:6px">
							<?php print_icon( 'fa-download', 'ace-icon' ); ?>
							<?php echo lang_get( 'repo_clone_button' ) ?>
						</a>
<?php		if( repository_user_can_push( $f_project_id ) ): ?>
						<a href="dwg_repo_push_page.php?project_id=<?php echo (int)$f_project_id ?>"
							class="btn btn-primary btn-sm btn-white btn-round" style="margin-top:6px">
							<?php print_icon( 'fa-upload', 'ace-icon' ); ?>
							<?php echo lang_get( 'repo_push_button' ) ?>
						</a>
<?php		endif; ?>
<?php	endif; ?>
<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th class="category"><?php echo lang_get( 'project_repository_assignment' ) ?></th>
					<td>
						<p class="small"><?php echo lang_get( $t_repo_state['bound_id'] > 0
							? 'project_repository_fixed_help' : 'project_repository_binding_help' ) ?></p>
<?php if( !$t_repo_own && ( ( !$t_repo_used && $t_repo_doc_count === 0 )
	|| ( $t_repo_state['bound_id'] === 0 && access_has_global_level( ADMINISTRATOR ) ) ) ): ?>
						<select name="repository_id" aria-label="<?php echo lang_get( 'project_repository_select' ) ?>" class="input-sm">
							<option value="0"><?php echo lang_get( 'project_repository_select' ) ?></option>
<?php
	$t_repo_choices = db_query( 'SELECT id, name, owner_project_id FROM {repository} ORDER BY name, id' );
	while( $t_choice = db_fetch_array( $t_repo_choices ) ) {
		$t_choice_owner = (int)$t_choice['owner_project_id'];
		if( !project_exists( $t_choice_owner ) || !access_has_project_level( config_get( 'manage_project_threshold' ), $t_choice_owner ) ) {
			continue;
		}
?>
							<option value="<?php echo (int)$t_choice['id'] ?>"><?php
								echo string_display_line( repository_basename( (int)$t_choice['id'] ) ) ?></option>
<?php } ?>
						</select>
						<button type="submit" name="action" value="assign" class="btn btn-sm btn-white btn-round"><?php echo lang_get( 'project_repository_assign' ) ?></button>
						<p class="small"><?php echo lang_get( 'project_repository_assignment_help' ) ?></p>
<?php endif; ?>
<?php if( access_has_global_level( ADMINISTRATOR ) ): ?>
						<a href="manage_repo_associations_page.php"><?php echo lang_get( 'project_repository_review' ) ?></a>
<?php endif; ?>
					</td>
				</tr>

				<tr>
					<th class="category"><?php echo lang_get( 'push_policy_label' ) ?></th>
					<td>
<?php if( !$t_repo_on_disk ): ?>
						<span class="grey small"><?php echo lang_get( 'project_repository_policy_later' ) ?></span>
<?php elseif( $t_repo_can_policy ): ?>
						<select name="push_policy" class="input-sm">
							<option value="<?php echo DWG_PUSH_POLICY_DOCUMENT ?>"<?php
								echo $t_repo_policy === DWG_PUSH_POLICY_DOCUMENT ? ' selected="selected"' : '' ?>><?php
								echo lang_get( 'push_policy_document' ) ?></option>
							<option value="<?php echo DWG_PUSH_POLICY_SOURCE ?>"<?php
								echo $t_repo_policy === DWG_PUSH_POLICY_SOURCE ? ' selected="selected"' : '' ?>><?php
								echo lang_get( 'push_policy_source' ) ?></option>
						</select>
						<br /><span class="small"><?php echo lang_get( $t_repo_policy === DWG_PUSH_POLICY_SOURCE
							? 'push_policy_source_help' : 'push_policy_document_help' ) ?></span>
<?php	if( $t_repo_sharers > 1 ): ?>
						<br /><span class="small"><strong><?php echo sprintf(
							lang_get( 'project_repository_policy_shared_warning' ), $t_repo_sharers ) ?></strong></span>
<?php	endif; ?>
<?php else: ?>
						<?php echo lang_get( $t_repo_policy === DWG_PUSH_POLICY_SOURCE
							? 'push_policy_source' : 'push_policy_document' ) ?>
						<br /><span class="small"><?php echo $t_repo_own
							? lang_get( 'project_repository_policy_admin_only' )
							: sprintf( lang_get( 'project_repository_policy_on_owner' ),
								'<a href="manage_proj_edit_page.php?project_id=' . $t_repo_owner . '#repository">'
								. string_display_line( project_get_name( $t_repo_owner ) ) . '</a>' ) ?></span>
<?php endif; ?>
					</td>
				</tr>

				<tr>
					<th class="category"><?php echo lang_get( 'project_repository_releases_label' ) ?></th>
					<td>
						<label class="nopadding">
							<input type="checkbox" class="ace" name="source_release_enabled"
								<?php echo $t_repo_releases ? 'checked="checked"' : '' ?> />
							<span class="lbl">&nbsp;<?php echo lang_get( 'project_repository_releases_enable' ) ?></span>
						</label>
						<br /><span class="small"><?php echo lang_get( 'project_repository_releases_help' ) ?></span>
					</td>
				</tr>
				<tr>
					<th class="category"><?php echo lang_get( 'repository_submodules' ) ?></th>
					<td><p class="small"><?php echo lang_get( 'repository_submodules_help' ) ?></p>
<?php if( $t_repo_id > 0 && $t_repo_own ): ?>
<?php $t_composition = repository_submodule_report()[$t_repo_id]; ?>
						<strong><?php echo lang_get( 'repository_submodules_' . $t_composition['state'] ) ?></strong>
						<a href="manage_repo_submodules_page.php?project_id=<?php echo (int)$f_project_id ?>"><?php echo lang_get( 'repository_submodules_manage' ) ?></a>
<?php endif; ?>
					</td>
				</tr>

				<tr>
					<th class="category"><?php echo lang_get( 'project_repository_separate' ) ?></th>
					<td>
<?php if( $t_repo_own ): ?>
						<span class="small"><?php echo lang_get( 'project_repository_already_own' ) ?></span>
<?php elseif( !$t_repo_can_split ): ?>
						<span class="small"><?php echo sprintf(
							lang_get( 'project_repository_has_documents' ), $t_repo_doc_count ) ?></span>
<?php else: ?>
						<button type="submit" name="action" value="create"
							class="btn btn-sm btn-white btn-round">
							<?php echo lang_get( 'project_repository_create_button' ) ?>
						</button>
						<br /><span class="small"><?php echo lang_get( 'project_repository_create_help' ) ?></span>
<?php endif; ?>
					</td>
				</tr>
			</table>
			</div>
			</div>
			<div class="widget-toolbox padding-8 clearfix">
				<button type="submit" name="action" value="update" class="btn btn-primary btn-white btn-round">
					<?php echo lang_get( 'project_repository_update_button' ) ?>
				</button>
			</div>
			</div>
		</div>
	</form>
	</div>
</div>
