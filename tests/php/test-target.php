<?php
/**
 * C1: Target URL normalisation and validation.
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Target;

/**
 * Target::from_input().
 */
class Test_Target extends WP_UnitTestCase {

	/**
	 * Valid inputs and their normalised form.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public function valid_inputs(): array {
		return array(
			'missing scheme gets https' => array( 'example.com', 'https://example.com/', 'example.com', 'example.com' ),
			'www is dropped for dns'    => array( 'https://www.Example.COM', 'https://www.example.com/', 'www.example.com', 'example.com' ),
			'http kept'                 => array( 'http://example.com/', 'http://example.com/', 'example.com', 'example.com' ),
			'path and query dropped'    => array( 'https://example.com/blog/?p=1#x', 'https://example.com/', 'example.com', 'example.com' ),
			'default https port'        => array( 'https://example.com:443/', 'https://example.com/', 'example.com', 'example.com' ),
			'default http port'         => array( 'http://example.com:80', 'http://example.com/', 'example.com', 'example.com' ),
			'subdomain kept'            => array( 'shop.example.co.uk', 'https://shop.example.co.uk/', 'shop.example.co.uk', 'shop.example.co.uk' ),
			'whitespace trimmed'        => array( "  example.com\n", 'https://example.com/', 'example.com', 'example.com' ),
			'trailing dot dropped'      => array( 'example.com.', 'https://example.com/', 'example.com', 'example.com' ),
			'ipv4 literal'              => array( 'http://93.184.216.34/', 'http://93.184.216.34/', '93.184.216.34', '93.184.216.34' ),
		);
	}

	/**
	 * Valid URLs are normalised to the homepage of the origin.
	 *
	 * @dataProvider valid_inputs
	 *
	 * @param string $input      User input.
	 * @param string $url        Expected input_url.
	 * @param string $host       Expected host.
	 * @param string $dns_domain Expected dns_domain.
	 */
	public function test_valid_input_is_normalised( string $input, string $url, string $host, string $dns_domain ): void {
		$target = Target::from_input( $input );

		$this->assertInstanceOf( Target::class, $target );
		$this->assertSame( $url, $target->input_url );
		$this->assertSame( $host, $target->host );
		$this->assertSame( $dns_domain, $target->dns_domain );
	}

	/**
	 * The fallback domain is the last two labels, or null when it equals dns_domain.
	 */
	public function test_fallback_domain_is_last_two_labels(): void {
		$this->assertSame( 'example.com', Target::from_input( 'shop.example.com' )->fallback_domain() );
		// No Public Suffix List in the prototype (intent, decision 6): the last two labels, even for co.uk.
		$this->assertSame( 'co.uk', Target::from_input( 'shop.example.co.uk' )->fallback_domain() );
		$this->assertNull( Target::from_input( 'www.example.com' )->fallback_domain() );
		$this->assertNull( Target::from_input( '93.184.216.34' )->fallback_domain() );
	}

	/**
	 * IP literals are recognised.
	 */
	public function test_ip_literal_flag(): void {
		$this->assertTrue( Target::from_input( '93.184.216.34' )->is_ip() );
		$this->assertTrue( Target::from_input( 'https://[2606:2800:220:1::248]/' )->is_ip() );
		$this->assertFalse( Target::from_input( 'example.com' )->is_ip() );
	}

	/**
	 * Origin URL for another scheme.
	 */
	public function test_origin_for_scheme(): void {
		$target = Target::from_input( 'https://example.com/' );
		$this->assertSame( 'http://example.com/', $target->origin( 'http' ) );
		$this->assertSame( 'https://example.com/', $target->origin( 'https' ) );
	}

	/**
	 * Invalid inputs.
	 *
	 * @return array<string, array{string}>
	 */
	public function invalid_inputs(): array {
		return array(
			'empty'             => array( '' ),
			'userinfo'          => array( 'https://admin:secret@example.com/' ),
			'user only'         => array( 'https://admin@example.com/' ),
			'custom port'       => array( 'https://example.com:8443/' ),
			'http on 443'       => array( 'http://example.com:443/' ),
			'ftp'               => array( 'ftp://example.com/' ),
			'javascript'        => array( 'javascript:alert(1)' ),
			'file'              => array( 'file:///etc/passwd' ),
			'no host'           => array( 'https:///path' ),
			'bad characters'    => array( 'https://exa mple.com/' ),
			'underscore host'   => array( 'https://ex_ample.com/' ),
			'too long'          => array( 'https://' . str_repeat( 'a', 2050 ) . '.com/' ),
			'protocol relative' => array( '//example.com/' ),
		);
	}

	/**
	 * Invalid URLs give wpzero_invalid_url with HTTP 400.
	 *
	 * @dataProvider invalid_inputs
	 *
	 * @param string $input User input.
	 */
	public function test_invalid_input_is_rejected( string $input ): void {
		$result = Target::from_input( $input );

		$this->assertWPError( $result );
		$this->assertSame( 'wpzero_invalid_url', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}
}
