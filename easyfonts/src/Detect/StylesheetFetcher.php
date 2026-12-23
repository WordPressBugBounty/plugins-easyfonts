<?php
/**
 * Fetches the *contents* of linked stylesheets so fonts hidden inside theme /
 * plugin / CDN CSS can be detected — the capability plain output-buffer
 * scanners miss.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Detect;

use EasyFonts\Fonts\Downloader;

use EasyFonts\Parser\FontFaceParser;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves stylesheet URLs to CSS contents (disk for local, HTTP for external).
 */
class StylesheetFetcher {

	/**
	 * Read a same-origin stylesheet from disk.
	 *
	 * @param string $url Absolute or root-relative URL.
	 * @return string|null
	 */
	public function read_local( string $url ): ?string {
		$path = $this->url_to_path( $this->normalize( $url ) );

		if ( null === $path || ! is_file( $path ) ) {
			return null;
		}

		$css = @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return false === $css ? null : $css;
	}

	/**
	 * Read an external stylesheet (from cache on a visitor render). '' when it
	 * loads no provider fonts.
	 *
	 * @param string     $url        URL.
	 * @param Downloader $downloader Downloader.
	 * @return string|null
	 */
	public function read_external( string $url, Downloader $downloader ): ?string {
		return $downloader->fetch_css( $this->normalize( $url ), true );
	}

	/**
	 * Is this URL same-origin?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public function is_local( string $url ): bool {
		$url  = $this->normalize( $url );
		$home = home_url();

		return str_starts_with( $url, $home ) || str_starts_with( $url, '/' );
	}

	/**
	 * Should we skip this stylesheet entirely (core, our own cache, etc.)?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public function is_skippable( string $url ): bool {
		foreach ( array( 'wp-includes', '/easyfonts/', 'fonts.googleapis.com', 'fonts.bunny.net' ) as $needle ) {
			if ( false !== strpos( $url, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Absolutize relative url() references against a base URL so a cleaned copy
	 * served from /uploads/easyfonts/ still resolves theme assets correctly.
	 *
	 * @param string $css      CSS.
	 * @param string $base_url Base URL of the original file.
	 * @return string
	 */
	public function absolutize_urls( string $css, string $base_url ): string {
		// Quoted @import "file.css" first; url() is handled below.
		foreach ( array_reverse( ( new FontFaceParser() )->imports( $css ) ) as $import ) {
			if ( ! preg_match( '/^@import\s*url\(/i', $import['full'] ) ) {
				$css = substr_replace( $css, Providers::normalize_url( $import['url'], $base_url ), $import['url_start'], strlen( $import['url'] ) );
			}
		}

		$out = preg_replace_callback(
			'/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
			function ( $m ) use ( $base_url ) {
				$url = trim( $m[2] );

				// Already absolute, data:, or a #fragment of the page.
				if ( '' === $url || '#' === $url[0] || 0 === strpos( $url, '%23' ) || 0 === strpos( $url, '//' ) || preg_match( '/^[a-z][a-z0-9+.\-]*:/i', $url ) ) {
					return $m[0];
				}

				return "url('" . Providers::normalize_url( $url, $base_url ) . "')";
			},
			$css
		);

		return is_string( $out ) ? $out : $css;
	}

	/**
	 * What changes when a same-origin stylesheet does (path, time and size), or
	 * '' when it isn't a readable local file.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public function fingerprint( string $url ): string {
		$path = $this->url_to_path( $this->normalize( $url ) );

		return $path && is_file( $path ) ? $path . '|' . filemtime( $path ) . '|' . filesize( $path ) : '';
	}

	/**
	 * Map a same-origin URL to a filesystem path.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	private function url_to_path( string $url ): ?string {
		$url = strtok( $url, '?' ); // Drop query (dynamic CSS handled elsewhere).

		// LFI guard. A linked stylesheet is always a real .css file with no
		// path-traversal. Reject anything else BEFORE it can touch the disk, so
		// a crafted href like "/wp-config.php" or "/a/../../../etc/passwd" can
		// never be read. Decode first so percent-encoded "%2e%2e" is caught too.
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( false !== strpos( rawurldecode( (string) $url ), '..' ) ) {
			return null;
		}

		if ( ! preg_match( '/\.css$/i', $path ) ) {
			return null;
		}

		$content_url = content_url();

		if ( str_starts_with( $url, $content_url ) ) {
			return str_replace( $content_url, WP_CONTENT_DIR, $url );
		}

		$home = home_url();

		if ( str_starts_with( $url, $home ) ) {
			return str_replace( $home, untrailingslashit( ABSPATH ), $url );
		}

		if ( str_starts_with( $url, '/' ) ) {
			return untrailingslashit( ABSPATH ) . $url;
		}

		return null;
	}

	/**
	 * Normalize protocol-relative / root-relative URLs to absolute.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function normalize( string $url ): string {
		$url = html_entity_decode( $url, ENT_QUOTES, 'UTF-8' );

		if ( str_starts_with( $url, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $url;
		}

		if ( str_starts_with( $url, '/' ) ) {
			return Providers::origin( home_url() ) . $url;
		}

		return $url;
	}
}
