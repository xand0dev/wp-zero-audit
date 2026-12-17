<?php
/**
 * C4: Dns_Resolver (TXT lookups, boundaries B3 and B9).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Budget;
use WPZeroAudit\Dns_Resolver;

/**
 * Dns_Resolver::txt().
 */
class Test_Dns_Resolver extends WP_UnitTestCase {

	/**
	 * TXT records come from the injected lookup and are counted.
	 */
	public function test_txt_records_are_returned_and_counted(): void {
		$asked    = array();
		$clock    = new Fake_Clock();
		$resolver = new Dns_Resolver(
			static function ( string $name ) use ( &$asked ) {
				$asked[] = $name;
				return array( 'v=spf1 -all', 'google-site-verification=abc' );
			},
			new Budget( $clock, 15000 )
		);

		$this->assertSame( array( 'v=spf1 -all', 'google-site-verification=abc' ), $resolver->txt( 'example.com' ) );
		$this->assertSame( array( 'example.com' ), $asked );
		$this->assertSame( 1, $resolver->queries() );
	}

	/**
	 * The same name is not asked twice.
	 */
	public function test_lookups_are_cached(): void {
		$calls    = 0;
		$resolver = new Dns_Resolver(
			static function () use ( &$calls ) {
				++$calls;
				return array();
			},
			new Budget( new Fake_Clock(), 15000 )
		);

		$resolver->txt( 'example.com' );
		$resolver->txt( 'EXAMPLE.com' );

		$this->assertSame( 1, $calls );
		$this->assertSame( 1, $resolver->queries() );
	}

	/**
	 * At most 4 lookups per audit.
	 */
	public function test_limit_of_four_lookups(): void {
		$calls    = 0;
		$resolver = new Dns_Resolver(
			static function () use ( &$calls ) {
				++$calls;
				return array();
			},
			new Budget( new Fake_Clock(), 15000 )
		);

		foreach ( array( 'a.example', 'b.example', 'c.example', 'd.example' ) as $name ) {
			$this->assertSame( array(), $resolver->txt( $name ) );
		}
		$fifth = $resolver->txt( 'e.example' );

		$this->assertSame( 'wpzero_dns_limit', $fifth->get_error_code() );
		$this->assertSame( 4, $calls );
		$this->assertSame( 4, $resolver->queries() );
	}

	/**
	 * dns_get_record() has no timeout, so the budget is checked before every lookup (B9).
	 */
	public function test_budget_is_checked_before_lookup(): void {
		$clock    = new Fake_Clock();
		$budget   = new Budget( $clock, 15000 );
		$resolver = new Dns_Resolver(
			function () {
				$this->fail( 'No lookup without budget.' );
			},
			$budget
		);
		$clock->advance( 14500 );

		$result = $resolver->txt( 'example.com' );

		$this->assertSame( 'wpzero_budget_exhausted', $result->get_error_code() );
		$this->assertSame( 0, $resolver->queries() );
	}

	/**
	 * A failed lookup is an error, not an empty answer.
	 */
	public function test_failed_lookup(): void {
		$resolver = new Dns_Resolver( static fn() => false, new Budget( new Fake_Clock(), 15000 ) );

		$this->assertSame( 'wpzero_dns_failed', $resolver->txt( 'example.com' )->get_error_code() );
		$this->assertSame( 1, $resolver->queries() );
	}

	/**
	 * The default lookup turns dns_get_record() rows into strings (multi-part TXT joined).
	 */
	public function test_rows_to_strings(): void {
		$rows = array(
			array(
				'type'    => 'TXT',
				'txt'     => 'v=spf1 include:_spf.google.com ~all',
				'entries' => array( 'v=spf1 include:_spf.google.com ', '~all' ),
			),
			array(
				'type' => 'TXT',
				'txt'  => 'hello',
			),
		);

		$this->assertSame( array( 'v=spf1 include:_spf.google.com ~all', 'hello' ), Dns_Resolver::rows_to_strings( $rows ) );
	}
}
