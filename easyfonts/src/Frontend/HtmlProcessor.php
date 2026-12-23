<?php
/**
 * HTML manipulation backed by WordPress's native HTML API.
 *
 * Link discovery/rewriting goes through WP_HTML_Tag_Processor (a real
 * tokenizer — no catastrophic backtracking). Operations the tokenizer can't do
 * in core (reading <style> text, deleting nodes) use tightly-scoped helpers.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Frontend;

use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Reliable HTML read/rewrite helpers.
 */
class HtmlProcessor {

	/**
	 * Is WordPress's HTML API available? (WP 6.2+.) When it isn't, every method
	 * here fails open — returning the HTML unchanged — so a missing core class can
	 * never fatal inside the output buffer and white-screen the site.
	 *
	 * @return bool
	 */
	private function api_ready(): bool {
		return class_exists( '\\WP_HTML_Tag_Processor' );
	}

	/**
	 * Iterate every <link rel="stylesheet"> — and rel="preload" as="style", which
	 * pages turn into a stylesheet by script — letting a callback change it.
	 *
	 * @param string   $html     HTML.
	 * @param callable $callback fn(string $href, array $attrs): string|array|null — a new href,
	 *                           array( 'html' => … ) to replace the whole tag, or null to skip.
	 * @return array{html:string,changed:bool}
	 */
	public function rewrite_stylesheet_links( string $html, callable $callback ): array {
		if ( ! $this->api_ready() ) {
			return array( 'html' => $html, 'changed' => false );
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		$changed   = false;
		$replace   = array();

		while ( $processor->next_tag( array( 'tag_name' => 'LINK' ) ) ) {
			$rel     = (string) $processor->get_attribute( 'rel' );
			$preload = false === stripos( $rel, 'stylesheet' );

			if ( $preload && ( false === stripos( $rel, 'preload' ) || 'style' !== strtolower( (string) $processor->get_attribute( 'as' ) ) ) ) {
				continue;
			}

			$href = $processor->get_attribute( 'href' );

			if ( ! is_string( $href ) || '' === $href ) {
				continue;
			}

			$attrs = array(
				'id'      => $processor->get_attribute( 'id' ),
				'media'   => $processor->get_attribute( 'media' ),
				'onload'  => $processor->get_attribute( 'onload' ),
				'preload' => $preload,
			);

			$new = $callback( $href, $attrs );

			if ( is_array( $new ) ) {
				// The tokenizer can't replace a node, so mark it and swap it below.
				$replace[] = (string) $new['html'];
				$processor->set_attribute( 'data-easyfonts-replace', (string) ( count( $replace ) - 1 ) );
				$changed = true;
			} elseif ( is_string( $new ) && $new !== $href ) {
				$processor->set_attribute( 'href', $new );
				// Both described the original file.
				$processor->remove_attribute( 'integrity' );
				$processor->remove_attribute( 'crossorigin' );
				$changed = true;
			}
		}

		$updated = $processor->get_updated_html();

		if ( ! empty( $replace ) ) {
			// If PCRE bails, keep the tokenized HTML rather than blanking the document.
			$swapped = preg_replace_callback(
				'#<link\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>\s*#i',
				static function ( $m ) use ( $replace ) {
					if ( ! preg_match( '/\sdata-easyfonts-replace="(\d+)"/', $m[0], $n ) ) {
						return $m[0];
					}

					$html = $replace[ (int) $n[1] ] ?? '';

					return '' === $html ? '' : $html . "\n";
				},
				$updated
			);
			$updated = is_string( $swapped ) ? $swapped : $updated;
		}

		return array(
			'html'    => $updated,
			'changed' => $changed,
		);
	}

	/**
	 * Process the CSS contents of each <style> block.
	 *
	 * @param string   $html     HTML.
	 * @param callable $callback fn(string $css): ?string — return new CSS or null to leave unchanged.
	 * @return array{html:string,changed:bool}
	 */
	public function rewrite_style_blocks( string $html, callable $callback ): array {
		$changed = false;

		// Not a regex: one that spans <style>…</style> backtracks (and on
		// PCRE2+JIT can crash the process) over the megabyte-sized inline CSS that
		// page builders emit, which silently blanked the page.
		$max    = (int) apply_filters( 'easyfonts_max_style_block', 2 * 1024 * 1024 );
		$out    = '';
		$offset = 0;

		if ( false === stripos( $html, '<style' ) ) {
			return array( 'html' => $html, 'changed' => false );
		}

		foreach ( $this->scan( $html )['styles'] as list( $start, $end ) ) {
			$content = substr( $html, $start, $end - $start );

			if ( strlen( $content ) > $max ) {
				continue;
			}

			$new = $callback( $content );

			if ( is_string( $new ) && $new !== $content ) {
				$changed = true;
				$out    .= substr( $html, $offset, $start - $offset ) . $new;
				$offset  = $end;
			}
		}

		$out .= substr( $html, $offset );

		return array(
			'html'    => $out,
			'changed' => $changed,
		);
	}

	/**
	 * Find the page's real <style> contents, </head> and <body>: not the ones
	 * written inside a comment, script, textarea or attribute value. Walks the
	 * markup once, tag by tag, the way a browser does.
	 *
	 * @param string $html      HTML.
	 * @param bool   $head_only Stop at </head> or <body>.
	 * @return array{styles:array<int,array{0:int,1:int}>,head:int|false}
	 */
	private function scan( string $html, bool $head_only = false ): array {
		$found = array( 'styles' => array(), 'head' => false );
		$lower = strtolower( $html );
		$len   = strlen( $html );
		$pos   = 0;

		while ( $pos < $len && false !== ( $lt = strpos( $html, '<', $pos ) ) ) {
			if ( 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				$end = strpos( $html, '-->', $lt + 2 );

				if ( false === $end ) {
					break;
				}

				$pos = $end + 3;
				continue;
			}

			$closing = '/' === ( $html[ $lt + 1 ] ?? '' ) ? 1 : 0;
			$at      = $lt + 1 + $closing;

			if ( ! ctype_alpha( $html[ $at ] ?? '' ) ) {
				$pos = $lt + 1;
				continue;
			}

			$size = strcspn( $html, " \t\r\n\f/>", $at );
			$name = substr( $lower, $at, $size );

			// The end of the tag: the first ">" that isn't in a quoted value.
			$gt = $at + $size;

			while ( true ) {
				$gt += strcspn( $html, '>"\'', $gt );

				if ( $gt >= $len ) {
					break 2;
				}

				if ( '>' === $html[ $gt ] ) {
					break;
				}

				// A quote opens a value only right after "=".
				$before = $gt - 1;

				while ( ctype_space( $html[ $before ] ) ) {
					$before--;
				}

				$gt = '=' === $html[ $before ] ? strpos( $html, $html[ $gt ], $gt + 1 ) : $gt;

				if ( false === $gt ) {
					break 2;
				}

				$gt++;
			}

			$pos = $gt + 1;

			if ( false === $found['head'] && ( $closing ? 'head' === $name : 'body' === $name ) ) {
				$found['head'] = $lt;
			}

			if ( $head_only && false !== $found['head'] ) {
				break;
			}

			// These hold text, not tags, up to their own closing tag.
			if ( ! $closing && in_array( $name, array( 'style', 'script', 'textarea', 'title', 'iframe', 'xmp', 'noembed', 'noframes' ), true ) ) {
				$end = $pos;

				do {
					$end = strpos( $lower, '</' . $name, $end );

					if ( false === $end ) {
						break 2;
					}

					$end += 2 + $size;
				} while ( isset( $html[ $end ] ) && false === strpos( " \t\r\n\f/>", $html[ $end ] ) );

				$end -= 2 + $size;

				if ( 'style' === $name ) {
					$found['styles'][] = array( $pos, $end );
				}

				$pos = $end;
			}
		}

		return $found;
	}

	/**
	 * Remove Google-font resource hints (preconnect / dns-prefetch / preload).
	 *
	 * @param string   $html     HTML.
	 * @param string[] $domains  Domains to strip hints for.
	 * @return array{html:string,changed:bool}
	 */
	public function strip_font_hints( string $html, array $domains ): array {
		if ( ! $this->api_ready() ) {
			return array( 'html' => $html, 'changed' => false );
		}

		$input     = $html;
		$processor = new WP_HTML_Tag_Processor( $html );
		$remove    = array();

		// Identify offending hint tags by their href (read pass).
		while ( $processor->next_tag( array( 'tag_name' => 'LINK' ) ) ) {
			$rel = strtolower( (string) $processor->get_attribute( 'rel' ) );

			if ( ! in_array( $rel, array( 'preconnect', 'dns-prefetch', 'preload' ), true ) ) {
				continue;
			}

			$href = (string) $processor->get_attribute( 'href' );

			foreach ( $domains as $domain ) {
				if ( false !== strpos( $href, $domain ) ) {
					// Neutralise: blank the href + rel so the hint is inert.
					$processor->set_attribute( 'href', '' );
					$processor->set_attribute( 'rel', 'easyfonts-removed' );
					$remove[] = true;
					break;
				}
			}
		}

		$html = $processor->get_updated_html();

		// Physically drop the neutralised tags. If PCRE bails, fall back to the
		// input HTML rather than returning '' (which would blank the page).
		$cleaned = preg_replace( '/<link\b[^>]*\brel=([\'"])easyfonts-removed\1[^>]*>\s*/i', '', $html );

		if ( null === $cleaned ) {
			return array( 'html' => $input, 'changed' => false );
		}

		return array(
			'html'    => $cleaned,
			'changed' => ! empty( $remove ),
		);
	}

	/**
	 * Insert a snippet at the end of the head: before </head>, or — both tags are
	 * optional in HTML — before <body>, or else at the first tag that can't be in
	 * a head.
	 *
	 * @param string $html    HTML.
	 * @param string $snippet Snippet.
	 * @return string
	 */
	public function before_head_close( string $html, string $snippet ): string {
		$pos = $this->scan( $html, true )['head'];

		if ( false === $pos && preg_match(
			'#\A(?:\s++|<!--.*?-->|<!doctype[^>]*+>|</?(?:html|head|meta|link|base)\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>|<(title|style|script|noscript|template)\b[^>]*+>.*?</\1\s*+>)*+#is',
			$html,
			$m
		) ) {
			$pos = strlen( $m[0] );
		}

		if ( false === $pos ) {
			return $html;
		}

		return substr_replace( $html, $snippet . "\n", $pos, 0 );
	}
}
