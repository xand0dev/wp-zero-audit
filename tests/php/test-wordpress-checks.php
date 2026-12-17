<?php
/**
 * C7: WordPress detection and the WordPress checks (R3, intent decisions 1, 2, 7).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Checks\WordPress_Checks;
use WPZeroAudit\Checks\WordPress_Detector;
use WPZeroAudit\Target;

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText -- lower-case "wordpress" is part of the contract check ids.
// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- HTML of the audited site, not output.

/**
 * WordPress_Detector and WordPress_Checks.
 */
class Test_WordPress_Checks extends WP_UnitTestCase {

	private const ORIGIN = 'https://www.northwind-bakery.example/';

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
	 * Sets up the mock.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->http  = new Mock_Http();
		$this->clock = new Fake_Clock();
	}

	/**
	 * Removes the mock.
	 */
	public function tear_down(): void {
		$this->http->detach();
		parent::tear_down();
	}

	/**
	 * Context whose HTTPS homepage has the given body and headers.
	 *
	 * @param string $body    Homepage HTML.
	 * @param array  $headers Homepage headers.
	 */
	private function context( string $body, array $headers = array() ): Audit_Context {
		return new Audit_Context(
			Target::from_input( 'northwind-bakery.example' ),
			Result_Factory::response( 'https://northwind-bakery.example/', 200, $headers, $body, array(), self::ORIGIN ),
			null,
			Result_Factory::client( $this->clock )
		);
	}

	/**
	 * Runs detection and checks, indexed by id.
	 *
	 * @param Audit_Context $context Context.
	 * @return array<string, array>
	 */
	private function run_checks( Audit_Context $context ): array {
		$detection = WordPress_Detector::detect( $context );
		$checks    = WordPress_Checks::run( $context, $detection['is_wordpress'] );

		$this->assertSame(
			array( 'wordpress.version_disclosure', 'wordpress.user_enumeration', 'wordpress.xmlrpc', 'wordpress.jquery_version' ),
			array_column( $checks, 'id' )
		);
		return array_column( $checks, null, 'id' );
	}

	/**
	 * Detection uses only the homepage that was already fetched.
	 */
	public function test_detects_wordpress_from_homepage(): void {
		$detection = WordPress_Detector::detect( $this->context( Result_Factory::fixture( 'home-wordpress.html' ) ) );

		$this->assertTrue( $detection['is_wordpress'] );
		$this->assertSame(
			array(
				'meta generator: WordPress 6.4.2',
				'/wp-content/ and /wp-includes/ in asset URLs',
				'<link rel="https://api.w.org/"> in <head>',
			),
			$detection['signals']
		);
		$this->assertSame( array(), $this->http->requests );
	}

	/**
	 * The REST API Link header alone is enough.
	 */
	public function test_detects_wordpress_from_link_header(): void {
		$detection = WordPress_Detector::detect(
			$this->context( '<html><head></head></html>', array( 'link' => '<https://www.northwind-bakery.example/wp-json/>; rel="https://api.w.org/"' ) )
		);

		$this->assertTrue( $detection['is_wordpress'] );
		$this->assertSame( array( 'Link: rel="https://api.w.org/" header' ), $detection['signals'] );
	}

	/**
	 * Not WordPress: every WordPress check is skipped and nothing is requested.
	 */
	public function test_non_wordpress_is_skipped_without_requests(): void {
		$context   = $this->context( Result_Factory::fixture( 'home-static.html' ) );
		$detection = WordPress_Detector::detect( $context );
		$checks    = $this->run_checks( $context );

		$this->assertFalse( $detection['is_wordpress'] );
		$this->assertSame( array(), $detection['signals'] );
		foreach ( $checks as $id => $check ) {
			$this->assertSame( 'skipped', $check['status'], $id );
			$this->assertStringContainsString( 'not detected as WordPress', $check['evidence']['summary'] );
		}
		$this->assertSame( array(), $this->http->requests );
	}

	/**
	 * An exposed WordPress site, like the contract sample.
	 */
	public function test_exposed_wordpress(): void {
		$this->http->on( self::ORIGIN . 'feed/', 200, array( 'content-type' => 'application/rss+xml' ), Result_Factory::fixture( 'feed.xml' ) )
			->on( self::ORIGIN . 'readme.html', 200, array(), '<html><title>WordPress &rsaquo; ReadMe</title></html>' )
			->on( self::ORIGIN . 'wp-json/wp/v2/users', 200, array( 'x-wp-total' => '4' ), Result_Factory::fixture( 'users.json' ) )
			->on( self::ORIGIN . 'xmlrpc.php', 405, array(), 'XML-RPC server accepts POST requests only.' );

		$checks = $this->run_checks( $this->context( Result_Factory::fixture( 'home-wordpress.html' ) ) );

		$version = $checks['wordpress.version_disclosure'];
		$this->assertSame( 'warn', $version['status'] );
		$this->assertSame( 'WordPress 6.4.2 is visible in 3 public places.', $version['evidence']['summary'] );
		$this->assertSame(
			array( '<meta name="generator">', '/feed/ <generator>', '/readme.html' ),
			array_column( $version['evidence']['items'], 'label' )
		);

		$users = $checks['wordpress.user_enumeration'];
		$this->assertSame( 'fail', $users['status'] );
		$this->assertSame( 'high', $users['severity'] );
		$this->assertSame(
			array(
				array(
					'label' => 'Users exposed',
					'value' => '4',
				),
				array(
					'label' => 'Slugs (masked)',
					'value' => 'a***r, e***r, ***, о***а',
				),
			),
			$users['evidence']['items']
		);
		$this->assertSame( array( self::ORIGIN . 'wp-json/wp/v2/users' ), $users['evidence']['sources'] );

		$this->assertSame( 'warn', $checks['wordpress.xmlrpc']['status'] );
		$this->assertSame( '405 Method Not Allowed', $checks['wordpress.xmlrpc']['evidence']['items'][0]['value'] );

		$this->assertSame( 'pass', $checks['wordpress.jquery_version']['status'] );
		$this->assertSame( 'The bundled jQuery 3.7.1 is loaded.', $checks['wordpress.jquery_version']['evidence']['summary'] );

		// Every request is a whitelisted GET.
		$this->assertSame(
			array( self::ORIGIN . 'feed/', self::ORIGIN . 'readme.html', self::ORIGIN . 'wp-json/wp/v2/users', self::ORIGIN . 'xmlrpc.php' ),
			$this->http->urls()
		);
	}

	/**
	 * Full logins never leave the check (decision 7).
	 */
	public function test_full_logins_are_not_in_the_result(): void {
		$this->http->on( self::ORIGIN . 'wp-json/wp/v2/users', 200, array(), Result_Factory::fixture( 'users.json' ) );

		$json = wp_json_encode( $this->run_checks( $this->context( Result_Factory::fixture( 'home-wordpress.html' ) ) ), JSON_UNESCAPED_UNICODE );

		$this->assertStringContainsString( 'о***а', $json );

		foreach ( array( 'administrator', 'eddie-baker', '"jo"', 'олена', 'Anna Admin', '/author/' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
	}

	/**
	 * Slug masking.
	 */
	public function test_mask_slug(): void {
		$this->assertSame( 'a***n', WordPress_Checks::mask_slug( 'admin' ) );
		$this->assertSame( 'a***c', WordPress_Checks::mask_slug( 'abc' ) );
		$this->assertSame( '***', WordPress_Checks::mask_slug( 'ab' ) );
		$this->assertSame( '***', WordPress_Checks::mask_slug( 'a' ) );
		$this->assertSame( '***', WordPress_Checks::mask_slug( '' ) );
		$this->assertSame( 'о***а', WordPress_Checks::mask_slug( 'олена' ) );
	}

	/**
	 * A hardened WordPress site passes.
	 */
	public function test_hardened_wordpress(): void {
		$this->http->on( self::ORIGIN . 'feed/', 200, array(), '<rss><channel><title>x</title></channel></rss>' )
			->on( self::ORIGIN . 'wp-json/wp/v2/users', 401, array(), '{"code":"rest_user_cannot_view"}' )
			->on( self::ORIGIN . 'xmlrpc.php', 403, array(), 'Forbidden' );
		$home = '<html><head><script src="/wp-includes/js/jquery/jquery.min.js?ver=3.7.1"></script></head></html>';

		$checks = $this->run_checks( $this->context( $home ) );

		foreach ( array( 'wordpress.version_disclosure', 'wordpress.user_enumeration', 'wordpress.xmlrpc', 'wordpress.jquery_version' ) as $id ) {
			$this->assertSame( 'pass', $checks[ $id ]['status'], $id );
		}
	}

	/**
	 * An empty user list or a non-JSON answer is not an exposure.
	 */
	public function test_empty_user_list_passes(): void {
		$this->http->on( self::ORIGIN . 'wp-json/wp/v2/users', 200, array(), '[]' );

		$checks = $this->run_checks( $this->context( Result_Factory::fixture( 'home-wordpress.html' ) ) );

		$this->assertSame( 'pass', $checks['wordpress.user_enumeration']['status'] );
	}

	/**
	 * Old jQuery raises the severity.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function jquery_versions(): array {
		return array(
			'very old'      => array( '/wp-includes/js/jquery/jquery.js?ver=1.12.4-wp', 'fail', 'high' ),
			'before 3.5'    => array( '/wp-includes/js/jquery/jquery.min.js?ver=3.4.1', 'warn', 'medium' ),
			'cdn file name' => array( 'https://code.jquery.com/jquery-3.6.0.min.js', 'pass', 'medium' ),
			'no version'    => array( '/wp-includes/js/jquery/jquery.min.js', 'skipped', 'medium' ),
		);
	}

	/**
	 * Jquery_version statuses.
	 *
	 * @dataProvider jquery_versions
	 *
	 * @param string $src      Script src.
	 * @param string $status   Expected status.
	 * @param string $severity Expected severity.
	 */
	public function test_jquery_version( string $src, string $status, string $severity ): void {
		$home  = '<html><head><meta name="generator" content="WordPress 6.4.2"><script src="' . $src . '"></script></head></html>';
		$check = $this->run_checks( $this->context( $home ) )['wordpress.jquery_version'];

		$this->assertSame( $status, $check['status'] );
		$this->assertSame( $severity, $check['severity'] );
	}

	/**
	 * When the request limit or budget is spent, the checks that need a request are skipped.
	 */
	public function test_budget_exhausted_skips(): void {
		$context = $this->context( '<html><head><meta name="generator" content="WordPress 6.4.2"></head></html>' );
		$this->clock->advance( 15000 );

		$checks = $this->run_checks( $context );

		$this->assertSame( 'skipped', $checks['wordpress.user_enumeration']['status'] );
		$this->assertSame( 'skipped', $checks['wordpress.xmlrpc']['status'] );
		// The generator tag alone is still evidence.
		$this->assertSame( 'warn', $checks['wordpress.version_disclosure']['status'] );
		$this->assertSame( array(), $this->http->requests );
	}
}
