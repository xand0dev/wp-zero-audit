<?php
/**
 * Audit target: a normalised, syntactically valid public http(s) origin.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object built from user input (C1, boundary B8, ADR 0002).
 *
 * Only the origin is kept: the audit reads the homepage and a fixed list of paths (ADR 0001),
 * so any path, query or fragment in the input is dropped.
 */
final class Target {

	/**
	 * Maximum URL length (audit-request.schema.json).
	 */
	public const MAX_URL_LENGTH = 2048;

	/**
	 * Default port per allowed scheme.
	 */
	private const DEFAULT_PORTS = array(
		'http'  => 80,
		'https' => 443,
	);

	/**
	 * Homepage URL: scheme://host/.
	 *
	 * @var string
	 */
	public readonly string $input_url;

	/**
	 * Scheme: http or https.
	 *
	 * @var string
	 */
	public readonly string $scheme;

	/**
	 * Lower-case host without brackets (IPv6) and without a trailing dot.
	 *
	 * @var string
	 */
	public readonly string $host;

	/**
	 * Domain for SPF/DMARC: host without a leading www.
	 *
	 * @var string
	 */
	public readonly string $dns_domain;

	/**
	 * Constructor.
	 *
	 * @param string $scheme http or https.
	 * @param string $host   Normalised host.
	 */
	private function __construct( string $scheme, string $host ) {
		$this->scheme     = $scheme;
		$this->host       = $host;
		$this->input_url  = self::build_origin( $scheme, $host );
		$this->dns_domain = self::domain_for_host( $host );
	}

	/**
	 * Domain for SPF/DMARC of any host: without a leading www. (intent, decision 6).
	 *
	 * @param string $host Host.
	 */
	public static function domain_for_host( string $host ): string {
		$host = strtolower( trim( $host, '[].' ) );
		if ( false === filter_var( $host, FILTER_VALIDATE_IP ) && str_starts_with( $host, 'www.' ) && substr_count( $host, '.' ) >= 2 ) {
			return substr( $host, 4 );
		}
		return $host;
	}

	/**
	 * Fallback domain: the last two labels, or null if it equals the domain or the domain is an IP.
	 *
	 * @param string $domain Domain from domain_for_host().
	 */
	public static function fallback_for_domain( string $domain ): ?string {
		if ( false !== filter_var( $domain, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		$fallback = implode( '.', array_slice( explode( '.', $domain ), -2 ) );

		return $fallback === $domain ? null : $fallback;
	}

	/**
	 * Parses and validates user input. A missing scheme means https.
	 *
	 * @param string $input Raw URL from the request.
	 * @return Target|WP_Error WP_Error with code wpzero_invalid_url and status 400.
	 */
	public static function from_input( string $input ): Target|WP_Error {
		$input = trim( $input );
		if ( '' === $input || strlen( $input ) > self::MAX_URL_LENGTH ) {
			return self::invalid( __( 'Enter a URL of at most 2048 characters.', 'wp-zero-audit' ) );
		}
		if ( preg_match( '/[\s\x00-\x1f\x7f]/', $input ) ) {
			return self::invalid( __( 'The URL contains spaces or control characters.', 'wp-zero-audit' ) );
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $input ) ) {
			if ( str_starts_with( $input, '/' ) ) {
				return self::invalid( __( 'Enter a full URL such as https://example.com.', 'wp-zero-audit' ) );
			}
			$input = 'https://' . $input;
		}

		$parts = wp_parse_url( $input );
		if ( ! is_array( $parts ) ) {
			return self::invalid( __( 'The URL could not be parsed.', 'wp-zero-audit' ) );
		}

		$scheme = strtolower( $parts['scheme'] ?? '' );
		if ( ! isset( self::DEFAULT_PORTS[ $scheme ] ) ) {
			return self::invalid( __( 'Only http:// and https:// URLs can be audited.', 'wp-zero-audit' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return self::invalid( __( 'The URL must not contain a username or password.', 'wp-zero-audit' ) );
		}
		if ( isset( $parts['port'] ) && self::DEFAULT_PORTS[ $scheme ] !== (int) $parts['port'] ) {
			return self::invalid( __( 'Only the standard ports 80 (http) and 443 (https) are allowed.', 'wp-zero-audit' ) );
		}

		$host = self::normalise_host( (string) ( $parts['host'] ?? '' ) );
		if ( null === $host ) {
			return self::invalid( __( 'The URL has no valid host name.', 'wp-zero-audit' ) );
		}

		return new self( $scheme, $host );
	}

	/**
	 * Whether the host is an IPv4 or IPv6 literal.
	 */
	public function is_ip(): bool {
		return false !== filter_var( $this->host, FILTER_VALIDATE_IP );
	}

	/**
	 * Fallback domain for SPF/DMARC: the last two labels, or null if it equals dns_domain (intent, decision 6).
	 */
	public function fallback_domain(): ?string {
		return self::fallback_for_domain( $this->dns_domain );
	}

	/**
	 * Homepage URL of this host for the given scheme.
	 *
	 * @param string $scheme http or https.
	 */
	public function origin( string $scheme ): string {
		return self::build_origin( $scheme, $this->host );
	}

	/**
	 * Builds scheme://host/ (IPv6 in brackets).
	 *
	 * @param string $scheme Scheme.
	 * @param string $host   Host.
	 */
	private static function build_origin( string $scheme, string $host ): string {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$host = '[' . $host . ']';
		}
		return $scheme . '://' . $host . '/';
	}

	/**
	 * Lower-cases the host, converts IDN to ASCII and validates the label syntax.
	 *
	 * @param string $host Host from wp_parse_url().
	 * @return string|null Null if the host is not valid.
	 */
	private static function normalise_host( string $host ): ?string {
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$ip = substr( $host, 1, -1 );
			return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? strtolower( $ip ) : null;
		}

		$host = rtrim( strtolower( $host ), '.' );
		if ( '' === $host ) {
			return null;
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $host;
		}
		if ( preg_match( '/[^\x20-\x7e]/', $host ) ) {
			if ( ! function_exists( 'idn_to_ascii' ) ) {
				return null;
			}
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			if ( false === $ascii ) {
				return null;
			}
			$host = strtolower( $ascii );
		}
		if ( strlen( $host ) > 253 ) {
			return null;
		}
		$label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
		if ( ! preg_match( '/^' . $label . '(?:\.' . $label . ')*$/', $host ) ) {
			return null;
		}

		return $host;
	}

	/**
	 * Error for an invalid URL (ADR 0002).
	 *
	 * @param string $message Human-readable reason.
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'wpzero_invalid_url', $message, array( 'status' => 400 ) );
	}
}
