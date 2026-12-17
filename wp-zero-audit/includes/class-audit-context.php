<?php
/**
 * Everything the checks may read during one audit.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

defined( 'ABSPATH' ) || exit;

/**
 * Shared state of one audit. Checks read the already fetched responses; the few extra whitelisted
 * paths (WordPress checks) go through the same Http_Client, so limits and cache stay shared.
 */
final class Audit_Context {

	/**
	 * Parsed homepage, built on first use.
	 *
	 * @var Html_Page|null
	 */
	private ?Html_Page $page = null;

	/**
	 * Constructor.
	 *
	 * @param Target            $target     Target.
	 * @param Http_Result|null  $https_home GET https://host/ with redirects.
	 * @param Http_Result|null  $http_home  GET http://host/ with redirects.
	 * @param Http_Client|null  $client     Client for extra whitelisted paths.
	 * @param Dns_Resolver|null $dns        DNS resolver.
	 */
	public function __construct(
		public readonly Target $target,
		public readonly ?Http_Result $https_home,
		public readonly ?Http_Result $http_home,
		public readonly ?Http_Client $client = null,
		public readonly ?Dns_Resolver $dns = null
	) {
	}

	/**
	 * The homepage the other checks read: the HTTPS answer if it stayed on https, else the HTTP answer.
	 */
	public function homepage(): ?Http_Result {
		if ( $this->https_home && $this->https_home->ok() && $this->https_home->is_https() ) {
			return $this->https_home;
		}
		if ( $this->http_home && $this->http_home->ok() ) {
			return $this->http_home;
		}
		if ( $this->https_home && $this->https_home->ok() ) {
			return $this->https_home;
		}
		return null;
	}

	/**
	 * Parsed homepage HTML (empty page if unreachable).
	 */
	public function page(): Html_Page {
		if ( null === $this->page ) {
			$home       = $this->homepage();
			$this->page = new Html_Page( $home ? $home->body : '' );
		}
		return $this->page;
	}

	/**
	 * Origin of the final homepage URL: scheme://host/ (where the whitelisted paths are requested).
	 */
	public function origin(): string {
		$home = $this->homepage();
		if ( ! $home ) {
			return $this->target->input_url;
		}
		$parts = wp_parse_url( $home->final_url );
		$host  = (string) ( $parts['host'] ?? $this->target->host );

		return strtolower( (string) ( $parts['scheme'] ?? 'https' ) ) . '://' . strtolower( $host ) . '/';
	}

	/**
	 * Domain for SPF/DMARC: the final host without www. (contracts: target.dns_domain).
	 */
	public function dns_domain(): string {
		return Target::domain_for_host( $this->final_host() );
	}

	/**
	 * Host of the final homepage URL.
	 */
	public function final_host(): string {
		$home = $this->homepage();
		$host = $home ? (string) wp_parse_url( $home->final_url, PHP_URL_HOST ) : '';
		return '' === $host ? $this->target->host : strtolower( trim( $host, '[]' ) );
	}
}
