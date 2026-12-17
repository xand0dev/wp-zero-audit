<?php
/**
 * C13: boundary tests through the REST endpoints (DoD 5; B1-B5, B8; ADR 0001).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Http_Client;
use WPZeroAudit\Services;

/**
 * Boundaries end to end.
 */
class Test_Boundaries extends WP_UnitTestCase {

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
	 * REST server, fake services, administrator.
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
						'rebind.example'   => array( '10.0.0.1' ),
						'metadata.example' => array( '169.254.169.254' ),
					)[ $host ] ?? array( '93.184.216.34' );
				},
				'txt_lookup'  => function ( string $name ) use ( $lookup ) {
					$this->txt_asked[] = $name;
					return $lookup( $name );
				},
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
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
	 * POST to an endpoint.
	 *
	 * @param string $route Route.
	 * @param array  $body  Body.
	 */
	private function post( string $route, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Runs /audit and validates the report.
	 *
	 * @param string $url URL.
	 */
	private function audit( string $url ): array {
		$response = $this->post(
			'/wpzero/v1/audit',
			array(
				'url'     => $url,
				'consent' => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), Contract_Validator::errors( $response->get_data(), Contract_Validator::AUDIT_RESULT ) );
		return $response->get_data();
	}

	/**
	 * Every request to the target is a GET with the honest User-Agent, a timeout, no automatic redirects and a size limit.
	 */
	private function assert_requests_are_passive(): void {
		foreach ( $this->http->requests as $request ) {
			$args = $request['args'];
			$this->assertSame( 'GET', $args['method'], $request['url'] );
			$this->assertSame( 'WP-Zero-Audit/0.1', $args['user-agent'], $request['url'] );
			$this->assertGreaterThan( 0, $args['timeout'], $request['url'] );
			$this->assertLessThanOrEqual( 5, $args['timeout'], $request['url'] );
			$this->assertSame( 0, $args['redirection'], $request['url'] );
			$this->assertSame( 2 * 1024 * 1024, $args['limit_response_size'], $request['url'] );
		}
	}

	/**
	 * A hostile WordPress site where every path redirects in long chains: still at most 20 requests (B3).
	 */
	public function test_at_most_twenty_get_requests(): void {
		$origin = 'https://loop.example/';
		$this->http->redirect( 'http://loop.example/', $origin )
			->on( $origin, 200, array(), Result_Factory::fixture( 'home-wordpress.html' ) );
		foreach ( array( 'feed/', 'readme.html', 'wp-json/wp/v2/users', 'xmlrpc.php' ) as $k => $path ) {
			$this->http->redirect( $origin . $path, "{$origin}r{$k}-0" );
			for ( $i = 0; $i < 10; $i++ ) {
				$this->http->redirect( "{$origin}r{$k}-{$i}", "{$origin}r{$k}-" . ( $i + 1 ) );
			}
		}

		$report = $this->audit( 'loop.example' );

		$this->assertLessThanOrEqual( 20, count( $this->http->requests ) );
		$this->assertSame( count( $this->http->requests ), $report['requests']['target'] );
		$this->assert_requests_are_passive();
		$this->assertLessThanOrEqual( 4, count( $this->txt_asked ) );
	}

	/**
	 * The sample site: all requests passive, every URL on the whitelist or a redirect hop of one.
	 */
	public function test_sample_site_requests_are_passive(): void {
		Fake_Site::wordpress( $this->http );

		$report = $this->audit( 'northwind-bakery.example' );

		$this->assert_requests_are_passive();
		$this->assertSame( 7, $report['requests']['target'] );
		foreach ( $this->http->urls() as $url ) {
			$this->assertContains( wp_parse_url( $url, PHP_URL_PATH ), array( '/', '/feed/', '/readme.html', '/wp-json/wp/v2/users', '/xmlrpc.php' ), $url );
		}
	}

	/**
	 * Redirects to loopback, the metadata service or a host that resolves to a private IP are never followed (B8).
	 */
	public function test_redirect_to_private_address_is_stopped(): void {
		$this->http->redirect( 'http://evil.example/', 'http://127.0.0.1/' )
			->redirect( 'https://evil.example/', 'http://169.254.169.254/latest/meta-data/' );

		$report = $this->audit( 'evil.example' );

		$this->assertSame( array( 'http://evil.example/', 'https://evil.example/' ), $this->http->urls() );
		$this->assertNull( $report['target']['final_url'] );
		$this->assertSame( 'fail', $report['checks'][0]['status'] );
		$this->assertStringContainsString( 'not a public', wp_json_encode( $report['checks'][0] ) );
	}

	/**
	 * Same for host names that resolve to private addresses.
	 */
	public function test_redirect_to_private_host_name_is_stopped(): void {
		$this->http->redirect( 'http://evil.example/', 'http://rebind.example/' )
			->redirect( 'https://evil.example/', 'https://metadata.example/' );

		$this->audit( 'evil.example' );

		$this->assertSame( array( 'http://evil.example/', 'https://evil.example/' ), $this->http->urls() );
		$this->assertContains( 'rebind.example', $this->resolved );
		$this->assertContains( 'metadata.example', $this->resolved );
	}

	/**
	 * A redirect from a whitelisted WordPress path to the same path on a private address is stopped by B8.
	 */
	public function test_redirect_from_wordpress_path_is_stopped(): void {
		Fake_Site::wordpress( $this->http );
		$this->http->redirect( Fake_Site::WP_HOME . 'xmlrpc.php', 'http://169.254.169.254/xmlrpc.php' );

		$report = $this->audit( 'northwind-bakery.example' );
		$xmlrpc = array_column( $report['checks'], null, 'id' )['wordpress.xmlrpc'];

		$this->assertSame( 'skipped', $xmlrpc['status'] );
		$this->assertNotContains( 'http://169.254.169.254/xmlrpc.php', $this->http->urls() );
	}

	/**
	 * A redirect from a whitelisted WordPress path to another path is not followed at all (B1, ADR 0001):
	 * no request, no lookup, and the check explains the redirect.
	 */
	public function test_redirect_from_wordpress_path_to_another_path_is_not_followed(): void {
		Fake_Site::wordpress( $this->http );
		$this->http->redirect( Fake_Site::WP_HOME . 'xmlrpc.php', 'http://169.254.169.254/latest/meta-data/' );

		$report = $this->audit( 'northwind-bakery.example' );
		$xmlrpc = array_column( $report['checks'], null, 'id' )['wordpress.xmlrpc'];

		$this->assertSame( 'pass', $xmlrpc['status'] );
		$this->assertSame( '301 Moved Permanently → http://169.254.169.254/latest/meta-data/', $xmlrpc['evidence']['items'][0]['value'] );
		$this->assertNotContains( '169.254.169.254', $this->resolved );
		foreach ( $this->http->urls() as $url ) {
			$this->assertContains( wp_parse_url( $url, PHP_URL_PATH ), Http_Client::ALLOWED_PATHS, $url );
		}
	}

	/**
	 * A B8 lookup that eats the whole budget: /audit still answers 200 with a valid report and no HTTP request (B9).
	 */
	public function test_slow_b8_resolve_gives_valid_report_without_requests(): void {
		Fake_Site::wordpress( $this->http );
		$clock = new Fake_Clock();
		$calls = 0;
		Services::override(
			array(
				'clock'       => $clock,
				'ip_resolver' => static function () use ( $clock, &$calls ): array {
					// The first lookup is the REST pre-check; the second, inside the audit, takes 15 s.
					if ( 2 === ++$calls ) {
						$clock->advance( 15000 );
					}
					return array( '93.184.216.34' );
				},
			)
		);

		$report = $this->audit( 'northwind-bakery.example' );

		$this->assertSame( 2, $calls, 'After the budget is gone the resolver is not called again.' );
		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( 0, $report['requests']['target'] );
		$this->assertNull( $report['target']['final_url'] );
		$this->assertSame( 17, $report['summary']['skipped'] );
		$this->assertLessThanOrEqual( 15000, $report['duration_ms'] );
	}

	/**
	 * A refused redirect with user:pass in Location never brings the password into the response.
	 */
	public function test_refused_redirect_with_credentials_is_redacted(): void {
		$this->http->redirect( 'http://evil.example/', 'https://admin:s3cr3t-pa55@evil.example/' )
			->redirect( 'https://evil.example/', '//root:hunter2-pw@evil.example/wp-admin/', 302 );

		$response = $this->post(
			'/wpzero/v1/audit',
			array(
				'url'     => 'evil.example',
				'consent' => true,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), Contract_Validator::errors( $response->get_data(), Contract_Validator::AUDIT_RESULT ) );
		$json = (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ), JSON_UNESCAPED_SLASHES );

		foreach ( array( 's3cr3t-pa55', 'hunter2-pw', 'admin:', 'root:' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
		$this->assertStringContainsString( 'https://***@evil.example/', $json );
		$this->assertStringContainsString( 'https://***@evil.example/wp-admin/', $json );
		$this->assertSame( array( 'http://evil.example/', 'https://evil.example/' ), $this->http->urls() );
	}

	/**
	 * The 15 s budget starts before the first B8 lookup of /audit: a slow pre-check leaves less time for requests (B9).
	 */
	public function test_budget_includes_the_initial_b8_lookup(): void {
		Fake_Site::wordpress( $this->http );
		$clock = new Fake_Clock();
		$calls = 0;
		Services::override(
			array(
				'clock'       => $clock,
				'ip_resolver' => static function () use ( $clock, &$calls ): array {
					// The first lookup is the REST pre-check and takes 12 s.
					if ( 1 === ++$calls ) {
						$clock->advance( 12000 );
					}
					return array( '93.184.216.34' );
				},
			)
		);

		$report = $this->audit( 'northwind-bakery.example' );

		$this->assertNotEmpty( $this->http->requests );
		$this->assertEqualsWithDelta( 3.0, $this->http->requests[0]['args']['timeout'], 0.001, 'Only 3 s of the budget are left for the first request.' );
		$this->assertSame( WPZeroAudit\Clock::iso( Fake_Clock::START_MS ), $report['started_at'] );
		$this->assertGreaterThanOrEqual( 12000, $report['duration_ms'] );
		$this->assertLessThanOrEqual( 15000, $report['duration_ms'] );
	}

	/**
	 * A pre-check that eats the whole budget: no HTTP request at all, 200 with a valid report.
	 */
	public function test_initial_b8_lookup_that_eats_the_budget_gives_report_without_requests(): void {
		Fake_Site::wordpress( $this->http );
		$clock = new Fake_Clock();
		$calls = 0;
		Services::override(
			array(
				'clock'       => $clock,
				'ip_resolver' => static function () use ( $clock, &$calls ): array {
					// Only the REST pre-check is slow.
					if ( 1 === ++$calls ) {
						$clock->advance( 15000 );
					}
					return array( '93.184.216.34' );
				},
			)
		);

		$report = $this->audit( 'northwind-bakery.example' );

		$this->assertSame( 1, $calls, 'With the budget gone, Http_Client does not resolve again.' );
		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( 0, $report['requests']['target'] );
		$this->assertSame( 17, $report['summary']['skipped'] );
	}

	/**
	 * Full user logins never appear in the REST response (decision 7, DoD 5).
	 */
	public function test_full_logins_are_not_in_response(): void {
		Fake_Site::wordpress( $this->http );

		$response = $this->post(
			'/wpzero/v1/audit',
			array(
				'url'     => 'northwind-bakery.example',
				'consent' => true,
			)
		);
		$json     = (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ), JSON_UNESCAPED_UNICODE );

		$this->assertStringContainsString( 'a***r, e***r, ***, о***а', $json );
		foreach ( array( 'administrator', 'eddie-baker', 'олена', 'Anna Admin', 'author/jo' ) as $login ) {
			$this->assertStringNotContainsString( $login, $json );
		}
	}

	/**
	 * Without consent neither endpoint makes any outgoing request: no HTTP, no DNS, no PageSpeed (B5).
	 */
	public function test_no_consent_no_requests(): void {
		Fake_Site::wordpress( $this->http );

		foreach ( array( '/wpzero/v1/audit', '/wpzero/v1/audit/pagespeed' ) as $route ) {
			foreach ( array( array( 'consent' => false ), array() ) as $consent ) {
				$response = $this->post( $route, array_merge( array( 'url' => 'northwind-bakery.example' ), $consent ) );
				$this->assertSame( 400, $response->get_status(), $route );
			}
		}

		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( array(), $this->resolved );
		$this->assertSame( array(), $this->txt_asked );
	}

	/**
	 * The plugin code uses no HTTP function other than wp_remote_get, and only in the two gateways (B4, ADR 0001).
	 */
	public function test_code_uses_only_wp_remote_get(): void {
		$root  = dirname( __DIR__, 2 ) . '/wp-zero-audit';
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		$users = array();

		foreach ( $files as $file ) {
			$path = (string) $file;
			if ( ! str_ends_with( $path, '.php' ) || str_contains( $path, '/build/' ) ) {
				continue;
			}
			$code = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source file.
			$this->assertDoesNotMatchRegularExpression(
				'/\b(wp_remote_post|wp_remote_request|wp_remote_head|wp_safe_remote_\w+|curl_\w+|fsockopen|stream_socket_client)\s*\(|file_get_contents\s*\(\s*[\'"]https?:/',
				$code,
				$path
			);
			$this->assertDoesNotMatchRegularExpression( '/__return_true/', $code, $path );
			if ( preg_match( '/\bwp_remote_get\s*\(/', $code ) ) {
				$users[] = basename( $path );
			}
		}

		sort( $users );
		$this->assertSame( array( 'class-http-client.php', 'class-pagespeed-client.php' ), $users );
	}
}
