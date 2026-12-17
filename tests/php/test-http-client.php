<?php
/**
 * C3: Http_Client, the only gateway to the target (boundaries B1-B4, B8, B9; ADR 0001).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Budget;
use WPZeroAudit\Http_Client;
use WPZeroAudit\Public_Ip_Guard;

/**
 * Http_Client::get().
 */
class Test_Http_Client extends WP_UnitTestCase {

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
	 * Client under test.
	 *
	 * @var Http_Client
	 */
	private Http_Client $client;

	/**
	 * Fresh mock, clock and client; hosts resolve to a public IP unless listed.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->http   = new Mock_Http();
		$this->clock  = new Fake_Clock();
		$this->client = $this->make_client();
	}

	/**
	 * Removes the mock.
	 */
	public function tear_down(): void {
		$this->http->detach();
		parent::tear_down();
	}

	/**
	 * Builds a client with a fake resolver.
	 *
	 * @param array<string, string[]> $dns Host => IPs; others resolve to 93.184.216.34.
	 */
	private function make_client( array $dns = array() ): Http_Client {
		$guard = new Public_Ip_Guard( static fn( string $host ): array => $dns[ $host ] ?? array( '93.184.216.34' ) );
		return new Http_Client( $guard, $this->clock, new Budget( $this->clock, 15000 ) );
	}

	/**
	 * A plain GET carries the boundary arguments.
	 */
	public function test_get_sends_boundary_arguments(): void {
		$this->http->on( 'https://example.com/', 200, array( 'Content-Type' => 'text/html' ), '<html></html>' );

		$result = $this->client->get( 'https://example.com/' );

		$this->assertTrue( $result->ok() );
		$this->assertSame( 200, $result->status );
		$this->assertSame( '<html></html>', $result->body );
		$this->assertSame( 'text/html', $result->header( 'content-type' ) );
		$this->assertSame( 'https://example.com/', $result->final_url );

		$this->assertCount( 1, $this->http->requests );
		$args = $this->http->requests[0]['args'];
		$this->assertSame( 'GET', $args['method'] );
		$this->assertSame( 'WP-Zero-Audit/0.1', $args['user-agent'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertEquals( 5, $args['timeout'] );
		$this->assertSame( 2 * 1024 * 1024, $args['limit_response_size'] );
		$this->assertSame( 1, $this->client->requests_made() );
	}

	/**
	 * Paths outside the whitelist throw and are never requested.
	 */
	public function test_path_outside_whitelist_is_refused(): void {
		foreach ( array( 'https://example.com/wp-login.php', 'https://example.com/?s=x', 'https://example.com/.git/config', 'ftp://example.com/' ) as $url ) {
			try {
				$this->client->get( $url );
				$this->fail( 'Expected InvalidArgumentException for ' . $url );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNotEmpty( $e->getMessage() );
			}
		}
		$this->assertSame( array(), $this->http->requests );
	}

	/**
	 * Every whitelisted path is allowed.
	 */
	public function test_whitelisted_paths_are_allowed(): void {
		foreach ( Http_Client::ALLOWED_PATHS as $path ) {
			$this->client->get( 'https://example.com' . $path );
		}
		$this->assertCount( count( Http_Client::ALLOWED_PATHS ), $this->http->requests );
	}

	/**
	 * Redirects are followed by hand; every hop is counted and recorded.
	 */
	public function test_redirects_are_followed_manually(): void {
		$this->http->redirect( 'http://example.com/', 'https://example.com/' )
			->redirect( 'https://example.com/', '/en/', 302 )
			->on( 'https://example.com/en/', 200, array(), 'home' );

		$result = $this->client->get( 'http://example.com/' );

		$this->assertSame( 200, $result->status );
		$this->assertSame( 'https://example.com/en/', $result->final_url );
		$this->assertSame( array( 'http://example.com/', 'https://example.com/', 'https://example.com/en/' ), $this->http->urls() );
		$this->assertSame( 3, $this->client->requests_made() );
		$this->assertSame(
			array(
				array(
					'url'      => 'http://example.com/',
					'status'   => 301,
					'location' => 'https://example.com/',
				),
				array(
					'url'      => 'https://example.com/',
					'status'   => 302,
					'location' => 'https://example.com/en/',
				),
			),
			$result->redirects
		);
	}

	/**
	 * Redirects of whitelisted paths other than the homepage: (from, Location, followed?).
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public function path_redirects(): array {
		return array(
			'homepage to /en/'              => array( 'https://example.com/', '/en/', true ),
			'homepage to a query'           => array( 'https://example.com/', '/?lang=en', true ),
			'readme.html to /'              => array( 'https://example.com/readme.html', 'https://example.com/', false ),
			'xmlrpc.php to /'               => array( 'https://example.com/xmlrpc.php', '/', false ),
			'wp-json to ?rest_route'        => array( 'https://example.com/wp-json/', '/?rest_route=/', false ),
			'users to another path'         => array( 'https://example.com/wp-json/wp/v2/users', '/wp-json/', false ),
			'feed with a query'             => array( 'https://example.com/feed/', '/feed/?type=rss2', false ),
			'readme.html http to https'     => array( 'http://example.com/readme.html', 'https://example.com/readme.html', true ),
			'robots.txt to www'             => array( 'https://example.com/robots.txt', 'https://www.example.com/robots.txt', true ),
			'sitemap.xml to another host'   => array( 'https://example.com/sitemap.xml', 'https://cdn.example.net/sitemap.xml', true ),
			'sitemap.xml to sitemap_index'  => array( 'https://example.com/sitemap.xml', '/sitemap_index.xml', false ),
			'xmlrpc.php relative same path' => array( 'http://example.com/xmlrpc.php', '//www.example.com/xmlrpc.php', true ),
		);
	}

	/**
	 * Homepage redirects may go anywhere on a public host; other whitelisted paths only change scheme or host
	 * (ADR 0001, "білий список і редіректи"). A redirect that is not followed sends no request and returns the 3xx.
	 *
	 * @dataProvider path_redirects
	 *
	 * @param string $from     Requested URL.
	 * @param string $location Location header.
	 * @param bool   $followed Whether the hop may be followed.
	 */
	public function test_redirect_rule_by_path( string $from, string $location, bool $followed ): void {
		$this->http->redirect( $from, $location, 302 );

		$result = $this->client->get( $from );
		$next   = WP_Http::make_absolute_url( $location, $from );

		if ( $followed ) {
			$this->assertSame( array( $from, $next ), $this->http->urls() );
			$this->assertSame( $next, $result->final_url );
			$this->assertSame( 404, $result->status, 'The mock answers 404 for unknown URLs.' );
		} else {
			$this->assertSame( array( $from ), $this->http->urls(), 'No request for a redirect to another path.' );
			$this->assertTrue( $result->ok() );
			$this->assertSame( 302, $result->status );
			$this->assertSame( $from, $result->final_url );
			$this->assertSame( $location, $result->header( 'location' ) );
			$this->assertSame(
				array(
					array(
						'url'      => $from,
						'status'   => 302,
						'location' => $next,
					),
				),
				$result->redirects
			);
		}
		$this->assertSame( count( $this->http->requests ), $this->client->requests_made() );
	}

	/**
	 * A redirect that is not followed still hides user:pass@ in its Location.
	 */
	public function test_unfollowed_redirect_with_credentials_is_redacted(): void {
		$this->http->redirect( 'https://example.com/readme.html', 'https://admin:pw-123@example.com/', 302 );

		$result = $this->client->get( 'https://example.com/readme.html' );

		$this->assertSame( array( 'https://example.com/readme.html' ), $this->http->urls() );
		$this->assertSame( 'https://***@example.com/', $result->redirects[0]['location'] );
		$this->assertStringNotContainsString( 'pw-123', (string) wp_json_encode( $result->redirects ) );
	}

	/**
	 * Without follow the first hop is returned as is.
	 */
	public function test_no_follow_returns_redirect(): void {
		$this->http->redirect( 'http://example.com/', 'https://example.com/' );

		$result = $this->client->get( 'http://example.com/', false );

		$this->assertSame( 301, $result->status );
		$this->assertSame( 'https://example.com/', $result->header( 'location' ) );
		$this->assertCount( 1, $this->http->requests );
	}

	/**
	 * A redirect to a private address is stopped before the request (B8).
	 */
	public function test_redirect_to_private_ip_is_stopped(): void {
		$this->client = $this->make_client( array( 'metadata.example' => array( '169.254.169.254' ) ) );
		$this->http->redirect( 'https://example.com/', 'http://127.0.0.1/' )
			// Same path on another host passes the path rule, so B8 has to stop it.
			->redirect( 'https://example.com/feed/', 'http://metadata.example/feed/' );

		$loopback = $this->client->get( 'https://example.com/' );
		$metadata = $this->client->get( 'https://example.com/feed/' );

		$this->assertSame( 'wpzero_target_not_public', $loopback->error->get_error_code() );
		$this->assertSame( 'wpzero_target_not_public', $metadata->error->get_error_code() );
		$this->assertFalse( $loopback->ok() );
		$this->assertSame( array( 'https://example.com/', 'https://example.com/feed/' ), $this->http->urls() );
	}

	/**
	 * The first request is checked too.
	 */
	public function test_private_target_is_never_requested(): void {
		$this->client = $this->make_client( array( 'intranet.example' => array( '10.0.0.7' ) ) );

		$result = $this->client->get( 'https://intranet.example/' );

		$this->assertSame( 'wpzero_target_not_public', $result->error->get_error_code() );
		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( 0, $this->client->requests_made() );
	}

	/**
	 * Redirects to other schemes, custom ports or with credentials are stopped.
	 */
	public function test_redirect_to_unsafe_url_is_stopped(): void {
		$this->http->redirect( 'https://example.com/', 'ftp://example.com/' )
			->redirect( 'https://example.com/feed/', 'https://example.com:8443/feed/' )
			->redirect( 'https://example.com/readme.html', 'https://user:pw@example.com/' );

		foreach ( array( '/', '/feed/', '/readme.html' ) as $path ) {
			$result = $this->client->get( 'https://example.com' . $path );
			$this->assertSame( 'wpzero_redirect_refused', $result->error->get_error_code(), $path );
		}
		$this->assertCount( 3, $this->http->requests );
	}

	/**
	 * No more than 20 requests per audit, redirect hops included (B3).
	 */
	public function test_request_limit_counts_redirect_hops(): void {
		// Every whitelisted path starts its own endless redirect chain on the same path across hosts
		// (allowed for every path): 6 requests each before the chain is cut.
		foreach ( Http_Client::ALLOWED_PATHS as $path ) {
			$this->http->redirect( 'https://example.com' . $path, "https://h0.example.com{$path}" );
			for ( $i = 0; $i < 10; $i++ ) {
				$this->http->redirect( "https://h{$i}.example.com{$path}", 'https://h' . ( $i + 1 ) . ".example.com{$path}" );
			}
		}

		$results = array();
		foreach ( Http_Client::ALLOWED_PATHS as $path ) {
			$results[] = $this->client->get( 'https://example.com' . $path );
		}

		$this->assertCount( 20, $this->http->requests );
		$this->assertSame( 20, $this->client->requests_made() );
		$this->assertSame( 'wpzero_request_limit', end( $results )->error->get_error_code() );
	}

	/**
	 * A redirect chain longer than 5 hops is cut.
	 */
	public function test_long_redirect_chain_is_cut(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			$this->http->redirect( "https://example.com/hop{$i}", 'https://example.com/hop' . ( $i + 1 ) );
		}
		$this->http->redirect( 'https://example.com/', 'https://example.com/hop0' );

		$result = $this->client->get( 'https://example.com/' );

		$this->assertSame( 'wpzero_too_many_redirects', $result->error->get_error_code() );
		$this->assertCount( 6, $this->http->requests );
	}

	/**
	 * 250 ms pause between requests, none before the first one.
	 */
	public function test_pause_between_requests(): void {
		$this->http->redirect( 'http://example.com/', 'https://example.com/' );
		$this->client->get( 'http://example.com/' );
		$this->client->get( 'https://example.com/robots.txt' );

		$this->assertSame( array( 250, 250 ), $this->clock->sleeps );
	}

	/**
	 * Timeout is min(5 s, remaining budget).
	 */
	public function test_timeout_shrinks_with_budget(): void {
		$this->clock->advance( 12000 );
		$this->client->get( 'https://example.com/' );

		$this->assertEqualsWithDelta( 3.0, $this->http->requests[0]['args']['timeout'], 0.001 );
	}

	/**
	 * No request when the budget is (almost) spent (B9).
	 */
	public function test_exhausted_budget_stops_requests(): void {
		$this->clock->advance( 14800 );

		$result = $this->client->get( 'https://example.com/' );

		$this->assertSame( 'wpzero_budget_exhausted', $result->error->get_error_code() );
		$this->assertSame( array(), $this->http->requests );
	}

	/**
	 * Builds a client whose resolver records calls and may "sleep" (advance the fake clock).
	 *
	 * @param int $resolve_ms Time each lookup takes.
	 * @param int $calls      Receives the number of lookups.
	 */
	private function client_with_slow_resolver( int $resolve_ms, int &$calls ): Http_Client {
		$clock = $this->clock;
		$guard = new Public_Ip_Guard(
			static function () use ( $clock, $resolve_ms, &$calls ): array {
				++$calls;
				$clock->advance( $resolve_ms );
				return array( '93.184.216.34' );
			}
		);
		return new Http_Client( $guard, $this->clock, new Budget( $this->clock, 15000 ) );
	}

	/**
	 * Exhausted budget: the B8 resolver is not even called, nothing is requested.
	 */
	public function test_exhausted_budget_skips_resolver(): void {
		$calls  = 0;
		$client = $this->client_with_slow_resolver( 0, $calls );
		$this->clock->advance( 14800 );

		$result = $client->get( 'https://example.com/' );

		$this->assertSame( 'wpzero_budget_exhausted', $result->error_code() );
		$this->assertSame( 0, $calls );
		$this->assertSame( array(), $this->http->requests );
	}

	/**
	 * A slow lookup that eats the rest of the budget: wp_remote_get is not called.
	 */
	public function test_slow_resolver_eating_budget_stops_request(): void {
		$calls  = 0;
		$client = $this->client_with_slow_resolver( 14800, $calls );

		$result = $client->get( 'https://example.com/' );

		$this->assertSame( 'wpzero_budget_exhausted', $result->error_code() );
		$this->assertSame( 1, $calls );
		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( 0, $client->requests_made() );
	}

	/**
	 * Responses are cached within the audit, including hops of other chains.
	 */
	public function test_responses_are_cached(): void {
		$this->http->redirect( 'http://example.com/', 'https://www.example.com/' )
			->redirect( 'https://example.com/', 'https://www.example.com/' )
			->on( 'https://www.example.com/', 200, array(), 'home' );

		$this->client->get( 'http://example.com/' );
		$again = $this->client->get( 'http://example.com/' );
		$https = $this->client->get( 'https://example.com/' );

		$this->assertSame( 'home', $again->body );
		$this->assertSame( 'https://www.example.com/', $https->final_url );
		$this->assertSame( array( 'http://example.com/', 'https://www.example.com/', 'https://example.com/' ), $this->http->urls() );
		$this->assertSame( 3, $this->client->requests_made() );
	}

	/**
	 * Transport errors are returned, counted and cached.
	 */
	public function test_transport_error(): void {
		$this->http->fail( 'https://example.com/' );

		$first  = $this->client->get( 'https://example.com/' );
		$second = $this->client->get( 'https://example.com/' );

		$this->assertSame( 'http_request_failed', $first->error->get_error_code() );
		$this->assertNull( $first->status );
		$this->assertSame( 'http_request_failed', $second->error->get_error_code() );
		$this->assertSame( 1, $this->client->requests_made() );
	}
}
