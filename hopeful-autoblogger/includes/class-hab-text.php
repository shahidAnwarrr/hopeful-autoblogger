<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Text helpers: DOM handling, style checks, Gutenberg block conversion. */
class HAB_Text {

	/** Phrases that make copy read as machine-written. Used in the prompt and as a post-check. */
	public static function cliches() {
		return array(
			"in today's fast-paced world", 'in the ever-evolving', 'in the realm of', 'delve', 'tapestry', 'testament to',
			'navigate the complexities', 'unlock the power', 'unlock your', 'game-changer', 'game changer', 'dive into',
			'it is important to note', "it's important to note", "it's worth noting", 'in conclusion', 'in summary',
			'embark on', 'journey of', 'harness the', 'leverage', 'seamless', 'elevate your', 'a plethora of',
			'bustling', 'beacon of', 'paramount', 'holistic approach', 'cornerstone', 'pivotal role', 'moreover,',
			'furthermore,', 'ultimately,', 'whether you are a', "whether you're a", 'look no further',
		);
	}

	public static function find_cliches( $html ) {
		$text  = strtolower( wp_strip_all_tags( $html ) );
		$found = array();
		foreach ( self::cliches() as $p ) {
			if ( false !== strpos( $text, $p ) ) {
				$found[] = $p;
			}
		}
		return $found;
	}

	public static function word_count( $html ) {
		return str_word_count( wp_strip_all_tags( $html ) );
	}

	/** Light mechanical clean-up of common AI punctuation tells. */
	public static function polish( $html ) {
		$html = preg_replace( '/\s*—\s*/u', ', ', $html );
		$html = str_replace( array( '’', '“', '”' ), array( "'", '"', '"' ), $html );
		$html = preg_replace( '/<p>\s*<\/p>/i', '', $html );
		return $html;
	}

	/** @return array( DOMDocument, DOMElement root ) */
	public static function load( $html ) {
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"><div id="hab-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		return array( $doc, $doc->getElementById( 'hab-root' ) );
	}

	public static function inner( DOMElement $root ) {
		$out = '';
		foreach ( $root->childNodes as $n ) {
			$out .= $root->ownerDocument->saveHTML( $n );
		}
		return $out;
	}

	public static function unwrap( DOMElement $el ) {
		while ( $el->firstChild ) {
			$el->parentNode->insertBefore( $el->firstChild, $el );
		}
		$el->parentNode->removeChild( $el );
	}

	/** Convert plain HTML into Gutenberg block markup so the editor shows native blocks. */
	public static function to_blocks( $html ) {
		list( $doc, $root ) = self::load( $html );
		if ( ! $root ) {
			return $html;
		}
		$out = '';
		foreach ( iterator_to_array( $root->childNodes ) as $n ) {
			if ( XML_TEXT_NODE === $n->nodeType ) {
				if ( '' !== trim( $n->textContent ) ) {
					$out .= "<!-- wp:paragraph -->\n<p>" . esc_html( trim( $n->textContent ) ) . "</p>\n<!-- /wp:paragraph -->\n\n";
				}
				continue;
			}
			if ( XML_ELEMENT_NODE !== $n->nodeType ) {
				continue;
			}
			$markup = $doc->saveHTML( $n );
			$tag    = strtolower( $n->nodeName );
			switch ( $tag ) {
				case 'p':
					$out .= "<!-- wp:paragraph -->\n{$markup}\n<!-- /wp:paragraph -->\n\n";
					break;
				case 'h2':
				case 'h3':
				case 'h4':
					$lvl  = (int) substr( $tag, 1 );
					$attr = 2 === $lvl ? '' : ' {"level":' . $lvl . '}';
					$out .= "<!-- wp:heading{$attr} -->\n{$markup}\n<!-- /wp:heading -->\n\n";
					break;
				case 'ul':
				case 'ol':
					$attr = 'ol' === $tag ? ' {"ordered":true}' : '';
					$out .= "<!-- wp:list{$attr} -->\n{$markup}\n<!-- /wp:list -->\n\n";
					break;
				case 'blockquote':
					$out .= "<!-- wp:quote -->\n{$markup}\n<!-- /wp:quote -->\n\n";
					break;
				case 'figure':
					$id = 0;
					if ( preg_match( '/wp-image-(\d+)/', $markup, $m ) ) {
						$id = (int) $m[1];
					}
					$out .= '<!-- wp:image {"id":' . $id . ',"sizeSlug":"large","linkDestination":"none"} -->' . "\n{$markup}\n<!-- /wp:image -->\n\n";
					break;
				case 'table':
					$out .= "<!-- wp:table -->\n<figure class=\"wp-block-table\">{$markup}</figure>\n<!-- /wp:table -->\n\n";
					break;
				default:
					$out .= "<!-- wp:html -->\n{$markup}\n<!-- /wp:html -->\n\n";
			}
		}
		return trim( $out );
	}
}
