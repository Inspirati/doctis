<?php
# Doctis — Microsoft Graph diagnostics for the single-tenant Teams pilot.

const TEAMS_PILOT_ID_LABELS = array(
	'TENANT_ID' => 'Directory (tenant) ID',
	'CLIENT_ID' => 'Application (client) ID',
	'ORGANISER_ID' => 'Approved organiser user object ID',
	'EXCLUDED_ORGANISER_ID' => 'Excluded organiser user object ID',
);

function teams_pilot_is_guid( $p_value ): bool {
	return is_string( $p_value ) &&
		preg_match( '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $p_value ) === 1;
}

function teams_pilot_load_environment(): array {
	$t_config = array();
	foreach( array_merge( array_keys( TEAMS_PILOT_ID_LABELS ), array( 'ENABLED', 'CLIENT_SECRET' ) ) as $t_name ) {
		$t_config[$t_name] = (string)getenv( 'DOCTIS_TEAMS_PILOT_' . $t_name );
	}

	return $t_config;
}

/**
 * Manual tests use the submitted IDs and secret. A server-supplied secret
 * can only be used with the full server-supplied set of IDs.
 */
function teams_pilot_config_from_form( array $p_post, array $p_environment ): array {
	$t_config = array();
	$t_matches_environment = true;
	foreach( array_keys( TEAMS_PILOT_ID_LABELS ) as $t_name ) {
		$t_value = $p_post[$t_name] ?? '';
		$t_config[$t_name] = is_string( $t_value ) ? substr( trim( $t_value ), 0, 100 ) : '';
		$t_matches_environment = $t_matches_environment && strcasecmp( $t_config[$t_name], $p_environment[$t_name] ) === 0;
	}
	$t_secret = $p_post['CLIENT_SECRET'] ?? '';
	$t_config['CLIENT_SECRET'] = is_string( $t_secret ) ? $t_secret : '';
	if( trim( $t_config['CLIENT_SECRET'] ) === '' && $t_matches_environment && $p_environment['ENABLED'] === '1' ) {
		$t_config['CLIENT_SECRET'] = $p_environment['CLIENT_SECRET'];
	}
	# An authenticated form submission is the opt-in for manual tests.
	$t_config['ENABLED'] = '1';

	return $t_config;
}

function teams_pilot_configuration_status( array $p_config ): array {
	$t_status = array(
		'ENABLED' => $p_config['ENABLED'] === '1' ? 'Enabled' : 'Disabled (set to 1 to enable)',
		'CLIENT_SECRET' => trim( $p_config['CLIENT_SECRET'] ) !== '' ? 'Present' : 'Missing',
	);
	foreach( array_keys( TEAMS_PILOT_ID_LABELS ) as $t_name ) {
		$t_status[$t_name] = 'Missing';
		if( $p_config[$t_name] !== '' ) {
			$t_status[$t_name] = teams_pilot_is_guid( $p_config[$t_name] ) ? 'Valid GUID format' : 'Invalid GUID format';
		}
	}
	if( $p_config['ORGANISER_ID'] !== '' && strcasecmp( $p_config['ORGANISER_ID'], $p_config['EXCLUDED_ORGANISER_ID'] ) === 0 ) {
		$t_status['EXCLUDED_ORGANISER_ID'] = 'Must differ from the approved organiser';
	}

	return $t_status;
}

/**
 * Perform a single HTTPS request. Keep response bodies in memory only.
 * The response used by the runner is also the contract for offline tests.
 */
function teams_pilot_http( string $p_method, string $p_url, array $p_headers, ?string $p_body ): array {
	$t_headers = array();
	$t_body = '';
	$t_oversize = false;
	$t_curl = curl_init( $p_url );
	curl_setopt_array( $t_curl, array(
		CURLOPT_CUSTOMREQUEST => $p_method,
		CURLOPT_HTTPHEADER => $p_headers,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_SSL_VERIFYPEER => true,
		CURLOPT_SSL_VERIFYHOST => 2,
		CURLOPT_CONNECTTIMEOUT_MS => 3000,
		CURLOPT_TIMEOUT_MS => 5000,
		CURLOPT_HEADERFUNCTION => static function( $p_handle, string $p_line ) use ( &$t_headers ): int {
			if( strpos( $p_line, 'HTTP/' ) === 0 ) {
				$t_headers = array();
			}
			$t_parts = explode( ':', $p_line, 2 );
			$t_name = strtolower( $t_parts[0] );
			if( count( $t_parts ) === 2 && in_array( $t_name, array( 'request-id', 'x-ms-request-id', 'retry-after' ), true ) ) {
				$t_headers[$t_name] = trim( $t_parts[1] );
			}
			return strlen( $p_line );
		},
		CURLOPT_WRITEFUNCTION => static function( $p_handle, string $p_chunk ) use ( &$t_body, &$t_oversize ): int {
			if( strlen( $t_body ) + strlen( $p_chunk ) > 262144 ) {
				$t_oversize = true;
				return 0;
			}
			$t_body .= $p_chunk;
			return strlen( $p_chunk );
		},
	) );
	if( $p_body !== null ) {
		curl_setopt( $t_curl, CURLOPT_POSTFIELDS, $p_body );
	}
	curl_exec( $t_curl );
	$t_errno = curl_errno( $t_curl );
	$t_result = array(
		'status' => (int)curl_getinfo( $t_curl, CURLINFO_RESPONSE_CODE ),
		'elapsed_ms' => (int)round( curl_getinfo( $t_curl, CURLINFO_TOTAL_TIME ) * 1000 ),
		'headers' => $t_headers,
		'error' => '',
		'json' => null,
	);
	if( $t_oversize ) {
		$t_result['error'] = 'Response exceeded 256 KiB';
	} else if( $t_errno !== 0 ) {
		# curl_error() can contain URLs, proxy details and names from the response.
		$t_result['error'] = 'cURL ' . $t_errno . ' (' . curl_strerror( $t_errno ) . ')';
	} else {
		$t_result['json'] = json_decode( $t_body, true, 32 );
	}
	return $t_result;
}

/** Log selected response fields. Never copy HTTP bodies or free-form remote errors into the log. */
function teams_pilot_log_response( array &$p_log, string $p_step, array $p_response ): int {
	$t_status = $p_response['status'];
	$t_detail = $t_status ? 'HTTP ' . $t_status : 'No HTTP response';
	$t_detail .= ' · ' . $p_response['elapsed_ms'] . ' ms';
	$t_data = $p_response['json'];
	$t_error = $t_data['error'] ?? null;
	$t_codes = is_array( $t_error )
		? array( $t_error['code'] ?? '', $t_error['innerError']['code'] ?? '' )
		: array( $t_error );
	foreach( $t_codes as $t_code ) {
		if( is_string( $t_code ) && preg_match( '/\A[A-Za-z][A-Za-z0-9_]{1,79}\z/', $t_code ) ) {
			$t_detail .= ' · ' . $t_code;
		}
	}
	foreach( array_slice( (array)( $t_data['error_codes'] ?? array() ), 0, 3 ) as $t_code ) {
		if( is_int( $t_code ) && $t_code > 0 ) {
			$t_detail .= ' · AADSTS' . $t_code;
		}
	}
	$t_ids = array(
		'Request ID' => $p_response['headers']['request-id'] ?? $p_response['headers']['x-ms-request-id'] ?? '',
		'Correlation ID' => $t_data['correlation_id'] ?? '',
		'Trace ID' => $t_data['trace_id'] ?? '',
	);
	foreach( $t_ids as $t_name => $t_id ) {
		if( teams_pilot_is_guid( $t_id ) ) {
			$t_detail .= ' · ' . $t_name . ' ' . $t_id;
		}
	}
	$t_retry = $p_response['headers']['retry-after'] ?? '';
	if( ctype_digit( $t_retry ) && strlen( $t_retry ) <= 9 ) {
		$t_detail .= ' · Retry after ' . $t_retry . ' seconds';
	}
	if( $p_response['error'] !== '' ) {
		$t_detail .= ' · ' . $p_response['error'];
		$t_status = 0;
	}
	$p_log[] = $p_step . ' — ' . $t_detail;
	return $t_status;
}

function teams_pilot_run( string $p_test, array $p_config, callable $p_http ): array {
	$t_log = array();
	$t_status = teams_pilot_configuration_status( $p_config );
	if( !in_array( $p_test, array( 'connection', 'calendar', 'transaction' ), true ) ) {
		return array( 'Unknown test.' );
	}
	if( $p_config['ENABLED'] !== '1' ) {
		return array( 'Pilot disabled. Set DOCTIS_TEAMS_PILOT_ENABLED=1 in the pilot web runtime.' );
	}
	if( !function_exists( 'curl_init' ) ) {
		return array( 'PHP cURL is unavailable in the web runtime.' );
	}
	$t_required = array( 'TENANT_ID', 'CLIENT_ID' );
	if( $p_test !== 'connection' ) {
		$t_required[] = 'ORGANISER_ID';
		$t_required[] = 'EXCLUDED_ORGANISER_ID';
	}
	foreach( $t_required as $t_name ) {
		if( $t_status[$t_name] !== 'Valid GUID format' ) {
			$t_log[] = TEAMS_PILOT_ID_LABELS[$t_name] . ' — ' . $t_status[$t_name];
		}
	}
	if( $t_status['CLIENT_SECRET'] !== 'Present' ) {
		$t_log[] = 'Pilot client secret missing. Enter the secret value or use the matching enabled server settings.';
	}
	if( $t_log ) {
		$t_log[] = 'Correct the pilot settings and rerun the test.';
		return $t_log;
	}

	$t_token_response = $p_http(
		'POST', 'https://login.microsoftonline.com/' . $p_config['TENANT_ID'] . '/oauth2/v2.0/token',
		array( 'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json' ),
		http_build_query( array(
			'client_id' => $p_config['CLIENT_ID'],
			'client_secret' => $p_config['CLIENT_SECRET'],
			'grant_type' => 'client_credentials',
			'scope' => 'https://graph.microsoft.com/.default',
		) )
	);
	$t_status_code = teams_pilot_log_response( $t_log, 'Entra · POST /{tenant}/oauth2/v2.0/token', $t_token_response );
	$t_token = $t_token_response['json']['access_token'] ?? '';
	if( $t_status_code !== 200 ) {
		$t_log[] = 'Sign-in failed. Check the tenant, client ID, secret value and expiry, and outbound connectivity.';
		return $t_log;
	}
	if( !is_string( $t_token ) || !preg_match( '/\A[A-Za-z0-9._~+\/=-]+\z/', $t_token ) ) {
		$t_log[] = 'Sign-in failed. The response did not contain a usable access token.';
		return $t_log;
	}

	$t_log[] = 'Entra sign-in passed. Doctis obtained an application access token for Microsoft Graph.';
	if( $p_test === 'connection' ) {
		return $t_log;
	}

	$t_headers = array( 'Authorization: Bearer ' . $t_token, 'Accept: application/json' );
	$t_graph = 'https://graph.microsoft.com/v1.0/users/';
	$t_approved = $t_graph . $p_config['ORGANISER_ID'];
	$t_excluded = $t_graph . $p_config['EXCLUDED_ORGANISER_ID'];
	$t_select = '/calendar?$select=id,allowedOnlineMeetingProviders';
	$t_calendar = $p_http( 'GET', $t_approved . $t_select, $t_headers, null );
	$t_approved_status = teams_pilot_log_response( $t_log, 'Graph · GET /users/{approved}/calendar', $t_calendar );
	$t_providers = $t_calendar['json']['allowedOnlineMeetingProviders'] ?? array();
	$t_supported = $t_approved_status === 200 && is_array( $t_providers ) && in_array( 'teamsForBusiness', $t_providers, true );
	if( $t_approved_status !== 200 ) {
		$t_log[] = 'Approved calendar read failed. Check the mailbox and Exchange Application RBAC assignment.';
	} else {
		$t_log[] = $t_supported ? 'Approved calendar supports teamsForBusiness.' : 'Approved calendar did not advertise teamsForBusiness. Check the organiser licence and Teams policy.';
	}

	$t_denial = $p_http( 'GET', $t_excluded . $t_select, $t_headers, null );
	$t_excluded_status = teams_pilot_log_response( $t_log, 'Graph · GET /users/{excluded}/calendar', $t_denial );
	if( $t_excluded_status !== 403 ) {
		$t_log[] = $t_excluded_status >= 200 && $t_excluded_status < 300
			? 'Scope check failed. The excluded mailbox returned success. Review all Exchange assignments and Entra calendar grants before continuing.'
			: 'Scope check inconclusive. Expected HTTP 403 for a known valid excluded mailbox.';
		return $t_log;
	}
	$t_log[] = 'Excluded calendar denied (expected).';
	if( !$t_supported ) {
		$t_log[] = 'Calendar check failed. Resolve the approved calendar error before attempting a write.';
		return $t_log;
	}
	if( $p_test === 'calendar' ) {
		$t_log[] = 'Calendar check passed.';
		return $t_log;
	}

	$t_id = bin2hex( random_bytes( 16 ) );
	$t_subject = 'Doctis Teams pilot ' . $t_id;
	$t_start = time() + 3600;
	$t_payload = json_encode( array(
		'subject' => $t_subject,
		'transactionId' => $t_id,
		'start' => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s', $t_start ), 'timeZone' => 'UTC' ),
		'end' => array( 'dateTime' => gmdate( 'Y-m-d\TH:i:s', $t_start + 600 ), 'timeZone' => 'UTC' ),
		'isOnlineMeeting' => true,
		'onlineMeetingProvider' => 'teamsForBusiness',
		'isReminderOn' => false,
		'sensitivity' => 'private',
		'showAs' => 'free',
	) );
	$t_log[] = 'Synthetic event subject — ' . $t_subject;
	$t_created = $p_http( 'POST', $t_approved . '/events', array_merge( $t_headers, array( 'Content-Type: application/json' ) ), $t_payload );
	$t_create_status = teams_pilot_log_response( $t_log, 'Graph · POST /users/{approved}/events', $t_created );
	$t_event_id = $t_created['json']['id'] ?? '';
	if( $t_create_status !== 201 || !is_string( $t_event_id ) || $t_event_id === '' ) {
		$t_log[] = 'Create failed or could not be confirmed. Check the organiser calendar for the synthetic subject and remove it if present before rerunning.';
		return $t_log;
	}
	$t_join_url = $t_created['json']['onlineMeeting']['joinUrl'] ?? '';
	$t_has_link = is_string( $t_join_url ) && strpos( $t_join_url, 'https://' ) === 0;
	$t_log[] = $t_has_link ? 'The event response contained a Teams join link.' : 'The event response did not contain a Teams join link.';

	$t_deleted = $p_http( 'DELETE', $t_approved . '/events/' . rawurlencode( $t_event_id ), $t_headers, null );
	$t_delete_status = teams_pilot_log_response( $t_log, 'Graph · DELETE /users/{approved}/events/{event}', $t_deleted );
	if( $t_delete_status !== 204 ) {
		$t_log[] = 'Cleanup could not be confirmed. Check the organiser calendar for the synthetic subject and remove it if present before rerunning.';
	} else {
		$t_log[] = $t_has_link ? 'Transaction passed. The synthetic Teams event was created and deleted.' : 'Transaction failed the join-link check. The synthetic event was deleted.';
	}
	return $t_log;
}
