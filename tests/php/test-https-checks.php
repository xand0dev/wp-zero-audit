<?php
/**
 * C5: https.* checks (R1).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Checks\Https_Checks;
use WPZeroAudit\Target;

/**
 * Https_Checks::run().
 */
class Test_Https_Checks extends WP_UnitTestCase {

	/**
	 * Runs the checks and indexes them by id.
	 *
	 * @param WPZeroAudit\Http_Result|null $https HTTPS homepage.
	 * @param WPZeroAudit\Http_Result|null $http  HTTP homepage.
	 * @return array<string, array>
	 */
	private function run_checks( $https, $http ): array {
		$context = new Audit_Context( Target::from_input( 'northwind-bakery.example' ), $https, $http );
		$checks  = Https_Checks::run( $context );

		$this->assertSame( array( 'https.available', 'https.redirect', 'https.mixed_content' ), array_column( $checks, 'id' ) );
		return array_column( $checks, null, 'id' );
	}

	/**
	 * Healthy site: HTTPS answers, http redirects permanently, no mixed content.
	 */
	public function test_all_pass(): void {
		$https = Result_Factory::response(
			'https://northwind-bakery.example/',
			200,
			array(),
			Result_Factory::fixture( 'home-static.html' ),
			array( Result_Factory::hop( 'https://northwind-bakery.example/', 301, 'https://www.northwind-bakery.example/' ) ),
			'https://www.northwind-bakery.example/'
		);
		$http  = Result_Factory::response(
			'http://northwind-bakery.example/',
			200,
			array(),
			'',
			array( Result_Factory::hop( 'http://northwind-bakery.example/', 301, 'https://www.northwind-bakery.example/' ) ),
			'https://www.northwind-bakery.example/'
		);

		$checks = $this->run_checks( $https, $http );

		$this->assertSame( 'pass', $checks['https.available']['status'] );
		$this->assertSame( 'high', $checks['https.available']['severity'] );
		$this->assertNull( $checks['https.available']['recommendation'] );
		$this->assertContains(
			array(
				'label' => 'Final URL',
				'value' => 'https://www.northwind-bakery.example/',
			),
			$checks['https.available']['evidence']['items']
		);
		$this->assertSame( 'pass', $checks['https.redirect']['status'] );
		$this->assertContains(
			array(
				'label' => 'Response',
				'value' => '301 Moved Permanently',
			),
			$checks['https.redirect']['evidence']['items']
		);
		$this->assertSame( 'pass', $checks['https.mixed_content']['status'] );
	}

	/**
	 * Mixed content: only loaded resources count, plain links do not.
	 */
	public function test_mixed_content_warns(): void {
		$https = Result_Factory::response( 'https://northwind-bakery.example/', 200, array(), Result_Factory::fixture( 'home-wordpress.html' ) );
		$http  = Result_Factory::response( 'http://northwind-bakery.example/', 200, array(), '', array( Result_Factory::hop( 'http://northwind-bakery.example/', 301, 'https://northwind-bakery.example/' ) ), 'https://northwind-bakery.example/' );

		$check = $this->run_checks( $https, $http )['https.mixed_content'];

		$this->assertSame( 'warn', $check['status'] );
		$this->assertNotEmpty( $check['recommendation'] );
		$this->assertStringStartsWith( '2 resources', $check['evidence']['summary'] );
		$values = array_column( $check['evidence']['items'], 'value' );
		$this->assertContains( 'http://fonts.googleapis.com/css?family=Lato:400,700', $values );
		$this->assertContains( 'http://www.northwind-bakery.example/wp-content/uploads/2021/03/hero-croissants.jpg', $values );
		$this->assertNotContains( 'http://www.northwind-bakery.example/about/', $values );
		$this->assertNotContains( 'http://www.northwind-bakery.example/feed/', $values );
	}

	/**
	 * A temporary redirect works but is weaker than 301/308.
	 */
	public function test_temporary_redirect_warns(): void {
		$https = Result_Factory::response( 'https://northwind-bakery.example/', 200 );
		$http  = Result_Factory::response( 'http://northwind-bakery.example/', 200, array(), '', array( Result_Factory::hop( 'http://northwind-bakery.example/', 302, 'https://northwind-bakery.example/' ) ), 'https://northwind-bakery.example/' );

		$check = $this->run_checks( $https, $http )['https.redirect'];

		$this->assertSame( 'warn', $check['status'] );
		$this->assertStringContainsString( '301', $check['recommendation'] );
	}

	/**
	 * Plain http:// serves the page without a redirect.
	 */
	public function test_no_redirect_fails(): void {
		$https = Result_Factory::response( 'https://northwind-bakery.example/', 200 );
		$http  = Result_Factory::response( 'http://northwind-bakery.example/', 200, array(), '<html></html>' );

		$this->assertSame( 'fail', $this->run_checks( $https, $http )['https.redirect']['status'] );
	}

	/**
	 * Plain http:// does not answer at all.
	 */
	public function test_http_not_answering_warns(): void {
		$https = Result_Factory::response( 'https://northwind-bakery.example/', 200 );
		$http  = Result_Factory::error( 'http://northwind-bakery.example/', 'http_request_failed', 'cURL error 7: Failed to connect' );

		$this->assertSame( 'warn', $this->run_checks( $https, $http )['https.redirect']['status'] );
	}

	/**
	 * TLS error on https, site only on http: HTTPS fails, the other checks still read the http homepage.
	 */
	public function test_https_broken(): void {
		$https = Result_Factory::error( 'https://northwind-bakery.example/' );
		$http  = Result_Factory::response( 'http://northwind-bakery.example/', 200, array(), '<html></html>' );

		$checks = $this->run_checks( $https, $http );

		$this->assertSame( 'fail', $checks['https.available']['status'] );
		$this->assertStringContainsString( 'SSL connect error', wp_json_encode( $checks['https.available']['evidence'] ) );
		$this->assertSame( 'fail', $checks['https.redirect']['status'] );
		$this->assertSame( 'skipped', $checks['https.mixed_content']['status'] );
	}

	/**
	 * HTTPS redirects back to http.
	 */
	public function test_https_downgrade_fails(): void {
		$https = Result_Factory::response( 'https://northwind-bakery.example/', 200, array(), '', array( Result_Factory::hop( 'https://northwind-bakery.example/', 301, 'http://northwind-bakery.example/' ) ), 'http://northwind-bakery.example/' );
		$http  = Result_Factory::response( 'http://northwind-bakery.example/', 200 );

		$this->assertSame( 'fail', $this->run_checks( $https, $http )['https.available']['status'] );
	}

	/**
	 * HTTPS answers with an error status.
	 */
	public function test_https_error_status_warns(): void {
		$https = Result_Factory::response( 'https://northwind-bakery.example/', 503 );
		$http  = Result_Factory::response( 'http://northwind-bakery.example/', 200, array(), '', array( Result_Factory::hop( 'http://northwind-bakery.example/', 301, 'https://northwind-bakery.example/' ) ), 'https://northwind-bakery.example/' );

		$check = $this->run_checks( $https, $http )['https.available'];

		$this->assertSame( 'warn', $check['status'] );
		$this->assertStringContainsString( '503', $check['evidence']['summary'] );
	}

	/**
	 * Out of budget: skipped, not failed.
	 */
	public function test_budget_errors_skip_redirect_check(): void {
		$https = Result_Factory::response( 'https://northwind-bakery.example/', 200 );
		$http  = Result_Factory::error( 'http://northwind-bakery.example/', 'wpzero_budget_exhausted', 'The 15 s time budget of the audit ran out.' );

		$this->assertSame( 'skipped', $this->run_checks( $https, $http )['https.redirect']['status'] );
	}
}
