<?php
/**
 * R2: security headers of the homepage.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit\Checks;

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Check;
use WPZeroAudit\Http_Result;

defined( 'ABSPATH' ) || exit;

/**
 * Header checks (C6). Read only the final homepage response.
 */
final class Header_Checks {

	/**
	 * Headers.hsts: max-age below this (180 days, in seconds) gives warn; no header on HTTPS gives fail.
	 */
	public const HSTS_MIN_MAX_AGE = 15552000;

	/**
	 * Headers.server_disclosure: X-Powered-By PHP below this minor version adds an end-of-life note
	 * (oldest PHP branch with security fixes, December 2026).
	 */
	public const PHP_MIN_SUPPORTED = '8.2';

	/**
	 * Runs the checks.
	 *
	 * @param Audit_Context $context Context.
	 * @return array[]
	 */
	public static function run( Audit_Context $context ): array {
		$home = $context->homepage();
		$ids  = array( 'headers.hsts', 'headers.content_type_options', 'headers.frame_options', 'headers.referrer_policy', 'headers.server_disclosure' );

		if ( ! $home ) {
			return array_map( static fn( string $id ): array => Check::skipped( $id, __( 'The homepage did not answer.', 'wp-zero-audit' ) ), $ids );
		}

		return array(
			self::hsts( $home ),
			self::content_type_options( $home ),
			self::frame_options( $home ),
			self::referrer_policy( $home ),
			self::server_disclosure( $home ),
		);
	}

	/**
	 * Headers.hsts.
	 *
	 * @param Http_Result $home Homepage.
	 */
	private static function hsts( Http_Result $home ): array {
		$id = 'headers.hsts';
		if ( ! $home->is_https() ) {
			return Check::skipped( $id, __( 'The homepage is not served over HTTPS, so HSTS does not apply.', 'wp-zero-audit' ), array( $home->final_url ) );
		}

		$value  = $home->header( 'strict-transport-security' );
		$items  = array( array( 'Strict-Transport-Security', $value ?? '(missing)' ) );
		$advice = __( 'Send \'Strict-Transport-Security: max-age=31536000; includeSubDomains\' from the web server or CDN once every subdomain works over HTTPS.', 'wp-zero-audit' );

		if ( null === $value ) {
			return Check::result( $id, Check::FAIL, __( 'The HTTPS homepage has no Strict-Transport-Security header.', 'wp-zero-audit' ), $items, array( $home->final_url ), $advice );
		}
		$max_age  = preg_match( '/max-age\s*=\s*"?(\d+)/i', $value, $m ) ? (int) $m[1] : 0;
		$min_days = intdiv( self::HSTS_MIN_MAX_AGE, DAY_IN_SECONDS );
		if ( $max_age < self::HSTS_MIN_MAX_AGE ) {
			return Check::result(
				$id,
				Check::WARN,
				/* translators: 1: max-age in seconds, 2: minimum in days. */
				sprintf( __( 'HSTS is set, but max-age is only %1$d seconds (less than %2$d days).', 'wp-zero-audit' ), $max_age, $min_days ),
				$items,
				array( $home->final_url ),
				$advice
			);
		}

		/* translators: %d: minimum in days. */
		return Check::result( $id, Check::PASS, sprintf( __( 'HSTS is set with a max-age of at least %d days.', 'wp-zero-audit' ), $min_days ), $items, array( $home->final_url ) );
	}

	/**
	 * Headers.content_type_options.
	 *
	 * @param Http_Result $home Homepage.
	 */
	private static function content_type_options( Http_Result $home ): array {
		$id    = 'headers.content_type_options';
		$value = $home->header( 'x-content-type-options' );
		$items = array( array( 'X-Content-Type-Options', $value ?? '(missing)' ) );

		if ( null !== $value && 'nosniff' === strtolower( trim( $value ) ) ) {
			return Check::result( $id, Check::PASS, __( 'Header is present with the expected value.', 'wp-zero-audit' ), $items, array( $home->final_url ) );
		}

		return Check::result(
			$id,
			Check::WARN,
			null === $value ? __( 'No X-Content-Type-Options header.', 'wp-zero-audit' ) : __( 'X-Content-Type-Options is not nosniff.', 'wp-zero-audit' ),
			$items,
			array( $home->final_url ),
			__( 'Send \'X-Content-Type-Options: nosniff\' so browsers do not guess content types.', 'wp-zero-audit' )
		);
	}

	/**
	 * Headers.frame_options.
	 *
	 * @param Http_Result $home Homepage.
	 */
	private static function frame_options( Http_Result $home ): array {
		$id    = 'headers.frame_options';
		$xfo   = $home->header( 'x-frame-options' );
		$csp   = $home->header( 'content-security-policy' );
		$items = array(
			array( 'X-Frame-Options', $xfo ?? '(missing)' ),
			array( 'Content-Security-Policy', $csp ?? '(missing)' ),
		);

		if ( null !== $csp && preg_match( '/(^|;)\s*frame-ancestors\s/i', $csp ) ) {
			return Check::result( $id, Check::PASS, __( 'CSP frame-ancestors restricts who may frame the site.', 'wp-zero-audit' ), $items, array( $home->final_url ) );
		}
		if ( null !== $xfo && in_array( strtoupper( trim( $xfo ) ), array( 'DENY', 'SAMEORIGIN' ), true ) ) {
			return Check::result( $id, Check::PASS, __( 'X-Frame-Options restricts framing; no CSP frame-ancestors.', 'wp-zero-audit' ), $items, array( $home->final_url ) );
		}

		return Check::result(
			$id,
			Check::WARN,
			null === $xfo
				? __( 'Neither X-Frame-Options nor CSP frame-ancestors is set, so other sites can frame this one.', 'wp-zero-audit' )
				: __( 'X-Frame-Options has a value that modern browsers ignore.', 'wp-zero-audit' ),
			$items,
			array( $home->final_url ),
			__( 'Send \'X-Frame-Options: SAMEORIGIN\' or a Content-Security-Policy with frame-ancestors \'self\'.', 'wp-zero-audit' )
		);
	}

	/**
	 * Headers.referrer_policy.
	 *
	 * @param Http_Result $home Homepage.
	 */
	private static function referrer_policy( Http_Result $home ): array {
		$id     = 'headers.referrer_policy';
		$value  = $home->header( 'referrer-policy' );
		$items  = array( array( 'Referrer-Policy', $value ?? '(missing)' ) );
		$advice = __( 'Send \'Referrer-Policy: strict-origin-when-cross-origin\' so full URLs are not leaked to other sites.', 'wp-zero-audit' );

		if ( null === $value ) {
			return Check::result( $id, Check::WARN, __( 'No Referrer-Policy header; browsers fall back to their default policy.', 'wp-zero-audit' ), $items, array( $home->final_url ), $advice );
		}
		$policies = array_map( 'trim', explode( ',', strtolower( $value ) ) );
		$last     = (string) end( $policies );
		if ( in_array( $last, array( 'unsafe-url', 'no-referrer-when-downgrade' ), true ) ) {
			return Check::result( $id, Check::WARN, __( 'Referrer-Policy sends the full URL to other sites.', 'wp-zero-audit' ), $items, array( $home->final_url ), $advice );
		}

		return Check::result( $id, Check::PASS, __( 'Referrer-Policy is set.', 'wp-zero-audit' ), $items, array( $home->final_url ) );
	}

	/**
	 * Headers.server_disclosure.
	 *
	 * @param Http_Result $home Homepage.
	 */
	private static function server_disclosure( Http_Result $home ): array {
		$id      = 'headers.server_disclosure';
		$items   = array();
		$version = false;
		foreach ( array(
			'server'           => 'Server',
			'x-powered-by'     => 'X-Powered-By',
			'x-aspnet-version' => 'X-AspNet-Version',
		) as $name => $label ) {
			$value = $home->header( $name );
			if ( null === $value || '' === trim( $value ) ) {
				continue;
			}
			if ( 'server' === $name && ! preg_match( '/\d+\.\d+/', $value ) ) {
				continue;
			}
			$items[] = array( $label, $value );
			$version = $version || (bool) preg_match( '/\d+\.\d+/', $value );
		}

		if ( ! $items ) {
			return Check::result( $id, Check::PASS, __( 'Response headers do not reveal software versions.', 'wp-zero-audit' ), array(), array( $home->final_url ) );
		}

		$advice = __( 'Set \'ServerTokens Prod\' in Apache (or \'server_tokens off\' in nginx) and \'expose_php = Off\' in php.ini.', 'wp-zero-audit' );
		$php    = $home->header( 'x-powered-by' ) ?? '';
		if ( preg_match( '/PHP\/(\d+\.\d+)/i', $php, $m ) && version_compare( $m[1], self::PHP_MIN_SUPPORTED, '<' ) ) {
			/* translators: %s: PHP version such as 7.4. */
			$advice .= ' ' . sprintf( __( 'PHP %s is end-of-life: plan an upgrade to a supported PHP version.', 'wp-zero-audit' ), $m[1] );
		}

		if ( ! $version ) {
			return Check::result( $id, Check::WARN, __( 'Response headers reveal the server software, but not its version.', 'wp-zero-audit' ), $items, array( $home->final_url ), $advice );
		}

		return Check::result( $id, Check::FAIL, __( 'Response headers reveal software versions.', 'wp-zero-audit' ), $items, array( $home->final_url ), $advice );
	}
}
