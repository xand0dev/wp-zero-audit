<?php
/**
 * Test helper: complete mocked sites for runner and REST tests.
 *
 * @package WPZeroAudit
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- test helper, never loaded by the plugin.

/**
 * Fake sites.
 */
class Fake_Site {

	public const WP_HOST = 'northwind-bakery.example';
	public const WP_HOME = 'https://www.northwind-bakery.example/';

	/**
	 * The contract sample: a WordPress site on www. with weak headers and exposed users.
	 *
	 * @param Mock_Http $http Mock.
	 */
	public static function wordpress( Mock_Http $http ): void {
		$http->redirect( 'http://northwind-bakery.example/', self::WP_HOME )
			->redirect( 'https://northwind-bakery.example/', self::WP_HOME )
			->on(
				self::WP_HOME,
				200,
				array(
					'content-type'           => 'text/html; charset=UTF-8',
					'content-encoding'       => 'gzip',
					'x-content-type-options' => 'nosniff',
					'x-frame-options'        => 'SAMEORIGIN',
					'server'                 => 'Apache/2.4.41 (Ubuntu)',
					'x-powered-by'           => 'PHP/7.4.3',
				),
				Result_Factory::fixture( 'home-wordpress.html' )
			)
			->on( self::WP_HOME . 'feed/', 200, array( 'content-type' => 'application/rss+xml' ), Result_Factory::fixture( 'feed.xml' ) )
			->on( self::WP_HOME . 'readme.html', 200, array(), '<html><title>WordPress &rsaquo; ReadMe</title></html>' )
			->on( self::WP_HOME . 'wp-json/wp/v2/users', 200, array( 'x-wp-total' => '4' ), Result_Factory::fixture( 'users.json' ) )
			->on( self::WP_HOME . 'xmlrpc.php', 405, array(), 'XML-RPC server accepts POST requests only.' );
	}

	/**
	 * TXT records of the sample domain.
	 *
	 * @return callable fn( string $name ): string[]
	 */
	public static function txt_lookup(): callable {
		$records = array(
			'northwind-bakery.example' => array( 'v=spf1 include:_spf.google.com ~all' ),
		);
		return static fn( string $name ): array => $records[ $name ] ?? array();
	}

	/**
	 * A small static (non-WordPress) site on https with good headers.
	 *
	 * @param Mock_Http $http Mock.
	 * @param string    $host Host.
	 */
	public static function static_site( Mock_Http $http, string $host = 'static.example' ): void {
		$http->redirect( "http://{$host}/", "https://{$host}/" )
			->on(
				"https://{$host}/",
				200,
				array(
					'strict-transport-security' => 'max-age=63072000',
					'x-content-type-options'    => 'nosniff',
					'x-frame-options'           => 'DENY',
					'referrer-policy'           => 'no-referrer',
				),
				Result_Factory::fixture( 'home-static.html' )
			);
	}
}
