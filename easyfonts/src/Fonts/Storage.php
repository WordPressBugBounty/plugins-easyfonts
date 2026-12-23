<?php
/**
 * Font cache storage.
 *
 * All writes are atomic (tmp + rename) so a concurrent request never serves a
 * half-written CSS or font file.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Fonts;

defined( 'ABSPATH' ) || exit;

/**
 * Reads/writes files in the cache directory.
 */
class Storage {

	/**
	 * Ensure the cache directory exists (and is shielded from listing).
	 *
	 * @return bool
	 */
	public function ensure_dir(): bool {
		if ( is_dir( EASYFONTS_CACHE_DIR ) ) {
			return true;
		}

		$made = wp_mkdir_p( EASYFONTS_CACHE_DIR );

		if ( $made ) {
			$index = trailingslashit( EASYFONTS_CACHE_DIR ) . 'index.html';

			if ( ! file_exists( $index ) ) {
				@file_put_contents( $index, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}

		return $made;
	}

	/**
	 * Absolute path for a cache-relative filename.
	 *
	 * Defence-in-depth: `..` segments are stripped so a filename can never
	 * escape the cache directory, even though filenames are internally
	 * generated (hashes / slugs) and not user-supplied.
	 *
	 * @param string $filename Filename.
	 * @return string
	 */
	public function path( string $filename ): string {
		$filename = str_replace( "\0", '', ltrim( $filename, '/' ) );

		// Iteratively strip '..' so a removal can never re-form a traversal
		// sequence (a single-pass '../' replace turns '....//' into '../').
		while ( false !== strpos( $filename, '..' ) ) {
			$filename = str_replace( '..', '', $filename );
		}

		return trailingslashit( EASYFONTS_CACHE_DIR ) . $filename;
	}

	/**
	 * Public URL for a cache-relative filename.
	 *
	 * When a CDN base is configured (Settings → cdn_url), the site origin is
	 * swapped for the CDN origin while the path is preserved — the standard
	 * pull-zone model. This one method is the single emission point for the
	 * consolidated stylesheet, every @font-face src, localised external CSS,
	 * and all preloads, so the CDN applies everywhere consistently.
	 *
	 * @param string $filename Filename.
	 * @return string
	 */
	public function url( string $filename ): string {
		$url = trailingslashit( EASYFONTS_CACHE_URL ) . ltrim( $filename, '/' );

		return self::cdn_rewrite( $url );
	}

	/**
	 * Public URL of a hosted FONT, versioned by the file itself.
	 *
	 * (2.0.4) Font URLs used to carry the site-wide cache-buster, which every
	 * settings save bumps. The consolidated stylesheet is written once and
	 * reused, so its @font-face URLs kept the old buster while preloads took
	 * the new one: two URLs for one file — the preload went unused ("preloaded
	 * but not used") and the font downloaded twice. A file's own modification
	 * time changes only when the file itself is (re)written, so every place
	 * that links a font — stylesheet, preload, localised theme CSS — computes
	 * the same URL, and a settings save no longer makes every returning visitor
	 * download every font again. Fonts are served immutable for a year, so the
	 * version is still needed for when a file really is re-downloaded.
	 *
	 * @param string $filename Cache-relative font filename.
	 * @return string
	 */
	public function font_url( string $filename ): string {
		$mtime = @filemtime( $this->path( $filename ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		return add_query_arg( 'ver', $mtime ? (int) $mtime : \EasyFonts\Settings::buster(), $this->url( $filename ) );
	}

	/**
	 * Rewrite a same-origin asset URL onto the configured CDN origin.
	 *
	 * The CDN value is treated as an origin (scheme + host[/optional base]);
	 * the asset path is preserved. Returns the URL unchanged when no CDN is set,
	 * the CDN is invalid, or the URL isn't same-origin.
	 *
	 * @param string $url Absolute same-origin URL.
	 * @return string
	 */
	public static function cdn_rewrite( string $url ): string {
		$cdn = self::cdn_base();

		if ( '' === $cdn || '' === $url ) {
			return $url;
		}

		$home = wp_parse_url( home_url() );

		if ( empty( $home['host'] ) ) {
			return $url;
		}

		$origin = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . $home['host']
			. ( isset( $home['port'] ) ? ':' . $home['port'] : '' );

		// Only rewrite our own origin; never touch third-party URLs.
		if ( 0 === strpos( $url, $origin ) ) {
			return $cdn . substr( $url, strlen( $origin ) );
		}

		// Protocol-relative or root-relative cache URLs (rare) → prefix the CDN.
		if ( 0 === strpos( $url, '//' ) ) {
			return $cdn . substr( $url, strpos( $url, '/', 2 ) );
		}

		return $url;
	}

	/**
	 * Normalised CDN origin from settings ('' when unset/invalid). Cached.
	 *
	 * @return string
	 */
	private static function cdn_base(): string {
		static $base = null;

		if ( null !== $base ) {
			return $base;
		}

		$raw = trim( (string) \EasyFonts\Settings::get( 'cdn_url', '' ) );

		if ( '' === $raw ) {
			return $base = '';
		}

		// Accept protocol-relative input by adopting the current scheme.
		if ( 0 === strpos( $raw, '//' ) ) {
			$raw = ( is_ssl() ? 'https:' : 'http:' ) . $raw;
		}

		if ( ! preg_match( '#^https?://#i', $raw ) ) {
			return $base = '';
		}

		return $base = untrailingslashit( esc_url_raw( $raw ) );
	}

	/**
	 * Is a current copy of this file in the cache? Files from before the last
	 * "Empty cache" don't count: they only stay for cached pages (see purge()).
	 *
	 * @param string $filename Filename.
	 * @return bool
	 */
	public function exists( string $filename ): bool {
		$path = $this->path( $filename );

		return is_file( $path ) && (int) filemtime( $path ) >= self::purged_at();
	}

	/**
	 * When the cache was last emptied (0 = never).
	 *
	 * @return int
	 */
	private static function purged_at(): int {
		return (int) get_option( 'easyfonts_purged_at', 0 );
	}

	/**
	 * Mark a stylesheet as still in use, at most once a day, so gc() keeps it.
	 *
	 * @param string $filename Filename.
	 * @return void
	 */
	public function keep( string $filename ): void {
		$path = $this->path( $filename );

		if ( (int) @filemtime( $path ) < time() - DAY_IN_SECONDS ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			@touch( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
	}

	/**
	 * File size in bytes (0 if missing).
	 *
	 * @param string $filename Filename.
	 * @return int
	 */
	public function size( string $filename ): int {
		$path = $this->path( $filename );

		return is_file( $path ) ? (int) filesize( $path ) : 0;
	}

	/**
	 * Atomically write content to a cache file.
	 *
	 * @param string $filename Filename (may include a subdir).
	 * @param string $content  Bytes.
	 * @return bool
	 */
	public function write( string $filename, string $content ): bool {
		$this->ensure_dir();

		$path = $this->path( $filename );
		$dir  = dirname( $path );

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$tmp = $path . '.' . wp_generate_password( 6, false ) . '.tmp';

		// phpcs:disable WordPress.WP.AlternativeFunctions
		$written = file_put_contents( $tmp, $content, LOCK_EX );

		if ( false === $written || $written < strlen( $content ) ) {
			@unlink( $tmp );
			return false;
		}

		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return true;
	}

	/**
	 * Total cache size in bytes.
	 *
	 * @return int
	 */
	public function total_size(): int {
		if ( ! is_dir( EASYFONTS_CACHE_DIR ) ) {
			return 0;
		}

		$bytes = 0;
		$since = self::purged_at();
		$iter  = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( EASYFONTS_CACHE_DIR, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iter as $file ) {
			if ( $file->getMTime() >= $since ) {
				$bytes += $file->getSize();
			}
		}

		return $bytes;
	}

	/**
	 * Empty the cache. Everything is downloaded and built again, but the old
	 * files stay on disk until gc() removes them: pages held by a page cache or
	 * CDN still link to them, and would lose their fonts.
	 */
	public function purge(): void {
		update_option( 'easyfonts_purged_at', time(), true );
		clearstatcache();
	}

	/**
	 * Remove files nothing links to any more: those from before the last
	 * "Empty cache", and stylesheets no page has used, once $days old.
	 *
	 * @param int $days Days to keep them for cached pages.
	 * @return void
	 */
	public function gc( int $days = 30 ): void {
		if ( ! is_dir( EASYFONTS_CACHE_DIR ) ) {
			return;
		}

		$limit  = time() - max( 1, $days ) * DAY_IN_SECONDS;
		$purged = self::purged_at();
		$iter   = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( EASYFONTS_CACHE_DIR, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iter as $file ) {
			$ext   = strtolower( $file->getExtension() );
			$mtime = $file->getMTime();
			$stale = $mtime < $purged ? $purged < $limit : ( 'css' === $ext && $mtime < $limit );

			if ( $stale && 'html' !== $ext ) {
				@unlink( $file->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		}
	}
}
