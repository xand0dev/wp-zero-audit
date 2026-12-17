/**
 * REST client for wpzero/v1. `@wordpress/api-fetch` adds the X-WP-Nonce header itself.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const namespace = () => window.wpZeroAudit?.restNamespace || 'wpzero/v1';

function post( route, { url, consent } ) {
	if ( consent !== true ) {
		return Promise.reject(
			new Error(
				__(
					'Confirm that you own this site or have permission to audit it.',
					'wp-zero-audit'
				)
			)
		);
	}
	return apiFetch( {
		path: `/${ namespace() }${ route }`,
		method: 'POST',
		data: { url, consent },
	} );
}

export const runAudit = ( request ) => post( '/audit', request );

export const runPagespeed = ( request ) => post( '/audit/pagespeed', request );
