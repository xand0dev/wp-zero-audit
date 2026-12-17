<?php
/**
 * R5a: local performance checks from the homepage HTML.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit\Checks;

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Check;
use WPZeroAudit\Http_Client;

defined( 'ABSPATH' ) || exit;

/**
 * Performance checks (C9). PageSpeed (R5b) lives in its own endpoint.
 */
final class Performance_Checks {

	private const WARN_BYTES = 204800;
	private const FAIL_BYTES = 1048576;
	private const MAX_LISTED = 10;

	/**
	 * Runs the checks.
	 *
	 * @param Audit_Context $context Context.
	 * @return array[]
	 */
	public static function run( Audit_Context $context ): array {
		$home = $context->homepage();
		$ids  = array( 'performance.html_weight', 'performance.render_blocking_scripts', 'performance.image_dimensions' );
		if ( ! $home ) {
			return array_map( static fn( string $id ): array => Check::skipped( $id, __( 'The homepage did not answer.', 'wp-zero-audit' ) ), $ids );
		}

		return array(
			self::html_weight( $context ),
			self::render_blocking_scripts( $context ),
			self::image_dimensions( $context ),
		);
	}

	/**
	 * Performance.html_weight.
	 *
	 * @param Audit_Context $context Context.
	 */
	private static function html_weight( Audit_Context $context ): array {
		$home  = $context->homepage();
		$bytes = strlen( $home->body );
		$kb    = (int) round( $bytes / 1024 );
		$items = array( array( __( 'HTML size', 'wp-zero-audit' ), Check::bytes( $bytes ) ) );
		if ( null !== $home->header( 'content-encoding' ) ) {
			$items[] = array( 'Content-Encoding', (string) $home->header( 'content-encoding' ) );
		}
		$sources = array( $home->final_url );
		$advice  = __( 'Reduce the HTML: remove inline CSS/JS and SVG sprites, limit the number of items on the homepage and avoid large page-builder markup.', 'wp-zero-audit' );

		if ( $bytes >= Http_Client::MAX_RESPONSE_BYTES ) {
			return Check::result( 'performance.html_weight', Check::FAIL, __( 'Homepage HTML is at least 2 MB (the download was cut at 2 MB).', 'wp-zero-audit' ), $items, $sources, $advice );
		}
		if ( $bytes > self::FAIL_BYTES ) {
			/* translators: %d: size in KB. */
			return Check::result( 'performance.html_weight', Check::FAIL, sprintf( __( 'Homepage HTML is %d KB (threshold for fail: 1024 KB).', 'wp-zero-audit' ), $kb ), $items, $sources, $advice );
		}
		if ( $bytes > self::WARN_BYTES ) {
			/* translators: %d: size in KB. */
			return Check::result( 'performance.html_weight', Check::WARN, sprintf( __( 'Homepage HTML is %d KB (threshold for warn: 200 KB).', 'wp-zero-audit' ), $kb ), $items, $sources, $advice );
		}

		/* translators: %d: size in KB. */
		return Check::result( 'performance.html_weight', Check::PASS, sprintf( __( 'Homepage HTML is %d KB (threshold for warn: 200 KB).', 'wp-zero-audit' ), $kb ), $items, $sources );
	}

	/**
	 * Performance.render_blocking_scripts.
	 *
	 * @param Audit_Context $context Context.
	 */
	private static function render_blocking_scripts( Audit_Context $context ): array {
		$id       = 'performance.render_blocking_scripts';
		$scripts  = $context->page()->head_scripts();
		$blocking = array_values( array_filter( $scripts, static fn( array $script ): bool => $script['blocking'] ) );
		$sources  = array( $context->homepage()->final_url );

		if ( ! $blocking ) {
			/* translators: %d: number of scripts. */
			return Check::result( $id, Check::PASS, sprintf( __( 'All %d external scripts in <head> use defer or async (or there are none).', 'wp-zero-audit' ), count( $scripts ) ), array(), $sources );
		}

		$items = array_map(
			static fn( array $script ): array => array( __( 'Script', 'wp-zero-audit' ), $script['src'] ),
			array_slice( $blocking, 0, self::MAX_LISTED )
		);

		return Check::result(
			$id,
			Check::WARN,
			/* translators: 1: blocking scripts, 2: all external scripts in head. */
			sprintf( __( '%1$d of %2$d scripts in <head> have neither defer nor async.', 'wp-zero-audit' ), count( $blocking ), count( $scripts ) ),
			$items,
			$sources,
			__( 'Load these scripts with \'defer\' (WordPress 6.3+: the \'strategy\' argument of wp_register_script) or move them to the footer.', 'wp-zero-audit' )
		);
	}

	/**
	 * Performance.image_dimensions.
	 *
	 * @param Audit_Context $context Context.
	 */
	private static function image_dimensions( Audit_Context $context ): array {
		$id      = 'performance.image_dimensions';
		$images  = $context->page()->images();
		$unsized = array_values( array_filter( $images, static fn( array $img ): bool => ! $img['sized'] ) );
		$sources = array( $context->homepage()->final_url );

		if ( ! $unsized ) {
			/* translators: %d: number of images. */
			return Check::result( $id, Check::PASS, sprintf( __( 'All %d <img> tags on the homepage have width and height.', 'wp-zero-audit' ), count( $images ) ), array(), $sources );
		}

		$ratio = count( $unsized ) . ' of ' . count( $images );
		$items = array( array( __( 'Images without size', 'wp-zero-audit' ), $ratio ) );
		foreach ( array_slice( $unsized, 0, 5 ) as $img ) {
			$items[] = array( __( 'Example', 'wp-zero-audit' ), '' === $img['src'] ? '(no src)' : $img['src'] );
		}

		return Check::result(
			$id,
			Check::WARN,
			/* translators: %s: "6 of 14". */
			sprintf( __( '%s <img> tags on the homepage have no width/height, which causes layout shift.', 'wp-zero-audit' ), $ratio ),
			$items,
			$sources,
			__( 'Add width and height attributes (or CSS aspect-ratio) to images, especially the hero image and logo.', 'wp-zero-audit' )
		);
	}
}
