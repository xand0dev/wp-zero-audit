<?php
/**
 * REST routes of wpzero/v1.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * POST /wpzero/v1/audit (C11) and POST /wpzero/v1/audit/pagespeed (C12). ADR 0002, boundaries B5, B6, B8.
 */
final class Rest_Controller {

	/**
	 * Registers the routes.
	 */
	public function register(): void {
		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/audit',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'audit' ),
				'permission_callback' => array( $this, 'can_audit' ),
				'args'                => self::args(),
			)
		);
		register_rest_route(
			Plugin::REST_NAMESPACE,
			'/audit/pagespeed',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'pagespeed' ),
				'permission_callback' => array( $this, 'can_audit' ),
				'args'                => self::args(),
			)
		);
	}

	/**
	 * POST /audit/pagespeed. Stateless: validates url and consent and checks B8 again (ADR 0002).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function pagespeed( WP_REST_Request $request ) {
		$target = self::prepare_target( $request );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		return rest_ensure_response( ( new Pagespeed_Client( Services::clock() ) )->run( $target ) );
	}

	/**
	 * Only administrators (B6). Core turns false into 401 for guests and 403 for logged-in users.
	 */
	public function can_audit(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * POST /audit.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function audit( WP_REST_Request $request ) {
		// The 15 s budget covers the first B8 lookup too (B9): it starts before prepare_target().
		$clock  = Services::clock();
		$budget = new Budget( $clock, Audit_Runner::BUDGET_MS );

		$target = self::prepare_target( $request );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$runner = new Audit_Runner( $clock, Services::guard(), Services::txt_lookup() );

		return rest_ensure_response( $runner->run( $target, $budget ) );
	}

	/**
	 * Request arguments, mirroring contracts/audit-request.schema.json.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		return array(
			'url'     => array(
				'description'       => __( 'Target URL. A missing scheme is treated as https://.', 'wp-zero-audit' ),
				'type'              => 'string',
				'required'          => true,
				'minLength'         => 1,
				'maxLength'         => Target::MAX_URL_LENGTH,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => array( self::class, 'sanitize_url' ),
			),
			'consent' => array(
				'description'       => __( 'The "I own this site or have permission to audit it" checkbox.', 'wp-zero-audit' ),
				'type'              => 'boolean',
				'required'          => true,
				'validate_callback' => array( self::class, 'validate_consent' ),
				'sanitize_callback' => array( self::class, 'sanitize_consent' ),
			),
		);
	}

	/**
	 * Accepts only a real JSON boolean. Core's boolean validation would also accept "true", 1 and "1" (B5).
	 *
	 * @param mixed  $value Raw value.
	 * @param mixed  $request Request (unused).
	 * @param string $param Parameter name.
	 * @return true|WP_Error
	 */
	public static function validate_consent( $value, $request, string $param ) {
		unset( $request );
		if ( is_bool( $value ) ) {
			return true;
		}
		return new WP_Error(
			'rest_invalid_type',
			/* translators: %s: parameter name. */
			sprintf( __( '%s must be the JSON value true.', 'wp-zero-audit' ), $param ),
			array( 'param' => $param )
		);
	}

	/**
	 * Keeps the boolean as is: no coercion of strings or numbers to true.
	 *
	 * @param mixed $value Validated value.
	 */
	public static function sanitize_consent( $value ): bool {
		return true === $value;
	}

	/**
	 * Sanitises the URL: trims and drops control characters. Full validation is in Target (esc_url_raw would add http://).
	 *
	 * @param mixed $value Raw value.
	 */
	public static function sanitize_url( $value ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $value ) );
	}

	/**
	 * Consent, URL syntax and public-IP check, in this order: nothing leaves the server before consent (B5).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Target|WP_Error
	 */
	public static function prepare_target( WP_REST_Request $request ) {
		if ( true !== $request->get_param( 'consent' ) ) {
			return new WP_Error(
				'wpzero_consent_required',
				__( 'Confirm that you own this site or have permission to audit it.', 'wp-zero-audit' ),
				array( 'status' => 400 )
			);
		}

		$target = Target::from_input( (string) $request->get_param( 'url' ) );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$public = Services::guard()->check_host( $target->host );
		// A host that does not resolve is reported as unreachable (200), not as a request error (ADR 0002).
		if ( is_wp_error( $public ) && 'wpzero_target_unresolved' !== $public->get_error_code() ) {
			return $public;
		}

		return $target;
	}
}
