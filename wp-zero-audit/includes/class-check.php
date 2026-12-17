<?php
/**
 * Builds check objects that match $defs.check of contracts/audit-result.schema.json.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Check catalogue and result builder. All strings from the target are cleaned and cut to the schema limits here.
 */
final class Check {

	public const PASS    = 'pass';
	public const WARN    = 'warn';
	public const FAIL    = 'fail';
	public const SKIPPED = 'skipped';

	/**
	 * Error codes that mean "not enough budget or requests left": the check is skipped, not failed.
	 */
	public const SKIP_ERRORS = array( 'wpzero_budget_exhausted', 'wpzero_request_limit', 'wpzero_dns_limit' );

	/**
	 * Schema limits.
	 */
	private const MAX_TITLE   = 120;
	private const MAX_SUMMARY = 500;
	private const MAX_LABEL   = 100;
	private const MAX_VALUE   = 1000;
	private const MAX_ITEMS   = 20;
	private const MAX_SOURCES = 10;
	private const MAX_SOURCE  = 2048;
	private const MAX_RECOMM  = 1000;

	/**
	 * Catalogue: id => array{title, severity}. Ids follow $defs.check_id.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function catalogue(): array {
		return array(
			'https.available'                     => array( __( 'Site is served over HTTPS', 'wp-zero-audit' ), 'high' ),
			'https.redirect'                      => array( __( 'HTTP redirects to HTTPS', 'wp-zero-audit' ), 'high' ),
			'https.mixed_content'                 => array( __( 'No mixed content on the homepage', 'wp-zero-audit' ), 'medium' ),
			'headers.hsts'                        => array( __( 'Strict-Transport-Security is set', 'wp-zero-audit' ), 'medium' ),
			'headers.content_type_options'        => array( __( 'X-Content-Type-Options is nosniff', 'wp-zero-audit' ), 'low' ),
			'headers.frame_options'               => array( __( 'Clickjacking protection (X-Frame-Options or CSP frame-ancestors)', 'wp-zero-audit' ), 'medium' ),
			'headers.referrer_policy'             => array( __( 'Referrer-Policy is set', 'wp-zero-audit' ), 'low' ),
			'headers.server_disclosure'           => array( __( 'Server software versions are not disclosed', 'wp-zero-audit' ), 'low' ),
			'wordpress.version_disclosure'        => array( __( 'WordPress version is not disclosed', 'wp-zero-audit' ), 'medium' ),
			'wordpress.user_enumeration'          => array( __( 'User list is not public via REST API', 'wp-zero-audit' ), 'high' ),
			'wordpress.xmlrpc'                    => array( __( 'XML-RPC endpoint is disabled', 'wp-zero-audit' ), 'medium' ),
			'wordpress.jquery_version'            => array( __( 'jQuery is up to date', 'wp-zero-audit' ), 'medium' ),
			'email_dns.spf'                       => array( __( 'SPF record is published', 'wp-zero-audit' ), 'medium' ),
			'email_dns.dmarc'                     => array( __( 'DMARC record is published', 'wp-zero-audit' ), 'medium' ),
			'performance.html_weight'             => array( __( 'Homepage HTML size', 'wp-zero-audit' ), 'low' ),
			'performance.render_blocking_scripts' => array( __( 'Scripts in <head> use defer or async', 'wp-zero-audit' ), 'medium' ),
			'performance.image_dimensions'        => array( __( 'Images have width and height', 'wp-zero-audit' ), 'low' ),
			'performance.pagespeed_mobile'        => array( __( 'PageSpeed Insights (mobile)', 'wp-zero-audit' ), 'medium' ),
		);
	}

	/**
	 * Ids of the checks returned by POST /audit, in report order.
	 *
	 * @return string[]
	 */
	public static function audit_ids(): array {
		return array_values( array_diff( array_keys( self::catalogue() ), array( 'performance.pagespeed_mobile' ) ) );
	}

	/**
	 * Builds one check.
	 *
	 * @param string      $id             Check id from the catalogue.
	 * @param string      $status         pass|warn|fail|skipped.
	 * @param string      $summary        One sentence.
	 * @param array       $items          List of array{0: label, 1: value}.
	 * @param string[]    $sources        URLs or DNS names.
	 * @param string|null $recommendation Required for warn/fail, ignored otherwise.
	 * @param string|null $severity       Raised severity, or null for the catalogue value.
	 * @return array<string, mixed>
	 */
	public static function result( string $id, string $status, string $summary, array $items = array(), array $sources = array(), ?string $recommendation = null, ?string $severity = null ): array {
		$catalogue                        = self::catalogue();
		list( $title, $default_severity ) = $catalogue[ $id ];

		$clean_items = array();
		foreach ( array_slice( $items, 0, self::MAX_ITEMS ) as $item ) {
			$clean_items[] = array(
				'label' => self::clean( (string) $item[0], self::MAX_LABEL, '-' ),
				'value' => self::clean( (string) $item[1], self::MAX_VALUE ),
			);
		}

		$clean_sources = array();
		foreach ( $sources as $source ) {
			$source = self::clean( (string) $source, self::MAX_SOURCE );
			if ( '' !== $source && ! in_array( $source, $clean_sources, true ) ) {
				$clean_sources[] = $source;
			}
		}

		if ( in_array( $status, array( self::WARN, self::FAIL ), true ) ) {
			$recommendation = self::clean( (string) $recommendation, self::MAX_RECOMM, __( 'Review the evidence and fix the issue.', 'wp-zero-audit' ) );
		} else {
			$recommendation = null;
		}

		$check = array(
			'id'             => $id,
			'category'       => strstr( $id, '.', true ),
			'title'          => self::clean( $title, self::MAX_TITLE ),
			'status'         => $status,
			'severity'       => $severity ?? $default_severity,
			'evidence'       => array(
				'summary' => self::clean( $summary, self::MAX_SUMMARY, '-' ),
				'items'   => $clean_items,
				'sources' => array_slice( $clean_sources, 0, self::MAX_SOURCES ),
			),
			'recommendation' => $recommendation,
		);

		return $check;
	}

	/**
	 * A skipped check.
	 *
	 * @param string   $id      Check id.
	 * @param string   $reason  Why it was skipped.
	 * @param string[] $sources Sources, if any.
	 */
	public static function skipped( string $id, string $reason, array $sources = array() ): array {
		return self::result( $id, self::SKIPPED, $reason, array(), $sources );
	}

	/**
	 * A skipped check for a failed request or lookup.
	 *
	 * @param string   $id      Check id.
	 * @param WP_Error $error   Error.
	 * @param string[] $sources Sources.
	 */
	public static function skipped_for_error( string $id, WP_Error $error, array $sources = array() ): array {
		return self::result(
			$id,
			self::SKIPPED,
			/* translators: %s: error message. */
			sprintf( __( 'Could not be checked: %s', 'wp-zero-audit' ), $error->get_error_message() ),
			array(),
			$sources
		);
	}

	/**
	 * Counts per status (contracts: summary).
	 *
	 * @param array $checks Checks.
	 * @return array{total: int, pass: int, warn: int, fail: int, skipped: int}
	 */
	public static function summarise( array $checks ): array {
		$summary = array(
			'total'   => count( $checks ),
			'pass'    => 0,
			'warn'    => 0,
			'fail'    => 0,
			'skipped' => 0,
		);
		foreach ( $checks as $check ) {
			++$summary[ $check['status'] ];
		}
		return $summary;
	}

	/**
	 * Valid UTF-8, no control characters, at most $max characters.
	 *
	 * @param string $text     Text, possibly from the target.
	 * @param int    $max      Maximum length in characters.
	 * @param string $fallback Used if the result is empty.
	 */
	public static function clean( string $text, int $max, string $fallback = '' ): string {
		$text = wp_check_invalid_utf8( $text, true );
		$text = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text ) );
		if ( mb_strlen( $text ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
		}
		return '' === $text ? $fallback : $text;
	}

	/**
	 * "301 Moved Permanently".
	 *
	 * @param int $status HTTP status.
	 */
	public static function status_text( int $status ): string {
		return trim( $status . ' ' . get_status_header_desc( $status ) );
	}

	/**
	 * Bytes as "86 213 bytes".
	 *
	 * @param int $bytes Bytes.
	 */
	public static function bytes( int $bytes ): string {
		return number_format( $bytes, 0, '.', ' ' ) . ' bytes';
	}
}
