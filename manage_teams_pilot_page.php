<?php
# Doctis — Teams pilot setup and diagnostics.

require_once( 'core.php' );
require_api( 'access_api.php' );
require_api( 'authentication_api.php' );
require_api( 'constant_inc.php' );
require_api( 'form_api.php' );
require_api( 'html_api.php' );
require_api( 'lang_api.php' );
require_api( 'print_api.php' );
require_api( 'session_api.php' );
require_api( 'teams_pilot_api.php' );

access_ensure_global_level( ADMINISTRATOR );
auth_reauthenticate();
header( 'Cache-Control: no-store' );

$t_environment = teams_pilot_load_environment();
$t_ids = array_replace(
	array_intersect_key( $t_environment, TEAMS_PILOT_ID_LABELS ),
	session_get( 'teams_pilot_ids', array() )
);
$t_https = http_is_protocol_https();
$t_tests = array(
	'connection' => 'Test Entra connection',
	'calendar' => 'Test calendar access',
	'transaction' => 'Create and delete test event',
);
$t_runs = session_get( 'teams_pilot_runs', array() );
if( $_SERVER['REQUEST_METHOD'] === 'POST' ) {
	if( !form_security_validate( 'manage_teams_pilot' ) ) {
		return;
	}
	form_security_purge( 'manage_teams_pilot' );
	$t_test = $_POST['pilot_test'] ?? '';
	if( $t_test === 'reset' ) {
		session_delete( 'teams_pilot_ids' );
	} else if( is_string( $t_test ) && isset( $t_tests[$t_test] ) ) {
		$t_config = teams_pilot_config_from_form( $_POST, $t_environment );
		session_set( 'teams_pilot_ids', array_intersect_key( $t_config, TEAMS_PILOT_ID_LABELS ) );
		$t_posted_secret = $_POST['CLIENT_SECRET'] ?? '';
		$t_lines = !$t_https && is_string( $t_posted_secret ) && $t_posted_secret !== ''
			? array( 'Open Doctis over HTTPS to submit a client secret. This test did not contact Microsoft.' )
			: teams_pilot_run( $t_test, $t_config, 'teams_pilot_http' );
		array_unshift( $t_runs, array(
			'time' => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'test' => $t_tests[$t_test],
			'lines' => $t_lines,
		) );
		session_set( 'teams_pilot_runs', array_slice( $t_runs, 0, 10 ) );
	}
	print_header_redirect( 'manage_teams_pilot_page.php' );
	return;
}

layout_page_header( lang_get( 'manage_teams_pilot_link' ) );
layout_page_begin( __FILE__ );
print_manage_menu( 'manage_teams_pilot_page.php' );
?>

<div class="col-md-12 col-xs-12">
	<div class="space-10"></div>
	<section class="widget-box widget-color-blue2" aria-labelledby="teams-pilot-tests">
		<div class="widget-header widget-header-small">
			<h2 class="widget-title lighter" id="teams-pilot-tests">Teams pilot tests</h2>
		</div>
		<div class="widget-body">
			<div class="widget-main">
				<p>Run these checks from the Doctis pilot deployment in the Microsoft 365 global cloud.</p>
				<ul>
					<li><strong>Test Entra connection</strong> requests an application token for Microsoft Graph.</li>
					<li><strong>Test calendar access</strong> checks that the approved calendar supports Teams and that Graph denies the excluded mailbox.</li>
					<li><strong>Create and delete test event</strong> repeats the calendar checks, creates a private, free calendar entry with a Teams join link, then deletes it. The entry has no attendees. If cleanup is uncertain, look up the subject in the organiser calendar before rerunning.</li>
				</ul>
				<form method="post" action="manage_teams_pilot_page.php">
					<?php echo form_security_field( 'manage_teams_pilot' ); ?>
					<fieldset>
						<legend>Pilot settings</legend>
						<p>Enter the pilot values from IT. The connection test needs only the tenant ID, client ID and secret. The calendar and event tests also need both organiser IDs.</p>
						<?php foreach( TEAMS_PILOT_ID_LABELS as $t_name => $t_label ) { ?>
							<div class="form-group">
								<label for="teams-pilot-<?php echo htmlspecialchars( $t_name ); ?>"><?php echo htmlspecialchars( $t_label ); ?></label>
								<input type="text" class="form-control" id="teams-pilot-<?php echo htmlspecialchars( $t_name ); ?>"
									name="<?php echo htmlspecialchars( $t_name ); ?>" value="<?php echo htmlspecialchars( $t_ids[$t_name], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); ?>"
									maxlength="100" autocomplete="off" spellcheck="false">
							</div>
						<?php } ?>
						<div class="form-group">
							<label for="teams-pilot-client-secret">Pilot client secret value</label>
							<input type="password" class="form-control" id="teams-pilot-client-secret" name="CLIENT_SECRET"
								autocomplete="new-password" aria-describedby="teams-pilot-secret-help"<?php echo $t_https ? '' : ' disabled'; ?>>
							<p class="help-block" id="teams-pilot-secret-help">
								<?php if( !$t_https ) { ?>
									Open the page over HTTPS to enter a client secret.
								<?php } ?>
								Doctis remembers the IDs for this session. Enter the secret again for each test, or leave it blank to use an enabled server credential with its original IDs.
							</p>
						</div>
					</fieldset>
					<?php foreach( $t_tests as $t_value => $t_label ) { ?>
						<button type="submit" name="pilot_test" value="<?php echo htmlspecialchars( $t_value ); ?>"
							class="btn btn-sm <?php echo $t_value === 'transaction' ? 'btn-warning' : 'btn-primary'; ?>">
							<?php echo htmlspecialchars( $t_label ); ?>
						</button>
					<?php } ?>
					<button type="submit" name="pilot_test" value="reset" class="btn btn-sm btn-default">Reset settings</button>
				</form>
			</div>
		</div>
	</section>

	<div class="space-10"></div>
	<section class="widget-box widget-color-blue2" aria-labelledby="teams-pilot-log">
		<div class="widget-header widget-header-small">
			<h2 class="widget-title lighter" id="teams-pilot-log">Diagnostic log</h2>
		</div>
		<div class="widget-body">
			<div class="widget-main">
				<p>The latest 10 runs in your session appear here. Give IT the UTC time, error codes and request IDs through the private pilot change ticket.</p>
				<?php if( !$t_runs ) { ?>
					<p>No tests run in this session.</p>
				<?php } ?>
				<?php foreach( $t_runs as $t_run ) { ?>
					<h3 class="smaller"><?php echo htmlspecialchars( $t_run['time'] . ' — ' . $t_run['test'] ); ?></h3>
					<pre><?php echo htmlspecialchars( implode( "\n", $t_run['lines'] ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); ?></pre>
				<?php } ?>
			</div>
		</div>
	</section>

	<div class="space-10"></div>
	<section class="widget-box widget-color-blue2" aria-labelledby="teams-pilot-it">
		<div class="widget-header widget-header-small">
			<h2 class="widget-title lighter" id="teams-pilot-it">IT setup for the single-tenant pilot</h2>
		</div>
		<div class="widget-body">
			<div class="widget-main">
				<ol>
					<li>
						<p><strong>Microsoft 365 administrator.</strong> Confirm the tenant is in the global cloud.
							Identify one approved organiser and one excluded test organiser with working Exchange Online
							mailboxes and Teams scheduling rights. Give DevOps both Entra user object IDs through the
							private pilot ticket. Choose two synthetic meeting attendees for the later transcript test.</p>
					</li>
					<li>
						<p><strong>Entra administrator.</strong> In App registrations, create a dedicated Doctis pilot
							application with Accounts in this organizational directory only. Record the Directory (tenant)
							ID, Application (client) ID and enterprise application's service principal object ID.
							Under Certificates &amp; secrets, create a short-lived client secret for this pilot and
							deliver its <em>value</em> to DevOps through the approved secret store. Record the expiry
							and the person responsible for revoking it.</p>
						<p><a href="https://learn.microsoft.com/en-us/graph/auth-v2-service">Microsoft Graph application authentication</a></p>
					</li>
					<li>
						<p><strong>Exchange administrator.</strong> Connect to Exchange Online PowerShell
							and register the enterprise service principal. Substitute the client ID and the
							service principal object ID from the previous step.</p>
						<pre>New-ServicePrincipal -AppId &lt;client-id&gt; -ObjectId &lt;service-principal-id&gt; -DisplayName "Doctis Teams pilot"
New-ManagementScope -Name "Doctis Teams pilot" -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'pilot-organiser@example.com'"
Get-Recipient -RecipientPreviewFilter (Get-ManagementScope -Identity "Doctis Teams pilot").RecipientFilter</pre>
						<p>Replace the example address with the approved mailbox. Confirm the preview matches
							exactly one mailbox, then assign and check the role.</p>
						<pre>New-ManagementRoleAssignment -Name "Doctis Teams pilot calendar" -App &lt;service-principal-id&gt; -Role "Application Calendars.ReadWrite" -CustomResourceScope "Doctis Teams pilot"
Test-ServicePrincipalAuthorization -Identity &lt;service-principal-id&gt; -Resource &lt;approved-mailbox&gt;
Test-ServicePrincipalAuthorization -Identity &lt;service-principal-id&gt; -Resource &lt;excluded-mailbox&gt;</pre>
						<p>Expect the approved mailbox to be in scope and the excluded mailbox to be out of scope. Remove any unrestricted
							calendar grants from this pilot app. Exchange and Entra grants are additive.
							Wait for changes to propagate before running the Doctis tests.</p>
						<p><a href="https://learn.microsoft.com/en-us/exchange/permissions-exo/application-rbac">Exchange Online Application RBAC</a></p>
					</li>
					<li>
						<p><strong>Teams and Entra administrators.</strong> For the later transcript proof, add
							<code>OnlineMeetings.Read.All</code> and <code>OnlineMeetingTranscript.Read.All</code> as
							Microsoft Graph application permissions and grant admin consent. In Teams PowerShell, add
							the pilot client ID to an application access policy assigned only to the approved organiser.
							Preserve required app IDs in the organiser's existing policy when preparing the replacement.</p>
						<pre>New-CsApplicationAccessPolicy -Identity "DoctisTeamsPilot" -AppIds &lt;client-id&gt;
Grant-CsApplicationAccessPolicy -PolicyName "DoctisTeamsPilot" -Identity &lt;approved-organiser-object-id&gt;</pre>
						<p>Keep the pilot app out of global and excluded-user policies. Allow up to 30 minutes
							for policy propagation. Check that the organiser and the participant starting
							transcription have meeting policies allowing transcription. In Teams admin center
							under Meetings → Meeting settings → Transcript API access, confirm Microsoft Graph
							access is on and record the speaker attribution setting for the pilot. Confirm the
							tenant-wide setting with the information owner before changing it.</p>
						<p><a href="https://learn.microsoft.com/en-us/graph/cloud-communication-online-meeting-application-access-policy">Teams application access policy</a> ·
							<a href="https://learn.microsoft.com/en-us/microsoftteams/meeting-transcription-captions">Meeting transcription policy</a> ·
							<a href="https://learn.microsoft.com/en-us/microsoftteams/meeting-transcript-api-access">Transcript API settings</a></p>
					</li>
					<li>
						<p><strong>Doctis server administrator.</strong> Verify PHP cURL is available and allow
							outbound HTTPS on port 443 to <code>login.microsoftonline.com</code> and
							<code>graph.microsoft.com</code>. Verify DNS, proxy rules and trusted CA certificates.</p>
						<p>PHP cURL is <?php echo function_exists( 'curl_init' ) ? 'available' : 'unavailable'; ?> in this web runtime.
							The pilot owner can enter the settings on this page over HTTPS. Use the optional
							server settings below if the pilot owner should run tests without handling the secret.</p>

						<details>
							<summary>Optional server settings</summary>
							<div class="table-responsive">
							<table class="table table-bordered table-condensed">
								<thead>
									<tr><th scope="col">Environment variable</th><th scope="col">Required value</th><th scope="col">Web runtime status</th></tr>
								</thead>
								<tbody>
									<?php
									$t_settings = array(
										'ENABLED' => '1 for the pilot deployment',
										'TENANT_ID' => 'Directory (tenant) ID',
										'CLIENT_ID' => 'Application (client) ID',
										'CLIENT_SECRET' => 'Pilot client secret value from the secret store',
										'ORGANISER_ID' => 'Approved organiser Entra user object ID',
										'EXCLUDED_ORGANISER_ID' => 'Excluded organiser Entra user object ID',
									);
									$t_status = teams_pilot_configuration_status( $t_environment );
									foreach( $t_settings as $t_name => $t_description ) { ?>
										<tr>
											<th scope="row"><code>DOCTIS_TEAMS_PILOT_<?php echo htmlspecialchars( $t_name ); ?></code></th>
											<td><?php echo htmlspecialchars( $t_description ); ?></td>
											<td><?php echo htmlspecialchars( $t_status[$t_name] ); ?></td>
										</tr>
									<?php } ?>
								</tbody>
							</table>
							</div>
						</details>
					</li>
					<li><p><strong>Pilot owner.</strong> Run the tests in order and record the results in the private ticket.
						A passing event test covers initial calendar creation and cleanup. Complete the separate
						synthetic meeting and transcript retrieval proof before closing Stage 1.</p></li>
				</ol>
			</div>
		</div>
	</section>
</div>

<?php layout_page_end(); ?>
