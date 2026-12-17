<?php
/**
 * Read-only view of a fetched HTML page.
 *
 * @package WPZeroAudit
 */

namespace WPZeroAudit;

use DOMDocument;
use DOMElement;
use DOMXPath;

defined( 'ABSPATH' ) || exit;

/**
 * Parses HTML with DOMDocument (no network, errors suppressed). Nothing from the page is executed.
 */
final class Html_Page {

	/**
	 * Link rel values that load a resource (others, such as alternate or canonical, are plain links).
	 */
	private const RESOURCE_RELS = array( 'stylesheet', 'icon', 'shortcut', 'apple-touch-icon', 'preload', 'modulepreload', 'manifest' );

	/**
	 * XPath over the document.
	 *
	 * @var DOMXPath
	 */
	private DOMXPath $xpath;

	/**
	 * Constructor.
	 *
	 * @param string $html HTML.
	 */
	public function __construct( string $html ) {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		if ( '' !== trim( $html ) ) {
			$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT );
		}
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$this->xpath = new DOMXPath( $document );
	}

	/**
	 * Content of every <meta name="generator">.
	 *
	 * @return string[]
	 */
	public function generators(): array {
		return $this->attribute_values( "//meta[translate(@name,'GENERATOR','generator')='generator']", 'content' );
	}

	/**
	 * Whether <link rel="https://api.w.org/"> is present.
	 */
	public function has_api_link(): bool {
		return (bool) $this->query( "//link[@rel='https://api.w.org/']" );
	}

	/**
	 * Every src of <script>.
	 *
	 * @return string[]
	 */
	public function script_sources(): array {
		return $this->attribute_values( '//script[@src]', 'src' );
	}

	/**
	 * Every src/href of scripts, styles, links and images: used to look for /wp-content/ and /wp-includes/.
	 *
	 * @return string[]
	 */
	public function asset_urls(): array {
		return array_merge(
			$this->attribute_values( '//script[@src]', 'src' ),
			$this->attribute_values( '//link[@href]', 'href' ),
			$this->attribute_values( '//img[@src]', 'src' )
		);
	}

	/**
	 * Resources that the browser loads (not plain links): list of array{0: "<tag attr>", 1: url}.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public function resources(): array {
		$resources = array();
		$query     = '//img[@src] | //img[@srcset] | //script[@src] | //link[@href] | //iframe[@src] | //source[@src] | //source[@srcset]'
			. ' | //video[@src] | //video[@poster] | //audio[@src] | //embed[@src] | //object[@data] | //track[@src]';

		foreach ( $this->query( $query ) as $element ) {
			$tag = strtolower( $element->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMElement property.
			if ( 'link' === $tag && ! array_intersect( self::RESOURCE_RELS, $this->rels( $element ) ) ) {
				continue;
			}
			foreach ( array( 'src', 'href', 'data', 'poster', 'srcset' ) as $attribute ) {
				if ( ! $element->hasAttribute( $attribute ) ) {
					continue;
				}
				$value = trim( $element->getAttribute( $attribute ) );
				$urls  = 'srcset' === $attribute ? self::srcset_urls( $value ) : array( $value );
				foreach ( $urls as $url ) {
					if ( '' !== $url ) {
						$resources[] = array( '<' . $tag . ' ' . $attribute . '>', $url );
					}
				}
			}
		}

		return $resources;
	}

	/**
	 * External scripts in <head>: list of array{src: string, blocking: bool}.
	 *
	 * Blocking means a classic script without defer or async (type=module is deferred by default).
	 *
	 * @return array<int, array{src: string, blocking: bool}>
	 */
	public function head_scripts(): array {
		$scripts = array();
		foreach ( $this->query( '//head//script[@src]' ) as $script ) {
			$type = strtolower( trim( $script->getAttribute( 'type' ) ) );
			if ( '' !== $type && ! in_array( $type, array( 'text/javascript', 'application/javascript', 'module' ), true ) ) {
				continue;
			}
			$scripts[] = array(
				'src'      => $script->getAttribute( 'src' ),
				'blocking' => 'module' !== $type && ! $script->hasAttribute( 'defer' ) && ! $script->hasAttribute( 'async' ),
			);
		}
		return $scripts;
	}

	/**
	 * Images: list of array{src: string, sized: bool}.
	 *
	 * @return array<int, array{src: string, sized: bool}>
	 */
	public function images(): array {
		$images = array();
		foreach ( $this->query( '//img' ) as $img ) {
			$images[] = array(
				'src'   => $img->getAttribute( 'src' ),
				'sized' => '' !== trim( $img->getAttribute( 'width' ) ) && '' !== trim( $img->getAttribute( 'height' ) ),
			);
		}
		return $images;
	}

	/**
	 * Elements matching an XPath query.
	 *
	 * @param string $expression XPath.
	 * @return DOMElement[]
	 */
	private function query( string $expression ): array {
		$nodes = $this->xpath->query( $expression );
		$found = array();
		foreach ( false === $nodes ? array() : $nodes as $node ) {
			if ( $node instanceof DOMElement ) {
				$found[] = $node;
			}
		}
		return $found;
	}

	/**
	 * Attribute values of the matching elements.
	 *
	 * @param string $expression XPath.
	 * @param string $attribute  Attribute.
	 * @return string[]
	 */
	private function attribute_values( string $expression, string $attribute ): array {
		return array_map( static fn( DOMElement $el ): string => trim( $el->getAttribute( $attribute ) ), $this->query( $expression ) );
	}

	/**
	 * Lower-case rel tokens of an element.
	 *
	 * @param DOMElement $element Element.
	 * @return string[]
	 */
	private function rels( DOMElement $element ): array {
		return preg_split( '/\s+/', strtolower( trim( $element->getAttribute( 'rel' ) ) ), -1, PREG_SPLIT_NO_EMPTY );
	}

	/**
	 * URLs from a srcset attribute.
	 *
	 * @param string $srcset Attribute value.
	 * @return string[]
	 */
	private static function srcset_urls( string $srcset ): array {
		$urls = array();
		foreach ( explode( ',', $srcset ) as $candidate ) {
			$parts = preg_split( '/\s+/', trim( $candidate ), 2 );
			if ( ! empty( $parts[0] ) ) {
				$urls[] = $parts[0];
			}
		}
		return $urls;
	}
}
