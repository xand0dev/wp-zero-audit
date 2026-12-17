<?php
/**
 * C11: REST POST /wpzero/v1/audit (B5, B6, ADR 0002, DoD 3).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Services;

/**
 * REST audit endpoint.
 */
class Test_Rest_Audit extends WP_UnitTestCase {

	private const ROUTE = '/wpzero/v1/audit';

	/**
	 * HTTP mock.
	 *
	 * @var Mock_Http
	 */
	private Mock_Http $http;

	/**
	 * Hosts given to the resolver.
	 *
	 * @var string[]
	 */
	private array $resolved = array();

	/**
	 * Names given to the TXT lookup.
	 *
	 * @var string[]
	 */
	private array $txt_asked = array();

	/**
	 * Fresh REST server and fake services.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- fresh server per test.
		do_action( 'rest_api_init', $wp_rest_server );

		$this->http      = new Mock_Http();
		$this->resolved  = array();
		$this->txt_asked = array();
		$lookup          = Fake_Site::txt_lookup();
		Services::override(
			array(
				'clock'       => new Fake_Clock(),
				'ip_resolver' => function ( string $host ): array {
					$this->resolved[] = $host;
					return array(
						'intranet.example' => array( '10.0.0.7' ),
						'nx.example'       => array(),
					)[ $host ] ?? array( '93.184.216.34' );
				},
				'txt_lookup'  => function ( string $name ) use ( $lookup ) {
					$this->txt_asked[] = $name;
					return $lookup( $name );
				},
			)
		);
	}

	/**
	 * Restores services and the mock.
	 */
	public function tear_down(): void {
		Services::reset();
		$this->http->detach();
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset.
		parent::tear_down();
	}

	/**
	 * Logs in a user with a role.
	 *
	 * @param string $role Role.
	 */
	private function login( string $role = 'administrator' ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Dispatches a JSON POST.
	 *
	 * @param array  $body  Body.
	 * @param string $route Route.
	 */
	private function post( array $body, string $route = self::ROUTE ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Asserts an error response and that nothing left the server.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param int              $status   HTTP status.
	 * @param string           $code     Error code.
	 */
	private function assert_error( WP_REST_Response $response, int $status, string $code ): void {
		$this->assertSame( $status, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( array(), $this->http->requests, 'No HTTP request may leave the server.' );
		$this->assertSame( array(), $this->txt_asked, 'No DNS TXT lookup may leave the server.' );
	}

	/**
	 * Administrators get a contract-valid report.
	 */
	public function test_admin_gets_valid_report(): void {
		Fake_Site::wordpress( $this->http );
		$this->login();

		$response = $this->post(
			array(
				'url'     => 'northwind-bakery.example',
				'consent' => true,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array(), Contract_Validator::errors( $data, Contract_Validator::AUDIT_RESULT ), wp_json_encode( $data, JSON_PRETTY_PRINT ) );
		$this->assertSame( 'https://northwind-bakery.example/', $data['target']['input_url'] );
		$this->assertSame( 17, $data['summary']['total'] );
	}

	/**
	 * The route accepts POST only.
	 */
	public function test_get_is_not_routed(): void {
		$this->login();
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Anonymous: 401.
	 */
	public function test_anonymous_is_rejected(): void {
		wp_set_current_user( 0 );
		$this->assert_error(
			$this->post(
				array(
					'url'     => 'example.com',
					'consent' => true,
				)
			),
			401,
			'rest_forbidden'
		);
	}

	/**
	 * Without manage_options: 403 (B6).
	 */
	public function test_editor_is_forbidden(): void {
		$this->login( 'editor' );
		$this->assert_error(
			$this->post(
				array(
					'url'     => 'example.com',
					'consent' => true,
				)
			),
			403,
			'rest_forbidden'
		);
	}

	/**
	 * An invalid nonce is refused by core for cookie auth (403 rest_cookie_invalid_nonce).
	 */
	public function test_invalid_nonce_is_refused(): void {
		global $wp_rest_auth_cookie;
		$this->login();
		$wp_rest_auth_cookie        = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- simulate cookie auth.
		$_SERVER['HTTP_X_WP_NONCE'] = 'invalid';
		$_REQUEST['_wpnonce']       = 'invalid';
		$result                     = rest_cookie_check_errors( null );
		unset( $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'] );
		$wp_rest_auth_cookie = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset.

		$this->assertWPError( $result );
		$this->assertSame( 'rest_cookie_invalid_nonce', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/**
	 * Without consent nothing leaves the server (B5).
	 */
	public function test_consent_false_is_rejected_without_requests(): void {
		$this->login();
		$this->assert_error(
			$this->post(
				array(
					'url'     => 'northwind-bakery.example',
					'consent' => false,
				)
			),
			400,
			'wpzero_consent_required'
		);
		$this->assertSame( array(), $this->resolved, 'No DNS lookup without consent.' );
	}

	/**
	 * Values that WordPress would coerce to true for a plain boolean arg, on both routes.
	 *
	 * @return array<string, array{mixed, string}>
	 */
	public function loose_consent_values(): array {
		$cases = array();
		foreach ( array( self::ROUTE, self::ROUTE . '/pagespeed' ) as $route ) {
			foreach ( array(
				'string true' => 'true',
				'int 1'       => 1,
				'string 1'    => '1',
			) as $name => $value ) {
				$cases[ $route . ' ' . $name ] = array( $value, $route );
			}
		}
		return $cases;
	}

	/**
	 * Consent must be the JSON value true (contract: const true). Anything else is a type error, nothing leaves the server (B5).
	 *
	 * @dataProvider loose_consent_values
	 *
	 * @param mixed  $consent Consent value.
	 * @param string $route   Route.
	 */
	public function test_loose_consent_is_rejected_without_requests( $consent, string $route ): void {
		$this->login();
		$this->assert_error(
			$this->post(
				array(
					'url'     => 'northwind-bakery.example',
					'consent' => $consent,
				),
				$route
			),
			400,
			'rest_invalid_param'
		);
		$this->assertSame( array(), $this->resolved, 'No DNS lookup without consent.' );
	}

	/**
	 * Consent false is refused on the PageSpeed route as well.
	 */
	public function test_consent_false_is_rejected_on_pagespeed_route(): void {
		$this->login();
		$this->assert_error(
			$this->post(
				array(
					'url'     => 'northwind-bakery.example',
					'consent' => false,
				),
				self::ROUTE . '/pagespeed'
			),
			400,
			'wpzero_consent_required'
		);
		$this->assertSame( array(), $this->resolved, 'No DNS lookup without consent.' );
	}

	/**
	 * Missing parameters: rest_missing_callback_param.
	 */
	public function test_missing_parameters(): void {
		$this->login();
		$this->assert_error( $this->post( array( 'url' => 'example.com' ) ), 400, 'rest_missing_callback_param' );
		$this->assert_error( $this->post( array( 'consent' => true ) ), 400, 'rest_missing_callback_param' );
		$this->assertSame( array(), $this->resolved );
	}

	/**
	 * Wrong types or lengths: rest_invalid_param.
	 */
	public function test_invalid_parameters(): void {
		$this->login();
		$this->assert_error(
			$this->post(
				array(
					'url'     => array( 'x' ),
					'consent' => true,
				)
			),
			400,
			'rest_invalid_param'
		);
		$this->assert_error(
			$this->post(
				array(
					'url'     => 'https://' . str_repeat( 'a', 2050 ) . '.com/',
					'consent' => true,
				)
			),
			400,
			'rest_invalid_param'
		);
		$this->assert_error(
			$this->post(
				array(
					'url'     => '',
					'consent' => true,
				)
			),
			400,
			'rest_invalid_param'
		);
		$this->assert_error(
			$this->post(
				array(
					'url'     => 'example.com',
					'consent' => 'maybe',
				)
			),
			400,
			'rest_invalid_param'
		);
	}

	/**
	 * Invalid URLs: wpzero_invalid_url.
	 */
	public function test_invalid_url(): void {
		$this->login();
		foreach ( array( 'ftp://example.com/', 'https://admin:pw@example.com/', 'https://example.com:8080/' ) as $url ) {
			$this->assert_error(
				$this->post(
					array(
						'url'     => $url,
						'consent' => true,
					)
				),
				400,
				'wpzero_invalid_url'
			);
		}
	}

	/**
	 * Non-public targets: wpzero_target_not_public, nothing requested (B8).
	 */
	public function test_non_public_target(): void {
		$this->login();
		foreach ( array( 'http://localhost/', 'http://127.0.0.1/', 'http://169.254.169.254/', 'https://intranet.example/', 'http://[::1]/' ) as $url ) {
			$this->assert_error(
				$this->post(
					array(
						'url'     => $url,
						'consent' => true,
					)
				),
				400,
				'wpzero_target_not_public'
			);
		}
	}

	/**
	 * A host that does not resolve is not a request error: the report says the site did not answer.
	 */
	public function test_unresolvable_host_gives_report(): void {
		$this->login();
		$response = $this->post(
			array(
				'url'     => 'nx.example',
				'consent' => true,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['target']['final_url'] );
	}
}
