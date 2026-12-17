<?php
/**
 * R3: WordPress checks version_disclosure, user_enumeration, xmlrpc and jquery_version.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit\Checks;

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Check;
use WPZeroAudit\Http_Result;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText -- lower-case "wordpress" is part of the contract check ids and of wordpress.org.

/**
 * WordPress checks (C7). Run only when the target was detected as WordPress; extra GETs go to
 * whitelisted paths through the shared Http_Client.
 */
final class WordPress_Checks {

	/**
	 * Ids in report order.
	 */
	public const IDS = array( 'wordpress.version_disclosure', 'wordpress.user_enumeration', 'wordpress.xmlrpc', 'wordpress.jquery_version' );

	/**
	 * Text of WordPress' xmlrpc.php answer to GET.
	 */
	private const XMLRPC_TEXT = 'XML-RPC server accepts POST requests only.';

	/**
	 * The xmlrpc check: these statuses (without the XML-RPC text) count as "blocked".
	 */
	public const XMLRPC_BLOCKED_STATUSES = array( 401, 403, 404, 410 );

	/**
	 * The xmlrpc and user_enumeration checks: besides any 5xx, these statuses give skipped (timeout, rate limit).
	 */
	public const INCONCLUSIVE_STATUSES = array( 408, 429 );

	/**
	 * The jquery_version check: below this version gives fail with severity high.
	 */
	public const JQUERY_FAIL_BELOW = '3.0.0';

	/**
	 * The jquery_version check: below this version gives warn (CVE-2020-11022, CVE-2020-11023).
	 */
	public const JQUERY_WARN_BELOW = '3.5.0';

	/**
	 * Runs the checks.
	 *
	 * @param Audit_Context $context      Context.
	 * @param bool          $is_wordpress Detection result.
	 * @return array[]
	 */
	public static function run( Audit_Context $context, bool $is_wordpress ): array {
		if ( ! $is_wordpress || ! $context->homepage() ) {
			return array_map(
				static fn( string $id ): array => Check::skipped( $id, __( 'The site was not detected as WordPress, so WordPress checks do not apply.', 'wp-zero-audit' ) ),
				self::IDS
			);
		}

		return array(
			self::version_disclosure( $context ),
			self::user_enumeration( $context ),
			self::xmlrpc( $context ),
			self::jquery_version( $context ),
		);
	}

	/**
	 * Masks a user slug: first and last character, or *** for 1-2 characters (intent, decision 7).
	 *
	 * @param string $slug Slug.
	 */
	public static function mask_slug( string $slug ): string {
		if ( mb_strlen( $slug ) <= 2 ) {
			return '***';
		}
		return mb_substr( $slug, 0, 1 ) . '***' . mb_substr( $slug, -1 );
	}

	/**
	 * Check version_disclosure: generator tag, /feed/ generator, public readme.html.
	 *
	 * @param Audit_Context $context Context.
	 */
	private static function version_disclosure( Audit_Context $context ): array {
		$id      = 'wordpress.version_disclosure';
		$home    = $context->homepage();
		$items   = array();
		$sources = array();
		$version = null;
		$failed  = 0;

		foreach ( $context->page()->generators() as $generator ) {
			if ( preg_match( '/^WordPress\s+(\d+(?:\.\d+)+)/i', $generator, $m ) ) {
				$items[]   = array( '<meta name="generator">', $generator );
				$sources[] = $home->final_url;
				$version   = $m[1];
				break;
			}
		}

		// Redirect notes are evidence for the reader, not places where the version is visible.
		$notes = array();

		$feed = self::fetch( $context, 'feed/' );
		if ( ! $feed->ok() ) {
			++$failed;
		} elseif ( self::redirected_away( $feed ) && ! self::is_feed( $feed ) ) {
			/* translators: %s: "301 Moved Permanently → https://example.com/". */
			$notes[] = array( '/feed/', sprintf( __( '%s (not a feed)', 'wp-zero-audit' ), self::redirect_text( $feed ) ) );
		} elseif ( 200 === $feed->status && preg_match( '#<generator>\s*([^<]*wordpress\.org[^<]*)</generator>#i', $feed->body, $m ) ) {
			$items[]   = array( '/feed/ <generator>', trim( $m[1] ) );
			$sources[] = $feed->final_url;
			if ( null === $version && preg_match( '/[?&]v=(\d+(?:\.\d+)+)/', $m[1], $v ) ) {
				$version = $v[1];
			}
		}

		$readme = self::fetch( $context, 'readme.html' );
		if ( ! $readme->ok() ) {
			++$failed;
		} elseif ( self::redirected_away( $readme ) ) {
			/* translators: %s: "302 Found → https://example.com/". */
			$notes[] = array( '/readme.html', sprintf( __( '%s (file is not served)', 'wp-zero-audit' ), self::redirect_text( $readme ) ) );
		} elseif ( 200 === $readme->status && false !== stripos( $readme->body, 'WordPress' ) ) {
			$items[]   = array( '/readme.html', __( '200 OK (file is public)', 'wp-zero-audit' ) );
			$sources[] = $readme->final_url;
		}

		if ( ! $items ) {
			if ( 2 === $failed ) {
				return Check::skipped_for_error( $id, $feed->error, array( $feed->url, $readme->url ) );
			}
			return Check::result(
				$id,
				Check::PASS,
				__( 'No WordPress version was found in the generator tag, /feed/ or /readme.html.', 'wp-zero-audit' ),
				$notes,
				array( $home->final_url, $feed->url, $feed->final_url, $readme->url, $readme->final_url )
			);
		}

		$count   = count( $items );
		$summary = null === $version
			/* translators: %d: number of places. */
			? sprintf( _n( 'WordPress version information is visible in %d public place.', 'WordPress version information is visible in %d public places.', $count, 'wp-zero-audit' ), $count )
			/* translators: 1: WordPress version, 2: number of places. */
			: sprintf( _n( 'WordPress %1$s is visible in %2$d public place.', 'WordPress %1$s is visible in %2$d public places.', $count, 'wp-zero-audit' ), $version, $count );

		return Check::result(
			$id,
			Check::WARN,
			$summary,
			array_merge( $items, $notes ),
			$sources,
			__( 'Keep WordPress core on the latest release, delete readme.html, and remove the generator tag (remove_action(\'wp_head\', \'wp_generator\') and the \'the_generator\' filter).', 'wp-zero-audit' )
		);
	}

	/**
	 * Check user_enumeration: /wp-json/wp/v2/users. Only a count and masked slugs leave this method.
	 *
	 * @param Audit_Context $context Context.
	 */
	private static function user_enumeration( Audit_Context $context ): array {
		$id     = 'wordpress.user_enumeration';
		$result = self::fetch( $context, 'wp-json/wp/v2/users' );
		if ( ! $result->ok() ) {
			return Check::skipped_for_error( $id, $result->error, array( $result->url ) );
		}

		$masked = array();
		$data   = 200 === $result->status ? json_decode( $result->body, true ) : null;
		if ( is_array( $data ) && array_is_list( $data ) ) {
			foreach ( $data as $user ) {
				if ( is_array( $user ) && isset( $user['slug'] ) && is_string( $user['slug'] ) ) {
					$masked[] = self::mask_slug( $user['slug'] );
				}
			}
		}
		unset( $data );

		if ( ! $masked && ! self::redirected_away( $result ) && self::inconclusive( $result ) ) {
			return self::skipped_for_status( $id, '/wp-json/wp/v2/users', $result );
		}

		if ( ! $masked ) {
			return Check::result(
				$id,
				Check::PASS,
				self::redirected_away( $result )
					? __( '/wp-json/wp/v2/users redirects to another page and does not list users to anonymous visitors.', 'wp-zero-audit' )
					: __( '/wp-json/wp/v2/users does not list users to anonymous visitors.', 'wp-zero-audit' ),
				self::response_items( $result ),
				self::response_sources( $result )
			);
		}

		$total = $result->header( 'x-wp-total' );
		$count = ( null !== $total && ctype_digit( trim( $total ) ) ) ? (int) $total : count( $masked );

		return Check::result(
			$id,
			Check::FAIL,
			/* translators: %d: number of users. */
			sprintf( _n( '/wp-json/wp/v2/users lists %d user to anonymous visitors. Slugs are masked in this report.', '/wp-json/wp/v2/users lists %d users to anonymous visitors. Slugs are masked in this report.', $count, 'wp-zero-audit' ), $count ),
			array_merge(
				array(
					array( __( 'Users exposed', 'wp-zero-audit' ), (string) $count ),
					array( __( 'Slugs (masked)', 'wp-zero-audit' ), implode( ', ', array_slice( $masked, 0, 20 ) ) ),
				),
				$result->redirects ? self::response_items( $result ) : array()
			),
			self::response_sources( $result ),
			__( 'Restrict the users endpoint to logged-in users (rest_endpoints filter or a security plugin) and make sure author archives do not reveal login names. Use strong passwords and 2FA for all admins.', 'wp-zero-audit' )
		);
	}

	/**
	 * Check xmlrpc: GET only (intent, decision 2).
	 *
	 * @param Audit_Context $context Context.
	 */
	private static function xmlrpc( Audit_Context $context ): array {
		$id     = 'wordpress.xmlrpc';
		$result = self::fetch( $context, 'xmlrpc.php' );
		if ( ! $result->ok() ) {
			return Check::skipped_for_error( $id, $result->error, array( $result->url ) );
		}

		$items   = self::response_items( $result );
		$sources = self::response_sources( $result );

		if ( false !== stripos( $result->body, self::XMLRPC_TEXT ) ) {
			$items[] = array( __( 'Body', 'wp-zero-audit' ), self::XMLRPC_TEXT );
			return Check::result(
				$id,
				Check::WARN,
				__( '/xmlrpc.php is reachable and accepts POST requests (checked with GET only).', 'wp-zero-audit' ),
				$items,
				$sources,
				__( 'If Jetpack or the mobile app are not used, block /xmlrpc.php at the web server or with the \'xmlrpc_enabled\' filter. It is a common target for password brute force.', 'wp-zero-audit' )
			);
		}

		if ( ! self::redirected_away( $result ) && self::inconclusive( $result ) ) {
			return self::skipped_for_status( $id, '/xmlrpc.php', $result );
		}

		if ( self::redirected_away( $result ) ) {
			$summary = sprintf(
				/* translators: %s: redirect target URL. */
				__( '/xmlrpc.php redirects to %s, so it does not answer as an XML-RPC server.', 'wp-zero-audit' ),
				self::redirect_target( $result )
			);
		} elseif ( in_array( $result->status, self::XMLRPC_BLOCKED_STATUSES, true ) ) {
			/* translators: %d: HTTP status code. */
			$summary = sprintf( __( '/xmlrpc.php is blocked (HTTP %d).', 'wp-zero-audit' ), $result->status );
		} else {
			$summary = __( '/xmlrpc.php does not answer as an XML-RPC server.', 'wp-zero-audit' );
		}

		return Check::result( $id, Check::PASS, $summary, $items, $sources );
	}

	/**
	 * Check jquery_version: version from the script URL (ver= or file name).
	 *
	 * @param Audit_Context $context Context.
	 */
	private static function jquery_version( Audit_Context $context ): array {
		$id     = 'wordpress.jquery_version';
		$source = $context->homepage()->final_url;
		$script = null;
		foreach ( $context->page()->script_sources() as $src ) {
			if ( preg_match( '#/jquery(?:-\d+(?:\.\d+)*)?(?:\.min)?\.js(?:[?\#]|$)#i', $src ) ) {
				$script = $src;
				break;
			}
		}

		if ( null === $script ) {
			return Check::result( $id, Check::PASS, __( 'jQuery is not loaded on the homepage.', 'wp-zero-audit' ), array(), array( $source ) );
		}

		$items = array( array( __( 'Script', 'wp-zero-audit' ), $script ) );
		if ( ! preg_match( '#[?&]ver=(\d+(?:\.\d+)+)#i', $script, $m ) && ! preg_match( '#/jquery-(\d+(?:\.\d+)+)(?:\.min)?\.js#i', $script, $m ) ) {
			return Check::result( $id, Check::SKIPPED, __( 'jQuery is loaded, but its URL has no version number.', 'wp-zero-audit' ), $items, array( $source ) );
		}

		$version = $m[1];
		$advice  = __( 'Update WordPress core and replace plugins or themes that load their own old jQuery. jQuery before 3.5 has known XSS issues (CVE-2020-11022, CVE-2020-11023).', 'wp-zero-audit' );

		if ( version_compare( $version, self::JQUERY_FAIL_BELOW, '<' ) ) {
			/* translators: %s: jQuery version. */
			return Check::result( $id, Check::FAIL, sprintf( __( 'jQuery %s is loaded; this branch is no longer maintained and has known vulnerabilities.', 'wp-zero-audit' ), $version ), $items, array( $source ), $advice, 'high' );
		}
		if ( version_compare( $version, self::JQUERY_WARN_BELOW, '<' ) ) {
			/* translators: %s: jQuery version. */
			return Check::result( $id, Check::WARN, sprintf( __( 'jQuery %s is older than 3.5 and has known XSS issues.', 'wp-zero-audit' ), $version ), $items, array( $source ), $advice );
		}

		$bundled = false !== stripos( $script, '/wp-includes/' );
		$summary = $bundled
			/* translators: %s: jQuery version. */
			? sprintf( __( 'The bundled jQuery %s is loaded.', 'wp-zero-audit' ), $version )
			/* translators: %s: jQuery version. */
			: sprintf( __( 'jQuery %s is loaded.', 'wp-zero-audit' ), $version );

		return Check::result( $id, Check::PASS, $summary, $items, array( $source ) );
	}

	/**
	 * Whether redirects led away from the requested path (for example to the homepage). The answer then
	 * belongs to another page and does not show that the whitelisted file or endpoint is served.
	 *
	 * @param Http_Result $result Result.
	 */
	private static function redirected_away( Http_Result $result ): bool {
		if ( ! $result->redirects ) {
			return false;
		}
		// The last Location: where a followed chain ended, or where an unfollowed redirect pointed (ADR 0001).
		$target = wp_parse_url( self::redirect_target( $result ) );
		return ! is_array( $target ) || isset( $target['query'] )
			|| ( $target['path'] ?? '/' ) !== wp_parse_url( $result->url, PHP_URL_PATH );
	}

	/**
	 * Location of the last redirect hop (redacted by Http_Client if it was refused).
	 *
	 * @param Http_Result $result Result with at least one redirect.
	 */
	private static function redirect_target( Http_Result $result ): string {
		return (string) $result->redirects[ array_key_last( $result->redirects ) ]['location'];
	}

	/**
	 * Whether the status says nothing about the endpoint: a server error (5xx), a timeout (408) or a
	 * rate limit (429). Such answers give skipped, not pass.
	 *
	 * @param Http_Result $result Result with a response.
	 */
	private static function inconclusive( Http_Result $result ): bool {
		return $result->status >= 500 || in_array( $result->status, self::INCONCLUSIVE_STATUSES, true );
	}

	/**
	 * Skipped check for an inconclusive status, with the response in evidence and no recommendation.
	 *
	 * @param string      $id     Check id.
	 * @param string      $path   Path for the summary.
	 * @param Http_Result $result Result.
	 */
	private static function skipped_for_status( string $id, string $path, Http_Result $result ): array {
		return Check::result(
			$id,
			Check::SKIPPED,
			sprintf(
				/* translators: 1: path, 2: HTTP status code. */
				__( 'Could not be checked: %1$s answered HTTP %2$d (server error or temporary refusal), so the answer says nothing about the endpoint. Run the audit again later.', 'wp-zero-audit' ),
				$path,
				$result->status
			),
			self::response_items( $result ),
			self::response_sources( $result )
		);
	}

	/**
	 * Whether the answer is an RSS/Atom feed by Content-Type.
	 *
	 * @param Http_Result $result Result.
	 */
	private static function is_feed( Http_Result $result ): bool {
		// An unfollowed 3xx is never a feed, whatever its Content-Type.
		return 200 === $result->status && (bool) preg_match( '#(rss|atom|xml)#i', (string) $result->header( 'content-type' ) );
	}

	/**
	 * "302 Found → https://example.com/": status of the first redirect and where the chain ended.
	 *
	 * @param Http_Result $result Result with at least one redirect.
	 */
	private static function redirect_text( Http_Result $result ): string {
		return Check::status_text( (int) $result->redirects[0]['status'] ) . ' → ' . self::redirect_target( $result );
	}

	/**
	 * "Response" items: every redirect hop with its Location, then the final status unless the chain
	 * left the requested path (the status of another page would be misleading).
	 *
	 * @param Http_Result $result Result with a response.
	 * @return array[]
	 */
	private static function response_items( Http_Result $result ): array {
		$items = array();
		foreach ( $result->redirects as $i => $hop ) {
			$items[] = array(
				0 === $i ? __( 'Response', 'wp-zero-audit' ) : __( 'Then', 'wp-zero-audit' ),
				Check::status_text( (int) $hop['status'] ) . ' → ' . $hop['location'],
			);
		}
		if ( ! self::redirected_away( $result ) ) {
			$items[] = array(
				$result->redirects ? __( 'Final response', 'wp-zero-audit' ) : __( 'Response', 'wp-zero-audit' ),
				Check::status_text( (int) $result->status ),
			);
		}
		return $items;
	}

	/**
	 * Requested URL and, after redirects, the URL that answered.
	 *
	 * @param Http_Result $result Result.
	 * @return string[]
	 */
	private static function response_sources( Http_Result $result ): array {
		return array_values( array_unique( array( $result->url, $result->final_url ) ) );
	}

	/**
	 * GET a whitelisted path on the final origin.
	 *
	 * @param Audit_Context $context Context.
	 * @param string        $path    Path without the leading slash.
	 */
	private static function fetch( Audit_Context $context, string $path ): Http_Result {
		return $context->client->get( $context->origin() . $path );
	}
}
