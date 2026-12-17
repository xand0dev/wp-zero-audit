<?php
/**
 * Runs the fast audit (R1-R4, R5a) and builds the report of POST /wpzero/v1/audit.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use WPZeroAudit\Checks\Email_Dns_Checks;
use WPZeroAudit\Checks\Header_Checks;
use WPZeroAudit\Checks\Https_Checks;
use WPZeroAudit\Checks\Performance_Checks;
use WPZeroAudit\Checks\WordPress_Checks;
use WPZeroAudit\Checks\WordPress_Detector;

defined( 'ABSPATH' ) || exit;

/**
 * Audit runner (C10). Produces data valid against contracts/audit-result.schema.json.
 */
final class Audit_Runner {

	public const SCHEMA_VERSION = '1.0';
	public const BUDGET_MS      = 15000;
	public const PENDING        = array( 'performance.pagespeed_mobile' );

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Public IP guard.
	 *
	 * @var Public_Ip_Guard
	 */
	private Public_Ip_Guard $guard;

	/**
	 * TXT lookup for Dns_Resolver, or null for dns_get_record().
	 *
	 * @var callable|null
	 */
	private $txt_lookup;

	/**
	 * Constructor.
	 *
	 * @param Clock           $clock      Clock.
	 * @param Public_Ip_Guard $guard      Guard.
	 * @param callable|null   $txt_lookup fn( string $name ): string[]|false.
	 */
	public function __construct( Clock $clock, Public_Ip_Guard $guard, ?callable $txt_lookup = null ) {
		$this->clock      = $clock;
		$this->guard      = $guard;
		$this->txt_lookup = $txt_lookup;
	}

	/**
	 * Runs the audit. Never throws for target problems: an unreachable site gives a report with final_url null.
	 *
	 * @param Target      $target Validated target (B8 already checked by the caller).
	 * @param Budget|null $budget Budget started by the caller before its B8 check, or null to start one now.
	 * @return array<string, mixed>
	 */
	public function run( Target $target, ?Budget $budget = null ): array {
		$budget ??= new Budget( $this->clock, self::BUDGET_MS );

		$client = new Http_Client( $this->guard, $this->clock, $budget );
		$dns    = new Dns_Resolver( $this->txt_lookup, $budget );

		// http:// first: its redirect chain usually ends on the final https URL, which is then cached.
		$http_home  = $client->get( $target->origin( 'http' ) );
		$https_home = $client->get( $target->origin( 'https' ) );
		$context    = new Audit_Context( $target, $https_home, $http_home, $client, $dns );
		$home       = $context->homepage();

		if ( ! $home ) {
			$checks     = $this->unreachable_checks( $context );
			$dns_domain = $target->dns_domain;
			$detection  = array(
				'is_wordpress' => false,
				'signals'      => array(),
			);
		} else {
			// Cheap local checks and DNS first; WordPress paths (extra requests) last.
			$https       = Https_Checks::run( $context );
			$headers     = Header_Checks::run( $context );
			$performance = Performance_Checks::run( $context );
			$email       = Email_Dns_Checks::evaluate( $context );
			$dns_domain  = $email['dns_domain'];
			$detection   = WordPress_Detector::detect( $context );
			$wordpress   = WordPress_Checks::run( $context, $detection['is_wordpress'] );
			$checks      = array_merge( $https, $headers, $wordpress, $email['checks'], $performance );
		}

		$final_url = $home && strlen( $home->final_url ) <= Target::MAX_URL_LENGTH ? $home->final_url : null;

		return array(
			'schema_version'    => self::SCHEMA_VERSION,
			'target'            => array(
				'input_url'  => $target->input_url,
				'final_url'  => $final_url,
				'host'       => $home ? $context->final_host() : $target->host,
				'dns_domain' => $dns_domain,
			),
			'started_at'        => Clock::iso( $budget->started_ms ),
			'finished_at'       => Clock::iso( $this->clock->now_ms() ),
			'duration_ms'       => $budget->elapsed_ms(),
			'budget_ms'         => self::BUDGET_MS,
			'is_wordpress'      => $detection['is_wordpress'],
			'wordpress_signals' => array_slice( array_map( static fn( string $s ): string => Check::clean( $s, 200 ), $detection['signals'] ), 0, 10 ),
			'requests'          => array(
				'target'       => $client->requests_made(),
				'target_limit' => Http_Client::MAX_REQUESTS,
				'dns'          => $dns->queries(),
				'user_agent'   => Http_Client::USER_AGENT,
			),
			'checks'            => $checks,
			'pending_checks'    => self::PENDING,
			'summary'           => Check::summarise( $checks ),
		);
	}

	/**
	 * The site did not answer: https.available fails, everything else is skipped (ADR 0002).
	 *
	 * @param Audit_Context $context Context.
	 * @return array[]
	 */
	private function unreachable_checks( Audit_Context $context ): array {
		$reason = __( 'Skipped because the site did not answer over HTTPS or HTTP.', 'wp-zero-audit' );
		$checks = array( Https_Checks::available( $context ) );
		foreach ( array_slice( Check::audit_ids(), 1 ) as $id ) {
			$checks[] = Check::skipped( $id, $reason );
		}
		return $checks;
	}
}
