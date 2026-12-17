<?php
/**
 * Plugin Name:       WP Zero Audit
 * Description:       Passive security, email and performance audit of a public website, from the WordPress admin.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            WP Zero Audit
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-zero-audit
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

defined( 'ABSPATH' ) || exit;

const VERSION     = '0.1.0';
const PLUGIN_FILE = __FILE__;

/*
 * Autoloader for the WPZeroAudit namespace, WordPress file naming:
 * WPZeroAudit\Foo_Bar          -> includes/class-foo-bar.php
 * WPZeroAudit\Checks\Https     -> includes/checks/class-https.php
 */
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$parts = explode( '\\', substr( $class_name, strlen( $prefix ) ) );
		$class = array_pop( $parts );
		$dirs  = array_map( static fn( string $part ): string => strtolower( str_replace( '_', '-', $part ) ), $parts );
		$file  = __DIR__ . '/includes/' . ( $dirs ? implode( '/', $dirs ) . '/' : '' )
			. 'class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
