<?php
/**
 * REST API.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Admin;

use EasyFonts\Database\Migrator;
use EasyFonts\Detect\Providers;
use EasyFonts\Fonts\Registry;
use EasyFonts\Fonts\Storage;
use EasyFonts\Fonts\UsageTracker;
use EasyFonts\Settings;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and handles all REST routes.
 */
class RestApi {

	const NS = 'easyfonts/v1';

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
		// After core's cookie check (priority 100).
		add_filter( 'rest_authentication_errors', array( $this, 'accept_cached_page_token' ), 101 );
	}

	/**
	 * (2.0.4) Let a page-cached beacon through on its cache-safe token.
	 *
	 * A cached page carries the nonce it was rendered with, which expires
	 * within a day. WordPress rejects ANY REST request carrying an invalid
	 * nonce (403 rest_cookie_invalid_nonce) before the route runs — logged in
	 * or not — so the token those pages also send was never checked, and every
	 * beacon from a day-old cached page failed. Since 2.0.4 the scripts send
	 * the token alone; this covers pages cached by older versions. Only for
	 * the two public endpoints, only with a valid token, and the request then
	 * runs as no user — exactly as if no nonce had been sent.
	 *
	 * @param mixed $result Authentication result so far.
	 * @return mixed
	 */
	public function accept_cached_page_token( $result ) {
		if ( ! is_wp_error( $result ) || 'rest_cookie_invalid_nonce' !== $result->get_error_code() ) {
			return $result;
		}

		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? untrailingslashit( (string) $GLOBALS['wp']->query_vars['rest_route'] ) : '';

		if ( ! in_array( $route, array( '/' . self::NS . '/beacon', '/' . self::NS . '/async-fonts' ), true ) ) {
			return $result;
		}

		$token = isset( $_GET['_eftoken'] ) ? (string) wp_unslash( $_GET['_eftoken'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( '' === $token || ! hash_equals( Settings::beacon_token(), $token ) ) {
			return $result;
		}

		wp_set_current_user( 0 );

		return true;
	}

	/**
	 * Register routes.
	 */
	public function register(): void {
		$admin = array( $this, 'can_manage' );

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => $admin,
				),
			)
		);

		register_rest_route( self::NS, '/fonts', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_fonts' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/font/toggle', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'toggle_font' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/fonts/bulk', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'bulk_toggle' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/optimize', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'optimize' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/usage', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_usage' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/stats', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_stats' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/purge', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'purge' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/repair', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'repair' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/diagnostics', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'diagnostics' ),
			'permission_callback' => $admin,
		) );

		// Public beacon ingest (nonce-checked in handler).
		register_rest_route( self::NS, '/beacon', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'beacon' ),
			'permission_callback' => '__return_true',
		) );

		// Public async-font ingest: records Google/Bunny CSS URLs injected by JS
		// at runtime so the next render can self-host them (nonce-checked).
		register_rest_route( self::NS, '/async-fonts', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'async_fonts' ),
			'permission_callback' => '__return_true',
		) );

		// Settings export / import (admin only).
		register_rest_route( self::NS, '/export', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'export_settings' ),
			'permission_callback' => $admin,
		) );

		register_rest_route( self::NS, '/import', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'import_settings' ),
			'permission_callback' => $admin,
		) );
	}

	/**
	 * Authorise a public (beacon / async-fonts) request: accept the cache-safe
	 * site token, or a valid REST nonce (fresh, uncached pages).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private function public_request_authorized( WP_REST_Request $request ): bool {
		$token = (string) $request->get_param( '_eftoken' );

		if ( '' !== $token && hash_equals( Settings::beacon_token(), $token ) ) {
			return true;
		}

		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( ! $nonce ) {
			$nonce = $request->get_param( '_wpnonce' );
		}

		return (bool) wp_verify_nonce( (string) $nonce, 'wp_rest' );
	}

	/**
	 * Capability gate.
	 *
	 * @return bool
	 */
	public function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /settings
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings(): WP_REST_Response {
		return new WP_REST_Response( Settings::all(), 200 );
	}

	/**
	 * POST /settings
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function save_settings( WP_REST_Request $request ): WP_REST_Response {
		$input   = (array) $request->get_json_params();
		$current = Settings::all();

		$bools = array( 'enabled', 'auto_config', 'strip_hints', 'smart_preload', 'metric_fallbacks', 'beacon', 'inline_css', 'async_blocker', 'remove_data_on_uninstall' );

		foreach ( $bools as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = $input[ $key ] ? 1 : 0;
			}
		}

		if ( isset( $input['font_display'] ) ) {
			$allowed                  = array( 'swap', 'fallback', 'optional', 'block', 'auto', 'none' );
			$val                      = sanitize_text_field( $input['font_display'] );
			$current['font_display']  = in_array( $val, $allowed, true ) ? $val : 'swap';
		}

		if ( array_key_exists( 'cdn_url', $input ) ) {
			$cdn = trim( (string) $input['cdn_url'] );

			// Accept protocol-relative; require http(s); store without trailing slash.
			if ( '' === $cdn ) {
				$current['cdn_url'] = '';
			} else {
				if ( 0 === strpos( $cdn, '//' ) ) {
					$cdn = ( is_ssl() ? 'https:' : 'http:' ) . $cdn;
				}

				$current['cdn_url'] = preg_match( '#^https?://#i', $cdn )
					? untrailingslashit( esc_url_raw( $cdn ) )
					: '';
			}
		}

		if ( isset( $input['subsets'] ) && is_array( $input['subsets'] ) ) {
			$current['subsets'] = array_values( array_map( 'sanitize_text_field', $input['subsets'] ) );
		}

		if ( isset( $input['excluded_urls'] ) && is_array( $input['excluded_urls'] ) ) {
			$current['excluded_urls'] = array_values( array_filter( array_map( array( $this, 'clean_path' ), $input['excluded_urls'] ) ) );
		}

		Settings::save( $current );
		Settings::bump_buster();

		return new WP_REST_Response( Settings::all(), 200 );
	}

	/**
	 * GET /fonts
	 *
	 * @return WP_REST_Response
	 */
	public function get_fonts(): WP_REST_Response {
		$rendered = ( new UsageTracker() )->rendered_set();

		$grouped = ( new Registry() )->grouped_with_usage(
			$rendered['variants'],
			$rendered['families']
		);

		return new WP_REST_Response( $grouped, 200 );
	}

	/**
	 * POST /font/toggle — enable/disable or set preload on a variant or family.
	 *
	 * Body: { field: 'enabled'|'preloaded', value: bool, family: string,
	 *         weight?: string, style?: string }
	 * Omitting weight/style targets the whole family.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function toggle_font( WP_REST_Request $request ): WP_REST_Response {
		$params = (array) $request->get_json_params();

		$field  = sanitize_text_field( $params['field'] ?? '' );
		$family = sanitize_text_field( $params['family'] ?? '' );
		$weight = isset( $params['weight'] ) ? sanitize_text_field( (string) $params['weight'] ) : '';
		$style  = isset( $params['style'] ) ? sanitize_text_field( (string) $params['style'] ) : '';
		$value  = ! empty( $params['value'] );

		$column = 'enabled' === $field ? 'is_enabled' : ( 'preloaded' === $field ? 'is_preloaded' : '' );

		if ( '' === $column || '' === $family ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'bad_request' ), 400 );
		}

		( new Registry() )->set_flag( $column, $value, $family, $weight, $style );

		// Enabling/disabling changes which fonts the stylesheet contains, so the
		// next render must rebuild it; bump the buster to invalidate caches.
		if ( 'is_enabled' === $column ) {
			Settings::bump_buster();
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * POST /fonts/bulk — enable/disable (or preload) every font in a scope at
	 * once. Body: { field:'enabled'|'preloaded', value:bool, scope:'used'|'unused'|'all' }
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function bulk_toggle( WP_REST_Request $request ): WP_REST_Response {
		$params = (array) $request->get_json_params();

		$field  = 'preloaded' === ( $params['field'] ?? '' ) ? 'is_preloaded' : 'is_enabled';
		$value  = ! empty( $params['value'] );
		$scope  = in_array( $params['scope'] ?? 'all', array( 'used', 'unused', 'all' ), true ) ? ( $params['scope'] ?? 'all' ) : 'all';

		// With a search filter on, only the families on screen.
		$only = isset( $params['families'] ) && is_array( $params['families'] )
			? array_map( 'strval', array_filter( $params['families'], 'is_scalar' ) )
			: null;

		$registry = new Registry();

		if ( 'all' === $scope && null === $only ) {
			$registry->set_flag_all( $field, $value );
		} else {
			$rendered = ( new UsageTracker() )->rendered_set();
			$grouped  = $registry->grouped_with_usage( $rendered['variants'], $rendered['families'] );

			foreach ( $grouped as $family ) {
				$is_used = ! empty( $family['used'] );

				if ( null !== $only && ! in_array( (string) $family['family'], $only, true ) ) {
					continue;
				}

				if ( 'all' === $scope || ( 'used' === $scope && $is_used ) || ( 'unused' === $scope && ! $is_used ) ) {
					$registry->set_flag( $field, $value, $family['family'] );
				}
			}
		}

		if ( 'is_enabled' === $field ) {
			Settings::bump_buster();
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Clean an excluded address. Decoded first: sanitize_text_field() drops
	 * percent-encoded letters, which is how a non-Latin address is copied.
	 *
	 * @param mixed $url Address or path.
	 * @return string
	 */
	private function clean_path( $url ): string {
		return is_scalar( $url ) ? sanitize_text_field( rawurldecode( (string) $url ) ) : '';
	}

	/**
	 * POST /optimize — prime optimisation now via a cache-busting loopback to
	 * the front page, so the user doesn't have to visit it manually.
	 *
	 * @return WP_REST_Response
	 */
	public function optimize(): WP_REST_Response {
		$targets = apply_filters(
			'easyfonts_optimize_urls',
			array( home_url( '/' ) )
		);

		// Clear any throttled decision for the target routes so the X-ray beacon
		// that runs right after this is accepted immediately (a fresh, on-demand
		// measurement rather than waiting out the throttle window).
		$tracker = new UsageTracker();

		foreach ( (array) $targets as $t ) {
			$tracker->forget_decision( UsageTracker::route_for( (string) $t ) );
		}

		$ok = 0;

		foreach ( (array) $targets as $target ) {
			// Cache-busting param forces a fresh PHP render (bypasses page cache).
			// The warm key authorises this unauthenticated self-request to download.
			$url = add_query_arg(
				array(
					'easyfonts_probe' => Settings::warm_key(),
					'efbust'          => (string) time(),
				),
				$target
			);

			$response = wp_remote_get(
				$url,
				array(
					'timeout'   => 30,
					/**
					 * Verify SSL on the loopback self-request. True by default;
					 * filter to false only for self-signed/staging certs.
					 *
					 * @param bool $verify
					 */
					'sslverify' => (bool) apply_filters( 'easyfonts_loopback_sslverify', true ),
				)
			);

			if ( ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) < 400 ) {
				$ok++;
			}
		}

		$stats = ( new Registry() )->stats();

		return new WP_REST_Response(
			array(
				'ok'       => $ok > 0,
				'probed'   => $ok,
				'families' => $stats['families'],
				'variants' => $stats['variants'],
				// The admin loads this in a hidden iframe to run the real-browser
				// X-ray (beacon), which measures rendered fonts + subsets.
				'probe_url' => add_query_arg( 'easyfonts_probe', (string) time(), home_url( '/' ) ),
				// Snapshot of the last-beacon time BEFORE the X-ray; the client
				// polls /stats and watches for this to advance, which confirms the
				// iframe actually rendered (and wasn't blocked by X-Frame-Options).
				'beacon_before' => (int) get_option( 'easyfonts_last_beacon', 0 ),
			),
			200
		);
	}

	/**
	 * GET /usage
	 *
	 * @return WP_REST_Response
	 */
	public function get_usage(): WP_REST_Response {
		return new WP_REST_Response( ( new UsageTracker() )->summary(), 200 );
	}

	/**
	 * GET /stats
	 *
	 * @return WP_REST_Response
	 */
	public function get_stats(): WP_REST_Response {
		$registry = new Registry();
		$storage  = new Storage();
		$stats    = $registry->stats();

		return new WP_REST_Response(
			array(
				'families'    => $stats['families'],
				'variants'    => $stats['variants'],
				'hosted_kb'   => (int) round( $stats['bytes'] / 1024 ),
				'cache_kb'    => (int) round( $storage->total_size() / 1024 ),
				'detectors'   => (array) Settings::get( 'detectors', array() ),
				'last_buster' => Settings::buster(),
				'last_beacon' => (int) get_option( 'easyfonts_last_beacon', 0 ),
			),
			200
		);
	}

	/**
	 * POST /purge — clear cache + tables, keep settings.
	 *
	 * @return WP_REST_Response
	 */
	public function purge(): WP_REST_Response {
		( new Storage() )->purge();
		( new Registry() )->truncate();
		( new UsageTracker() )->truncate();

		delete_option( 'easyfonts_processed_local' );
		delete_option( 'easyfonts_processed_external' );
		delete_option( 'easyfonts_async_urls' );
		delete_option( 'easyfonts_warm_key' ); // Rotate the loopback secret.

		$settings              = Settings::all();
		$settings['detectors'] = array();
		Settings::save( $settings );
		Settings::bump_buster();

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * POST /repair — drop + recreate the tables (fixes stale/legacy schema),
	 * then clear cache + learned state so the next page view rebuilds cleanly.
	 *
	 * @return WP_REST_Response
	 */
	public function repair(): WP_REST_Response {
		( new Migrator() )->repair();
		( new Storage() )->purge();

		delete_option( 'easyfonts_processed_local' );
		delete_option( 'easyfonts_processed_external' );
		delete_option( 'easyfonts_async_urls' );
		delete_option( 'easyfonts_warm_key' ); // Rotate the loopback secret.
		delete_transient( 'easyfonts_schema_checked' );

		$settings              = Settings::all();
		$settings['detectors'] = array();
		Settings::save( $settings );
		Settings::bump_buster();

		return new WP_REST_Response(
			array(
				'ok'     => true,
				'tables' => ( new Migrator() )->status(),
			),
			200
		);
	}

	/**
	 * GET /diagnostics
	 *
	 * @return WP_REST_Response
	 */
	public function diagnostics(): WP_REST_Response {
		return new WP_REST_Response( Diagnostics::collect(), 200 );
	}

	/**
	 * POST /beacon — ingest real-render decisions.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function beacon( WP_REST_Request $request ): WP_REST_Response {
		if ( ! $this->public_request_authorized( $request ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		$params = (array) $request->get_json_params();
		$route  = UsageTracker::route_for( (string) wp_check_invalid_utf8( is_string( $params['route'] ?? null ) ? $params['route'] : '/' ) );
		$device = 'mobile' === ( $params['device'] ?? '' ) ? 'mobile' : 'desktop';
		$usage  = new UsageTracker();

		// Anyone can send this request, so it only counts for a page this site has
		// hosted fonts on, and (below) for the fonts it hosts.
		if ( ! $usage->is_known_route( $route ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => true ), 200 );
		}

		// Hard caps on payload size (defence against oversized public payloads).
		$rendered = $this->hosted_variants( $params['rendered'] ?? null );
		$unload   = $this->hosted_variants( $params['unload'] ?? null );

		// Per-route/device throttle: once we record a beacon for a route we
		// ignore further beacons for it for a short window. This bounds writes
		// on an anonymous endpoint and neutralises repeated-request abuse, while
		// still letting used/unused classification and page scoping self-correct
		// quickly (hourly by default) as pages change — the old week-long
		// write-once meant a font that started or stopped being used wasn't
		// reflected for days.
		$throttle = (int) apply_filters( 'easyfonts_beacon_throttle_hours', 1 );

		if ( $throttle > 0 && $usage->has_fresh_decision( $route, $device, $throttle )
			&& ! $usage->contradicts_misses( $route, array_column( $rendered, 'family' ) ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'cached' => true ), 200 );
		}

		// Mark that a real-browser beacon just reported in. The admin polls this
		// after opening the optimize iframe to confirm the X-ray actually ran
		// (vs. being blocked by X-Frame-Options / CSP).
		update_option( 'easyfonts_last_beacon', time(), false );

		// Record observed usage.
		$records = array();

		foreach ( $rendered as $r ) {
			$records[] = $r + array(
				'origin'   => 'beacon',
				'rendered' => 1,
			);
		}

		// Also record what loaded but never rendered, as beacon-origin rows with
		// rendered = 0. This is what lets page scoping tell a CONFIRMED-unused
		// font (drop it from this page) apart from a font that simply hasn't been
		// measured yet (keep it) — so a newly added/replaced font is never
		// wrongly scoped out before the beacon has judged it.
		foreach ( $unload as $u ) {
			$records[] = array( 'above_fold' => 0 ) + $u + array(
				'origin'   => 'beacon',
				'rendered' => 0,
			);
		}

		if ( ! empty( $records ) ) {
			$usage->record( $route, url_to_postid( Providers::normalize_url( $route ) ), $records );

			// Refresh the uniformly-above-the-fold family cache from the updated
			// usage data. Runs only when a beacon is accepted (throttled), so the
			// cost is a single grouped scan of the capped usage table.
			$usage->recompute_global_preload();
		}

		// Persist the raw beacon measurement for this route/device. Page scoping
		// and preload are driven from the recorded usage above (family-level,
		// self-correcting); this row anchors the per-route throttle (updated_at)
		// and keeps the raw above-the-fold/unrendered snapshot for diagnostics.
		$above = static function ( $r ) {
			return $r['above_fold'];
		};

		$usage->store_decision( $route, $device, array_filter( $rendered, $above ), $unload );

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Reduce reported {family,weight,style} entries to fonts this site hosts. A
	 * weight that isn't one of the hosted ones (text in 600 with only 400 and 700
	 * hosted) is kept, rounded to hundreds.
	 *
	 * @param mixed $list Reported list.
	 * @return array<int,array{family:string,weight:string,style:string,above_fold:int}>
	 */
	private function hosted_variants( $list ): array {
		static $hosted = null;

		if ( null === $hosted ) {
			$hosted = array();

			foreach ( ( new Registry() )->faces() as $family => $faces ) {
				$hosted[ strtolower( (string) $family ) ] = array( (string) $family, $faces );
			}
		}

		$out = array();

		foreach ( is_array( $list ) ? array_slice( $list, 0, 200 ) : array() as $item ) {
			$known = is_array( $item ) && is_string( $item['family'] ?? null ) ? ( $hosted[ strtolower( trim( $item['family'] ) ) ] ?? null ) : null;

			if ( null === $known ) {
				continue;
			}

			$weight = is_scalar( $item['weight'] ?? null ) ? (string) $item['weight'] : '400';
			$style  = is_scalar( $item['style'] ?? null ) ? (string) $item['style'] : 'normal';

			if ( ! isset( $known[1][ $weight . '|' . $style ] ) ) {
				$weight = (string) min( 900, max( 100, 100 * (int) round( (int) $weight / 100 ) ) );
				$style  = 0 === strpos( $style, 'italic' ) || 0 === strpos( $style, 'oblique' ) ? 'italic' : 'normal';
			}

			$out[] = array(
				'family'     => $known[0],
				'weight'     => $weight,
				'style'      => $style,
				'above_fold' => ! empty( $item['above_fold'] ) ? 1 : 0,
			);
		}

		return $out;
	}

	/**
	 * POST /async-fonts — record Google/Bunny CSS URLs that were injected by
	 * JavaScript at runtime (caught client-side by async-blocker.js) so the next
	 * server render can self-host them. Nonce-checked, provider-validated, and
	 * capped. Public input only ever queues *provider* CSS URLs for hosting; it
	 * cannot write arbitrary data or flip any persistent setting.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function async_fonts( WP_REST_Request $request ): WP_REST_Response {
		if ( ! $this->public_request_authorized( $request ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		if ( ! Settings::get( 'enabled', 1 ) || ! Settings::get( 'async_blocker', 0 ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		$params = (array) $request->get_json_params();
		$route  = is_string( $params['route'] ?? null ) ? $params['route'] : '';
		$sig    = is_string( $params['sig'] ?? null ) ? $params['sig'] : '';

		// Anyone can send this request: it only counts for the page it was sent
		// from, which proves with a signature that this site rendered it.
		if ( '' === $route || ! hash_equals( Settings::route_signature( $route ), $sig ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'queued' => 0 ), 200 );
		}

		$stored = array_filter( (array) get_option( 'easyfonts_async_urls', array() ), 'is_array' );
		$before = $stored;
		$list   = $stored[ $route ] ?? array();

		foreach ( is_array( $params['urls'] ?? null ) ? array_slice( $params['urls'], 0, 10 ) : array() as $raw ) {
			$url = is_string( $raw ) && strlen( $raw ) < 1000 ? esc_url_raw( Providers::normalize_url( $raw ) ) : '';

			// Only accept genuine provider stylesheet URLs.
			if ( '' !== $url && Providers::is_css_url( $url ) && ( isset( $list[ $url ] ) || count( $list ) < 10 ) ) {
				$list[ $url ] = $list[ $url ] ?? time();
			}
		}

		// Keep the queue bounded: 10 per page, the 200 latest pages.
		if ( ! empty( $list ) && $list !== ( $before[ $route ] ?? array() ) ) {
			unset( $stored[ $route ] );
			$stored[ $route ] = $list;
			update_option( 'easyfonts_async_urls', array_slice( $stored, -200, null, true ), false );
		}

		return new WP_REST_Response( array( 'ok' => true, 'queued' => count( $list ) ), 200 );
	}

	/**
	 * GET /export — return the current settings as a portable JSON payload.
	 *
	 * @return WP_REST_Response
	 */
	public function export_settings(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'_type'    => 'easyfonts-settings',
				'_version' => EASYFONTS_VERSION,
				'settings' => Settings::all(),
			),
			200
		);
	}

	/**
	 * POST /import — replace settings from an exported payload. Values are run
	 * through the same validation as the normal save path (no raw write).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function import_settings( WP_REST_Request $request ): WP_REST_Response {
		$body = (array) $request->get_json_params();

		// Accept either the wrapped export ({settings:{…}}) or a bare object.
		$incoming = isset( $body['settings'] ) && is_array( $body['settings'] ) ? $body['settings'] : $body;

		if ( empty( $incoming ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'empty' ), 400 );
		}

		$defaults = Migrator::default_settings();
		$current  = Settings::all();

		// Booleans.
		foreach ( array( 'enabled', 'auto_config', 'strip_hints', 'smart_preload', 'metric_fallbacks', 'beacon', 'inline_css', 'async_blocker', 'remove_data_on_uninstall' ) as $key ) {
			if ( array_key_exists( $key, $incoming ) ) {
				$current[ $key ] = $incoming[ $key ] ? 1 : 0;
			}
		}

		// font-display.
		if ( isset( $incoming['font_display'] ) ) {
			$allowed                 = array( 'swap', 'fallback', 'optional', 'block', 'auto', 'none' );
			$val                     = sanitize_text_field( (string) $incoming['font_display'] );
			$current['font_display'] = in_array( $val, $allowed, true ) ? $val : 'swap';
		}

		// Subsets / excluded URLs (arrays of strings).
		foreach ( array( 'subsets', 'excluded_urls' ) as $key ) {
			if ( isset( $incoming[ $key ] ) && is_array( $incoming[ $key ] ) ) {
				$current[ $key ] = array_values( array_filter( array_map( 'excluded_urls' === $key ? array( $this, 'clean_path' ) : 'sanitize_text_field', $incoming[ $key ] ) ) );
			}
		}

		// CDN URL.
		if ( array_key_exists( 'cdn_url', $incoming ) ) {
			$cdn = trim( (string) $incoming['cdn_url'] );

			if ( '' !== $cdn && 0 === strpos( $cdn, '//' ) ) {
				$cdn = ( is_ssl() ? 'https:' : 'http:' ) . $cdn;
			}

			$current['cdn_url'] = ( '' !== $cdn && preg_match( '#^https?://#i', $cdn ) )
				? untrailingslashit( esc_url_raw( $cdn ) )
				: '';
		}

		// Never import a foreign detector set; keep what this site learned.
		$current['detectors'] = (array) ( $current['detectors'] ?? $defaults['detectors'] );

		Settings::save( $current );
		Settings::bump_buster();

		return new WP_REST_Response( array( 'ok' => true, 'settings' => Settings::all() ), 200 );
	}
}