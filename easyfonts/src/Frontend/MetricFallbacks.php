<?php
/**
 * Metric-matched fallback fonts (zero-CLS).
 *
 * For every hosted family with extracted metrics, generates a fallback
 * @font-face that aliases a local system font but overrides its metrics
 * (size-adjust, ascent/descent/line-gap-override) so it occupies the same space
 * as the web font — eliminating layout shift during swap. The new name is then
 * added to the font stacks in the page's CSS, right after the web fonts.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Frontend;

use EasyFonts\Detect\Providers;
use EasyFonts\Detect\StylesheetFetcher;
use EasyFonts\Fonts\Registry;
use EasyFonts\Fonts\Storage;
use EasyFonts\Parser\FontMetricsReader;
use EasyFonts\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Builds + injects metric-matched fallback faces.
 */
class MetricFallbacks {

	/**
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->registry = new Registry();
	}

	/**
	 * Build the fallback faces for all families touched this request.
	 *
	 * @param array<int|string,array{family:string,weight:string,style:string}> $touched Touched fonts.
	 * @return array<string,string> Family => its fallback @font-face.
	 */
	public function build_for( array $touched ): array {
		$seen = array();
		$out  = array();

		foreach ( $touched as $item ) {
			$family = $item['family'];
			$key    = strtolower( $family );

			if ( isset( $seen[ $key ] ) || self::is_icon_font( $family ) ) {
				continue;
			}

			$seen[ $key ] = true;

			$metrics = $this->registry->metrics_for( $family );

			if ( ! $metrics ) {
				continue;
			}

			$face = $this->build_face( $family, $metrics );

			if ( '' !== $face ) {
				$out[ $family ] = $face;
			}
		}

		return $out;
	}

	/**
	 * Icon fonts have no text to stand in for.
	 *
	 * @param string $family Family.
	 * @return bool
	 */
	public static function is_icon_font( string $family ): bool {
		return (bool) preg_match( '/\b(?:icons?|symbols|emoji)\b/i', $family );
	}

	/**
	 * Add the fallback names to the font stacks of a page: in its <style> blocks
	 * and in the site's own stylesheets, which are served as a copy from then on.
	 *
	 * @param string   $html     HTML.
	 * @param string[] $families Families that have a fallback face.
	 * @param string[] $web      Every web font on the page.
	 * @return string
	 */
	public function apply( string $html, array $families, array $web ): string {
		$processor = new HtmlProcessor();
		$fetcher   = new StylesheetFetcher();
		$storage   = new Storage();
		$stack     = implode( '|', $families ) . '|' . implode( '|', $web );

		$html = $processor->rewrite_style_blocks(
			$html,
			static function ( $css ) use ( $families, $web ) {
				return self::add_to_stacks( $css, $families, $web );
			}
		)['html'];

		return $processor->rewrite_stylesheet_links(
			$html,
			static function ( $href, $attrs ) use ( $families, $web, $fetcher, $storage, $stack ) {
				$print = $fetcher->fingerprint( $href );

				if ( '' === $print || ! empty( $attrs['preload'] ) || false !== strpos( $href, 'wp-includes' ) ) {
					return null;
				}

				// Named by what goes in, so an unchanged file costs one look at the disk.
				$file = 'css/fb-' . substr( hash( 'sha256', EASYFONTS_VERSION . '|' . $href . '|' . $print . '|' . $stack ), 0, 18 ) . '.css';

				if ( $storage->exists( $file ) ) {
					$storage->keep( $file );
				} else {
					$css = (string) $fetcher->read_local( $href );
					$new = self::add_to_stacks( $css, $families, $web );

					if ( $new === $css || ! $storage->write( $file, $fetcher->absolutize_urls( $new, Providers::normalize_url( $href ) ) ) ) {
						return null;
					}
				}

				return add_query_arg( 'ver', Settings::buster(), $storage->url( $file ) );
			}
		)['html'];
	}

	/**
	 * Add fallback names to the font stacks in a piece of CSS. A name goes behind
	 * the last web font of its stack: before another one it would take over the
	 * characters that font is there for.
	 *
	 * @param string   $css      CSS.
	 * @param string[] $families Families that have a fallback face.
	 * @param string[] $web      Every web font on the page.
	 * @return string
	 */
	public static function add_to_stacks( string $css, array $families, array $web ): string {
		$name = static function ( $family ) {
			return str_replace( '\\ ', '\\s+', preg_quote( (string) $family, '/' ) );
		};

		$any = implode( '|', array_map( $name, $families ) );

		if ( '' === $any || ! preg_match( '/' . $any . '/i', $css ) ) {
			return $css;
		}

		$all  = implode( '|', array_map( $name, array_unique( array_merge( $families, $web ) ) ) );
		$item = '(["\']?)(' . $all . ')\1(?=\s*(?:,|!|$))';
		$list = '/(?:^|,)\s*' . $item . '/i';
		// In the font shorthand the first name follows the size.
		$font = '/(?:^|,\s*|[\d.][\w%.\/\-]*\s+|\)\s*|\b(?:small|medium|large|smaller|larger)\s+)' . $item . '/i';
		$keys = array_change_key_case( array_combine( $families, $families ) );

		$out = preg_replace_callback(
			'/@font-face\s*\{[^}]*+(?:\}|\z)|\/\*[^*]*+(?:\*(?!\/)[^*]*+)*+\*\/|(?<![\w-])(font-family|font|--[\w-]*font[\w-]*)(\s*:\s*)([^;{}]++)/i',
			static function ( $m ) use ( $list, $font, $keys ) {
				if ( ! isset( $m[3] ) || false !== stripos( $m[3], ' Fallback' )
					|| ! preg_match_all( 'font' === strtolower( $m[1] ) ? $font : $list, $m[3], $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
					return $m[0];
				}

				$add = '';

				foreach ( $found as $f ) {
					$key  = strtolower( (string) preg_replace( '/\s+/', ' ', $f[2][0] ) );
					$add .= '' === $add && isset( $keys[ $key ] ) ? ',"' . self::css_safe( $keys[ $key ] ) . ' Fallback"' : '';
				}

				$last = end( $found );

				return $m[1] . $m[2] . substr_replace( $m[3], $add, $last[0][1] + strlen( $last[0][0] ), 0 );
			},
			$css
		);

		return is_string( $out ) ? $out : $css;
	}

	/**
	 * Compute the override values and emit a fallback @font-face + nothing else.
	 * The fallback family is named "<Family> Fallback"; add_to_stacks() puts it to
	 * use.
	 *
	 * @param string                    $family  Family.
	 * @param array<string,float|int>   $metrics Web-font metrics.
	 * @return string
	 */
	private function build_face( string $family, array $metrics ): string {
		$units = (float) ( $metrics['unitsPerEm'] ?? 0 );

		if ( $units <= 0 ) {
			return '';
		}

		$ascent  = (float) ( $metrics['ascent'] ?? 0 );
		$descent = (float) ( $metrics['descent'] ?? 0 );
		$gap     = (float) ( $metrics['lineGap'] ?? 0 );
		$x_avg   = (float) ( $metrics['xAvgCharWidth'] ?? 0 );

		$category = $this->guess_category( $family );
		$fallback = FontMetricsReader::system_fallbacks()[ $category ];

		// size-adjust = webfont avg-width ratio / fallback avg-width ratio.
		$web_ratio = $x_avg > 0 ? ( $x_avg / $units ) : 0;
		$size_adj  = ( $web_ratio > 0 && $fallback['ratio'] > 0 ) ? ( $web_ratio / $fallback['ratio'] ) : 1.0;

		if ( $size_adj <= 0 ) {
			$size_adj = 1.0;
		}

		// Overrides are relative to the web font, scaled by size-adjust.
		$ascent_pct  = ( $ascent / ( $units * $size_adj ) ) * 100;
		$descent_pct = ( abs( $descent ) / ( $units * $size_adj ) ) * 100;
		$gap_pct     = ( $gap / ( $units * $size_adj ) ) * 100;

		// Harden against CSS-context injection: a malicious @font-face family
		// name elsewhere on the site must not be able to break out of the
		// declaration. Strip quotes/braces/semicolons before interpolation.
		$family_css   = self::css_safe( $family );
		$fallback_css = self::css_safe( (string) $fallback['local'] );

		return sprintf(
			"@font-face{font-family:'%s Fallback';src:local('%s');size-adjust:%s%%;ascent-override:%s%%;descent-override:%s%%;line-gap-override:%s%%;}\n",
			$family_css,
			$fallback_css,
			$this->fmt( $size_adj * 100 ),
			$this->fmt( $ascent_pct ),
			$this->fmt( $descent_pct ),
			$this->fmt( $gap_pct )
		);
	}

	/**
	 * Strip characters that could break out of a CSS string/declaration.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function css_safe( string $text ): string {
		return trim( str_replace( array( "'", '"', ';', '{', '}', '<', '>', "\\", "\r", "\n" ), '', $text ) );
	}

	/**
	 * Naive serif/sans/mono category guess from the family name.
	 *
	 * @param string $family Family.
	 * @return string
	 */
	private function guess_category( string $family ): string {
		$lower = strtolower( $family );

		if ( false !== strpos( $lower, 'mono' ) || false !== strpos( $lower, 'code' ) || false !== strpos( $lower, 'courier' ) ) {
			return 'monospace';
		}

		foreach ( array( 'serif', 'slab', 'georgia', 'times', 'playfair', 'merriweather', 'lora', 'pt serif', 'noto serif' ) as $hint ) {
			if ( false !== strpos( $lower, $hint ) ) {
				return 'serif';
			}
		}

		return 'sans-serif';
	}

	/**
	 * Format a percentage with up to 4 decimals, trimmed.
	 *
	 * @param float $value Value.
	 * @return string
	 */
	private function fmt( float $value ): string {
		return rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
	}
}
