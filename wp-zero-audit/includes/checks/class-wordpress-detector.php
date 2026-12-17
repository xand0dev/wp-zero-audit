<?php
/**
 * Decides whether the target runs WordPress.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit\Checks;

use WPZeroAudit\Audit_Context;
use WPZeroAudit\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Detection from the homepage that was already fetched; no probe requests (intent, "WordPress (is_wordpress)").
 */
final class WordPress_Detector {

	/**
	 * Detects WordPress.
	 *
	 * @param Audit_Context $context Context.
	 * @return array{is_wordpress: bool, signals: string[]}
	 */
	public static function detect( Audit_Context $context ): array {
		$home = $context->homepage();
		if ( ! $home ) {
			return array(
				'is_wordpress' => false,
				'signals'      => array(),
			);
		}

		$page    = $context->page();
		$signals = array();

		foreach ( $page->generators() as $generator ) {
			if ( 0 === stripos( $generator, 'WordPress' ) ) {
				$signals[] = 'meta generator: ' . Check::clean( $generator, 150 );
				break;
			}
		}

		$assets = implode( "\n", $page->asset_urls() );
		$found  = array_filter(
			array( '/wp-content/', '/wp-includes/' ),
			static fn( string $marker ): bool => false !== stripos( $assets, $marker )
		);
		if ( $found ) {
			$signals[] = implode( ' and ', $found ) . ' in asset URLs';
		}

		if ( $page->has_api_link() ) {
			$signals[] = '<link rel="https://api.w.org/"> in <head>';
		}
		if ( preg_match( '#rel="?https://api\.w\.org/"?#i', (string) $home->header( 'link' ) ) ) {
			$signals[] = 'Link: rel="https://api.w.org/" header';
		}

		return array(
			'is_wordpress' => (bool) $signals,
			'signals'      => $signals,
		);
	}
}
