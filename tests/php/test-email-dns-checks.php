<?php
/**
 * C8: email_dns.* checks (R4, intent decision 6).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Budget;
use WPZeroAudit\Checks\Email_Dns_Checks;
use WPZeroAudit\Dns_Resolver;
use WPZeroAudit\Target;

/**
 * Email_Dns_Checks::run().
 */
class Test_Email_Dns_Checks extends WP_UnitTestCase {

	/**
	 * Names asked from DNS.
	 *
	 * @var string[]
	 */
	private array $asked = array();

	/**
	 * Resolver in the last run.
	 *
	 * @var Dns_Resolver|null
	 */
	private ?Dns_Resolver $dns = null;

	/**
	 * Target.dns_domain decided in the last run.
	 *
	 * @var string
	 */
	private string $dns_domain = '';

	/**
	 * Which domain goes to target.dns_domain (team lead decision on PR #3).
	 *
	 * @return array<string, array{string, array, string}>
	 */
	public function dns_domain_cases(): array {
		return array(
			'both on fallback'        => array(
				'shop.example.com',
				array(
					'example.com'        => array( 'v=spf1 -all' ),
					'_dmarc.example.com' => array( 'v=DMARC1; p=reject' ),
				),
				'example.com',
			),
			'only spf, on fallback'   => array( 'shop.example.com', array( 'example.com' => array( 'v=spf1 -all' ) ), 'example.com' ),
			'only dmarc, on fallback' => array( 'shop.example.com', array( '_dmarc.example.com' => array( 'v=DMARC1; p=none' ) ), 'example.com' ),
			'both on primary'         => array(
				'www.shop.example.com',
				array(
					'shop.example.com'        => array( 'v=spf1 -all' ),
					'_dmarc.shop.example.com' => array( 'v=DMARC1; p=reject' ),
				),
				'shop.example.com',
			),
			'different domains'       => array(
				'shop.example.com',
				array(
					'shop.example.com'   => array( 'v=spf1 -all' ),
					'_dmarc.example.com' => array( 'v=DMARC1; p=reject' ),
				),
				'shop.example.com',
			),
			'nothing found'           => array( 'shop.example.com', array(), 'shop.example.com' ),
			'lookup failed'           => array( 'shop.example.com', array( 'shop.example.com' => false ), 'shop.example.com' ),
		);
	}

	/**
	 * Target.dns_domain is the fallback domain only when records were found there and nowhere else.
	 *
	 * @dataProvider dns_domain_cases
	 *
	 * @param string $host     Final host.
	 * @param array  $records  TXT records.
	 * @param string $expected Expected dns_domain.
	 */
	public function test_dns_domain_follows_found_records( string $host, array $records, string $expected ): void {
		$this->run_checks( $host, $records );

		$this->assertSame( $expected, $this->dns_domain );
	}

	/**
	 * Runs the checks for a site whose homepage ended on https://$host/.
	 *
	 * @param string                    $host    Final host.
	 * @param array<string, array|bool> $records Name => TXT strings, or false for a failed lookup; others empty.
	 * @return array<string, array>
	 */
	private function run_checks( string $host, array $records ): array {
		$this->asked = array();
		$clock       = new Fake_Clock();
		$this->dns   = new Dns_Resolver(
			function ( string $name ) use ( $records ) {
				$this->asked[] = $name;
				return $records[ $name ] ?? array();
			},
			new Budget( $clock, 15000 )
		);

		$home             = Result_Factory::response( 'https://' . $host . '/', 200 );
		$context          = new Audit_Context( Target::from_input( $host ), $home, null, null, $this->dns );
		$result           = Email_Dns_Checks::evaluate( $context );
		$checks           = $result['checks'];
		$this->dns_domain = $result['dns_domain'];

		$this->assertSame( $checks, Email_Dns_Checks::run( $context ) );
		$this->assertSame( array( 'email_dns.spf', 'email_dns.dmarc' ), array_column( $checks, 'id' ) );
		return array_column( $checks, null, 'id' );
	}

	/**
	 * The sample: SPF with ~all passes, no DMARC fails; www. is dropped.
	 */
	public function test_sample_domain(): void {
		$checks = $this->run_checks(
			'www.northwind-bakery.example',
			array( 'northwind-bakery.example' => array( 'google-site-verification=x', 'v=spf1 include:_spf.google.com ~all' ) )
		);

		$spf = $checks['email_dns.spf'];
		$this->assertSame( 'pass', $spf['status'] );
		$this->assertSame( 'One SPF record found for northwind-bakery.example (soft fail ~all).', $spf['evidence']['summary'] );
		$this->assertSame(
			array(
				array(
					'label' => 'TXT northwind-bakery.example',
					'value' => 'v=spf1 include:_spf.google.com ~all',
				),
			),
			$spf['evidence']['items']
		);
		$this->assertSame( array( 'northwind-bakery.example (TXT)' ), $spf['evidence']['sources'] );

		$dmarc = $checks['email_dns.dmarc'];
		$this->assertSame( 'fail', $dmarc['status'] );
		$this->assertSame( 'No DMARC record at _dmarc.northwind-bakery.example.', $dmarc['evidence']['summary'] );
		$this->assertSame( '(no record)', $dmarc['evidence']['items'][0]['value'] );
		$this->assertStringContainsString( 'v=DMARC1; p=none', $dmarc['recommendation'] );
		$this->assertSame( 2, $this->dns->queries() );
	}

	/**
	 * Without records on the host, the last two labels are tried (at most 4 lookups).
	 */
	public function test_fallback_to_last_two_labels(): void {
		$checks = $this->run_checks(
			'shop.example.com',
			array(
				'example.com'        => array( 'v=spf1 -all' ),
				'_dmarc.example.com' => array( 'v=DMARC1; p=reject; rua=mailto:d@example.com' ),
			)
		);

		$this->assertSame( 'pass', $checks['email_dns.spf']['status'] );
		$this->assertSame( 'pass', $checks['email_dns.dmarc']['status'] );
		$this->assertSame( array( 'shop.example.com', 'example.com', '_dmarc.shop.example.com', '_dmarc.example.com' ), $this->asked );
		$this->assertSame( 4, $this->dns->queries() );
		$this->assertContains( 'example.com (TXT)', $checks['email_dns.spf']['evidence']['sources'] );
	}

	/**
	 * Weak or broken records.
	 *
	 * @return array<string, array{array, string, string}>
	 */
	public function weak_records(): array {
		return array(
			'spf +all'          => array( array( 'example.com' => array( 'v=spf1 +all' ) ), 'email_dns.spf', 'warn' ),
			'spf ?all'          => array( array( 'example.com' => array( 'v=spf1 a mx ?all' ) ), 'email_dns.spf', 'warn' ),
			'spf no all'        => array( array( 'example.com' => array( 'v=spf1 a mx' ) ), 'email_dns.spf', 'warn' ),
			'spf redirect'      => array( array( 'example.com' => array( 'v=spf1 redirect=_spf.example.net' ) ), 'email_dns.spf', 'pass' ),
			'two spf records'   => array( array( 'example.com' => array( 'v=spf1 -all', 'v=spf1 mx -all' ) ), 'email_dns.spf', 'fail' ),
			'no spf'            => array( array(), 'email_dns.spf', 'fail' ),
			'spf lookup failed' => array( array( 'example.com' => false ), 'email_dns.spf', 'skipped' ),
			'dmarc none'        => array( array( '_dmarc.example.com' => array( 'v=DMARC1; p=none' ) ), 'email_dns.dmarc', 'warn' ),
			'dmarc quarantine'  => array( array( '_dmarc.example.com' => array( 'v=DMARC1;p=quarantine' ) ), 'email_dns.dmarc', 'pass' ),
			'dmarc no policy'   => array( array( '_dmarc.example.com' => array( 'v=DMARC1; rua=mailto:x@example.com' ) ), 'email_dns.dmarc', 'warn' ),
			'two dmarc'         => array( array( '_dmarc.example.com' => array( 'v=DMARC1; p=reject', 'v=DMARC1; p=none' ) ), 'email_dns.dmarc', 'fail' ),
		);
	}

	/**
	 * Status per record.
	 *
	 * @dataProvider weak_records
	 *
	 * @param array  $records Records.
	 * @param string $id      Check id.
	 * @param string $status  Expected status.
	 */
	public function test_record_status( array $records, string $id, string $status ): void {
		$check = $this->run_checks( 'example.com', $records )[ $id ];

		$this->assertSame( $status, $check['status'], wp_json_encode( $check ) );
	}

	/**
	 * An IP address has no domain.
	 */
	public function test_ip_target_is_skipped(): void {
		$checks = $this->run_checks( '93.184.216.34', array() );

		$this->assertSame( 'skipped', $checks['email_dns.spf']['status'] );
		$this->assertSame( 'skipped', $checks['email_dns.dmarc']['status'] );
		$this->assertSame( array(), $this->asked );
	}
}
