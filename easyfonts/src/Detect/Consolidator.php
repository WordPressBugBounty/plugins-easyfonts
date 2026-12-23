<?php
/**
 * Consolidator — the aggregate-and-replace engine.
 *
 * Instead of rewriting font URLs in place (which left protocol-relative URLs
 * behind, created @import chains, and produced malformed CSS), this runs ONE
 * pass that:
 *
 *   1. COLLECT  — find every Google/Bunny font source: <link> tags, inline
 *                 <style> (@import + remote @font-face), same-origin and external
 *                 CSS files, JS web-font loaders and links added at runtime.
 *   2. RESOLVE  — per source: parse it into normalized variants, filter by subset
 *                 and download each unique woff2 once. A source that resolves is
 *                 taken out of the page; one that can't be fetched stays as it is.
 *   3. HOST     — build ONE clean local stylesheet (correct font-display
 *                 placement) and register what it contains.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Detect;

use EasyFonts\Fonts\Downloader;
use EasyFonts\Fonts\Registry;
use EasyFonts\Fonts\Storage;
use EasyFonts\Fonts\UsageTracker;
use EasyFonts\Frontend\HtmlProcessor;
use EasyFonts\Parser\FontFaceParser;
use EasyFonts\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Detects, consolidates, and locally hosts web fonts.
 */
class Consolidator {

	/**
	 * @var FontFaceParser
	 */
	private FontFaceParser $parser;

	/**
	 * @var Downloader
	 */
	private Downloader $downloader;

	/**
	 * @var Storage
	 */
	private Storage $storage;

	/**
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * @var StylesheetFetcher
	 */
	private StylesheetFetcher $fetcher;

	/**
	 * @var HtmlProcessor
	 */
	private HtmlProcessor $html;

	/**
	 * Faces for the consolidated stylesheet: identity => [rule, family, weight, style].
	 *
	 * @var array<string,array<string,string>>
	 */
	private array $faces = array();

	/**
	 * Provider stylesheets resolved so far this request (see provider_sheet()).
	 *
	 * @var array<string,array{faces:array,rest:string}|null>
	 */
	private array $sheets = array();

	/**
	 * Registry rows for the variants seen this request, by variant key.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $rows = array();

	/**
	 * Fonts the user switched off (see Registry::switched_off()).
	 *
	 * @var array{families:array<string,bool>,faces:array<string,bool>}|null
	 */
	private ?array $off = null;

	/**
	 * Did this request replace or remove any font source?
	 *
	 * @var bool
	 */
	private bool $replaced = false;

	/**
	 * Is anything on this page still loaded from a provider?
	 *
	 * @var bool
	 */
	private bool $kept = false;

	/**
	 * Detector ids that contributed at least one source (for Auto-Config).
	 *
	 * @var array<string,bool>
	 */
	private array $contributed = array();

	/**
	 * Set true when an enabled variant the page needs is NOT yet cached and we
	 * couldn't download it on this request (visitor render = downloads disabled,
	 * or warm-budget exhausted). When true, run() leaves the page untouched and
	 * signals a background warm so the cache fills off the render path.
	 *
	 * @var bool
	 */
	private bool $missing = false;

	/**
	 * Font binaries downloaded so far this request (warm-budget counter).
	 *
	 * @var int
	 */
	private int $dl_count = 0;

	/**
	 * Monotonic start time of the first download this request (warm budget).
	 *
	 * @var float
	 */
	private float $dl_started = 0.0;

	/**
	 * Lowercased families the beacon has CONFIRMED as loaded-but-never-rendered
	 * on the current route — the only families page scoping drops. A font that
	 * hasn't been measured yet (newly declared, just added/replaced) is NOT in
	 * here, so it always loads until a beacon has judged it. See set_page_scope().
	 *
	 * @var array<string,bool>
	 */
	private array $scope_out = array();

	/**
	 * Whether the current route has been measured by a beacon. When false we
	 * never scope (the scope-out set is empty anyway); kept so the page-scope
	 * feature can be filtered off wholesale.
	 *
	 * @var bool
	 */
	private bool $route_measured = false;

	/**
	 * Provide the per-route scope-out set before run(). A declared font whose
	 * family is listed here is left out of THIS page's stylesheet (the beacon
	 * measured it loaded but it never rendered here). The font stays registered
	 * and is still hosted for the routes that use it.
	 *
	 * @param array<string,bool> $scope_out Lowercased family => true.
	 * @param bool               $measured  Route has beacon data.
	 * @return void
	 */
	public function set_page_scope( array $scope_out, bool $measured ): void {
		$this->scope_out      = $scope_out;
		$this->route_measured = $measured;
	}

	/**
	 * True when the most recent run found enabled fonts that aren't cached yet
	 * and downloads were disabled (visitor render) — i.e. a background warm is
	 * needed. Read by the output buffer to spawn a non-blocking loopback.
	 *
	 * @var bool
	 */
	private static bool $needs_warm = false;

	/**
	 * True when the most recent run actually committed a localization (a
	 * consolidated stylesheet and/or an in-place local stylesheet rewrite). The
	 * output buffer uses this to decide whether to inject head markup / strip
	 * resource hints.
	 *
	 * @var bool
	 */
	private static bool $localized = false;

	/**
	 * Whether the page still loads something from a provider after the most
	 * recent run (a source that couldn't be fetched keeps its original link).
	 *
	 * @var bool
	 */
	private static bool $uses_provider = false;

	/**
	 * Provider stylesheet URLs the most recent run hosted, for the async
	 * blocker: only these may be blocked in the browser.
	 *
	 * @var array<string,bool>
	 */
	private static array $hosted_urls = array();

	/**
	 * Variants hosted this request (for fallbacks + usage logging).
	 *
	 * @var array<int,array{family:string,weight:string,style:string}>
	 */
	private static array $touched = array();

	/**
	 * Consolidated stylesheet URL produced by the most recent run ('' if none).
	 *
	 * @var string
	 */
	private static string $stylesheet_url = '';

	/**
	 * Cache-relative path of the consolidated stylesheet from the most recent
	 * run ('' if none). Used by the output buffer to inline the CSS.
	 *
	 * @var string
	 */
	private static string $stylesheet_file = '';

	/**
	 * Fonts touched this request.
	 *
	 * @return array<int,array{family:string,weight:string,style:string}>
	 */
	public static function touched(): array {
		return self::$touched;
	}

	/**
	 * Does the current page need a background cache-warm? True when an enabled
	 * font isn't cached yet and downloads were disabled for this (visitor)
	 * render.
	 *
	 * @return bool
	 */
	public static function needs_warm(): bool {
		return self::$needs_warm;
	}

	/**
	 * Does the page still load something from a provider?
	 *
	 * @return bool
	 */
	public static function uses_provider(): bool {
		return self::$uses_provider;
	}

	/**
	 * Provider stylesheet URLs hosted on this page.
	 *
	 * @return string[]
	 */
	public static function hosted_urls(): array {
		return array_keys( self::$hosted_urls );
	}

	/**
	 * Did the most recent run commit a localization (so the output buffer should
	 * inject preloads/fallbacks and strip provider hints)?
	 *
	 * @return bool
	 */
	public static function localized(): bool {
		return self::$localized;
	}

	/**
	 * Consolidated stylesheet URL from the most recent run.
	 *
	 * @return string
	 */
	public static function stylesheet_url(): string {
		return self::$stylesheet_url;
	}

	/**
	 * Cache-relative path of the consolidated stylesheet from the most recent
	 * run ('' if none).
	 *
	 * @return string
	 */
	public static function stylesheet_file(): string {
		return self::$stylesheet_file;
	}

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->parser     = new FontFaceParser();
		$this->downloader = new Downloader();
		$this->storage    = new Storage();
		$this->registry   = new Registry();
		$this->fetcher    = new StylesheetFetcher();
		$this->html       = new HtmlProcessor();
	}

	/**
	 * Run the full consolidation pass over a document.
	 *
	 * Transactional + fail-safe: detection/rewriting happens on a working copy.
	 * If any needed font isn't cached yet and downloads are disabled for this
	 * request (a normal visitor render never downloads — that's what used to
	 * stall and white-screen the site), the ORIGINAL page is returned unchanged
	 * (so the original Google Fonts keep working — no FOUC, no missing text) and
	 * a background warm is flagged. A source that a warm already tried and could
	 * not get keeps its original link; the others are still replaced.
	 *
	 * @param string $html  Full HTML.
	 * @param bool   $force Reserved (probe mode); detection is identical.
	 * @return string
	 */
	public function run( string $html, bool $force = false ): string {
		unset( $force );

		$original = $html;

		self::$stylesheet_url  = '';
		self::$stylesheet_file = '';
		self::$needs_warm      = false;
		self::$localized       = false;
		self::$uses_provider   = false;
		self::$hosted_urls     = array();
		self::$touched         = array();
		$this->missing         = false;
		$this->replaced        = false;
		$this->kept            = false;
		Downloader::take_pending();

		// 1. COLLECT (each step may rewrite the working HTML — e.g. strip inline
		//    blocks, or rewrite a theme stylesheet to a cleaned local copy). We
		//    keep the untouched $original to fall back to.
		$working = $this->collect_from_links( $html );
		$working = $this->collect_from_inline( $working );
		$working = $this->collect_from_webfont( $working );
		$this->collect_async_urls();

		// Backstop: nothing in collection may ever blank the document. If a step
		// somehow emptied a non-empty page, discard the working copy entirely.
		if ( '' === $working && '' !== $original ) {
			return $original;
		}

		self::$needs_warm = Downloader::take_pending() || $this->missing || self::$needs_warm;

		// ANY enabled font the page needs isn't served locally yet → don't touch
		// the page, keep the originals working and warm the cache in background.
		// Nothing replaced → return the page untouched as well.
		if ( $this->missing || ! $this->replaced ) {
			return $this->bail( $original );
		}

		// 2. HOST: one stylesheet for everything the page still needs. None at all
		//    is fine too — every font switched off or unused here.
		if ( ! empty( $this->faces ) && ! $this->write_sheet() ) {
			return $this->bail( $original );
		}

		$this->save_rows();

		self::$localized     = true;
		self::$uses_provider = $this->kept;

		foreach ( array_keys( $this->contributed ) as $id ) {
			Settings::learn_detector( $id );
		}

		return $working;
	}

	/**
	 * Abort the rewrite: clear any partial output state and return the page
	 * exactly as it came in.
	 *
	 * @param string $original Untouched HTML.
	 * @return string
	 */
	private function bail( string $original ): string {
		self::$stylesheet_url  = '';
		self::$stylesheet_file = '';
		self::$touched         = array();
		self::$hosted_urls     = array();

		return $original;
	}

	/**
	 * Warm-download budget: bounds how much a single warm (probe) request will
	 * fetch, so it can't run long enough to hit max_execution_time. Anything left
	 * over is fetched by the next warm. Always true when downloads are disabled
	 * (the caller handles that case via the missing flag).
	 *
	 * @return bool
	 */
	private function within_budget(): bool {
		if ( 0.0 === $this->dl_started ) {
			$this->dl_started = microtime( true );
		}

		/**
		 * Max font binaries to download in a single warm request. One weight of
		 * a Japanese or Korean font is ~120 small files; the time limit below is
		 * what keeps a warm short.
		 *
		 * @param int $max
		 */
		$max_n = (int) apply_filters( 'easyfonts_warm_max_downloads', 150 );

		/**
		 * Max wall-clock seconds to spend downloading in a single warm request.
		 *
		 * @param float $max
		 */
		$max_s = (float) apply_filters( 'easyfonts_warm_max_seconds', 25.0 );

		if ( $this->dl_count >= $max_n ) {
			return false;
		}

		return ( microtime( true ) - $this->dl_started ) < $max_s;
	}

	/* --------------------------------------------------------------------- *
	 * 1. COLLECT
	 * --------------------------------------------------------------------- */

	/**
	 * Walk <link> tags: replace provider stylesheets, and rewrite
	 * same-origin/external CSS files that hide provider fonts to cleaned copies.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function collect_from_links( string $html ): string {
		$result = $this->html->rewrite_stylesheet_links(
			$html,
			function ( $href, $attrs ) {
				$url = Providers::normalize_url( $href );

				// Direct provider stylesheet → consolidated pipeline (removed +
				// re-emitted as one clean local sheet). Its other rules (the class
				// of an icon font) stay where the link was, so the theme's rules
				// after it still win.
				if ( Providers::is_css_url( $url ) ) {
					$sheet = $this->provider_sheet( $url );

					if ( null === $sheet ) {
						return null;
					}

					$this->add_sheet( $sheet, 'link' );

					if ( '' === $sheet['rest'] ) {
						return array( 'html' => '' );
					}

					$media = (string) ( $attrs['media'] ?? '' );
					$media = '' === $media || ! empty( $attrs['onload'] ) ? '' : ' media="' . esc_attr( $media ) . '"';

					return array( 'html' => '<style' . $media . '>' . $sheet['rest'] . '</style>' );
				}

				// A real CSS file (theme/plugin) that may hide provider fonts in
				// @import or @font-face rules.
				if ( ! empty( $attrs['preload'] ) || $this->fetcher->is_skippable( $url ) ) {
					return null;
				}

				$is_local = $this->fetcher->is_local( $url );
				$css      = $is_local
					? $this->fetcher->read_local( $url )
					: $this->fetcher->read_external( $url, $this->downloader );

				if ( null === $css ) {
					// An external file we haven't read yet: it may hold fonts, so the
					// page waits for the warm that reads it.
					$this->missing = $this->missing || ( ! $is_local && $this->downloader->cold );
					return null;
				}

				if ( ! Providers::mentioned_in( $css ) ) {
					return null;
				}

				// Localise IN PLACE: download the provider fonts, rewrite their
				// @font-face src to local URLs, inline any provider @import (also
				// localised). The rest of the file is preserved, so the sheet stays
				// in its original cascade position — just self-hosted now.
				$localized = $this->localize_stylesheet( $css, $url );

				if ( null === $localized ) {
					return null;
				}

				// Save the localised copy in a clean css/ folder (no doubled-hash
				// folder, which security scanners flag), named by its content:
				// written once, and a changed theme file gets a new copy while
				// page-cached HTML keeps the old one.
				$filename = 'css/ext-' . substr( hash( 'sha256', $url . '|' . $localized ), 0, 18 ) . '.css';

				if ( $this->storage->exists( $filename ) ) {
					$this->storage->keep( $filename );
				} elseif ( ! $this->storage->write( $filename, $localized ) ) {
					$this->kept = true;
					return null;
				}

				$this->mark( $is_local ? 'local_css' : 'external_css' );

				return add_query_arg( 'ver', Settings::buster(), $this->storage->url( $filename ) );
			}
		);

		return $result['html'];
	}

	/**
	 * Walk inline <style> blocks: pull provider @import URLs and remote
	 * @font-face blocks out, leaving the rest of the CSS (e.g. Font Awesome)
	 * untouched.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function collect_from_inline( string $html ): string {
		$result = $this->html->rewrite_style_blocks(
			$html,
			function ( $css ) {
				$original = $css;

				if ( false === stripos( $css, '@import' ) && ! Providers::mentioned_in( $css ) ) {
					return null;
				}

				// Provider @import → its faces join the consolidated sheet.
				$css = $this->replace_imports(
					$css,
					'',
					function ( $url ) {
						$sheet = $this->provider_sheet( $url );

						if ( null === $sheet ) {
							return null;
						}

						$this->add_sheet( $sheet, 'inline' );

						return array( '', $sheet['rest'] );
					}
				);

				// Remote @font-face → likewise.
				$css = $this->replace_faces(
					$css,
					'',
					true,
					function ( $face ) {
						if ( null !== $face ) {
							$this->add_sheet( array( 'faces' => array( $face['id'] => $face ) ), 'inline' );
						}

						return '';
					}
				);

				return $css === $original ? null : $css;
			}
		);

		return $result['html'];
	}

	/**
	 * Detect the JS Web Font Loader, host the Google fonts its configs ask for,
	 * and swap the loader for a stand-in. Only the loader itself is replaced:
	 * the page's own scripts, including the ones holding the config, stay and
	 * get the callbacks they expect.
	 *
	 * All or nothing: when any config can't be read, or also loads from another
	 * service (Typekit…), the loader is left alone.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function collect_from_webfont( string $html ): string {
		if ( false === stripos( $html, 'WebFont' ) ) {
			return $html;
		}

		$families = array();
		$subsets  = array();
		$first    = null;
		$offset   = 0;

		// Linear walk over inline scripts (no regex over the whole page).
		while ( false !== ( $open = stripos( $html, '<script', $offset ) ) ) {
			$gt    = strpos( $html, '>', $open );
			$close = false === $gt ? false : stripos( $html, '</script', $gt );

			if ( false === $close ) {
				break;
			}

			$code   = substr( $html, $gt + 1, $close - $gt - 1 );
			$offset = $close + 8;

			if ( ! preg_match( '/\bWebFont\s*\.\s*load\s*\(|\bWebFontConfig\b/', $code ) ) {
				continue;
			}

			$found = $this->webfont_families( $code );

			if ( null === $found ) {
				return $html;
			}

			$first    = $first ?? $open;
			$families = array_merge( $families, $found );
		}

		if ( empty( $families ) ) {
			return $html;
		}

		foreach ( $families as $spec ) {
			if ( '' !== $spec['subset'] ) {
				$subsets = array_merge( $subsets, explode( ',', $spec['subset'] ) );
			}
		}

		// Build a modern Google CSS2 request. CSS2 is the endpoint the rest of the
		// pipeline is proven against (subset comments + unicode-ranges parse
		// cleanly), unlike the legacy v1 /css endpoint. Each family becomes a
		// `family=Name:ital,wght@…` parameter. Subsets from the config travel as a
		// global &subset= param.
		$url     = $this->build_css2_url( $families );
		$subsets = array_values( array_unique( array_filter( $subsets ) ) );

		if ( ! empty( $subsets ) ) {
			$url .= '&subset=' . implode( ',', $subsets );
		}

		$sheet = $this->provider_sheet( $url );

		if ( null === $sheet ) {
			return $html;
		}

		// The stand-in goes first, then every way of loading the real one goes: as
		// a script tag, and as an address inside a script that adds the tag.
		$stub = '<script id="easyfonts-webfont">(function(w,d){var h=d.documentElement,r=function(c){c=c||{};if(c.classes!==false){h.className+=" wf-active"}["loading","active"].forEach(function(n){if(typeof c[n]==="function"){c[n]()}})};w.WebFont={load:function(c){(d.fonts&&d.fonts.ready?d.fonts.ready:Promise.resolve()).then(function(){r(c)})}};d.addEventListener("DOMContentLoaded",function(){if(w.WebFontConfig){w.WebFont.load(w.WebFontConfig)}})})(window,document);</script>';
		$out  = substr_replace( $html, $stub, $first, 0 );
		$out  = preg_replace( '#<script\b[^>]*\bsrc=[\'"][^\'"]*webfont(?:loader)?(?:\.min)?\.js[^\'"]*[\'"][^>]*>\s*</script>#i', '', $out );
		$out  = is_string( $out ) ? preg_replace( '#(?:https?:)?(?:\\\\?/){2}[a-z0-9.\-]+(?:\\\\?/[\w.\-]+)*\\\\?/webfont(?:loader)?(?:\.min)?\.js#i', 'data:text/javascript,', $out ) : null;

		if ( ! is_string( $out ) ) {
			$this->kept = true;
			return $html;
		}

		$this->add_sheet( $sheet, 'webfont' );

		return $out;
	}

	/**
	 * Google families asked for by the Web Font Loader configs in one script.
	 *
	 * @param string $code Script text.
	 * @return array<int,array{family:string,weights:string[],italics:string[],subset:string}>|null
	 *         Null when the script can't be served from local fonts alone.
	 */
	private function webfont_families( string $code ): ?array {
		if ( preg_match( '/\b(?:typekit|custom|fontdeck|monotype|ascender)[\'"]?\s*(?:\]\s*=|:)\s*\{/i', $code ) ) {
			return null;
		}

		// Match the Google config object in either authoring style:
		//   WebFontConfig['google'] = { families: [...] }   (bracket assignment)
		//   ... google: { families: [...] } ...             (object literal)
		// The object body has no nested braces (families uses [ ]), so [^{}] is safe.
		if ( ! preg_match_all( '/(?:WebFontConfig\s*(?:\[\s*[\'"]google[\'"]\s*\]|\.\s*google)\s*=\s*|[\'"]?google[\'"]?\s*:\s*)(\{[^{}]*\})/is', $code, $configs ) ) {
			return null;
		}

		$families = array();

		foreach ( $configs[1] as $block ) {
			// HTML-decode the captured object (&amp;subset=latin → &subset=latin)
			// BEFORE parsing, or the entity breaks family/subset extraction.
			$block = html_entity_decode( $block, ENT_QUOTES | ENT_HTML5 );

			if ( ! preg_match( '/families[\'"]?\s*:\s*\[(.*?)\]/is', $block, $fm ) || ! preg_match_all( '/\'([^\']+)\'|"([^"]+)"/', $fm[1], $items ) ) {
				return null;
			}

			foreach ( $items[0] as $item ) {
				$spec = $this->webfont_family_to_spec( substr( $item, 1, -1 ) );

				if ( '' !== $spec['family'] ) {
					$families[] = $spec;
				}
			}
		}

		return $families;
	}

	/**
	 * Convert one Web Font Loader families[] entry into a structured spec:
	 *   { family: 'Open Sans', weights: ['400','700'], italics: ['400'], subset: '' }
	 *
	 * Handles plain names, weight lists, FVD notation ("n4"/"i7"), a trailing
	 * "&subset=" / ":subset" segment, URL-encoded names ("%2C"), and skips font
	 * stacks / generic families (e.g. "Tahoma,Geneva, sans-serif").
	 *
	 * @param string $entry Raw families[] entry.
	 * @return array{family:string,weights:string[],italics:string[],subset:string}
	 */
	private function webfont_family_to_spec( string $entry ): array {
		$none  = array( 'family' => '', 'weights' => array(), 'italics' => array(), 'subset' => '' );
		$entry = html_entity_decode( trim( $entry ), ENT_QUOTES | ENT_HTML5 );

		if ( '' === $entry ) {
			return $none;
		}

		// Pull off a &subset= / &subsets= query suffix and capture it.
		$subset = '';

		if ( preg_match( '/[&?]subsets?=([a-z0-9,\-]+)/i', $entry, $sm ) ) {
			$subset = strtolower( $sm[1] );
		}

		$entry = (string) preg_replace( '/[&?].*$/', '', $entry ); // drop the query part.

		$parts      = explode( ':', $entry );
		$family_raw = rawurldecode( trim( $parts[0] ) ); // %2C → ",".

		// Skip font stacks / generic families — not Google fonts.
		if ( false !== strpos( $family_raw, ',' ) ) {
			return $none;
		}

		$lc = strtolower( trim( $family_raw ) );

		if ( in_array( $lc, array( 'sans-serif', 'serif', 'monospace', 'cursive', 'fantasy', 'system-ui', '-apple-system', 'blinkmacsystemfont', 'inherit', 'initial' ), true ) ) {
			return $none;
		}

		$family = trim( $family_raw );

		if ( '' === $family ) {
			return $none;
		}

		// A third colon segment is a subset list in WebFont loader syntax.
		if ( isset( $parts[2] ) && '' !== trim( $parts[2] ) ) {
			$third  = strtolower( trim( $parts[2] ) );
			$subset = '' !== $subset ? $subset . ',' . $third : $third;
		}

		// Weights (second segment) → split into upright + italic numeric lists.
		$weights = array();
		$italics = array();

		if ( isset( $parts[1] ) && '' !== trim( $parts[1] ) ) {
			foreach ( explode( ',', $parts[1] ) as $token ) {
				$token = trim( $token );

				if ( preg_match( '/^([nio])([1-9])$/i', $token, $fvd ) ) {
					$w = $fvd[2] . '00';
					'i' === strtolower( $fvd[1] ) ? $italics[] = $w : $weights[] = $w;
				} elseif ( preg_match( '/^(\d{3})italic$/i', $token, $wm ) ) {
					$italics[] = $wm[1];
				} elseif ( preg_match( '/^\d{3}$/', $token ) ) {
					$weights[] = $token;
				} elseif ( 'bold' === strtolower( $token ) ) {
					$weights[] = '700';
				} elseif ( in_array( strtolower( $token ), array( 'regular', 'normal' ), true ) ) {
					$weights[] = '400';
				} elseif ( 'italic' === strtolower( $token ) ) {
					$italics[] = '400';
				}
			}
		}

		// Default to a single upright 400 if no weight was specified.
		if ( empty( $weights ) && empty( $italics ) ) {
			$weights[] = '400';
		}

		return array(
			'family'  => $family,
			'weights' => array_values( array_unique( $weights ) ),
			'italics' => array_values( array_unique( $italics ) ),
			'subset'  => $subset,
		);
	}

	/**
	 * Build a single Google CSS2 URL from structured family specs.
	 *
	 * Produces e.g.
	 *   https://fonts.googleapis.com/css2?family=Open+Sans:ital,wght@0,400;0,700;1,400&family=Roboto:wght@400&display=swap
	 *
	 * @param array<int,array{family:string,weights:string[],italics:string[],subset:string}> $families Specs.
	 * @return string CSS2 URL, or '' if no families.
	 */
	private function build_css2_url( array $families ): string {
		$params = array();

		foreach ( $families as $spec ) {
			$name = str_replace( ' ', '+', $spec['family'] );

			if ( '' === $name ) {
				continue;
			}

			$uprights = $spec['weights'];
			$italics  = $spec['italics'];

			if ( ! empty( $italics ) ) {
				// Mixed axis: must list every tuple as ital,wght and sort ascending.
				$tuples = array();

				foreach ( $uprights as $w ) {
					$tuples[] = '0,' . $w;
				}

				foreach ( $italics as $w ) {
					$tuples[] = '1,' . $w;
				}

				sort( $tuples ); // CSS2 requires ascending tuple order.
				$params[] = $name . ':ital,wght@' . implode( ';', $tuples );
			} else {
				// Upright only.
				$ws = $uprights;
				sort( $ws, SORT_STRING );
				$params[] = $name . ':wght@' . implode( ';', $ws );
			}
		}

		if ( empty( $params ) ) {
			return '';
		}

		$display = (string) Settings::get( 'font_display', 'swap' );

		return 'https://fonts.googleapis.com/css2?family=' . implode( '&family=', $params ) . '&display=' . $display;
	}

	/**
	 * Fold in Google/Bunny CSS URLs that JavaScript added to THIS page at runtime
	 * and async-blocker.js reported (stored via REST /async-fonts). These never
	 * appear in the server-rendered HTML, so this is how arbitrary JS-loaded
	 * fonts get self-hosted. The page never waits for them: until they are
	 * hosted, the browser keeps loading them itself.
	 *
	 * @return void
	 */
	private function collect_async_urls(): void {
		if ( ! Settings::get( 'async_blocker', 0 ) ) {
			return;
		}

		$stored = (array) get_option( 'easyfonts_async_urls', array() );
		$urls   = $stored[ UsageTracker::current_route() ] ?? array();

		foreach ( array_keys( is_array( $urls ) ? $urls : array() ) as $url ) {
			$url = Providers::normalize_url( (string) $url );

			if ( Providers::is_css_url( $url ) && ! isset( self::$hosted_urls[ $url ] ) ) {
				$missing = $this->missing;
				$kept    = $this->kept;
				$sheet   = $this->provider_sheet( $url );

				if ( $this->missing && ! $missing ) {
					$this->missing = Downloader::fonts_allowed();
					self::$needs_warm = true;
				}

				$this->kept = $kept;

				if ( null !== $sheet ) {
					$this->add_sheet( $sheet, 'async' );
				}
			}
		}
	}

	/* --------------------------------------------------------------------- *
	 * 2. RESOLVE
	 * --------------------------------------------------------------------- */

	/**
	 * Host everything one provider stylesheet provides.
	 *
	 * @param string $url    Normalized stylesheet URL.
	 * @param bool   $scoped Leave out fonts measured as unused on this page.
	 * @return array{faces:array<string,array<string,string>>,rest:string}|null
	 *         Its faces and its other rules, or null when the page has to keep
	 *         the original (not hosted yet, or it can't be fetched).
	 */
	private function provider_sheet( string $url, bool $scoped = true ): ?array {
		$memo = $url . '|' . (int) $scoped;

		if ( ! array_key_exists( $memo, $this->sheets ) ) {
			$this->sheets[ $memo ] = $this->resolve_sheet( $url, $scoped );
		}

		if ( null === $this->sheets[ $memo ] ) {
			$this->kept = true;
		} else {
			self::$hosted_urls[ $url ] = true;
		}

		return $this->sheets[ $memo ];
	}

	/**
	 * Uncached part of provider_sheet().
	 *
	 * @param string $url    Normalized stylesheet URL.
	 * @param bool   $scoped See provider_sheet().
	 * @return array{faces:array<string,array<string,string>>,rest:string}|null
	 */
	private function resolve_sheet( string $url, bool $scoped ): ?array {
		// Google v1 URLs are augmented so the API actually returns the non-latin
		// subsets the user enabled.
		$css = $this->downloader->fetch_css( $this->augment_v1_subsets( $url, $this->effective_subsets() ) );

		if ( null === $css ) {
			$this->missing = $this->missing || $this->downloader->cold;
			return null;
		}

		$blocks = $this->parser->blocks( $css );

		// A download that was cut off: there may be fonts missing.
		if ( ! empty( $blocks ) && '}' !== substr( end( $blocks )['full'], -1 ) ) {
			return null;
		}

		$faces  = array();
		$rest   = '';
		$at     = 0;
		$ok     = true;
		$gone   = false;
		$off    = false;

		foreach ( $this->variants( $blocks, $url ) as $v ) {
			if ( null === $v ) {
				continue;
			}

			$face = $this->host_face( $v, $scoped );

			if ( is_array( $face ) ) {
				$faces[ $face['id'] ] = $faces[ $face['id'] ] ?? $face;
			} elseif ( 'gone' === $face ) {
				$gone = true; // Browsers can't get this file either; do without it.
			} elseif ( 'off' === $face ) {
				$off = true;
			} else {
				$ok = false;
			}
		}

		// Nothing usable in it → the original can't do worse.
		if ( ! $ok || empty( $blocks ) || ( $gone && empty( $faces ) && ! $off ) ) {
			return null;
		}

		// What's left besides the faces: the class rule of an icon font.
		foreach ( $blocks as $block ) {
			$rest .= substr( $css, $at, $block['start'] - $at );
			$at    = $block['start'] + strlen( $block['full'] );
		}

		$rest = trim( FontFaceParser::mask_comments( $rest . substr( $css, $at ) ) );
		$rest = false !== stripos( $rest, '</' ) || empty( $faces ) ? '' : $this->fetcher->absolutize_urls( $rest, $url );

		return array(
			'faces' => $faces,
			'rest'  => $rest,
		);
	}

	/**
	 * Turn @font-face blocks into variants, one per block. Null for a block that
	 * is not needed: a script the user didn't select, or one without a file.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @param string                         $source URL of the CSS they came from.
	 * @return array<int,array<string,mixed>|null>
	 */
	private function variants( array $blocks, string $source ): array {
		$variable = $this->parser->variable_families( $blocks );
		$selected = $this->effective_subsets();
		$out      = array();
		$has      = array();

		// In a font sliced for Chinese, Japanese or Korean only labelled scripts can
		// be told apart: a slice of accented letters looks like Vietnamese.
		$sliced = array();

		foreach ( $blocks as $block ) {
			$p = $this->parser->properties( $block['body'] );

			if ( 0 === strpos( FontFaceParser::subset_key( (string) $block['lead'], $p['unicode_range'], $p['src'] ), 'cjk-' ) ) {
				$sliced[ strtolower( $p['family'] ) ] = true;
			}
		}

		// A cut-down font (only some letters or icons) must never stand in for the
		// full one, or for another selection.
		$part = preg_match_all( '/[?&](?:text|icon_names)=[^&]*/', $source, $m ) ? 'part-' . substr( md5( implode( '', $m[0] ) ), 0, 8 ) : '';

		foreach ( $blocks as $i => $block ) {
			$p         = $this->parser->properties( $block['body'] );
			$out[ $i ] = null;

			if ( '' === $p['family'] || '' === $p['src'] ) {
				continue;
			}

			$src    = Providers::normalize_url( $p['src'], $source );
			$family = strtolower( $p['family'] );
			$lead   = '' === $block['lead'] && isset( $sliced[ $family ] ) ? '0' : (string) $block['lead'];
			$subset = '' !== $part ? $part : FontFaceParser::subset_key( $lead, $p['unicode_range'], $src );
			$subset = '' !== $subset ? $subset : 'latin';

			$has[ $family ] = ( $has[ $family ] ?? false ) || in_array( $subset, $selected, true );

			$width     = 'normal' === $p['stretch'] || '100%' === $p['stretch'] ? '' : $this->slug( $p['stretch'] );
			$out[ $i ] = array(
				'family'        => $p['family'],
				'weight'        => $p['weight'],
				'style'         => $p['style'],
				'stretch'       => $p['stretch'],
				'subset'        => $subset,
				'width'         => '' !== $width ? '-w' . $width : '',
				'src'           => $src,
				'unicode_range' => $p['unicode_range'],
				'is_variable'   => isset( $variable[ $family ] ) || (bool) preg_match( '/\d+\s+\d+/', $p['weight'] ),
				'provider'      => Providers::id_for( '' !== $source && Providers::is_css_url( $source ) ? $source : $src ),
				'source'        => $source,
			);
		}

		// Drop the scripts the user didn't select — unless the font has none of
		// the selected ones, when dropping them would lose the font.
		foreach ( $out as $i => $v ) {
			if ( null !== $v && ! empty( $has[ strtolower( $v['family'] ) ] )
				&& in_array( $v['subset'], FontFaceParser::SELECTABLE, true ) && ! in_array( $v['subset'], $selected, true ) ) {
				$out[ $i ] = null;
			}
		}

		return $out;
	}

	/**
	 * Make one variant available locally.
	 *
	 * @param array<string,mixed> $v      Variant.
	 * @param bool                $scoped Leave it out when measured as unused on this page.
	 * @return array<string,string>|string The face [id, rule, family, weight, style], or:
	 *         'off'     switched off by the user, or unused on this page
	 *         'gone'    the file no longer exists at the provider
	 *         'failed'  it couldn't be downloaded
	 *         'missing' not downloaded yet
	 */
	private function host_face( array $v, bool $scoped ) {
		$this->off = $this->off ?? $this->registry->switched_off();

		$family = strtolower( (string) $v['family'] );
		$off    = isset( $this->off['families'][ $family ] ) || isset( $this->off['faces'][ $family . '|' . $v['weight'] . '|' . $v['style'] ] );

		// An off or unused variant is still registered, so it stays visible and
		// re-enableable, but never downloaded and never blocks the page.
		if ( $off || ( $scoped && $this->is_scoped_out( $family ) ) ) {
			$this->add_row( $v, '', $off );
			return 'off';
		}

		$basename = $this->basename_for( $v );
		$file     = $this->locate_font( $basename );

		if ( null === $file ) {
			$failure = $this->downloader->font_failure( $v['src'] );

			if ( '' !== $failure ) {
				$this->add_row( $v, '' );
				return 'gone' === $failure ? 'gone' : 'failed';
			}

			if ( ! Downloader::fonts_allowed() || ! $this->within_budget() ) {
				$this->missing = true;
				return 'missing';
			}

			$this->dl_count++;
			$download = $this->downloader->fetch_font( $v['src'], $basename, $this->storage );

			if ( null === $download ) {
				$this->add_row( $v, '' );
				return 'gone' === $this->downloader->font_failure( $v['src'] ) ? 'gone' : 'failed';
			}

			$file = $download['file'];
		}

		$this->add_row( $v, $file );

		return array(
			'id'     => Registry::variant_key( $v['family'], $v['weight'], $v['style'], $v['subset'] . $v['width'] ),
			'rule'   => $this->build_face_rule( $v, $this->storage->font_url( $file ), (string) Settings::get( 'font_display', 'swap' ) ),
			'part'   => 0 === strpos( $v['subset'], 'part-' ) ? '1' : '',
			'family' => $v['family'],
			'weight' => $v['weight'],
			'style'  => $v['style'],
		);
	}

	/**
	 * Page scoping: when the route has been measured, drop only the fonts a
	 * beacon CONFIRMED are loaded-but-unused here (e.g. a theme enqueues a global
	 * Google-fonts set, but a font only renders on one template). Matched at the
	 * family level and beacon-confirmed, so a newly declared font is never
	 * dropped before it's been judged, and the decision can't oscillate (it's
	 * based on the page's authorial font-family, which holds even after the font
	 * is scoped out).
	 *
	 * @param string $family Lowercased family.
	 * @return bool
	 */
	private function is_scoped_out( string $family ): bool {
		if ( ! $this->route_measured || ! isset( $this->scope_out[ $family ] ) || ! apply_filters( 'easyfonts_page_scope_fonts', true ) ) {
			return false;
		}

		$force = array_map( 'strtolower', array_map( 'strval', (array) apply_filters( 'easyfonts_force_families', array() ) ) );

		return ! in_array( $family, $force, true );
	}

	/**
	 * Add resolved faces to the page's stylesheet. First one wins; identical
	 * variants from several sources collapse.
	 *
	 * @param array{faces:array<string,array<string,string>>} $sheet    Resolved faces.
	 * @param string                                          $detector Detector id.
	 * @return void
	 */
	private function add_sheet( array $sheet, string $detector ): void {
		$this->faces    += $sheet['faces'];
		$this->replaced  = true;

		$this->touch( $sheet['faces'] );
		$this->mark( $detector );
	}

	/**
	 * Note faces as present on this page (for preload, fallbacks and usage).
	 *
	 * @param array<string,array<string,string>> $faces Faces.
	 * @return void
	 */
	private function touch( array $faces ): void {
		foreach ( $faces as $f ) {
			self::$touched[ $f['family'] . '|' . $f['weight'] . '|' . $f['style'] ] = array(
				'family' => $f['family'],
				'weight' => $f['weight'],
				'style'  => $f['style'],
			);
		}
	}

	/* --------------------------------------------------------------------- *
	 * 3. HOST
	 * --------------------------------------------------------------------- */

	/**
	 * Queue the registry row of a variant. The slices of a Japanese or Korean
	 * font share one row (as do other pieces without a name), so the Fonts screen
	 * shows a weight, not 120 files.
	 *
	 * @param array<string,mixed> $v    Variant.
	 * @param string              $file Hosted file ('' = none).
	 * @param bool                $off  Switched off by the user.
	 * @return void
	 */
	private function add_row( array $v, string $file, bool $off = false ): void {
		$labels = array(
			'cjk-'  => 'slices',
			'set-'  => 'other',
			'part-' => 'partial',
		);
		$subset = $v['subset'];

		foreach ( $labels as $prefix => $label ) {
			$subset = 0 === strpos( $subset, $prefix ) ? $label : $subset;
		}

		$subset .= $v['width'];
		$key     = Registry::variant_key( $v['family'], $v['weight'], $v['style'], $subset );

		if ( ! isset( $this->rows[ $key ] ) ) {
			$this->rows[ $key ] = array( 'subset' => $subset, 'files' => array(), 'is_enabled' => $off ? 0 : 1 ) + $v;
		}

		if ( '' !== $file ) {
			$this->rows[ $key ]['files'][ $file ] = true;
		}
	}

	/**
	 * Write the queued registry rows. One batched read; only new rows are
	 * written, and changed ones when this is a warm — so a normal page view of a
	 * warm page writes nothing. Metric extraction is deliberately NOT done here;
	 * it runs off the page-render path (see MetricsBackfill).
	 *
	 * @return void
	 */
	private function save_rows(): void {
		$known = $this->registry->existing_map( array_keys( $this->rows ) );

		foreach ( $this->rows as $key => $row ) {
			$files = array_keys( $row['files'] );
			$file  = $files[0] ?? '';

			if ( isset( $known[ $key ] ) && ( '' === $file || $known[ $key ] === $file ) && ! ( Downloader::fonts_allowed() && count( $files ) > 1 ) ) {
				continue;
			}

			if ( ! empty( $known[ $key ] ) && ! Downloader::fonts_allowed() ) {
				continue;
			}

			$row['font_file']  = $file;
			$row['source_url'] = $row['source'];
			$row['file_size']  = array_sum( array_map( array( $this->storage, 'size' ), $files ) );

			$this->registry->upsert( $row );
		}

		$this->rows = array();
	}

	/**
	 * Write the page's stylesheet. Cut-down fonts go first: of two faces for the
	 * same characters the last one wins, and that must be the full font.
	 *
	 * Named by CONTENT, so pages sharing fonts share the file, and any change to
	 * what it should contain (a font downloaded again, a CDN switch) gives a new
	 * name. Older files are left for page-cached HTML that may still link them;
	 * Storage::gc() removes them later.
	 *
	 * @return bool
	 */
	private function write_sheet(): bool {
		$parts = '';
		$css   = '';

		foreach ( $this->faces as $face ) {
			if ( '' !== $face['part'] ) {
				$parts .= $face['rule'];
			} else {
				$css .= $face['rule'];
			}
		}

		$css   = "/**\n * Auto Generated by EasyFonts\n * @url: https://fluxpress.io\n */\n" . $parts . $css;
		$sheet = 'css/' . substr( hash( 'sha256', $css ), 0, 20 ) . '.css';

		if ( $this->storage->exists( $sheet ) ) {
			$this->storage->keep( $sheet );
		} elseif ( ! $this->storage->write( $sheet, $css ) ) {
			return false;
		}

		self::$stylesheet_file = $sheet;
		self::$stylesheet_url  = add_query_arg( 'ver', Settings::buster(), $this->storage->url( $sheet ) );

		return true;
	}

	/**
	 * Find an already-downloaded font file for a basename (any known extension).
	 *
	 * @param string $basename Cache-relative basename (no extension).
	 * @return string|null Cache-relative filename, or null if none.
	 */
	private function locate_font( string $basename ): ?string {
		foreach ( array( 'woff2', 'woff', 'ttf', 'otf' ) as $ext ) {
			$candidate = $basename . '.' . $ext;

			if ( $this->storage->exists( $candidate ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Build one clean @font-face rule (correct property order + placement).
	 *
	 * @param array<string,mixed> $v         Variant.
	 * @param string              $local_url Local font URL.
	 * @param string              $display   font-display value.
	 * @return string
	 */
	private function build_face_rule( array $v, string $local_url, string $display ): string {
		$ext    = strtolower( (string) pathinfo( (string) wp_parse_url( $local_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		$format = 'woff' === $ext ? 'woff' : ( 'ttf' === $ext ? 'truetype' : ( 'otf' === $ext ? 'opentype' : 'woff2' ) );

		// Harden every interpolated value against CSS-context breakout. Family /
		// weight / style / unicode-range originate from parsed @font-face bodies
		// and font URLs, which an author could craft; stripping CSS structural
		// characters stops a malicious value from escaping its declaration (and,
		// when the sheet is inlined, from breaking out of <style>). Legitimate
		// values — "Open Sans", "100 900", "oblique 10deg", "U+0000-00FF" — are
		// unaffected, so nothing is lost.
		$family  = self::css_token( (string) $v['family'] );
		$style   = self::css_token( (string) $v['style'] );
		$weight  = self::css_token( (string) $v['weight'] );
		$urange  = self::css_token( (string) $v['unicode_range'] );
		$stretch = self::css_token( (string) $v['stretch'] );

		$lines   = array();
		$lines[] = '@font-face {';
		$lines[] = "  font-family: '" . $family . "';";
		$lines[] = '  font-style: ' . ( '' !== $style ? $style : 'normal' ) . ';';
		$lines[] = '  font-weight: ' . ( '' !== $weight ? $weight : '400' ) . ';';

		if ( '' !== $stretch && 'normal' !== $stretch ) {
			$lines[] = '  font-stretch: ' . $stretch . ';';
		}

		if ( '' !== $display && 'auto' !== $display ) {
			$lines[] = '  font-display: ' . self::css_token( $display ) . ';';
		}

		$lines[] = "  src: url('" . esc_url_raw( $local_url ) . "') format('" . $format . "');";

		if ( '' !== $urange ) {
			$lines[] = '  unicode-range: ' . $urange . ';';
		}

		$lines[] = "}\n";

		return implode( "\n", $lines );
	}

	/**
	 * Strip characters that could break out of a CSS string or declaration (or,
	 * for an inlined sheet, out of the <style> element). Removes quotes, braces,
	 * semicolons, angle brackets, backslashes, comment delimiters and newlines.
	 * Real font-family / weight / style / unicode-range values never contain
	 * these, so this is purely defensive and lossless for legitimate input.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function css_token( string $value ): string {
		return trim(
			str_replace(
				array( "'", '"', ';', '{', '}', '<', '>', '\\', '/*', '*/', "\r", "\n", "\t" ),
				'',
				$value
			)
		);
	}

	/**
	 * Deterministic, human-readable font path for a variant, grouped by family.
	 * Variable fonts drop the weight. Returns a cache-relative basename (no ext).
	 *
	 * e.g. fonts/open-sans/open-sans-normal-latin-400
	 *
	 * @param array<string,mixed> $v Variant.
	 * @return string
	 */
	private function basename_for( array $v ): string {
		$slug  = $this->slug( $v['family'] );
		$parts = array( $slug, $v['style'], $v['subset'] . $v['width'] );

		if ( empty( $v['is_variable'] ) ) {
			$parts[] = $this->slug( $v['weight'] );
		}

		return 'fonts/' . $slug . '/' . implode( '-', array_filter( $parts ) );
	}

	/**
	 * Filesystem-safe slug (lowercase alphanumerics + hyphens).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function slug( string $text ): string {
		$text = strtolower( trim( $text ) );
		$text = preg_replace( '/[^a-z0-9]+/', '-', $text );

		return trim( (string) $text, '-' );
	}

	/* --------------------------------------------------------------------- *
	 * Helpers
	 * --------------------------------------------------------------------- */

	/**
	 * Localise a theme/plugin stylesheet IN PLACE: download provider fonts and
	 * rewrite their @font-face src to local URLs, and inline any provider
	 * @import (also localised). Everything else is preserved so the sheet keeps
	 * its cascade position. Returns the localised CSS, or null if there was
	 * nothing to localise.
	 *
	 * @param string $css      CSS contents.
	 * @param string $base_url The file's own URL (for absolutising).
	 * @return string|null
	 */
	private function localize_stylesheet( string $css, string $base_url ): ?string {
		$css  = $this->fetcher->absolutize_urls( $css, $base_url );
		$done = false;

		$out = $this->replace_faces(
			$css,
			$base_url,
			false,
			function ( $face ) use ( &$done ) {
				$done = true;

				if ( null === $face ) {
					return '';
				}

				$this->touch( array( $face ) );

				return rtrim( $face['rule'] );
			}
		);

		$out = $this->replace_imports(
			$out,
			$base_url,
			function ( $url ) use ( &$done ) {
				$sheet = $this->provider_sheet( $url, false );

				if ( null === $sheet ) {
					return null;
				}

				$done = true;
				$this->touch( $sheet['faces'] );

				return array( implode( '', array_column( $sheet['faces'], 'rule' ) ), $sheet['rest'] );
			}
		);

		$this->replaced = $this->replaced || $done;

		return $done ? $out : null;
	}

	/**
	 * Replace provider @import statements. What they are replaced with goes
	 * after the last remaining @import: browsers ignore an @import that follows
	 * any other rule.
	 *
	 * @param string   $css     CSS.
	 * @param string   $source  URL of the CSS ('' = the page itself).
	 * @param callable $resolve fn(string $url): ?array{0:string,1:string} — faces + other rules, or null to keep the @import.
	 * @return string
	 */
	private function replace_imports( string $css, string $source, callable $resolve ): string {
		$removed = array();
		$insert  = '';

		foreach ( $this->parser->imports( $css ) as $import ) {
			$url = Providers::normalize_url( $import['url'], $source );
			$new = Providers::is_css_url( $url ) ? $resolve( $url ) : null;

			if ( null === $new ) {
				continue;
			}

			$removed[] = $import;
			$rest      = $new[1];

			// Keep the statement's condition ("print") for the rules it applied to.
			$condition = trim( (string) preg_replace( '/^@import\s*(?:url\([^)]*\)|"[^"]*"|\'[^\']*\')|;$/i', '', $import['full'] ) );

			if ( '' !== $rest && '' !== $condition && ! preg_match( '/\b(?:layer|supports)\b/i', $condition ) ) {
				$rest = '@media ' . $condition . "{\n" . $rest . "\n}";
			}

			$insert .= $new[0] . ( '' !== $rest ? $rest . "\n" : '' );
		}

		foreach ( array_reverse( $removed ) as $import ) {
			$css = substr_replace( $css, '', $import['start'], strlen( $import['full'] ) );
		}

		if ( '' === $insert ) {
			return $css;
		}

		$at = FontFaceParser::prologue_end( $css );

		return substr( $css, 0, $at ) . "\n" . $insert . substr( $css, $at );
	}

	/**
	 * Replace every remote provider @font-face in a CSS string. Non-provider
	 * faces are left untouched, as is one that isn't hosted.
	 *
	 * @param string   $css     CSS.
	 * @param string   $source  URL of the CSS ('' = the page itself).
	 * @param bool     $scoped  Leave out fonts measured as unused on this page.
	 * @param callable $replace fn(?array $face): string — null = the face isn't needed.
	 * @return string
	 */
	private function replace_faces( string $css, string $source, bool $scoped, callable $replace ): string {
		$blocks = array_filter(
			$this->parser->blocks( $css ),
			function ( $block ) {
				return $this->parser->is_remote_origin( $block['full'] );
			}
		);
		$edits  = array();

		foreach ( $this->variants( $blocks, $source ) as $i => $v ) {
			$face = null === $v ? 'off' : $this->host_face( $v, $scoped );

			if ( 'failed' === $face || 'missing' === $face ) {
				$this->kept = true;
				continue;
			}

			$edits[ $i ] = $replace( is_array( $face ) ? $face : null );
			$this->replaced = true;
		}

		foreach ( array_reverse( $edits, true ) as $i => $new ) {
			$css = substr_replace( $css, $new, $blocks[ $i ]['start'], strlen( $blocks[ $i ]['full'] ) );
		}

		return $css;
	}

	/**
	 * Effective subset set: exactly what the user selected. Latin is no longer
	 * force-included — users may deselect it. As a safety net, if the selection
	 * is completely empty we fall back to latin so a site is never left without
	 * any matching faces (which would drop every identifiable-subset font).
	 *
	 * @return string[]
	 */
	private function effective_subsets(): array {
		$selected = array_values( array_filter( array_map( 'strval', (array) Settings::get( 'subsets', array( 'latin' ) ) ) ) );

		if ( empty( $selected ) ) {
			return array( 'latin' );
		}

		return array_values( array_unique( $selected ) );
	}

	/**
	 * Append/merge a global &subset= param onto a Google CSS v1 request so the
	 * API returns the requested scripts. Non-v1 URLs are returned unchanged.
	 *
	 * @param string   $url     URL.
	 * @param string[] $subsets Subsets to ensure are requested.
	 * @return string
	 */
	private function augment_v1_subsets( string $url, array $subsets ): string {
		// Only Google v1 (/css?) honours the global subset param; v2 (/css2) and
		// other providers control subsets differently.
		if ( false === strpos( $url, 'fonts.googleapis.com/css' ) || false !== strpos( $url, '/css2' ) ) {
			return $url;
		}

		$existing = array();

		if ( preg_match( '/[?&]subset=([^&]+)/i', $url, $m ) ) {
			$existing = explode( ',', strtolower( $m[1] ) );
		}

		$merged = array_values( array_unique( array_filter( array_merge( $existing, $subsets ) ) ) );

		// Strip any existing subset param, then re-append the merged list.
		$url = (string) preg_replace( '/([?&])subset=[^&]*/i', '$1', $url );
		$url = rtrim( $url, '?&' );
		$sep = false === strpos( $url, '?' ) ? '?' : '&';

		return $url . $sep . 'subset=' . implode( ',', $merged );
	}

	/**
	 * Flag a detector as having contributed.
	 *
	 * @param string $detector Detector id.
	 */
	private function mark( string $detector ): void {
		$this->contributed[ $detector ] = true;
	}
}
