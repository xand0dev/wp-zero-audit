<?php
/**
 * Plugin bootstrap: wires the admin page and the REST routes.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point called on plugins_loaded.
 */
final class Plugin {

	/**
	 * REST namespace (contracts/README.md, ADR 0002).
	 */
	public const REST_NAMESPACE = 'wpzero/v1';

	/**
	 * Registers hooks. Safe to call more than once.
	 */
	public static function boot(): void {
		( new Admin\Admin_Page() )->register();
		add_action( 'rest_api_init', array( self::class, 'register_rest_routes' ) );
	}

	/**
	 * Registers REST routes: POST /wpzero/v1/audit and POST /wpzero/v1/audit/pagespeed (ADR 0002).
	 */
	public static function register_rest_routes(): void {
		( new Rest_Controller() )->register();
	}
}
