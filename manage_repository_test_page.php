<?php
# Administrator-only development campaign operations. Disabled by default.
require_once( 'core.php' );
require_api( 'repository_api.php' );
require_api( 'repository_testing_api.php' );
require_api( 'form_api.php' );

if( !repository_testing_enabled() ) { http_response_code( 404 ); exit; }
auth_reauthenticate();
access_ensure_global_level( ADMINISTRATOR );

if( $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
	header( 'Content-Type: text/html; charset=utf-8' );
	echo '<h1>Development repository campaign</h1><p>Named fixture diagnostics and bounded failures. Disable repository_testing_enabled after the campaign.</p>';
	echo '<form method="post">', form_security_field( 'repository_testing' ), '</form>';
	exit;
}
form_security_validate( 'repository_testing' );
header( 'Content-Type: application/json; charset=utf-8' );
try {
	$t_action = gpc_get_string( 'action' );
	$t_args = json_decode( gpc_get_string( 'payload', '{}' ), true, 32, JSON_THROW_ON_ERROR );
	if( !is_array( $t_args ) ) { throw new \RuntimeException( 'Expected object payload.' ); }
	$t_result = repository_testing_action( $t_action, $t_args );
	echo json_encode( array( 'result' => $t_result ), JSON_THROW_ON_ERROR );
} catch( \Throwable $t_error ) {
	http_response_code( 400 );
	echo json_encode( array( 'error' => $t_error->getMessage() ) );
}
