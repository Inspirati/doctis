<?php
namespace Mantis\tests\Mantis;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/core/teams_pilot_api.php';

/** Exercise the initial Graph transaction without a tenant or real credentials. */
class TeamsPilotTest extends TestCase {
	private const CONFIG = array(
		'ENABLED' => '1',
		'TENANT_ID' => '10000000-0000-0000-0000-000000000001',
		'CLIENT_ID' => '10000000-0000-0000-0000-000000000002',
		'CLIENT_SECRET' => 'sensitive-pilot-secret',
		'ORGANISER_ID' => '10000000-0000-0000-0000-000000000003',
		'EXCLUDED_ORGANISER_ID' => '10000000-0000-0000-0000-000000000004',
	);

	private const APPROVED_CALENDAR = array( 'allowedOnlineMeetingProviders' => array( 'teamsForBusiness' ) );

	protected function setUp(): void {
		if( !function_exists( 'curl_init' ) ) {
			$this->markTestSkipped( 'The pilot requires PHP cURL.' );
		}
	}

	private function runProbe( string $p_test, array $p_responses, array &$p_requests, array $p_config = self::CONFIG ): string {
		$t_http = function( string $p_method, string $p_url, array $p_headers, ?string $p_body ) use ( &$p_responses, &$p_requests ): array {
			$p_requests[] = array( $p_method, $p_url, $p_headers, $p_body );
			$this->assertNotEmpty( $p_responses, 'Unexpected HTTP request' );
			return array_shift( $p_responses ) + array(
				'status' => 0, 'headers' => array(), 'json' => null, 'error' => '', 'elapsed_ms' => 20,
			);
		};
		$t_log = implode( "\n", teams_pilot_run( $p_test, $p_config, $t_http ) );
		$this->assertSame( array(), $p_responses );
		return $t_log;
	}

	public function testManualSettingsWorkWithoutEnabledServerConfiguration(): void {
		$t_environment = array_fill_keys( array_keys( self::CONFIG ), '' );
		$t_post = self::CONFIG;
		unset( $t_post['ENABLED'] );
		$t_post['TENANT_ID'] = ' ' . $t_post['TENANT_ID'] . ' ';
		$t_config = teams_pilot_config_from_form( $t_post, $t_environment );
		$this->assertEquals( self::CONFIG, $t_config );

		$t_requests = array();
		$t_log = $this->runProbe( 'connection', array(
			array( 'status' => 200, 'json' => array( 'access_token' => 'sensitive.token' ) ),
		), $t_requests, $t_config );
		$this->assertStringContainsString( 'Entra sign-in passed', $t_log );
		$this->assertStringNotContainsString( self::CONFIG['CLIENT_SECRET'], $t_log );
	}

	public function testServerSecretRequiresEnabledExactSettings(): void {
		$t_post = array_intersect_key( self::CONFIG, TEAMS_PILOT_ID_LABELS );
		$t_config = teams_pilot_config_from_form( $t_post, self::CONFIG );
		$this->assertEquals( self::CONFIG, $t_config );

		$t_environment = self::CONFIG;
		$t_environment['ENABLED'] = '0';
		$t_config = teams_pilot_config_from_form( $t_post, $t_environment );
		$this->assertSame( '', $t_config['CLIENT_SECRET'] );

		foreach( array_keys( TEAMS_PILOT_ID_LABELS ) as $t_field ) {
			$t_override = array_replace( $t_post, array( $t_field => '10000000-0000-0000-0000-000000000005' ) );
			$t_config = teams_pilot_config_from_form( $t_override, self::CONFIG );
			$this->assertSame( '', $t_config['CLIENT_SECRET'] );
		}
		$t_post['CLIENT_SECRET'] = 'manual-override';
		$t_config = teams_pilot_config_from_form( $t_post, self::CONFIG );
		$this->assertSame( 'manual-override', $t_config['CLIENT_SECRET'] );
	}

	public function testConnectionUsesClientCredentialsAndKeepsTokenOutOfLog(): void {
		$t_requests = array();
		$t_log = $this->runProbe( 'connection', array(
			array( 'status' => 200, 'json' => array( 'access_token' => 'sensitive.token' ) ),
		), $t_requests );
		$this->assertStringContainsString( 'Entra sign-in passed', $t_log );
		$this->assertStringNotContainsString( 'sensitive', $t_log );
		$this->assertSame( 'POST', $t_requests[0][0] );
		$this->assertSame( 'https://login.microsoftonline.com/' . self::CONFIG['TENANT_ID'] . '/oauth2/v2.0/token', $t_requests[0][1] );
		parse_str( $t_requests[0][3], $t_form );
		$this->assertSame( 'client_credentials', $t_form['grant_type'] );
		$this->assertSame( 'https://graph.microsoft.com/.default', $t_form['scope'] );
		$this->assertSame( self::CONFIG['CLIENT_SECRET'], $t_form['client_secret'] );
	}

	public function testWriteBlockedForDisabledPilotAndDuplicateOrganisers(): void {
		$t_config = self::CONFIG;
		$t_config['ENABLED'] = '';
		$t_requests = array();
		$this->assertStringContainsString( 'Pilot disabled', $this->runProbe( 'transaction', array(), $t_requests, $t_config ) );
		$t_config['ENABLED'] = '1';
		$t_config['EXCLUDED_ORGANISER_ID'] = $t_config['ORGANISER_ID'];
		$this->assertStringContainsString( 'Must differ', $this->runProbe( 'transaction', array(), $t_requests, $t_config ) );
	}

	public function testUnexpectedOrInconclusiveExcludedAccessPreventsWrite(): void {
		foreach( array( 200 => 'Scope check failed', 404 => 'Scope check inconclusive', 429 => 'Scope check inconclusive' ) as $t_status => $t_expected ) {
			$t_requests = array();
			$t_log = $this->runProbe( 'transaction', array(
				array( 'status' => 200, 'json' => array( 'access_token' => 'sensitive.token' ) ),
				array( 'status' => 200, 'json' => self::APPROVED_CALENDAR ),
				array( 'status' => $t_status ),
			), $t_requests );
			$this->assertStringContainsString( $t_expected, $t_log );
			$this->assertSame( array( 'POST', 'GET', 'GET' ), array_column( $t_requests, 0 ) );
		}
	}

	public function testCalendarCanBeCheckedWithoutWriting(): void {
		$t_requests = array();
		$t_log = $this->runProbe( 'calendar', array(
			array( 'status' => 200, 'json' => array( 'access_token' => 'sensitive.token' ) ),
			array( 'status' => 200, 'json' => self::APPROVED_CALENDAR ),
			array( 'status' => 403, 'json' => array( 'error' => array( 'code' => 'ErrorAccessDenied' ) ) ),
		), $t_requests );
		$this->assertStringContainsString( 'Calendar check passed', $t_log );
		$this->assertStringContainsString( 'ErrorAccessDenied', $t_log );
	}

	public function testTransactionCreatesOnlySyntheticEventAndAttemptsCleanup(): void {
		foreach( array( 204 => 'Transaction passed', 429 => 'Cleanup could not be confirmed' ) as $t_status => $t_expected ) {
			$t_requests = array();
			$t_log = $this->runProbe( 'transaction', array(
				array( 'status' => 200, 'json' => array( 'access_token' => 'sensitive.token' ) ),
				array( 'status' => 200, 'json' => self::APPROVED_CALENDAR ),
				array( 'status' => 403 ),
				array( 'status' => 201, 'json' => array(
					'id' => 'sensitive/event=',
					'onlineMeeting' => array( 'joinUrl' => 'https://example.com/sensitive' ),
				) ),
				array( 'status' => $t_status, 'headers' => array( 'retry-after' => '5' ) ),
			), $t_requests );
			$t_events = 'https://graph.microsoft.com/v1.0/users/' . self::CONFIG['ORGANISER_ID'] . '/events';
			$this->assertSame( $t_events, $t_requests[3][1] );
			$this->assertSame( $t_events . '/sensitive%2Fevent%3D', $t_requests[4][1] );
			$this->assertSame( array( 'POST', 'GET', 'GET', 'POST', 'DELETE' ), array_column( $t_requests, 0 ) );
			$t_event = json_decode( $t_requests[3][3], true );
			$this->assertArrayNotHasKey( 'attendees', $t_event );
			$this->assertTrue( $t_event['isOnlineMeeting'] );
			$this->assertSame( 'teamsForBusiness', $t_event['onlineMeetingProvider'] );
			$this->assertStringContainsString( $t_event['subject'], $t_log );
			$this->assertStringContainsString( $t_expected, $t_log );
			$this->assertStringNotContainsString( 'sensitive', $t_log );
		}
	}

	public function testFailureDiagnosticsOmitRemoteMessagesAndInvalidHeaders(): void {
		$t_requests = array();
		$t_log = $this->runProbe( 'connection', array(
			array(
				'status' => 401,
				'headers' => array( 'request-id' => 'sensitive-header' ),
				'json' => array(
					'error' => 'invalid_client',
					'error_codes' => array( 7000215 ),
					'error_description' => 'sensitive-pilot-secret',
					'correlation_id' => '10000000-0000-0000-0000-000000000005',
				),
			),
		), $t_requests );
		$this->assertStringContainsString( 'HTTP 401', $t_log );
		$this->assertStringContainsString( 'invalid_client', $t_log );
		$this->assertStringContainsString( 'AADSTS7000215', $t_log );
		$this->assertStringContainsString( 'Correlation ID 10000000-0000-0000-0000-000000000005', $t_log );
		$this->assertStringNotContainsString( 'sensitive', $t_log );
	}
}
