<?php
/**
 * R4: email_dns.spf and email_dns.dmarc.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit\Checks;

use WP_Error;
use WPZeroAudit\Audit_Context;
use WPZeroAudit\Check;
use WPZeroAudit\Dns_Resolver;
use WPZeroAudit\Target;

defined( 'ABSPATH' ) || exit;

/**
 * Email DNS checks (C8). Domain is the final host without www.; if it has no record, the last two labels
 * are tried (intent, decision 6). At most 4 TXT lookups in total (enforced by Dns_Resolver).
 */
final class Email_Dns_Checks {

	/**
	 * Runs the checks.
	 *
	 * @param Audit_Context $context Context.
	 * @return array[]
	 */
	public static function run( Audit_Context $context ): array {
		return self::evaluate( $context )['checks'];
	}

	/**
	 * Runs the checks and decides target.dns_domain.
	 *
	 * The fallback domain (last two labels) is reported only when records were found there and nowhere else;
	 * if nothing was found, or SPF and DMARC were found on different domains, the primary domain is reported
	 * (team lead decision on PR #3).
	 *
	 * @param Audit_Context $context Context.
	 * @return array{checks: array[], dns_domain: string}
	 */
	public static function evaluate( Audit_Context $context ): array {
		$domain = $context->dns_domain();
		if ( false !== filter_var( $domain, FILTER_VALIDATE_IP ) ) {
			$reason = __( 'The target is an IP address, so it has no domain for SPF and DMARC.', 'wp-zero-audit' );
			return array(
				'checks'     => array( Check::skipped( 'email_dns.spf', $reason ), Check::skipped( 'email_dns.dmarc', $reason ) ),
				'dns_domain' => $domain,
			);
		}

		$fallback    = Target::fallback_for_domain( $domain );
		$domains     = array_values( array_filter( array( $domain, $fallback ) ) );
		$spf_found   = self::find( $context->dns, $domains, '/^v=spf1(\s|$)/i' );
		$dmarc_names = array_map( static fn( string $d ): string => '_dmarc.' . $d, $domains );
		$dmarc_found = self::find( $context->dns, $dmarc_names, '/^v=DMARC1\s*(;|$)/i' );

		$found_on = array_unique(
			array_filter(
				array(
					$spf_found['name'] ?? null,
					isset( $dmarc_found['name'] ) ? substr( $dmarc_found['name'], strlen( '_dmarc.' ) ) : null,
				)
			)
		);

		return array(
			'checks'     => array(
				self::spf( $spf_found, $domains ),
				self::dmarc( $dmarc_found, $domains ),
			),
			'dns_domain' => ( null !== $fallback && array( $fallback ) === array_values( $found_on ) ) ? $fallback : $domain,
		);
	}

	/**
	 * Email_dns.spf.
	 *
	 * @param array    $found   Result of find() for SPF.
	 * @param string[] $domains Domain and optional fallback.
	 */
	private static function spf( array $found, array $domains ): array {
		$id = 'email_dns.spf';
		if ( isset( $found['error'] ) ) {
			return Check::skipped_for_error( $id, $found['error'], self::sources( $found['tried'] ) );
		}

		$advice = __( 'Publish one TXT record such as \'v=spf1 include:<your mail provider> -all\' that lists every service that sends mail for the domain.', 'wp-zero-audit' );
		if ( ! $found['records'] ) {
			return Check::result(
				$id,
				Check::FAIL,
				/* translators: %s: domain. */
				sprintf( __( 'No SPF record for %s.', 'wp-zero-audit' ), $domains[0] ),
				self::no_record_items( $found['tried'] ),
				self::sources( $found['tried'] ),
				$advice
			);
		}

		$name    = $found['name'];
		$records = $found['records'];
		$items   = array_map( static fn( string $record ): array => array( 'TXT ' . $name, $record ), $records );
		$sources = self::sources( $found['tried'] );

		if ( count( $records ) > 1 ) {
			return Check::result(
				$id,
				Check::FAIL,
				/* translators: 1: number of records, 2: domain. */
				sprintf( __( '%1$d SPF records found for %2$s; receivers treat this as an error (permerror).', 'wp-zero-audit' ), count( $records ), $name ),
				$items,
				$sources,
				__( 'Merge the SPF records into a single TXT record.', 'wp-zero-audit' )
			);
		}

		$record = $records[0];
		if ( preg_match( '/\s-all\b/i', $record ) ) {
			/* translators: %s: domain. */
			return Check::result( $id, Check::PASS, sprintf( __( 'One SPF record found for %s (hard fail -all).', 'wp-zero-audit' ), $name ), $items, $sources );
		}
		if ( preg_match( '/\s~all\b/i', $record ) ) {
			/* translators: %s: domain. */
			return Check::result( $id, Check::PASS, sprintf( __( 'One SPF record found for %s (soft fail ~all).', 'wp-zero-audit' ), $name ), $items, $sources );
		}
		if ( ! preg_match( '/\s[+?]?all\b/i', $record ) && preg_match( '/\sredirect=/i', $record ) ) {
			/* translators: %s: domain. */
			return Check::result( $id, Check::PASS, sprintf( __( 'One SPF record found for %s (policy delegated with redirect=).', 'wp-zero-audit' ), $name ), $items, $sources );
		}

		return Check::result(
			$id,
			Check::WARN,
			/* translators: %s: domain. */
			sprintf( __( 'The SPF record for %s does not reject other senders (no -all or ~all).', 'wp-zero-audit' ), $name ),
			$items,
			$sources,
			__( 'End the SPF record with \'~all\' or, once all senders are listed, \'-all\'.', 'wp-zero-audit' )
		);
	}

	/**
	 * Email_dns.dmarc.
	 *
	 * @param array    $found   Result of find() for _dmarc. names.
	 * @param string[] $domains Domain and optional fallback.
	 */
	private static function dmarc( array $found, array $domains ): array {
		$id    = 'email_dns.dmarc';
		$names = array_map( static fn( string $domain ): string => '_dmarc.' . $domain, $domains );
		if ( isset( $found['error'] ) ) {
			return Check::skipped_for_error( $id, $found['error'], self::sources( $found['tried'] ) );
		}

		$advice = sprintf(
			/* translators: %s: domain. */
			__( 'Publish \'v=DMARC1; p=none; rua=mailto:dmarc@%s\', review reports for 2–4 weeks, then move to p=quarantine.', 'wp-zero-audit' ),
			$domains[0]
		);
		if ( ! $found['records'] ) {
			return Check::result(
				$id,
				Check::FAIL,
				/* translators: %s: DNS name. */
				sprintf( __( 'No DMARC record at %s.', 'wp-zero-audit' ), $names[0] ),
				self::no_record_items( $found['tried'] ),
				self::sources( $found['tried'] ),
				$advice
			);
		}

		$name    = $found['name'];
		$records = $found['records'];
		$items   = array_map( static fn( string $record ): array => array( 'TXT ' . $name, $record ), $records );
		$sources = self::sources( $found['tried'] );

		if ( count( $records ) > 1 ) {
			return Check::result(
				$id,
				Check::FAIL,
				/* translators: %s: DNS name. */
				sprintf( __( 'More than one DMARC record at %s; receivers ignore all of them.', 'wp-zero-audit' ), $name ),
				$items,
				$sources,
				__( 'Keep exactly one DMARC TXT record.', 'wp-zero-audit' )
			);
		}

		$policy = '';
		foreach ( explode( ';', $records[0] ) as $tag ) {
			$pair = array_map( 'trim', explode( '=', $tag, 2 ) );
			if ( 2 === count( $pair ) && 'p' === strtolower( $pair[0] ) ) {
				$policy = strtolower( $pair[1] );
			}
		}

		if ( in_array( $policy, array( 'reject', 'quarantine' ), true ) ) {
			/* translators: 1: DNS name, 2: policy. */
			return Check::result( $id, Check::PASS, sprintf( __( 'DMARC record at %1$s with policy p=%2$s.', 'wp-zero-audit' ), $name, $policy ), $items, $sources );
		}

		return Check::result(
			$id,
			Check::WARN,
			'none' === $policy
				/* translators: %s: DNS name. */
				? sprintf( __( 'DMARC record at %s only monitors (p=none).', 'wp-zero-audit' ), $name )
				/* translators: %s: DNS name. */
				: sprintf( __( 'DMARC record at %s has no valid policy (p=).', 'wp-zero-audit' ), $name ),
			$items,
			$sources,
			__( 'After reviewing DMARC reports, move the policy to p=quarantine and then p=reject.', 'wp-zero-audit' )
		);
	}

	/**
	 * Looks up names in order until one has matching TXT records.
	 *
	 * @param Dns_Resolver $dns     Resolver.
	 * @param string[]     $names   DNS names.
	 * @param string       $pattern Regex for the record type.
	 * @return array{name?: string, records?: string[], tried: string[], error?: WP_Error}
	 */
	private static function find( Dns_Resolver $dns, array $names, string $pattern ): array {
		$tried = array();
		foreach ( $names as $name ) {
			$tried[] = $name;
			$txt     = $dns->txt( $name );
			if ( is_wp_error( $txt ) ) {
				return array(
					'tried' => $tried,
					'error' => $txt,
				);
			}
			$matching = array_values( array_filter( $txt, static fn( string $record ): bool => (bool) preg_match( $pattern, trim( $record ) ) ) );
			if ( $matching ) {
				return array(
					'name'    => $name,
					'records' => $matching,
					'tried'   => $tried,
				);
			}
		}
		return array(
			'records' => array(),
			'tried'   => $tried,
		);
	}

	/**
	 * "name (TXT)" sources.
	 *
	 * @param string[] $names Names.
	 * @return string[]
	 */
	private static function sources( array $names ): array {
		return array_map( static fn( string $name ): string => $name . ' (TXT)', $names );
	}

	/**
	 * "(no record)" items.
	 *
	 * @param string[] $names Names.
	 * @return array[]
	 */
	private static function no_record_items( array $names ): array {
		return array_map( static fn( string $name ): array => array( 'TXT ' . $name, '(no record)' ), $names );
	}
}
