/**
 * Pure helpers for the audit report (ADR 0002, "Потік в UI").
 */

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
