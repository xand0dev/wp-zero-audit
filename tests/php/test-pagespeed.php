<?php
/**
 * C12: Pagespeed_Client and REST POST /wpzero/v1/audit/pagespeed (R5b, B9).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Pagespeed_Client;
use WPZeroAudit\Services;
use WPZeroAudit\Target;

/**
 * PageSpeed client and endpoint.
 */
class Test_Pagespeed extends WP_UnitTestCase {

	private const API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?url=https%3A%2F%2Fnorthwind-bakery.example%2F&strategy=mobile';

	/**
	 * HTTP mock.
	 *
	 * @var Mock_Http
	 */
	private Mock_Http $http;

	/**
	 * Clock.
	 *
	 * @var Fake_Clock
	 */
	private Fake_Clock $clock;

	/**
	 * Sets up mock, clock and REST server.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->http  = new Mock_Http();
		$this->clock = new Fake_Clock();
		Services::override(
			array(
				'clock'       => $this->clock,
				'ip_resolver' => static fn( string $host ): array => 'intranet.example' === $host ? array( '10.0.0.7' ) : array( '93.184.216.34' ),
			)
		);
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- fresh server per test.
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Restores state.
	 */
	public function tear_down(): void {
		Services::reset();
		$this->http->detach();
		global $wp_rest_server;
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset.
		parent::tear_down();
	}

	/**
	 * Runs the client for the sample target.
	 */
	private function run_client(): array {
		$result = ( new Pagespeed_Client( $this->clock ) )->run( Target::from_input( 'https://northwind-bakery.example/' ) );

		$this->assertSame( array(), Contract_Validator::errors( $result, Contract_Validator::PAGESPEED_RESULT ), wp_json_encode( $result, JSON_PRETTY_PRINT ) );
		return $result;
	}

	/**
	 * Contract fixture without the fields that depend on time.
	 *
	 * @param string $name File name in contracts/fixtures.
	 */
	private function contract_fixture( string $name ): array {
		$data = json_decode( Result_Factory::fixture( '../../../contracts/fixtures/' . $name ), true );
		unset( $data['started_at'], $data['finished_at'], $data['duration_ms'] );
		return $data;
	}

	/**
	 * Drops time-dependent fields.
	 *
	 * @param array $result Result.
	 */
	private function without_times( array $result ): array {
		unset( $result['started_at'], $result['finished_at'], $result['duration_ms'] );
		return $result;
	}

	/**
	 * A successful API answer maps to sample-pagespeed.json.
	 */
	public function test_success_matches_contract_fixture(): void {
		$this->http->on( self::API, 200, array( 'content-type' => 'application/json' ), Result_Factory::fixture( 'pagespeed-api-200.json' ) );

		$result = $this->run_client();

		$this->assertSame( $this->contract_fixture( 'sample-pagespeed.json' ), $this->without_times( $result ) );
		$this->assertCount( 1, $this->http->requests );
		$this->assertEquals( 25, $this->http->requests[0]['args']['timeout'] );
		$this->assertSame( 'GET', $this->http->requests[0]['args']['method'] );
	}

	/**
	 * 429 maps to sample-pagespeed-skipped.json.
	 */
	public function test_rate_limit_matches_contract_fixture(): void {
		$this->http->on( self::API, 429, array(), '{"error":{"code":429,"message":"Quota exceeded"}}' );

		$this->assertSame( $this->contract_fixture( 'sample-pagespeed-skipped.json' ), $this->without_times( $this->run_client() ) );
	}

	/**
	 * Timeout after 25 s: skipped, metrics null.
	 */
	public function test_timeout_is_skipped(): void {
		$this->http->with_latency( $this->clock, 40000 );

		$result = $this->run_client();
		$check  = $result['checks'][0];

		$this->assertSame( 'skipped', $check['status'] );
		$this->assertNull( $check['metrics'] );
		$this->assertStringContainsString( '25 s', $check['evidence']['summary'] );
		$this->assertSame( 25000, $result['duration_ms'] );
	}

	/**
	 * Status by score.
	 *
	 * @return array<string, array{float, string}>
	 */
	public function scores(): array {
		return array(
			'90 pass' => array( 0.9, 'pass' ),
			'89 warn' => array( 0.894, 'warn' ),
			'50 warn' => array( 0.5, 'warn' ),
			'49 fail' => array( 0.49, 'fail' ),
		);
	}

	/**
	 * Score thresholds: >= 90 pass, 50-89 warn, < 50 fail.
	 *
	 * @dataProvider scores
	 *
	 * @param float  $score  Lighthouse score 0-1.
	 * @param string $status Expected status.
	 */
	public function test_status_by_score( float $score, string $status ): void {
		$body = json_decode( Result_Factory::fixture( 'pagespeed-api-200.json' ), true );
		$body['lighthouseResult']['categories']['performance']['score'] = $score;
		$this->http->on( self::API, 200, array(), (string) wp_json_encode( $body ) );

		$this->assertSame( $status, $this->run_client()['checks'][0]['status'] );
	}

	/**
	 * Redirect statuses from the API.
	 *
	 * @return array<string, array{int}>
	 */
	public function redirect_statuses(): array {
		return array(
			'301' => array( 301 ),
			'302' => array( 302 ),
			'307' => array( 307 ),
		);
	}

	/**
	 * A 3xx from the API is not followed: exactly one request, skipped, metrics null (B3).
	 *
	 * @dataProvider redirect_statuses
	 *
	 * @param int $status 3xx status.
	 */
	public function test_redirect_is_not_followed( int $status ): void {
		$this->http->redirect( self::API, 'https://consent.example.com/?continue=pagespeed', $status );

		$result = $this->run_client();
		$check  = $result['checks'][0];

		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( 0, $this->http->requests[0]['args']['redirection'] );
		$this->assertSame( 1, $result['requests']['pagespeed'] );
		$this->assertSame( 'skipped', $check['status'] );
		$this->assertNull( $check['metrics'] );
		$this->assertStringContainsString( 'redirect', $check['evidence']['summary'] );
		$this->assertSame( array(), Contract_Validator::errors( $result, Contract_Validator::PAGESPEED_RESULT ) );
	}

	/**
	 * Broken API answers are skipped, not errors.
	 */
	public function test_broken_answers_are_skipped(): void {
		foreach ( array( array( 500, '{"error":{"message":"Lighthouse returned error: FAILED_DOCUMENT_REQUEST"}}' ), array( 200, 'not json' ), array( 200, '{"lighthouseResult":{}}' ) ) as $case ) {
			$this->http->on( self::API, $case[0], array(), $case[1] );
			$check = $this->run_client()['checks'][0];
			$this->assertSame( 'skipped', $check['status'], $case[1] );
			$this->assertNull( $check['metrics'] );
		}
	}

	/**
	 * Dispatches a POST to the endpoint.
	 *
	 * @param array $body Body.
	 */
	private function post( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wpzero/v1/audit/pagespeed' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The endpoint returns a contract-valid result and never requests the target itself.
	 */
	public function test_endpoint_returns_valid_result(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->http->on( self::API, 200, array(), Result_Factory::fixture( 'pagespeed-api-200.json' ) );

		$response = $this->post(
			array(
				'url'     => 'northwind-bakery.example',
				'consent' => true,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), Contract_Validator::errors( $response->get_data(), Contract_Validator::PAGESPEED_RESULT ) );
		$this->assertSame( array( self::API ), $this->http->urls() );
	}

	/**
	 * The endpoint checks permissions, consent and B8 again (stateless, ADR 0002).
	 */
	public function test_endpoint_validates_like_audit(): void {
		$valid = array(
			'url'     => 'northwind-bakery.example',
			'consent' => true,
		);

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post( $valid )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->post( $valid )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$cases = array(
			'wpzero_consent_required'     => array(
				'url'     => 'northwind-bakery.example',
				'consent' => false,
			),
			'wpzero_invalid_url'          => array(
				'url'     => 'ftp://northwind-bakery.example/',
				'consent' => true,
			),
			'wpzero_target_not_public'    => array(
				'url'     => 'https://intranet.example/',
				'consent' => true,
			),
			'rest_missing_callback_param' => array( 'url' => 'northwind-bakery.example' ),
		);
		foreach ( $cases as $code => $body ) {
			$response = $this->post( $body );
			$this->assertSame( 400, $response->get_status(), $code );
			$this->assertSame( $code, $response->get_data()['code'] );
		}

		$this->assertSame( array(), $this->http->requests, 'No request to PageSpeed after a rejected call.' );
	}
}
