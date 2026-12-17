<?php
/**
 * Wall clock and sleep, injectable so tests are deterministic.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

defined( 'ABSPATH' ) || exit;

/**
 * System clock. Tests use a subclass that advances time instead of sleeping.
 */
class Clock {

	/**
	 * Milliseconds since the Unix epoch.
	 */
	public function now_ms(): int {
		return (int) round( microtime( true ) * 1000 );
	}

	/**
	 * Sleeps.
	 *
	 * @param int $ms Duration, ms.
	 */
	public function sleep_ms( int $ms ): void {
		if ( $ms > 0 ) {
			usleep( $ms * 1000 );
		}
	}

	/**
	 * ISO 8601 UTC timestamp (contracts: date-time).
	 *
	 * @param int $ms Milliseconds since the epoch.
	 */
	public static function iso( int $ms ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', intdiv( $ms, 1000 ) );
	}
}
