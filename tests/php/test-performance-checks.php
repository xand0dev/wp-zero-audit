<?php
/**
 * C9: local performance.* checks (R5a).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Checks\Performance_Checks;
use WPZeroAudit\Target;

/**
 * Performance_Checks::run().
 */
class Test_Performance_Checks extends WP_UnitTestCase {

	/**
	 * Runs the checks on a homepage body.
	 *
	 * @param string $body    HTML.
	 * @param array  $headers Headers.
	 * @return array<string, array>
	 */
	private function run_checks( string $body, array $headers = array() ): array {
		$home    = Result_Factory::response( 'https://example.com/', 200, $headers, $body );
		$context = new Audit_Context( Target::from_input( 'example.com' ), $home, null );
		$checks  = Performance_Checks::run( $context );

		$this->assertSame(
			array( 'performance.html_weight', 'performance.render_blocking_scripts', 'performance.image_dimensions' ),
			array_column( $checks, 'id' )
		);
		return array_column( $checks, null, 'id' );
	}

	/**
	 * The WordPress fixture: small HTML, 4 blocking scripts, 2 of 5 images without size.
	 */
	public function test_wordpress_fixture(): void {
		$body   = Result_Factory::fixture( 'home-wordpress.html' );
		$checks = $this->run_checks( $body, array( 'content-encoding' => 'gzip' ) );

		$weight = $checks['performance.html_weight'];
		$this->assertSame( 'pass', $weight['status'] );
		$this->assertContains(
			array(
				'label' => 'Content-Encoding',
				'value' => 'gzip',
			),
			$weight['evidence']['items']
		);

		$scripts = $checks['performance.render_blocking_scripts'];
		$this->assertSame( 'warn', $scripts['status'] );
		$this->assertSame( '4 of 7 scripts in <head> have neither defer nor async.', $scripts['evidence']['summary'] );
		$this->assertSame(
			array(
				'https://www.northwind-bakery.example/wp-includes/js/jquery/jquery.min.js?ver=3.7.1',
				'https://www.northwind-bakery.example/wp-includes/js/jquery/jquery-migrate.min.js?ver=3.4.1',
				'/wp-content/plugins/slider-lite/js/slider.js?ver=2.1.0',
				'/wp-content/themes/northwind/js/main.js?ver=1.0.3',
			),
			array_column( $scripts['evidence']['items'], 'value' )
		);

		$images = $checks['performance.image_dimensions'];
		$this->assertSame( 'warn', $images['status'] );
		$this->assertSame( '3 of 5', $images['evidence']['items'][0]['value'] );
	}

	/**
	 * A lean static page passes everything.
	 */
	public function test_static_fixture_passes(): void {
		foreach ( $this->run_checks( Result_Factory::fixture( 'home-static.html' ) ) as $id => $check ) {
			$this->assertSame( 'pass', $check['status'], $id );
		}
	}

	/**
	 * HTML weight thresholds: warn above 200 KB, fail above 1 MB.
	 */
	public function test_html_weight_thresholds(): void {
		$this->assertSame( 'warn', $this->run_checks( str_repeat( 'a', 250 * 1024 ) )['performance.html_weight']['status'] );
		$heavy = $this->run_checks( str_repeat( 'a', 1100 * 1024 ) )['performance.html_weight'];
		$this->assertSame( 'fail', $heavy['status'] );
		$this->assertSame( '1 126 400 bytes', $heavy['evidence']['items'][0]['value'] );
	}

	/**
	 * No homepage: skipped.
	 */
	public function test_unreachable_homepage(): void {
		$context = new Audit_Context( Target::from_input( 'example.com' ), Result_Factory::error( 'https://example.com/' ), null );

		foreach ( Performance_Checks::run( $context ) as $check ) {
			$this->assertSame( 'skipped', $check['status'] );
		}
	}
}
