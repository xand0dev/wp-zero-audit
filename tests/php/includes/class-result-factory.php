<?php
/**
 * Test helper: builds Http_Result objects and reads fixtures.
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Http_Result;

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
	 * @param string|null $final     Final URL (defaults to $url).
	 */
	public static function response( string $url, int $status = 200, array $headers = array(), string $body = '', array $redirects = array(), ?string $final = null ): Http_Result {
		return new Http_Result( $url, $final ?? $url, $status, $headers, $body, $redirects );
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
	 * Fixture contents from tests/php/fixtures/.
	 *
	 * @param string $name File name.
	 */
	public static function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local fixture.
	}
}
