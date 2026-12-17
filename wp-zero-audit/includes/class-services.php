<?php
/**
 * Default services, replaceable from PHP (tests) only.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

defined( 'ABSPATH' ) || exit;

/**
 * Tiny service locator for the REST controller: clock, IP resolver and TXT lookup.
 *
 * There is deliberately no WordPress filter here, so no other plugin can swap the resolver that enforces B8.
 */
final class Services {

	/**
	 * Overrides: clock => Clock, ip_resolver => callable, txt_lookup => callable.
	 *
	 * @var array<string, mixed>
	 */
	private static array $overrides = array();

	/**
	 * Replaces services (tests).
	 *
	 * @param array<string, mixed> $services Services by name.
	 */
	public static function override( array $services ): void {
		self::$overrides = array_merge( self::$overrides, $services );
	}

	/**
	 * Restores the defaults.
	 */
	public static function reset(): void {
		self::$overrides = array();
	}

	/**
	 * Clock.
	 */
	public static function clock(): Clock {
		return self::$overrides['clock'] ?? new Clock();
	}

	/**
	 * Public IP guard with the configured resolver.
	 */
	public static function guard(): Public_Ip_Guard {
		return new Public_Ip_Guard( self::$overrides['ip_resolver'] ?? null );
	}

	/**
	 * TXT lookup for Dns_Resolver, or null for dns_get_record().
	 */
	public static function txt_lookup(): ?callable {
		return self::$overrides['txt_lookup'] ?? null;
	}
}
