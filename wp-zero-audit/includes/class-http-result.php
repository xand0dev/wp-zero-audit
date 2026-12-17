<?php
/**
 * Result of one Http_Client::get() call, redirects included.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only response. Checks work only with these objects and never request anything themselves (ADR 0001).
 */
final class Http_Result {

	/**
	 * Constructor.
	 *
	 * @param string        $url       Requested URL.
	 * @param string        $final_url URL of the last hop that was requested (or refused).
	 * @param int|null      $status    HTTP status of the last hop; null on error before a response.
	 * @param array         $headers   Lower-case header name => value (repeated headers joined with ", ").
	 * @param string        $body      Body (at most 2 MB).
	 * @param array         $redirects Hops before the last one: list of array{url, status, location}.
	 * @param WP_Error|null $error     Transport or boundary error.
	 */
	public function __construct(
		public readonly string $url,
		public readonly string $final_url,
		public readonly ?int $status,
		public readonly array $headers,
		public readonly string $body,
		public readonly array $redirects,
		public readonly ?WP_Error $error = null
	) {
	}

	/**
	 * Whether a final response (any HTTP status) was received.
	 */
	public function ok(): bool {
		return null === $this->error && null !== $this->status;
	}

	/**
	 * Header value or null.
	 *
	 * @param string $name Header name, any case.
	 */
	public function header( string $name ): ?string {
		return $this->headers[ strtolower( $name ) ] ?? null;
	}

	/**
	 * Whether the final URL is https.
	 */
	public function is_https(): bool {
		return str_starts_with( $this->final_url, 'https://' );
	}

	/**
	 * Error code or null.
	 */
	public function error_code(): ?string {
		return $this->error ? (string) $this->error->get_error_code() : null;
	}
}
