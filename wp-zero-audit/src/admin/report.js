/**
 * Pure helpers for the audit report (ADR 0002, "Потік в UI").
 */

import { __, sprintf } from '@wordpress/i18n';

export const STATUSES = [ 'pass', 'warn', 'fail', 'skipped' ];

/**
 * Same counting as the server: total = pass + warn + fail + skipped = checks.length.
 *
 * @param {Array<{status: string}>} checks Checks to count.
 * @return {{total: number, pass: number, warn: number, fail: number, skipped: number}} Summary.
 */
export function summarise( checks ) {
	const summary = {
		total: checks.length,
		pass: 0,
		warn: 0,
		fail: 0,
		skipped: 0,
	};
	checks.forEach( ( check ) => {
		if ( STATUSES.includes( check.status ) ) {
			summary[ check.status ]++;
		}
	} );
	return summary;
}

/**
 * A `skipped` PageSpeed result for when /audit/pagespeed fails with an HTTP error (ADR 0002, step 4).
 * Shaped like a pagespeed-result so it goes through mergePagespeed unchanged.
 *
 * @param {string} reason Human-readable error text.
 * @return {{checks: Object[]}} Result with exactly one skipped check.
 */
export function skippedPagespeed( reason ) {
	return {
		checks: [
			{
				id: 'performance.pagespeed_mobile',
				category: 'performance',
				title: __( 'PageSpeed Insights (mobile)', 'wp-zero-audit' ),
				status: 'skipped',
				severity: 'medium',
				evidence: {
					summary: sprintf(
						/* translators: %s: error message */
						__(
							'PageSpeed Insights is unavailable: %s',
							'wp-zero-audit'
						),
						// evidence.summary is limited to 500 characters by the schema.
						reason.length > 400
							? `${ reason.slice( 0, 399 ) }…`
							: reason
					),
					items: [],
					sources: [],
				},
				recommendation: null,
				metrics: null,
			},
		],
	};
}

/**
 * Adds the PageSpeed check to the /audit report, clears it from pending_checks
 * and recounts the summary. Inputs are not mutated.
 *
 * @param {Object} report          Response of POST /audit.
 * @param {Object} pagespeedResult Response of POST /audit/pagespeed (or a synthesised one).
 * @return {Object} Full report, same shape as audit-result.schema.json.
 */
export function mergePagespeed( report, pagespeedResult ) {
	const incoming = pagespeedResult.checks;
	const ids = incoming.map( ( check ) => check.id );
	const checks = [
		...report.checks.filter( ( check ) => ! ids.includes( check.id ) ),
		...incoming,
	];
	return {
		...report,
		checks,
		pending_checks: report.pending_checks.filter(
			( id ) => ! ids.includes( id )
		),
		summary: summarise( checks ),
	};
}
