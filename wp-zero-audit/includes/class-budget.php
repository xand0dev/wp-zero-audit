<?php
/**
 * Time budget of one audit (boundary B9).
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

defined( 'ABSPATH' ) || exit;

/**
 * Starts counting on construction.
 */
final class Budget {

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Start, ms since the epoch.
	 *
	 * @var int
	 */
	public readonly int $started_ms;

	/**
	 * Limit, ms.
	 *
	 * @var int
	 */
	public readonly int $limit_ms;

	/**
	 * Constructor.
	 *
	 * @param Clock $clock    Clock.
	 * @param int   $limit_ms Budget, ms.
	 */
	public function __construct( Clock $clock, int $limit_ms ) {
		$this->clock      = $clock;
		$this->limit_ms   = $limit_ms;
		$this->started_ms = $clock->now_ms();
	}

	/**
	 * Elapsed time, ms.
	 */
	public function elapsed_ms(): int {
		return max( 0, $this->clock->now_ms() - $this->started_ms );
	}

	/**
	 * Remaining time, ms (never negative).
	 */
	public function remaining_ms(): int {
		return max( 0, $this->limit_ms - $this->elapsed_ms() );
	}

	/**
	 * The clock.
	 */
	public function clock(): Clock {
		return $this->clock;
	}
}
