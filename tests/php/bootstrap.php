<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite shipped with wp-env (WP_TESTS_DIR) and the plugin.
 *
 * Run with: npm run test:php
 *
 * @package WPZeroAudit
 */

$wpzero_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $wpzero_tests_dir || ! is_readable( $wpzero_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WP_TESTS_DIR is not set. Run the tests inside wp-env: npm run test:php\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI bootstrap, WordPress is not loaded yet.
	exit( 1 );
}

$wpzero_repo_root = dirname( __DIR__, 2 );

// Separate table prefix: see wp-tests-config.php.
define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );

// The WordPress test suite looks for the polyfills here.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $wpzero_repo_root . '/vendor/yoast/phpunit-polyfills' );

require_once $wpzero_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $wpzero_repo_root ): void {
		require $wpzero_repo_root . '/wp-zero-audit/wp-zero-audit.php';
	}
);

require $wpzero_tests_dir . '/includes/bootstrap.php';

// Test helpers (need the plugin classes, so they load after WordPress).
foreach ( glob( __DIR__ . '/includes/class-*.php' ) as $wpzero_helper ) {
	require_once $wpzero_helper;
}
