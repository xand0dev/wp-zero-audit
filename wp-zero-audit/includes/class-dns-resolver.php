<?php
/**
 * TXT lookups for SPF and DMARC.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Wrapper around dns_get_record( DNS_TXT ) with a limit of 4 lookups per audit and a budget check
 * before every lookup, because dns_get_record() has no timeout (C4; B3, B9; ADR 0002).
 */
final class Dns_Resolver {

	public const MAX_QUERIES = 4;

	/**
	 * Minimum remaining budget to start a lookup, ms.
	 */
	public const MIN_REMAINING_MS = 1000;

	/**
	 * Lookup: fn( string $name ): string[]|false.
	 *
	 * @var callable
	 */
	private $lookup;

	/**
	 * Budget.
	 *
	 * @var Budget
	 */
	private Budget $budget;

	/**
	 * Lookups made.
	 *
	 * @var int
	 */
	private int $queries = 0;

	/**
	 * Cache: name => string[]|WP_Error.
	 *
	 * @var array<string, array|WP_Error>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param callable|null $lookup fn( string $name ): string[]|false. Defaults to dns_get_record().
	 * @param Budget        $budget Budget of the audit.
	 */
	public function __construct( ?callable $lookup, Budget $budget ) {
		$this->lookup = $lookup ?? array( self::class, 'lookup' );
		$this->budget = $budget;
	}

	/**
	 * TXT records of a name.
	 *
	 * @param string $name DNS name.
	 * @return string[]|WP_Error Empty array if there are no TXT records.
	 */
	public function txt( string $name ) {
		$name = strtolower( rtrim( $name, '.' ) );
		if ( isset( $this->cache[ $name ] ) ) {
			return $this->cache[ $name ];
		}
		if ( $this->queries >= self::MAX_QUERIES ) {
			return new WP_Error( 'wpzero_dns_limit', __( 'The limit of 4 DNS lookups was reached.', 'wp-zero-audit' ) );
		}
		if ( $this->budget->remaining_ms() < self::MIN_REMAINING_MS ) {
			return new WP_Error( 'wpzero_budget_exhausted', __( 'The 15 s time budget of the audit ran out.', 'wp-zero-audit' ) );
		}

		++$this->queries;
		$records = call_user_func( $this->lookup, $name );

		$this->cache[ $name ] = is_array( $records )
			? array_values( array_map( 'strval', $records ) )
			: new WP_Error(
				'wpzero_dns_failed',
				/* translators: %s: DNS name. */
				sprintf( __( 'The DNS lookup for %s failed.', 'wp-zero-audit' ), $name )
			);

		return $this->cache[ $name ];
	}

	/**
	 * Lookups made (requests.dns).
	 */
	public function queries(): int {
		return $this->queries;
	}

	/**
	 * Default lookup via dns_get_record().
	 *
	 * @param string $name DNS name.
	 * @return string[]|false
	 */
	public static function lookup( string $name ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dns_get_record() warns on server errors; false is handled.
		$rows = @dns_get_record( $name . '.', DNS_TXT );
		return is_array( $rows ) ? self::rows_to_strings( $rows ) : false;
	}

	/**
	 * Converts dns_get_record() rows to TXT strings.
	 *
	 * @param array $rows Rows.
	 * @return string[]
	 */
	public static function rows_to_strings( array $rows ): array {
		$result = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['entries'] ) && is_array( $row['entries'] ) ) {
				$result[] = implode( '', array_map( 'strval', $row['entries'] ) );
			} elseif ( isset( $row['txt'] ) ) {
				$result[] = (string) $row['txt'];
			}
		}
		return $result;
	}
}
