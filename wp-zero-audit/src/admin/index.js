/**
 * Admin app entry point. Placeholder from the skeleton: lane/ui replaces it with the audit form and report.
 *
 * The page shell (includes/admin/class-admin-page.php) provides window.wpZeroAudit = { restNamespace, rootId, version }.
 * REST calls go through `@wordpress/api-fetch`, which adds the X-WP-Nonce header.
 */
import { createRoot } from '@wordpress/element';

const settings = window.wpZeroAudit || {};
const container = document.getElementById(
	settings.rootId || 'wpzero-admin-root'
);

if ( container ) {
	createRoot( container ).render( null );
}
