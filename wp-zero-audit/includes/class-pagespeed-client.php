<?php
/**
 * Google PageSpeed Insights (mobile) for POST /wpzero/v1/audit/pagespeed.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

defined( 'ABSPATH' ) || exit;

/**
 * One keyless request to the PageSpeed Insights API with a 25 s timeout (C12; R5b, B9).
 * Rate limit, timeout or any API error give a skipped check with metrics null, never an HTTP error.
 * The target itself is never requested here: Google fetches it.
 */
final class Pagespeed_Client {

	public const API        = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
	public const TIMEOUT_MS = 25000;
	private const ID        = 'performance.pagespeed_mobile';

	/**
	 * Performance score (0-100) at or above this gives pass.
	 */
	public const SCORE_PASS_MIN = 90;

	/**
	 * Performance score at or above this (and below SCORE_PASS_MIN) gives warn; below it gives fail.
	 */
	public const SCORE_WARN_MIN = 50;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Clock.
	 */
	public function __construct( Clock $clock ) {
		$this->clock = $clock;
	}

	/**
	 * Runs PageSpeed for the target homepage.
	 *
	 * @param Target $target Validated target.
	 * @return array<string, mixed> Data valid against contracts/pagespeed-result.schema.json.
	 */
	public function run( Target $target ): array {
		$started = $this->clock->now_ms();
		$api_url = self::API . '?url=' . rawurlencode( $target->input_url ) . '&strategy=mobile';

		$response = wp_remote_get(
			$api_url,
			array(
				'timeout'     => self::TIMEOUT_MS / 1000,
				'redirection' => 0,
				'user-agent'  => Http_Client::USER_AGENT,
			)
		);

		$final_url = null;
		if ( is_wp_error( $response ) ) {
			$check = $this->skipped_for_transport( $response->get_error_message(), $api_url );
		} else {
			$status = (int) wp_remote_retrieve_response_code( $response );
			$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( 200 === $status && is_array( $data ) ) {
				$check     = $this->from_lighthouse( $data, $api_url );
				$final_url = null === $check['metrics'] ? null : self::final_url( $data );
			} else {
				$check = $this->skipped_for_status( $status, $data, $api_url );
			}
		}

		$finished = $this->clock->now_ms();

		return array(
			'schema_version' => Audit_Runner::SCHEMA_VERSION,
			'target'         => array(
				'input_url'  => $target->input_url,
				'final_url'  => $final_url,
				'host'       => $target->host,
				'dns_domain' => $target->dns_domain,
			),
			'started_at'     => Clock::iso( $started ),
			'finished_at'    => Clock::iso( $finished ),
			'duration_ms'    => max( 0, $finished - $started ),
			'budget_ms'      => self::TIMEOUT_MS,
			'requests'       => array(
				'pagespeed' => 1,
				'target'    => 0,
			),
			'checks'         => array( $check ),
		);
	}

	/**
	 * Check from a Lighthouse result.
	 *
	 * @param array  $data    Decoded API answer.
	 * @param string $api_url Source.
	 */
	private function from_lighthouse( array $data, string $api_url ): array {
		$lighthouse = $data['lighthouseResult'] ?? array();
		$score      = $lighthouse['categories']['performance']['score'] ?? null;
		$audits     = $lighthouse['audits'] ?? array();
		$values     = array();
		foreach ( array( 'largest-contentful-paint', 'cumulative-layout-shift', 'total-blocking-time', 'total-byte-weight' ) as $audit ) {
			$values[ $audit ] = $audits[ $audit ]['numericValue'] ?? null;
		}

		if ( ! is_numeric( $score ) || in_array( null, array_map( static fn( $v ) => is_numeric( $v ) ? $v : null, $values ), true ) ) {
			return self::skipped( __( 'PageSpeed Insights API answered without a performance score.', 'wp-zero-audit' ), array(), $api_url );
		}

		$metrics = array(
			'performance_score' => max( 0, min( 100, (int) round( (float) $score * 100 ) ) ),
			'lcp_ms'            => max( 0, (int) round( (float) $values['largest-contentful-paint'] ) ),
			'cls'               => max( 0, round( (float) $values['cumulative-layout-shift'], 3 ) ),
			'tbt_ms'            => max( 0, (int) round( (float) $values['total-blocking-time'] ) ),
			'page_weight_bytes' => max( 0, (int) round( (float) $values['total-byte-weight'] ) ),
		);

		$points = $metrics['performance_score'];
		$status = $points >= self::SCORE_PASS_MIN ? Check::PASS : ( $points >= self::SCORE_WARN_MIN ? Check::WARN : Check::FAIL );

		$check = Check::result(
			self::ID,
			$status,
			sprintf(
				/* translators: 1: performance score 0-100, 2: pass minimum, 3: warn minimum, 4: warn maximum, 5: fail limit. */
				__( 'Mobile performance score is %1$d/100 (pass >= %2$d, warn %3$d-%4$d, fail < %5$d).', 'wp-zero-audit' ),
				$points,
				self::SCORE_PASS_MIN,
				self::SCORE_WARN_MIN,
				self::SCORE_PASS_MIN - 1,
				self::SCORE_WARN_MIN
			),
			array(
				array( __( 'Performance score', 'wp-zero-audit' ), (string) $points ),
				array( __( 'Largest Contentful Paint', 'wp-zero-audit' ), number_format( $metrics['lcp_ms'] / 1000, 1, '.', '' ) . ' s' ),
				array( __( 'Cumulative Layout Shift', 'wp-zero-audit' ), number_format( $metrics['cls'], 2, '.', '' ) ),
				array( __( 'Total Blocking Time', 'wp-zero-audit' ), $metrics['tbt_ms'] . ' ms' ),
				array( __( 'Page weight', 'wp-zero-audit' ), number_format( $metrics['page_weight_bytes'] / 1048576, 1, '.', '' ) . ' MB' ),
			),
			array( $api_url ),
			__( 'Start with the largest wins: compress and resize the hero image (LCP), defer render-blocking scripts (TBT), and set image dimensions (CLS).', 'wp-zero-audit' )
		);
		$check['metrics'] = $metrics;

		return $check;
	}

	/**
	 * Skipped check for a transport error (timeout and others).
	 *
	 * @param string $message Error message.
	 * @param string $api_url Source.
	 */
	private function skipped_for_transport( string $message, string $api_url ): array {
		$timed_out = false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'cURL error 28' );
		$summary   = $timed_out
			? __( 'PageSpeed Insights API did not answer within 25 s. Try again later.', 'wp-zero-audit' )
			: __( 'The request to the PageSpeed Insights API failed.', 'wp-zero-audit' );

		return self::skipped( $summary, array( array( __( 'API response', 'wp-zero-audit' ), $message ) ), $api_url );
	}

	/**
	 * Skipped check for an HTTP error or unreadable answer.
	 *
	 * @param int    $status  HTTP status.
	 * @param mixed  $data    Decoded body.
	 * @param string $api_url Source.
	 */
	private function skipped_for_status( int $status, $data, string $api_url ): array {
		$items = array( array( __( 'API response', 'wp-zero-audit' ), Check::status_text( $status ) ) );

		if ( 429 === $status ) {
			return self::skipped( __( 'PageSpeed Insights API answered 429 (rate limit for keyless requests). Try again in a few minutes.', 'wp-zero-audit' ), $items, $api_url );
		}
		if ( 200 === $status ) {
			return self::skipped( __( 'PageSpeed Insights API answered with data that could not be read.', 'wp-zero-audit' ), $items, $api_url );
		}
		if ( $status >= 300 && $status < 400 ) {
			/* translators: %d: HTTP status code. */
			return self::skipped( sprintf( __( 'PageSpeed Insights API answered with a redirect (HTTP %d); redirects are not followed.', 'wp-zero-audit' ), $status ), $items, $api_url );
		}
		if ( is_array( $data ) && isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ) {
			$items[] = array( __( 'API message', 'wp-zero-audit' ), $data['error']['message'] );
		}

		/* translators: %d: HTTP status code. */
		return self::skipped( sprintf( __( 'PageSpeed Insights API answered %d.', 'wp-zero-audit' ), $status ), $items, $api_url );
	}

	/**
	 * Skipped PageSpeed check with metrics null.
	 *
	 * @param string $summary Reason.
	 * @param array  $items   Items.
	 * @param string $api_url Source.
	 */
	private static function skipped( string $summary, array $items, string $api_url ): array {
		$check            = Check::result( self::ID, Check::SKIPPED, $summary, $items, array( $api_url ) );
		$check['metrics'] = null;
		return $check;
	}

	/**
	 * The URL PageSpeed measured, if it is a valid http(s) URL.
	 *
	 * @param array $data Decoded API answer.
	 */
	private static function final_url( array $data ): ?string {
		$url = $data['lighthouseResult']['finalDisplayedUrl'] ?? $data['lighthouseResult']['finalUrl'] ?? null;
		if ( ! is_string( $url ) || strlen( $url ) > Target::MAX_URL_LENGTH || ! preg_match( '#^https?://[^\s]+$#i', $url ) ) {
			return null;
		}
		return $url;
	}
}
