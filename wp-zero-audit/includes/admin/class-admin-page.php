<?php
/**
 * Admin page "Zero Audit": an empty container that the React app (src/admin) mounts into.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit\Admin;

use WPZeroAudit\Plugin;
use const WPZeroAudit\PLUGIN_FILE;
use const WPZeroAudit\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the menu item and loads the built admin app when it exists.
 */
final class Admin_Page {

	public const SLUG    = 'wp-zero-audit';
	public const ROOT_ID = 'wpzero-admin-root';

	/**
	 * Hook suffix returned by add_menu_page().
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Registers WordPress hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the top-level "Zero Audit" menu, visible only to administrators.
	 */
	public function add_menu(): void {
		$this->hook_suffix = (string) add_menu_page(
			__( 'Zero Audit', 'wp-zero-audit' ),
			__( 'Zero Audit', 'wp-zero-audit' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-shield',
			80
		);
	}

	/**
	 * Renders the page shell.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Zero Audit', 'wp-zero-audit' ); ?></h1>
			<div id="<?php echo esc_attr( self::ROOT_ID ); ?>"></div>
		</div>
		<?php
	}

	/**
	 * Enqueues build/admin.js on this page only, if it has been built (npm run build).
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		$dir        = plugin_dir_path( PLUGIN_FILE ) . 'build/';
		$asset_file = $dir . 'admin.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		wp_enqueue_script(
			'wpzero-admin',
			plugins_url( 'build/admin.js', PLUGIN_FILE ),
			$asset['dependencies'] ?? array(),
			$asset['version'] ?? VERSION,
			true
		);
		wp_add_inline_script(
			'wpzero-admin',
			'window.wpZeroAudit = ' . wp_json_encode(
				array(
					'restNamespace' => Plugin::REST_NAMESPACE,
					'rootId'        => self::ROOT_ID,
					'version'       => VERSION,
				)
			) . ';',
			'before'
		);
		wp_set_script_translations( 'wpzero-admin', 'wp-zero-audit' );

		wp_enqueue_style( 'wp-components' );
		if ( is_readable( $dir . 'admin.css' ) ) {
			wp_enqueue_style( 'wpzero-admin', plugins_url( 'build/admin.css', PLUGIN_FILE ), array( 'wp-components' ), $asset['version'] ?? VERSION );
		}
	}
}
