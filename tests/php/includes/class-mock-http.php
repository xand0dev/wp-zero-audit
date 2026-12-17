<?php
/**
 * Test helper: answers wp_remote_get() from a route table via pre_http_request and records every request.
 *
 * @package WPZeroAudit
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- test helper, never loaded by the plugin.

/**
 * HTTP mock. Tests never reach the network.
 */
class Mock_Http {

	/**
	 * Recorded requests: list of array{url: string, args: array}.
	 *
	 * @var array<int, array{url: string, args: array}>
	 */
	public array $requests = array();

	/**
	 * Routes: URL => response array or WP_Error.
	 *
	 * @var array<string, array|WP_Error>
	 */
	private array $routes = array();

	/**
	 * Optional clock advanced on every request to simulate latency.
	 *
	 * @var Fake_Clock|null
	 */
	private ?Fake_Clock $clock = null;

	/**
	 * Simulated latency per request, ms.
	 *
	 * @var int
	 */
	private int $latency_ms = 0;

	/**
	 * Registers the filter.
	 */
	public function __construct() {
		add_filter( 'pre_http_request', array( $this, 'handle' ), 10, 3 );
	}

	/**
	 * Removes the filter.
	 */
	public function detach(): void {
		remove_filter( 'pre_http_request', array( $this, 'handle' ), 10 );
	}

	/**
	 * Adds a response.
	 *
	 * @param string $url     Exact URL.
	 * @param int    $status  HTTP status.
	 * @param array  $headers Headers.
	 * @param string $body    Body.
	 */
	public function on( string $url, int $status = 200, array $headers = array(), string $body = '' ): self {
		$this->routes[ $url ] = array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
		return $this;
	}

	/**
	 * Adds a redirect.
	 *
	 * @param string $url      From.
	 * @param string $location Location header.
	 * @param int    $status   3xx status.
	 */
	public function redirect( string $url, string $location, int $status = 301 ): self {
		return $this->on( $url, $status, array( 'location' => $location ) );
	}

	/**
	 * Adds a transport error.
	 *
	 * @param string $url     URL.
	 * @param string $message Error message.
	 */
	public function fail( string $url, string $message = 'cURL error 28: Operation timed out after 5001 milliseconds' ): self {
		$this->routes[ $url ] = new WP_Error( 'http_request_failed', $message );
		return $this;
	}

	/**
	 * Advances the clock by the given latency on every request.
	 *
	 * @param Fake_Clock $clock      Clock.
	 * @param int        $latency_ms Latency.
	 */
	public function with_latency( Fake_Clock $clock, int $latency_ms ): self {
		$this->clock      = $clock;
		$this->latency_ms = $latency_ms;
		return $this;
	}

	/**
	 * Requested URLs in order.
	 *
	 * @return string[]
	 */
	public function urls(): array {
		return array_column( $this->requests, 'url' );
	}

	/**
	 * Filter callback. Unknown URLs answer 404.
	 *
	 * @param false|array|WP_Error $pre  Previous value.
	 * @param array                $args Request args.
	 * @param string               $url  URL.
	 * @return array|WP_Error
	 */
	public function handle( $pre, array $args, string $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		if ( $this->clock ) {
			// A real transport gives up at the timeout.
			$timeout_ms = (int) round( (float) $args['timeout'] * 1000 );
			$this->clock->advance( min( $this->latency_ms, $timeout_ms ) );
			if ( $this->latency_ms > $timeout_ms ) {
				return new WP_Error( 'http_request_failed', "cURL error 28: Operation timed out after {$timeout_ms} milliseconds" );
			}
		}
		if ( ! isset( $this->routes[ $url ] ) ) {
			$this->on( $url, 404, array( 'content-type' => 'text/html' ), 'Not Found' );
		}
		return $this->routes[ $url ];
	}
}
