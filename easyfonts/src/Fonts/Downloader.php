<?php
/**
 * Remote fetcher for stylesheets and font binaries.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Fonts;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads Google/Bunny CSS and font files.
 */
class Downloader {

	/**
	 * Whether the network may be used in the current request, for stylesheets
	 * and font binaries. False during a normal visitor render (so the page is
	 * never blocked by synchronous downloads); true during admin/CLI/warm (probe) requests.
	 *
	 * @var bool
	 */
	private static bool $allow_fonts = true;

	/**
	 * Allow/disallow remote font-binary downloads for this request.
	 *
	 * @param bool $allow Allowed?
	 * @return void
	 */
	public static function set_allow_fonts( bool $allow ): void {
		self::$allow_fonts = $allow;
	}

	/**
	 * Are remote font-binary downloads currently allowed?
	 *
	 * @return bool
	 */
	public static function fonts_allowed(): bool {
		return self::$allow_fonts;
	}

	/**
	 * Modern desktop UA so the API returns woff2.
	 */
	const UA_WOFF2 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:124.0) Gecko/20100101 Firefox/124.0';

	/**
	 * SSRF guard for stylesheet fetches. Unlike font binaries (locked to a
	 * provider allow-list), CSS may legitimately be fetched from ANY public host
	 * — that's how fonts hidden in third-party/CDN stylesheets are detected. So
	 * here we don't allow-list hosts; we deny-list internal targets: non-HTTP(S)
	 * schemes and any host that resolves to a private, reserved, loopback or
	 * link-local address (e.g. 127.0.0.1, 10/8, 192.168/16, 169.254.169.254).
	 * This blocks pointing the fetcher at internal services without affecting
	 * any real public stylesheet. Filterable for intranet installs.
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	public static function is_public_url( string $url ): bool {
		/**
		 * Allow fetching from private/internal hosts (intranet installs).
		 *
		 * @param bool   $allow Default false.
		 * @param string $url   The URL under test.
		 */
		if ( apply_filters( 'easyfonts_allow_private_fetch', false, $url ) ) {
			return true;
		}

		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = trim( (string) ( $parts['host'] ?? '' ), '[]' ); // [::1] → ::1.

		if ( ( 'http' !== $scheme && 'https' !== $scheme ) || '' === $host ) {
			return false;
		}

		// Collect candidate IPs: literal host, or resolved A/AAAA records.
		$ips = array();

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips[] = $host;
		} else {
			$v4 = gethostbynamel( $host );

			if ( is_array( $v4 ) ) {
				$ips = array_merge( $ips, $v4 );
			}

			if ( function_exists( 'dns_get_record' ) ) {
				$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

				if ( is_array( $v6 ) ) {
					foreach ( $v6 as $rec ) {
						if ( ! empty( $rec['ipv6'] ) ) {
							$ips[] = $rec['ipv6'];
						}
					}
				}
			}
		}

		// Couldn't resolve → not a known-internal target; let the HTTP layer
		// deal with it (it simply won't connect).
		if ( empty( $ips ) ) {
			return true;
		}

		foreach ( $ips as $ip ) {
			// An IPv4 address written as IPv6 (::ffff:127.0.0.1) is that address.
			$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

			if ( is_string( $bin ) && 16 === strlen( $bin ) && in_array( substr( $bin, 0, 12 ), array( str_repeat( "\0", 10 ) . "\xff\xff", str_repeat( "\0", 12 ), "\0\x64\xff\x9b" . str_repeat( "\0", 8 ) ), true ) ) {
				$ip = (string) inet_ntop( substr( $bin, 12 ) );
			}

			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE )
				|| preg_match( '/^100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip ) ) {
				return false; // private / reserved / loopback / link-local / shared (100.64/10).
			}
		}

		return true;
	}

	/**
	 * GET a URL, following redirects by hand so that every hop passes the same
	 * address check as the first. WordPress would follow them unchecked.
	 *
	 * @param string   $url     URL.
	 * @param array    $args    wp_remote_get() arguments.
	 * @param callable $allowed fn(string $url): bool.
	 * @return array|\WP_Error|null Response, or null when an address is refused.
	 */
	private static function get( string $url, array $args, callable $allowed ) {
		$args['redirection'] = 0;

		for ( $hop = 0; $hop <= 3; $hop++ ) {
			if ( ! $allowed( $url ) ) {
				return null;
			}

			$response = wp_remote_get( $url, $args );
			$location = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'location' );
			$location = is_array( $location ) ? (string) end( $location ) : (string) $location;

			if ( '' === $location || ! in_array( (int) wp_remote_retrieve_response_code( $response ), array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}

			$url = \WP_Http::make_absolute_url( $location, $url );
		}

		return null;
	}

	/**
	 * Did a visitor render need something that isn't stored yet? The output
	 * buffer then starts a background warm, which may use the network.
	 *
	 * @var bool
	 */
	private static bool $pending = false;

	/**
	 * Read and reset the pending flag.
	 *
	 * @return bool
	 */
	public static function take_pending(): bool {
		$pending       = self::$pending;
		self::$pending = false;

		return $pending;
	}

	/**
	 * Was the last null from fetch_css() "not fetched yet" (a warm will get it),
	 * as opposed to "the server didn't deliver it"?
	 *
	 * @var bool
	 */
	public bool $cold = false;

	/**
	 * CSS text of a remote stylesheet.
	 *
	 * A visitor render only ever reads the stored copy, so no page waits for
	 * another server: a missing copy returns null and an old one is used as it
	 * is, and both ask for a background warm, which fetches. A settings save
	 * keeps stored copies; "Empty cache" drops them.
	 *
	 * @param string $url        Stylesheet URL.
	 * @param bool   $fonts_only Store and return '' when the sheet loads no provider fonts.
	 * @return string|null
	 */
	public function fetch_css( string $url, bool $fonts_only = false ): ?string {
		$url    = \EasyFonts\Detect\Providers::normalize_url( $url );
		$key    = 'easyfonts_css_' . md5( $url . '|' . (int) get_option( 'easyfonts_purged_at', 0 ) );
		$stored = get_transient( $key );

		$this->cold = false;

		if ( ! is_array( $stored ) ) {
			// Stored by 2.0.4, under a key that changed with every settings save.
			$legacy = get_transient( 'easyfonts_css_' . md5( $url . '|' . \EasyFonts\Settings::buster() ) );
			$stored = is_string( $legacy ) && false !== strpos( $legacy, '{' ) ? array( 'css' => $legacy, 'at' => 0 ) : array();
		}

		/**
		 * How long a failed stylesheet fetch is remembered before retrying.
		 *
		 * @param int $ttl Seconds.
		 */
		$fail_ttl = (int) apply_filters( 'easyfonts_css_fail_ttl', HOUR_IN_SECONDS );
		$copy     = isset( $stored['css'] ) ? (string) $stored['css'] : null;
		$age      = time() - (int) ( $stored['at'] ?? 0 );

		// Still current — or failed so recently that asking again is pointless.
		if ( ! empty( $stored['failed'] ) ? $age < $fail_ttl : ( null !== $copy && $age < WEEK_IN_SECONDS ) ) {
			return $copy;
		}

		if ( ! self::$allow_fonts ) {
			self::$pending = true;
			$this->cold    = array() === $stored;
			return $copy;
		}

		$response = self::get(
			$url,
			array(
				/**
				 * Timeout for stylesheet fetches (seconds).
				 *
				 * @param int $timeout
				 */
				'timeout'    => (int) apply_filters( 'easyfonts_css_timeout', 10 ),
				'user-agent' => apply_filters( 'easyfonts_css_user_agent', self::UA_WOFF2 ),
			),
			array( __CLASS__, 'is_public_url' )
		);

		$ok   = null !== $response && ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		$body = $ok ? (string) wp_remote_retrieve_body( $response ) : '';

		// An error page sent with status 200 is a failure as well. A copy we
		// already have stays in use.
		if ( '' === $body || 0 === strpos( ltrim( $body ), '<' ) ) {
			set_transient( $key, array( 'css' => $copy, 'at' => time(), 'failed' => 1 ), 2 * MONTH_IN_SECONDS );
			return $copy;
		}

		if ( $fonts_only && ! \EasyFonts\Detect\Providers::mentioned_in( $body ) ) {
			$body = '';
		}

		set_transient( $key, array( 'css' => $body, 'at' => time() ), 2 * MONTH_IN_SECONDS );

		return $body;
	}

	/**
	 * Did this font file fail to download? 'gone' = the server says it doesn't
	 * exist, so browsers wouldn't get it either; 'retry' = some other failure;
	 * '' = no failure known, or time to try again. A visitor render can't try,
	 * so it keeps the last answer and asks for a warm.
	 *
	 * @param string $url Font file URL.
	 * @return string
	 */
	public function font_failure( string $url ): string {
		$known = get_transient( 'easyfonts_font_failures' );
		$entry = is_array( $known ) ? ( $known[ md5( $url ) ] ?? null ) : null;

		if ( ! is_array( $entry ) ) {
			return '';
		}

		if ( $entry[1] <= time() ) {
			if ( self::$allow_fonts ) {
				return '';
			}

			self::$pending = true;
		}

		return (string) $entry[0];
	}

	/**
	 * Remember a failed font download, so it isn't repeated on every warm.
	 *
	 * @param string $url  Font file URL.
	 * @param string $kind 'gone' (a day) or 'retry' (an hour).
	 * @return null
	 */
	private function fail_font( string $url, string $kind ) {
		$known = get_transient( 'easyfonts_font_failures' );
		$known = is_array( $known ) ? array_slice( $known, -199, null, true ) : array();

		$known[ md5( $url ) ] = array( $kind, time() + ( 'gone' === $kind ? DAY_IN_SECONDS : HOUR_IN_SECONDS ) );
		set_transient( 'easyfonts_font_failures', $known, WEEK_IN_SECONDS );

		return null;
	}

	/**
	 * Download a font binary into the cache and return [filename, ext, size].
	 *
	 * @param string  $url      Font file URL.
	 * @param string  $basename Cache basename (without extension).
	 * @param Storage $storage  Storage.
	 * @return array{file:string,ext:string,size:int}|null
	 */
	public function fetch_font( string $url, string $basename, Storage $storage ): ?array {
		// Never download a font binary during a normal visitor page render — that
		// is what could stall the request and white-screen the site. On the render
		// path we serve only already-cached fonts; missing ones are fetched by a
		// background warm (probe) request. Admin/CLI/warm requests set this true.
		if ( ! self::$allow_fonts ) {
			return null;
		}

		$url = \EasyFonts\Detect\Providers::normalize_url( $url );

		// SSRF guard: only fetch font binaries from recognised provider hosts
		// (or the site's own origin). A crafted @font-face can otherwise point
		// src at an internal address; this blocks that without affecting any
		// legitimate Google/Bunny/wp.com font. Filterable for niche providers.
		$response = self::get(
			$url,
			array(
				'timeout'    => 10,
				'user-agent' => self::UA_WOFF2,
			),
			array( __CLASS__, 'host_allowed' )
		);

		if ( null === $response || is_wp_error( $response ) ) {
			return $this->fail_font( $url, 'retry' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			return $this->fail_font( $url, 404 === $code || 410 === $code ? 'gone' : 'retry' );
		}

		// The bytes decide what it is: a firewall or login page can arrive with
		// status 200 and a font's Content-Type.
		$body = (string) wp_remote_retrieve_body( $response );
		$ext  = self::font_ext( $body );

		if ( '' === $ext ) {
			return $this->fail_font( $url, 'retry' );
		}

		$filename = $basename . '.' . $ext;

		if ( ! $storage->write( $filename, $body ) ) {
			return null;
		}

		return array(
			'file' => $filename,
			'ext'  => $ext,
			'size' => strlen( $body ),
		);
	}

	/**
	 * Font type from the first bytes of a file ('' = not a font).
	 *
	 * @param string $bytes File contents (the first 4 bytes are enough).
	 * @return string
	 */
	public static function font_ext( string $bytes ): string {
		$map = array(
			'wOF2'             => 'woff2',
			'wOFF'             => 'woff',
			"\x00\x01\x00\x00" => 'ttf',
			'true'             => 'ttf',
			'OTTO'             => 'otf',
		);

		return $map[ substr( $bytes, 0, 4 ) ] ?? '';
	}

	/**
	 * A small TrueType copy of a Google family, for reading its metrics: only
	 * the characters we measure (`text=`), and no browser user agent, which
	 * makes Google answer with TrueType. Never written to disk.
	 *
	 * @param string $family Family name (e.g. "Open Sans").
	 * @param string $weight Weight to measure.
	 * @return string|null
	 */
	public function fetch_family_ttf( string $family, string $weight = '400' ): ?string {
		$url = 'https://fonts.googleapis.com/css2?family=' . str_replace( '%20', '+', rawurlencode( $family ) )
			. ':wght@' . max( 1, absint( $weight ) ) . '&text=' . rawurlencode( count_chars( \EasyFonts\Parser\FontMetricsReader::SAMPLE, 3 ) );
		$args = array(
			'timeout'    => 10,
			'user-agent' => 'EasyFonts',
		);
		$ok   = static function ( $response ) {
			return null !== $response && ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		};

		$response = self::get( $url, $args, array( __CLASS__, 'host_allowed' ) );

		if ( ! $ok( $response ) || ! preg_match( '/url\(\s*[\'"]?([^\'")]+)/i', (string) wp_remote_retrieve_body( $response ), $m ) ) {
			return null;
		}

		$response = self::get( $m[1], $args, array( __CLASS__, 'host_allowed' ) );
		$bytes    = $ok( $response ) ? (string) wp_remote_retrieve_body( $response ) : '';

		return '' === $bytes ? null : $bytes;
	}

	/**
	 * Is this URL host allowed for font-binary downloads? Provider font hosts
	 * plus the site's own origin. Filterable via `easyfonts_font_src_hosts`.
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	public static function host_allowed( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' === $host || ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
			return false;
		}

		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		/**
		 * Allowed host suffixes for downloading font binaries.
		 *
		 * @param string[] $hosts
		 */
		$allowed = apply_filters(
			'easyfonts_font_src_hosts',
			array(
				'fonts.gstatic.com',
				'fonts.googleapis.com',
				'fonts.bunny.net',
				'fonts.wp.com',
				'fonts-api.wp.com',
				's.w.org',
				'i0.wp.com',
				'i1.wp.com',
				'i2.wp.com',
			)
		);

		if ( '' !== $own ) {
			$allowed[] = $own;
		}

		foreach ( $allowed as $candidate ) {
			$candidate = strtolower( trim( (string) $candidate ) );

			if ( '' === $candidate ) {
				continue;
			}

			// Exact host or a subdomain of an allowed host.
			if ( $host === $candidate || substr( $host, -strlen( '.' . $candidate ) ) === '.' . $candidate ) {
				return true;
			}
		}

		return false;
	}
}
