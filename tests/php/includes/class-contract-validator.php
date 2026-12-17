<?php
/**
 * Test helper: validates REST responses against contracts/*.schema.json with opis/json-schema (ADR 0002).
 *
 * @package WPZeroAudit
 */

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- test helper, never loaded by the plugin.

/**
 * Contract validator.
 */
class Contract_Validator {

	public const AUDIT_RESULT     = 'urn:wpzero:contracts:audit-result:1.0';
	public const PAGESPEED_RESULT = 'urn:wpzero:contracts:pagespeed-result:1.0';
	public const AUDIT_REQUEST    = 'urn:wpzero:contracts:audit-request:1.0';

	/**
	 * Shared validator.
	 *
	 * @var Validator|null
	 */
	private static ?Validator $validator = null;

	/**
	 * Validates data (arrays are converted to JSON objects).
	 *
	 * @param mixed  $data   Data.
	 * @param string $schema Schema id.
	 * @return string[] Errors; empty when valid.
	 */
	public static function errors( $data, string $schema ): array {
		$json   = json_decode( (string) wp_json_encode( $data ) );
		$result = self::validator()->validate( $json, $schema );
		if ( $result->isValid() ) {
			return array();
		}

		$errors = array();
		foreach ( ( new ErrorFormatter() )->format( $result->error() ) as $pointer => $messages ) {
			$errors[] = $pointer . ': ' . implode( '; ', (array) $messages );
		}
		return $errors;
	}

	/**
	 * Validator with all contract files registered by $id.
	 */
	private static function validator(): Validator {
		if ( null === self::$validator ) {
			$dir             = dirname( __DIR__, 3 ) . '/contracts/';
			self::$validator = new Validator();
			self::$validator->setMaxErrors( 10 );
			self::$validator->resolver()
				->registerFile( self::AUDIT_RESULT, $dir . 'audit-result.schema.json' )
				->registerFile( self::PAGESPEED_RESULT, $dir . 'pagespeed-result.schema.json' )
				->registerFile( self::AUDIT_REQUEST, $dir . 'audit-request.schema.json' );
		}
		return self::$validator;
	}
}
