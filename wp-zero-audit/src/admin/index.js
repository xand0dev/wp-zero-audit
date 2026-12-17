/**
 * Admin app entry point.
 *
 * The page shell (includes/admin/class-admin-page.php) provides window.wpZeroAudit = { restNamespace, rootId, version }.
 * REST calls go through `@wordpress/api-fetch`, which adds the X-WP-Nonce header.
 */
import { createRoot } from '@wordpress/element';
import App from './App.js';

const settings = window.wpZeroAudit || {};
const container = document.getElementById(
	settings.rootId || 'wpzero-admin-root'
);

if ( container ) {
	createRoot( container ).render( <App /> );
}
