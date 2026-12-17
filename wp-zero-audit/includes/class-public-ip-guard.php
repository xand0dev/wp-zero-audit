<?php
/**
 * SSRF guard: a host may be requested only if every address it resolves to is public.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Boundary B8 (C2). Used before the audit starts and before every request and redirect hop.
 */
final class Public_Ip_Guard {

	/**
	 * IPv4 ranges that are not public (RFC 6890 special-purpose registry, plus multicast and 240/4).
	 */
	private const BLOCKED_V4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	/**
	 * IPv6 ranges inside global unicast 2000::/3 that are still not public targets.
	 */
	private const BLOCKED_V6 = array(
		'2001::/23',
		'2001:db8::/32',
		'2002::/16',
		'3fff::/20',
	);

	/**
	 * Resolver: fn( string $host ): string[] of IPv4/IPv6 addresses.
	 *
	 * @var callable
	 */
	private $resolver;

	/**
	 * Constructor.
	 *
	 * @param callable|null $resolver fn( string $host ): string[]. Defaults to A + AAAA lookups.
	 */
	public function __construct( ?callable $resolver = null ) {
		$this->resolver = $resolver ?? array( self::class, 'resolve' );
	}

	/**
	 * Checks that the host is public.
	 *
	 * @param string $host Host name or IP literal (IPv6 may be in brackets).
	 * @return true|WP_Error wpzero_target_not_public (400) or wpzero_target_unresolved.
	 */
	public function check_host( string $host ): bool|WP_Error {
		$host = rtrim( strtolower( trim( $host, '[]' ) ), '.' );

		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return self::not_public( $host );
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::is_public_ip( $host ) ? true : self::not_public( $host );
		}

		$ips = array_values( array_unique( array_map( 'strval', (array) call_user_func( $this->resolver, $host ) ) ) );
		if ( ! $ips ) {
			return new WP_Error(
				'wpzero_target_unresolved',
				/* translators: %s: host name. */
				sprintf( __( 'The host %s could not be resolved.', 'wp-zero-audit' ), $host ),
				array( 'status' => 400 )
			);
		}

		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return self::not_public( $host );
			}
		}

		return true;
	}

	/**
	 * Whether an address is a public unicast IPv4 or IPv6 address.
	 *
	 * @param string $ip Address.
	 */
	public static function is_public_ip( string $ip ): bool {
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			foreach ( self::BLOCKED_V4 as $cidr ) {
				if ( self::in_cidr( $ip, $cidr ) ) {
					return false;
				}
			}
			return true;
		}

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return false;
		}

		// NAT64 (64:ff9b::/96): judge by the embedded IPv4 address.
		if ( self::in_cidr( $ip, '64:ff9b::/96' ) ) {
			$embedded = inet_ntop( substr( (string) inet_pton( $ip ), 12 ) );
			return false !== $embedded && self::is_public_ip( $embedded );
		}

		// Everything outside global unicast (loopback, mapped, ULA, link-local, multicast...) is not public.
		if ( ! self::in_cidr( $ip, '2000::/3' ) ) {
			return false;
		}
		foreach ( self::BLOCKED_V6 as $cidr ) {
			if ( self::in_cidr( $ip, $cidr ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Default resolver: A records via gethostbynamel() and AAAA records via dns_get_record().
	 *
	 * Not counted in requests.dns (ADR 0002, "Облік запитів").
	 *
	 * @param string $host Host name.
	 * @return string[]
	 */
	public static function resolve( string $host ): array {
		$ips = gethostbynamel( $host . '.' );
		$ips = is_array( $ips ) ? $ips : array();

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dns_get_record() warns on NXDOMAIN; an empty result is handled.
		$aaaa = @dns_get_record( $host . '.', DNS_AAAA );
		foreach ( is_array( $aaaa ) ? $aaaa : array() as $record ) {
			if ( isset( $record['ipv6'] ) ) {
				$ips[] = (string) $record['ipv6'];
			}
		}

		return $ips;
	}

	/**
	 * Whether an address is inside a CIDR range of the same family.
	 *
	 * @param string $ip   Address.
	 * @param string $cidr Range, e.g. 10.0.0.0/8.
	 */
	private static function in_cidr( string $ip, string $cidr ): bool {
		list( $network, $bits ) = explode( '/', $cidr );

		$ip_bin  = inet_pton( $ip );
		$net_bin = inet_pton( $network );
		if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) ) {
			return false;
		}

		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;

		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $net_bin[ $bytes ] ) & $mask );
	}

	/**
	 * Error for a non-public host (ADR 0002).
	 *
	 * @param string $host Host.
	 */
	private static function not_public( string $host ): WP_Error {
		return new WP_Error(
			'wpzero_target_not_public',
			/* translators: %s: host name. */
			sprintf( __( 'The host %s is not a public internet address.', 'wp-zero-audit' ), $host ),
			array( 'status' => 400 )
		);
	}
}
