<?php
/**
 * C2: Public_Ip_Guard (boundary B8).
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Public_Ip_Guard;

/**
 * Public_Ip_Guard::check_host() and ::is_public_ip().
 */
class Test_Public_Ip_Guard extends WP_UnitTestCase {

	/**
	 * Non-public addresses.
	 *
	 * @return array<string, array{string}>
	 */
	public function non_public_ips(): array {
		return array(
			'this network'        => array( '0.0.0.0' ),
			'private 10/8'        => array( '10.1.2.3' ),
			'cgnat 100.64/10'     => array( '100.64.0.1' ),
			'loopback'            => array( '127.0.0.1' ),
			'loopback other'      => array( '127.10.0.5' ),
			'metadata link-local' => array( '169.254.169.254' ),
			'private 172.16/12'   => array( '172.31.255.255' ),
			'ietf 192.0.0/24'     => array( '192.0.0.8' ),
			'test-net-1'          => array( '192.0.2.10' ),
			'private 192.168/16'  => array( '192.168.1.1' ),
			'benchmark 198.18/15' => array( '198.19.0.1' ),
			'test-net-2'          => array( '198.51.100.7' ),
			'test-net-3'          => array( '203.0.113.9' ),
			'multicast'           => array( '224.0.0.251' ),
			'reserved 240/4'      => array( '240.0.0.1' ),
			'broadcast'           => array( '255.255.255.255' ),
			'v6 unspecified'      => array( '::' ),
			'v6 loopback'         => array( '::1' ),
			'v4-mapped loopback'  => array( '::ffff:127.0.0.1' ),
			'v4-mapped private'   => array( '::ffff:10.0.0.1' ),
			'nat64 to metadata'   => array( '64:ff9b::a9fe:a9fe' ),
			'v6 documentation'    => array( '2001:db8::1' ),
			'v6 unique local'     => array( 'fd00::1' ),
			'v6 link-local'       => array( 'fe80::1' ),
			'v6 multicast'        => array( 'ff02::1' ),
			'not an ip'           => array( 'example.com' ),
		);
	}

	/**
	 * Non-public addresses are rejected.
	 *
	 * @dataProvider non_public_ips
	 *
	 * @param string $ip Address.
	 */
	public function test_non_public_ip_is_rejected( string $ip ): void {
		$this->assertFalse( Public_Ip_Guard::is_public_ip( $ip ) );
	}

	/**
	 * Public addresses are accepted.
	 */
	public function test_public_ips_are_accepted(): void {
		foreach ( array( '93.184.216.34', '8.8.8.8', '1.1.1.1', '2606:2800:220:1:248:1893:25c8:1946', '2a00:1450:4001:82a::200e' ) as $ip ) {
			$this->assertTrue( Public_Ip_Guard::is_public_ip( $ip ), $ip );
		}
	}

	/**
	 * A host that resolves only to public IPs passes; the resolver is injected.
	 */
	public function test_host_with_public_ips_passes(): void {
		$asked = array();
		$guard = new Public_Ip_Guard(
			static function ( string $host ) use ( &$asked ): array {
				$asked[] = $host;
				return array( '93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946' );
			}
		);

		$this->assertTrue( $guard->check_host( 'example.com' ) );
		$this->assertSame( array( 'example.com' ), $asked );
	}

	/**
	 * One private address among public ones is enough to reject (DNS rebinding with several records).
	 */
	public function test_host_with_any_private_ip_is_rejected(): void {
		$guard  = new Public_Ip_Guard( static fn(): array => array( '93.184.216.34', '10.0.0.5' ) );
		$result = $guard->check_host( 'mixed.example' );

		$this->assertWPError( $result );
		$this->assertSame( 'wpzero_target_not_public', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Localhost names are rejected without asking the resolver.
	 */
	public function test_localhost_names_are_rejected_without_lookup(): void {
		$guard = new Public_Ip_Guard(
			function (): array {
				$this->fail( 'Resolver must not be called for localhost names.' );
			}
		);

		foreach ( array( 'localhost', 'app.localhost', 'LOCALHOST' ) as $host ) {
			$result = $guard->check_host( $host );
			$this->assertWPError( $result, $host );
			$this->assertSame( 'wpzero_target_not_public', $result->get_error_code() );
		}
	}

	/**
	 * IP literals are checked directly without a lookup.
	 */
	public function test_ip_literal_is_checked_without_lookup(): void {
		$guard = new Public_Ip_Guard(
			function (): array {
				$this->fail( 'Resolver must not be called for IP literals.' );
			}
		);

		$this->assertTrue( $guard->check_host( '93.184.216.34' ) );
		$this->assertTrue( $guard->check_host( '[2606:2800:220:1:248:1893:25c8:1946]' ) );
		$this->assertSame( 'wpzero_target_not_public', $guard->check_host( '127.0.0.1' )->get_error_code() );
		$this->assertSame( 'wpzero_target_not_public', $guard->check_host( '[::1]' )->get_error_code() );
	}

	/**
	 * A host that does not resolve gives a separate error: the site is unreachable, not forbidden (ADR 0002).
	 */
	public function test_unresolvable_host(): void {
		$guard  = new Public_Ip_Guard( static fn(): array => array() );
		$result = $guard->check_host( 'nx.example' );

		$this->assertWPError( $result );
		$this->assertSame( 'wpzero_target_unresolved', $result->get_error_code() );
	}

	/**
	 * Garbage from the resolver is not trusted.
	 */
	public function test_invalid_resolver_output_is_rejected(): void {
		$guard = new Public_Ip_Guard( static fn(): array => array( 'not-an-ip' ) );

		$this->assertSame( 'wpzero_target_not_public', $guard->check_host( 'odd.example' )->get_error_code() );
	}
}
