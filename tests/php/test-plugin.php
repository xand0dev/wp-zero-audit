<?php
/**
 * Smoke tests for the plugin skeleton.
 *
 * @package WPZeroAudit
 */

use WPZeroAudit\Admin\Admin_Page;
use WPZeroAudit\Plugin;

/**
 * The plugin loads and registers its admin page.
 */
class Test_Plugin extends WP_UnitTestCase {

	/**
	 * The plugin classes load and the REST namespace matches the contract.
	 */
	public function test_plugin_is_loaded(): void {
		$this->assertTrue( class_exists( Plugin::class ) );
		$this->assertSame( 'wpzero/v1', Plugin::REST_NAMESPACE );
	}

	/**
	 * Administrators get the "Zero Audit" page.
	 */
	public function test_admin_page_is_registered_for_administrators(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		do_action( 'admin_menu' );

		$this->assertNotEmpty( menu_page_url( Admin_Page::SLUG, false ) );
		$this->assertNotFalse( has_action( 'toplevel_page_' . Admin_Page::SLUG ) );
	}

	/**
	 * Users without manage_options do not get the page callback.
	 */
	public function test_admin_page_is_not_rendered_for_editors(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		remove_all_actions( 'toplevel_page_' . Admin_Page::SLUG );
		do_action( 'admin_menu' );

		$this->assertFalse( has_action( 'toplevel_page_' . Admin_Page::SLUG ) );
	}
}
