<?php
/**
 * Test helper: deterministic clock. Sleeping advances time instantly.
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Clock;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- test helper, never loaded by the plugin.

/**
 * Fake clock.
 */
class Fake_Clock extends Clock {

	/**
	 * 2026-12-17T21:04:12Z in ms.
	 */
	public const START_MS = 1797541452000;

	/**
	 * Current time, ms since the epoch.
	 *
	 * @var int
	 */
	public int $now;

	/**
	 * Recorded sleeps, ms.
	 *
	 * @var int[]
	 */
	public array $sleeps = array();

	/**
	 * Constructor.
	 *
	 * @param int $now Start time, ms.
	 */
	public function __construct( int $now = self::START_MS ) {
		$this->now = $now;
	}

	/**
	 * Current time.
	 */
	public function now_ms(): int {
		return $this->now;
	}

	/**
	 * Records and "sleeps".
	 *
	 * @param int $ms Duration.
	 */
	public function sleep_ms( int $ms ): void {
		$this->sleeps[] = $ms;
		$this->now     += $ms;
	}

	/**
	 * Moves time forward.
	 *
	 * @param int $ms Duration.
	 */
	public function advance( int $ms ): void {
		$this->now += $ms;
	}
}
