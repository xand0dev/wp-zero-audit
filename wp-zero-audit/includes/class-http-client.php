<?php
/**
 * The single gateway for HTTP requests to the audit target.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use InvalidArgumentException;
use WP_Error;
use WP_Http;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces the passive-audit boundaries (C3; B1-B4, B8, B9; ADR 0001):
 * GET only, whitelisted paths, at most 20 requests per audit with every redirect hop counted,
 * manual redirects with the public-IP check on every hop, honest User-Agent, 250 ms pause,
 * timeout min(5 s, remaining budget), 2 MB response limit. Responses are cached per audit.
 */
final class Http_Client {

	public const USER_AGENT         = 'WP-Zero-Audit/0.1';
	public const MAX_REQUESTS       = 20;
	public const MAX_REDIRECTS      = 5;
	public const PAUSE_MS           = 250;
	public const MAX_TIMEOUT_MS     = 5000;
	public const MIN_REQUEST_MS     = 500;
	public const MAX_RESPONSE_BYTES = 2097152;
	private const REDIRECT_STATUSES = array( 301, 302, 303, 307, 308 );
	private const DEFAULT_PORTS     = array(
		'http'  => 80,
		'https' => 443,
	);

	/**
	 * "scheme://" or "//" followed by an authority with user info ("user:pass@"). Group 1 keeps the prefix.
	 */
	private const USERINFO_PATTERN = '#^((?:[a-z][a-z0-9+.\-]*:)?//)[^/?\#]*@#i';

	/**
	 * Paths the audit may request (B1). Redirects of the homepage may lead to any path; redirects of the other
	 * paths are followed only to the same path on another scheme or host (ADR 0001).
	 */
	public const ALLOWED_PATHS = array(
		'/',
		'/robots.txt',
		'/sitemap.xml',
		'/wp-json/',
		'/wp-json/wp/v2/users',
		'/xmlrpc.php',
		'/readme.html',
		'/feed/',
	);

	/**
	 * Public IP guard (B8).
	 *
	 * @var Public_Ip_Guard
	 */
	private Public_Ip_Guard $guard;

	/**
	 * Clock for the pause.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Audit time budget.
	 *
	 * @var Budget
	 */
	private Budget $budget;

	/**
	 * Requests sent to the target so far.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Per-URL cache of hops: URL => array{status, headers, body} or WP_Error.
	 *
	 * @var array<string, array|WP_Error>
	 */
	private array $hops = array();

	/**
	 * Constructor.
	 *
	 * @param Public_Ip_Guard $guard  Guard.
	 * @param Clock           $clock  Clock.
	 * @param Budget          $budget Budget of this audit.
	 */
	public function __construct( Public_Ip_Guard $guard, Clock $clock, Budget $budget ) {
		$this->guard  = $guard;
		$this->clock  = $clock;
		$this->budget = $budget;
	}

	/**
	 * GET a whitelisted URL of the target.
	 *
	 * @param string $url    Absolute http(s) URL whose path is in ALLOWED_PATHS, without query or fragment.
	 * @param bool   $follow Follow redirects.
	 * @throws InvalidArgumentException If the URL is not allowed (programming error, never requested).
	 */
	public function get( string $url, bool $follow = true ): Http_Result {
		$parts = wp_parse_url( $url );
		$path  = is_array( $parts ) ? ( $parts['path'] ?? '/' ) : '';
		if (
			! is_array( $parts )
			|| ! isset( self::DEFAULT_PORTS[ $parts['scheme'] ?? '' ] )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| ! in_array( $path, self::ALLOWED_PATHS, true )
		) {
			throw new InvalidArgumentException( esc_html( 'URL is not on the audit whitelist: ' . $url ) );
		}

		$current   = $url;
		$redirects = array();

		while ( true ) {
			$hop = $this->fetch( $current );
			if ( is_wp_error( $hop ) ) {
				return new Http_Result( $url, $current, null, array(), '', $redirects, $hop );
			}

			$location = $hop['headers']['location'] ?? '';
			if ( ! $follow || '' === $location || ! in_array( $hop['status'], self::REDIRECT_STATUSES, true ) ) {
				return new Http_Result( $url, $current, $hop['status'], $hop['headers'], $hop['body'], $redirects );
			}

			$next        = $this->resolve_location( $location, $current );
			$redirects[] = array(
				'url'      => $current,
				'status'   => $hop['status'],
				// A refused Location may carry user:pass@; only a redacted copy leaves this class.
				'location' => is_wp_error( $next ) ? self::redact_location( $location, $current ) : $next,
			);
			if ( is_wp_error( $next ) ) {
				return new Http_Result( $url, $current, $hop['status'], $hop['headers'], $hop['body'], $redirects, $next );
			}
			// B1: only the homepage may be redirected to another path or a query; other paths keep their path.
			if ( '/' !== $path && ! self::same_path( $next, $path ) ) {
				return new Http_Result( $url, $current, $hop['status'], $hop['headers'], $hop['body'], $redirects );
			}
			if ( count( $redirects ) > self::MAX_REDIRECTS ) {
				$error = new WP_Error( 'wpzero_too_many_redirects', __( 'Too many redirects.', 'wp-zero-audit' ) );
				return new Http_Result( $url, $next, null, array(), '', $redirects, $error );
			}
			$current = $next;
		}
	}

	/**
	 * Requests sent to the target so far (for requests.target).
	 */
	public function requests_made(): int {
		return $this->count;
	}

	/**
	 * Fetches one hop, from cache if possible.
	 *
	 * @param string $url URL.
	 * @return array|WP_Error array{status: int, headers: array, body: string}.
	 */
	private function fetch( string $url ) {
		if ( isset( $this->hops[ $url ] ) ) {
			return $this->hops[ $url ];
		}

		if ( $this->count >= self::MAX_REQUESTS ) {
			return new WP_Error( 'wpzero_request_limit', __( 'The limit of 20 requests to the site was reached.', 'wp-zero-audit' ) );
		}

		// Check the budget before the B8 lookup: an exhausted audit neither resolves nor requests.
		$pause = $this->count > 0 ? self::PAUSE_MS : 0;
		if ( $this->budget->remaining_ms() < $pause + self::MIN_REQUEST_MS ) {
			return new WP_Error( 'wpzero_budget_exhausted', __( 'The 15 s time budget of the audit ran out.', 'wp-zero-audit' ) );
		}

		$host    = (string) wp_parse_url( $url, PHP_URL_HOST );
		$is_safe = $this->guard->check_host( $host );
		if ( is_wp_error( $is_safe ) ) {
			return $is_safe;
		}

		// Check again after the lookup (a slow system resolver may have eaten the rest) and before the pause.
		if ( $this->budget->remaining_ms() < $pause + self::MIN_REQUEST_MS ) {
			return new WP_Error( 'wpzero_budget_exhausted', __( 'The 15 s time budget of the audit ran out.', 'wp-zero-audit' ) );
		}
		if ( $pause > 0 ) {
			$this->clock->sleep_ms( $pause );
		}
		$remaining = $this->budget->remaining_ms();

		++$this->count;
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => min( self::MAX_TIMEOUT_MS, $remaining ) / 1000,
				'redirection'         => 0,
				'user-agent'          => self::USER_AGENT,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'reject_unsafe_urls'  => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->hops[ $url ] = $response;
			return $response;
		}

		$this->hops[ $url ] = array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => self::normalise_headers( wp_remote_retrieve_headers( $response ) ),
			'body'    => (string) wp_remote_retrieve_body( $response ),
		);

		return $this->hops[ $url ];
	}

	/**
	 * Resolves a Location header and refuses unsafe redirect targets.
	 *
	 * @param string $location Location header.
	 * @param string $base     URL that answered with it.
	 * @return string|WP_Error Absolute URL without fragment.
	 */
	private function resolve_location( string $location, string $base ) {
		// make_absolute_url() silently drops user:pass@ from "//user:pass@host/", so look at the raw value first.
		if ( preg_match( self::USERINFO_PATTERN, trim( $location ) ) ) {
			return new WP_Error(
				'wpzero_redirect_refused',
				__( 'The site redirected to a URL that is not a public http(s) address on a standard port.', 'wp-zero-audit' )
			);
		}

		$absolute = WP_Http::make_absolute_url( trim( $location ), $base );
		$absolute = (string) preg_replace( '/#.*$/', '', $absolute );
		$parts    = wp_parse_url( $absolute );

		$scheme = is_array( $parts ) ? strtolower( $parts['scheme'] ?? '' ) : '';
		if (
			! isset( self::DEFAULT_PORTS[ $scheme ] )
			|| empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] )
			|| ( isset( $parts['port'] ) && self::DEFAULT_PORTS[ $scheme ] !== (int) $parts['port'] )
		) {
			return new WP_Error(
				'wpzero_redirect_refused',
				__( 'The site redirected to a URL that is not a public http(s) address on a standard port.', 'wp-zero-audit' )
			);
		}

		return $absolute;
	}

	/**
	 * Whether a redirect target keeps the whitelisted path and has no query (only scheme or host changed).
	 *
	 * @param string $next Absolute redirect target without fragment.
	 * @param string $path Whitelisted path of the original request.
	 */
	private static function same_path( string $next, string $path ): bool {
		$parts = wp_parse_url( $next );
		return is_array( $parts ) && ! isset( $parts['query'] ) && ( $parts['path'] ?? '/' ) === $path;
	}

	/**
	 * Location of a refused redirect for the report: user:pass@ replaced with ***@, scheme-relative URLs
	 * completed with the scheme of the hop. Never resolved against the base, so nothing is guessed.
	 *
	 * @param string $location Raw Location header.
	 * @param string $base     URL that answered with it.
	 */
	private static function redact_location( string $location, string $base ): string {
		$location = (string) preg_replace( self::USERINFO_PATTERN, '$1***@', trim( $location ) );
		if ( str_starts_with( $location, '//' ) ) {
			$location = (string) wp_parse_url( $base, PHP_URL_SCHEME ) . ':' . $location;
		}
		return $location;
	}

	/**
	 * Lower-case header names; repeated headers joined with ", ".
	 *
	 * @param mixed $headers Array or WpOrg\Requests\Utility\CaseInsensitiveDictionary.
	 * @return array<string, string>
	 */
	private static function normalise_headers( $headers ): array {
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		$result = array();
		foreach ( is_array( $headers ) ? $headers : array() as $name => $value ) {
			$result[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}
		return $result;
	}
}
