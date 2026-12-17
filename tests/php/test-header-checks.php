<?php
/**
 * C6: headers.* checks (R2).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Checks\Header_Checks;
use WPZeroAudit\Target;

/**
 * Header_Checks::run().
 */
class Test_Header_Checks extends WP_UnitTestCase {

	/**
	 * Runs the checks on an HTTPS homepage with the given headers.
	 *
	 * @param array  $headers Lower-case headers.
	 * @param string $scheme  Scheme of the homepage.
	 * @return array<string, array>
	 */
	private function run_checks( array $headers, string $scheme = 'https' ): array {
		$home = Result_Factory::response( $scheme . '://example.com/', 200, $headers, '<html></html>' );
		if ( 'https' === $scheme ) {
			$context = new Audit_Context( Target::from_input( 'example.com' ), $home, null );
		} else {
			$context = new Audit_Context( Target::from_input( 'example.com' ), Result_Factory::error( 'https://example.com/' ), $home );
		}
		$checks = Header_Checks::run( $context );

		$this->assertSame(
			array( 'headers.hsts', 'headers.content_type_options', 'headers.frame_options', 'headers.referrer_policy', 'headers.server_disclosure' ),
			array_column( $checks, 'id' )
		);
		return array_column( $checks, null, 'id' );
	}

	/**
	 * Hardened headers pass.
	 */
	public function test_all_pass(): void {
		$checks = $this->run_checks(
			array(
				'strict-transport-security' => 'max-age=31536000; includeSubDomains',
				'x-content-type-options'    => 'nosniff',
				'content-security-policy'   => "default-src 'self'; frame-ancestors 'none'",
				'referrer-policy'           => 'strict-origin-when-cross-origin',
				'server'                    => 'nginx',
			)
		);

		foreach ( $checks as $id => $check ) {
			$this->assertSame( 'pass', $check['status'], $id );
			$this->assertNull( $check['recommendation'], $id );
		}
	}

	/**
	 * Missing headers and version leaks (the sample site).
	 */
	public function test_sample_site(): void {
		$checks = $this->run_checks(
			array(
				'x-content-type-options' => 'nosniff',
				'x-frame-options'        => 'SAMEORIGIN',
				'server'                 => 'Apache/2.4.41 (Ubuntu)',
				'x-powered-by'           => 'PHP/7.4.3',
			)
		);

		$this->assertSame( 'fail', $checks['headers.hsts']['status'] );
		$this->assertSame( '(missing)', $checks['headers.hsts']['evidence']['items'][0]['value'] );
		$this->assertSame( 'pass', $checks['headers.content_type_options']['status'] );
		$this->assertSame( 'pass', $checks['headers.frame_options']['status'] );
		$this->assertSame( 'warn', $checks['headers.referrer_policy']['status'] );
		$this->assertSame( 'fail', $checks['headers.server_disclosure']['status'] );
		$this->assertSame( array( 'Apache/2.4.41 (Ubuntu)', 'PHP/7.4.3' ), array_column( $checks['headers.server_disclosure']['evidence']['items'], 'value' ) );
		$this->assertStringContainsString( 'PHP 7.4', $checks['headers.server_disclosure']['recommendation'] );
	}

	/**
	 * Weak values warn.
	 */
	public function test_weak_values_warn(): void {
		$checks = $this->run_checks(
			array(
				'strict-transport-security' => 'max-age=3600',
				'x-content-type-options'    => 'sniff',
				'x-frame-options'           => 'ALLOW-FROM https://partner.example',
				'referrer-policy'           => 'unsafe-url',
				'x-powered-by'              => 'Express',
			)
		);

		$this->assertSame( 'warn', $checks['headers.hsts']['status'] );
		$this->assertSame( 'warn', $checks['headers.content_type_options']['status'] );
		$this->assertSame( 'warn', $checks['headers.frame_options']['status'] );
		$this->assertSame( 'warn', $checks['headers.referrer_policy']['status'] );
		$this->assertSame( 'warn', $checks['headers.server_disclosure']['status'] );
	}

	/**
	 * Without HTTPS the HSTS header has no effect: skipped, the rest still read the http homepage.
	 */
	public function test_hsts_skipped_on_http(): void {
		$checks = $this->run_checks( array( 'x-content-type-options' => 'nosniff' ), 'http' );

		$this->assertSame( 'skipped', $checks['headers.hsts']['status'] );
		$this->assertSame( 'pass', $checks['headers.content_type_options']['status'] );
	}

	/**
	 * Long header values are cut to the schema limit.
	 */
	public function test_long_values_are_cut(): void {
		$checks = $this->run_checks( array( 'server' => 'Apache/2.4.1 ' . str_repeat( 'x', 3000 ) ) );

		$this->assertLessThanOrEqual( 1000, mb_strlen( $checks['headers.server_disclosure']['evidence']['items'][0]['value'] ) );
	}
}
