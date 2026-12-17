<?php
/**
 * R1: https.available, https.redirect, https.mixed_content.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit\Checks;

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Check;
use WPZeroAudit\Http_Result;

defined( 'ABSPATH' ) || exit;

/**
 * HTTPS checks (C5). Read only the two homepage responses.
 */
final class Https_Checks {

	/**
	 * Https.redirect: only these statuses count as permanent; any other hop in the chain gives warn.
	 */
	public const PERMANENT_REDIRECTS = array( 301, 308 );

	/**
	 * Https.available: an HTTPS homepage answering with this status or higher gives warn.
	 */
	public const HOME_ERROR_STATUS = 400;

	/**
	 * Https.mixed_content: at most this many insecure resources are listed in evidence.
	 */
	private const MAX_LISTED = 10;

	/**
	 * Runs the checks.
	 *
	 * @param Audit_Context $context Context.
	 * @return array[]
	 */
	public static function run( Audit_Context $context ): array {
		return array(
			self::available( $context ),
			self::redirect( $context ),
			self::mixed_content( $context ),
		);
	}

	/**
	 * Https.available.
	 *
	 * @param Audit_Context $context Context.
	 */
	public static function available( Audit_Context $context ): array {
		$id    = 'https.available';
		$https = $context->https_home;
		$url   = $context->target->origin( 'https' );

		if ( ! $https ) {
			return Check::result( $id, Check::FAIL, __( 'The site was not requested over HTTPS.', 'wp-zero-audit' ), array(), array( $url ), self::enable_https() );
		}
		if ( ! $https->ok() ) {
			if ( in_array( $https->error_code(), Check::SKIP_ERRORS, true ) ) {
				return Check::skipped_for_error( $id, $https->error, array( $url ) );
			}
			return Check::result(
				$id,
				Check::FAIL,
				__( 'The site does not answer over HTTPS.', 'wp-zero-audit' ),
				array_merge( self::chain_items( $https ), array( array( __( 'Error', 'wp-zero-audit' ), $https->error->get_error_message() ) ) ),
				self::chain_sources( $https ),
				self::enable_https()
			);
		}

		$items = array_merge(
			array( array( __( 'Final URL', 'wp-zero-audit' ), $https->final_url ) ),
			self::chain_items( $https ),
			array( array( __( 'HTTP status', 'wp-zero-audit' ), (string) $https->status ) )
		);

		if ( ! $https->is_https() ) {
			return Check::result(
				$id,
				Check::FAIL,
				__( 'https:// redirects back to plain http://.', 'wp-zero-audit' ),
				$items,
				self::chain_sources( $https ),
				__( 'Remove the redirect from https:// to http:// and serve the whole site over HTTPS with a valid certificate.', 'wp-zero-audit' )
			);
		}
		if ( $https->status >= self::HOME_ERROR_STATUS ) {
			return Check::result(
				$id,
				Check::WARN,
				/* translators: %d: HTTP status code. */
				sprintf( __( 'HTTPS works, but the homepage answered with HTTP %d.', 'wp-zero-audit' ), $https->status ),
				$items,
				self::chain_sources( $https ),
				__( 'Check why the homepage returns an error status (server error, firewall or maintenance mode).', 'wp-zero-audit' )
			);
		}

		return Check::result(
			$id,
			Check::PASS,
			/* translators: %d: HTTP status code. */
			sprintf( __( 'The homepage answered %d over HTTPS with a valid certificate.', 'wp-zero-audit' ), $https->status ),
			$items,
			self::chain_sources( $https )
		);
	}

	/**
	 * Https.redirect.
	 *
	 * @param Audit_Context $context Context.
	 */
	public static function redirect( Audit_Context $context ): array {
		$id   = 'https.redirect';
		$http = $context->http_home;
		$url  = $context->target->origin( 'http' );

		if ( ! $http ) {
			return Check::skipped( $id, __( 'http:// was not requested.', 'wp-zero-audit' ), array( $url ) );
		}
		if ( ! $http->ok() && in_array( $http->error_code(), Check::SKIP_ERRORS, true ) ) {
			return Check::skipped_for_error( $id, $http->error, array( $url ) );
		}

		$items = array( array( __( 'Request', 'wp-zero-audit' ), 'GET ' . $url ) );
		$first = $http->redirects[0] ?? null;
		if ( $first ) {
			$items[] = array( __( 'Response', 'wp-zero-audit' ), Check::status_text( $first['status'] ) );
			$items[] = array( __( 'Location', 'wp-zero-audit' ), $first['location'] );
		} elseif ( null !== $http->status ) {
			$items[] = array( __( 'Response', 'wp-zero-audit' ), Check::status_text( $http->status ) );
		}

		if ( ! $http->ok() && ! str_starts_with( $http->final_url, 'https://' ) ) {
			$items[] = array( __( 'Error', 'wp-zero-audit' ), $http->error->get_error_message() );
			return Check::result(
				$id,
				Check::WARN,
				__( 'http:// does not answer, so visitors who type the address without https:// get an error.', 'wp-zero-audit' ),
				$items,
				array( $url ),
				__( 'Open port 80 and answer every http:// request with a 301 redirect to the same https:// URL.', 'wp-zero-audit' )
			);
		}

		if ( ! str_starts_with( $http->final_url, 'https://' ) ) {
			return Check::result(
				$id,
				Check::FAIL,
				__( 'http:// serves the site without redirecting to https://.', 'wp-zero-audit' ),
				$items,
				array( $url ),
				__( 'Redirect every http:// request to the same https:// URL with a 301 (web server, CDN or the WordPress Address setting).', 'wp-zero-audit' )
			);
		}

		if ( ( $first['location'] ?? '' ) !== $http->final_url ) {
			$items[] = array( __( 'Final URL', 'wp-zero-audit' ), $http->final_url );
		}
		$temporary = array_filter( $http->redirects, static fn( array $hop ): bool => ! in_array( $hop['status'], self::PERMANENT_REDIRECTS, true ) );
		if ( $temporary ) {
			return Check::result(
				$id,
				Check::WARN,
				__( 'http:// redirects to https:// with a temporary redirect.', 'wp-zero-audit' ),
				$items,
				array( $url ),
				__( 'Use a permanent 301 (or 308) redirect so browsers and search engines remember the HTTPS address.', 'wp-zero-audit' )
			);
		}

		return Check::result( $id, Check::PASS, __( 'http:// answers with a permanent redirect to https://.', 'wp-zero-audit' ), $items, array( $url ) );
	}

	/**
	 * Https.mixed_content.
	 *
	 * @param Audit_Context $context Context.
	 */
	public static function mixed_content( Audit_Context $context ): array {
		$id   = 'https.mixed_content';
		$home = $context->homepage();

		if ( ! $home || ! $home->is_https() ) {
			return Check::skipped( $id, __( 'The homepage is not served over HTTPS, so mixed content does not apply.', 'wp-zero-audit' ) );
		}

		$insecure = array();
		foreach ( $context->page()->resources() as $resource ) {
			if ( 0 === stripos( $resource[1], 'http://' ) ) {
				$insecure[] = $resource;
			}
		}

		if ( ! $insecure ) {
			return Check::result( $id, Check::PASS, __( 'No resource on the homepage is loaded over plain http://.', 'wp-zero-audit' ), array(), array( $home->final_url ) );
		}

		return Check::result(
			$id,
			Check::WARN,
			/* translators: %d: number of resources. */
			sprintf( _n( '%d resource on the HTTPS homepage is loaded over plain http://.', '%d resources on the HTTPS homepage are loaded over plain http://.', count( $insecure ), 'wp-zero-audit' ), count( $insecure ) ),
			array_slice( $insecure, 0, self::MAX_LISTED ),
			array( $home->final_url ),
			sprintf(
				/* translators: %s: http:// origin of the site. */
				__( 'Change these URLs to https:// (for content in the database, a search-replace of %s). Browsers block or flag mixed content and it weakens HTTPS.', 'wp-zero-audit' ),
				'http://' . $context->final_host()
			)
		);
	}

	/**
	 * Evidence item with the redirect chain, if any.
	 *
	 * @param Http_Result $result Result.
	 * @return array[]
	 */
	private static function chain_items( Http_Result $result ): array {
		if ( ! $result->redirects ) {
			return array();
		}
		// Each hop's Location (redacted by Http_Client if refused), so a refused last hop shows where it pointed.
		$chain = $result->redirects[0]['url'];
		foreach ( $result->redirects as $hop ) {
			$chain .= ' → ' . $hop['status'] . ' → ' . $hop['location'];
		}
		return array( array( __( 'Redirect chain', 'wp-zero-audit' ), $chain ) );
	}

	/**
	 * URLs that were read.
	 *
	 * @param Http_Result $result Result.
	 * @return string[]
	 */
	private static function chain_sources( Http_Result $result ): array {
		return array_merge( array_column( $result->redirects, 'url' ), array( $result->final_url ) );
	}

	/**
	 * Recommendation when HTTPS does not work.
	 */
	private static function enable_https(): string {
		return __( 'Install a valid TLS certificate (for example a free Let\'s Encrypt certificate from the host) and serve the site over HTTPS.', 'wp-zero-audit' );
	}
}
