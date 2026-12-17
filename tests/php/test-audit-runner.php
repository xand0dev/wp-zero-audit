<?php
/**
 * C10: Audit_Runner builds the report of POST /audit (ADR 0002).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Audit_Runner;
use WPZeroAudit\Check;
use WPZeroAudit\Target;

/**
 * Audit_Runner::run().
 */
class Test_Audit_Runner extends WP_UnitTestCase {

	/**
	 * HTTP mock.
	 *
	 * @var Mock_Http
	 */
	private Mock_Http $http;

	/**
	 * Clock.
	 *
	 * @var Fake_Clock
	 */
	private Fake_Clock $clock;

	/**
	 * Sets up the mock.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->http  = new Mock_Http();
		$this->clock = new Fake_Clock();
	}

	/**
	 * Removes the mock.
	 */
	public function tear_down(): void {
		$this->http->detach();
		parent::tear_down();
	}

	/**
	 * Runs an audit.
	 *
	 * @param string        $url        URL.
	 * @param callable|null $txt_lookup TXT lookup.
	 * @param array         $dns        Host => IPs for the guard.
	 */
	private function audit( string $url, ?callable $txt_lookup = null, array $dns = array() ): array {
		$runner = new Audit_Runner( $this->clock, Result_Factory::guard( $dns ), $txt_lookup ?? static fn(): array => array() );
		$report = $runner->run( Target::from_input( $url ) );

		$this->assertSame( array(), Contract_Validator::errors( $report, Contract_Validator::AUDIT_RESULT ), wp_json_encode( $report, JSON_PRETTY_PRINT ) );
		$this->assertSame( Check::audit_ids(), array_column( $report['checks'], 'id' ) );
		$this->assertSame( Check::summarise( $report['checks'] ), $report['summary'] );
		return $report;
	}

	/**
	 * The contract sample site.
	 */
	public function test_wordpress_site_report(): void {
		Fake_Site::wordpress( $this->http );

		$report = $this->audit( 'https://northwind-bakery.example/', Fake_Site::txt_lookup() );
		$checks = array_column( $report['checks'], 'status', 'id' );

		$this->assertSame(
			array(
				'input_url'  => 'https://northwind-bakery.example/',
				'final_url'  => 'https://www.northwind-bakery.example/',
				'host'       => 'www.northwind-bakery.example',
				'dns_domain' => 'northwind-bakery.example',
			),
			$report['target']
		);
		$this->assertSame( '1.0', $report['schema_version'] );
		$this->assertSame( '2026-12-17T21:04:12Z', $report['started_at'] );
		$this->assertSame( 15000, $report['budget_ms'] );
		$this->assertTrue( $report['is_wordpress'] );
		$this->assertCount( 3, $report['wordpress_signals'] );
		$this->assertSame(
			array(
				'target'       => 7,
				'target_limit' => 20,
				'dns'          => 2,
				'user_agent'   => 'WP-Zero-Audit/0.1',
			),
			$report['requests']
		);
		$this->assertSame( array( 'performance.pagespeed_mobile' ), $report['pending_checks'] );
		$this->assertSame(
			array(
				'https.available'                     => 'pass',
				'https.redirect'                      => 'pass',
				'https.mixed_content'                 => 'warn',
				'headers.hsts'                        => 'fail',
				'headers.content_type_options'        => 'pass',
				'headers.frame_options'               => 'pass',
				'headers.referrer_policy'             => 'warn',
				'headers.server_disclosure'           => 'fail',
				'wordpress.version_disclosure'        => 'warn',
				'wordpress.user_enumeration'          => 'fail',
				'wordpress.xmlrpc'                    => 'warn',
				'wordpress.jquery_version'            => 'pass',
				'email_dns.spf'                       => 'pass',
				'email_dns.dmarc'                     => 'fail',
				'performance.html_weight'             => 'pass',
				'performance.render_blocking_scripts' => 'warn',
				'performance.image_dimensions'        => 'warn',
			),
			$checks
		);
		// 7 requests without latency: 6 pauses of 250 ms.
		$this->assertSame( 1500, $report['duration_ms'] );
		$this->assertSame( '2026-12-17T21:04:13Z', $report['finished_at'] );
	}

	/**
	 * A non-WordPress site: the WordPress checks are skipped, no WordPress paths requested.
	 */
	public function test_static_site_report(): void {
		Fake_Site::static_site( $this->http );

		$report = $this->audit( 'static.example' );

		$this->assertFalse( $report['is_wordpress'] );
		$this->assertSame( array(), $report['wordpress_signals'] );
		$this->assertSame( array( 'http://static.example/', 'https://static.example/' ), $this->http->urls() );
		$this->assertSame( 4, $report['summary']['skipped'] );
	}

	/**
	 * Records found only on the last two labels: target.dns_domain is that fallback domain.
	 */
	public function test_dns_domain_is_fallback_when_records_are_only_there(): void {
		Fake_Site::static_site( $this->http, 'shop.static.example' );
		$records = array(
			'static.example'        => array( 'v=spf1 -all' ),
			'_dmarc.static.example' => array( 'v=DMARC1; p=reject' ),
		);

		$report = $this->audit( 'shop.static.example', static fn( string $name ): array => $records[ $name ] ?? array() );

		$this->assertSame( 'shop.static.example', $report['target']['host'] );
		$this->assertSame( 'static.example', $report['target']['dns_domain'] );
	}

	/**
	 * Unreachable target: still a report, final_url null, https.available fail, the rest skipped.
	 */
	public function test_unreachable_target(): void {
		$this->http->fail( 'http://down.example/', 'cURL error 7: Failed to connect' )
			->fail( 'https://down.example/', 'cURL error 7: Failed to connect' );

		$report = $this->audit( 'down.example' );

		$this->assertNull( $report['target']['final_url'] );
		$this->assertSame( 'down.example', $report['target']['host'] );
		$this->assertSame( 'fail', $report['checks'][0]['status'] );
		$this->assertSame( 16, $report['summary']['skipped'] );
		$this->assertSame( 0, $report['requests']['dns'] );
	}

	/**
	 * A host that does not resolve is unreachable, not an error.
	 */
	public function test_unresolvable_target(): void {
		$report = $this->audit( 'nx.example', null, array( 'nx.example' => array() ) );

		$this->assertNull( $report['target']['final_url'] );
		$this->assertSame( 0, $report['requests']['target'] );
		$this->assertSame( array(), $this->http->requests );
	}

	/**
	 * A slow site: the audit stays within 15 s and checks that did not fit are skipped (B9).
	 */
	public function test_slow_site_stays_in_budget(): void {
		Fake_Site::wordpress( $this->http );
		$this->http->with_latency( $this->clock, 3000 );

		$report = $this->audit( 'northwind-bakery.example', Fake_Site::txt_lookup() );

		$this->assertLessThanOrEqual( 15000, $report['duration_ms'] );
		$this->assertGreaterThan( 0, $report['summary']['skipped'] );
		foreach ( $this->http->requests as $request ) {
			$this->assertLessThanOrEqual( 5, $request['args']['timeout'] );
		}
	}
}
