import { __ } from '@wordpress/i18n';

/**
 * Turns a rejected `apiFetch` value (WP_Error JSON: `{ code, message, data: { status } }`) into a message.
 *
 * @param {unknown} error Rejection value.
 * @return {string} Text for a Notice. Rendered as text only.
 */
export function describeError( error ) {
	const status = error?.data?.status;
	if ( status === 401 ) {
		return __(
			'You are not logged in, or your session has expired. Reload the page and log in again.',
			'wp-zero-audit'
		);
	}
	if ( status === 403 ) {
		return __(
			'You do not have permission to run audits, or the page security token has expired. Reload the page and try again.',
			'wp-zero-audit'
		);
	}
	if ( typeof error?.message === 'string' && error.message ) {
		return error.message;
	}
	return __( 'The request failed. Please try again.', 'wp-zero-audit' );
}
