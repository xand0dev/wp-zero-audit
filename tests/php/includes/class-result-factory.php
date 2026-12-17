<?php
/**
 * Test helper: builds Http_Result objects and reads fixtures.
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Http_Result;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- test helper, never loaded by the plugin.

/**
 * Factory for responses that checks read.
 */
class Result_Factory {

	/**
	 * A received response.
	 *
	 * @param string      $url       Requested URL.
	 * @param int         $status    Status.
	 * @param array       $headers   Headers (lower-case names).
	 * @param string      $body      Body.
	 * @param array       $redirects Redirect hops.
	 * @param string|null $final_url Final URL (defaults to $url).
	 */
	public static function response( string $url, int $status = 200, array $headers = array(), string $body = '', array $redirects = array(), ?string $final_url = null ): Http_Result {
		return new Http_Result( $url, $final_url ?? $url, $status, $headers, $body, $redirects );
	}

	/**
	 * A failed request.
	 *
	 * @param string $url     URL.
	 * @param string $code    Error code.
	 * @param string $message Message.
	 */
	public static function error( string $url, string $code = 'http_request_failed', string $message = 'cURL error 35: SSL connect error' ): Http_Result {
		return new Http_Result( $url, $url, null, array(), '', array(), new WP_Error( $code, $message ) );
	}

	/**
	 * One redirect hop.
	 *
	 * @param string $url      From.
	 * @param int    $status   Status.
	 * @param string $location To.
	 */
	public static function hop( string $url, int $status, string $location ): array {
		return array(
			'url'      => $url,
			'status'   => $status,
			'location' => $location,
		);
	}

	/**
	 * Http_Client with a fake clock; every host resolves to a public IP unless listed in $dns.
	 *
	 * @param Fake_Clock              $clock Clock.
	 * @param array<string, string[]> $dns   Host => IPs.
	 */
	public static function client( Fake_Clock $clock, array $dns = array() ): WPZeroAudit\Http_Client {
		return new WPZeroAudit\Http_Client(
			self::guard( $dns ),
			$clock,
			new WPZeroAudit\Budget( $clock, 15000 )
		);
	}

	/**
	 * Guard with a fake resolver.
	 *
	 * @param array<string, string[]> $dns Host => IPs; others resolve to 93.184.216.34.
	 */
	public static function guard( array $dns = array() ): WPZeroAudit\Public_Ip_Guard {
		return new WPZeroAudit\Public_Ip_Guard( static fn( string $host ): array => $dns[ $host ] ?? array( '93.184.216.34' ) );
	}

	/**
	 * Fixture contents from tests/php/fixtures/.
	 *
	 * @param string $name File name.
	 */
	public static function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
	}
}
