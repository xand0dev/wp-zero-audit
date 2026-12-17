<?php
/**
 * Test config: same database as the wp-env dev site, but separate tables (wptests_*),
 * so running PHPUnit never reinstalls the dev site.
 *
 * @package WPZeroAudit
 */

$wpzero_tests_dir = getenv( 'WP_TESTS_DIR' );

// Defaults from wp-env: database credentials, ABSPATH, test domain.
require $wpzero_tests_dir . '/wp-tests-config.php';

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the test suite reads this global.
