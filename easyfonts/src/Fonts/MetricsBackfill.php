<?php
/**
 * Metric backfill.
 *
 * Metric extraction needs an extra round-trip to Google (a TTF copy, since
 * served woff2 can't be parsed without Brotli). Doing that during a visitor's
 * page render risks slow responses or timeouts, so it runs here instead — on
 * admin page loads, throttled and capped, fully off the front-end critical
 * path. The metric-matched fallback faces appear as soon as the backfill has
 * populated each family's metrics.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Fonts;

use EasyFonts\Frontend\MetricFallbacks;
use EasyFonts\Parser\FontMetricsReader;
use EasyFonts\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Fills in font metrics for families that don't have them yet.
 */
class MetricsBackfill {

	/**
	 * Families processed per admin load.
	 */
	const BATCH = 3;

	/**
	 * Minimum seconds between backfill runs.
	 */
	const THROTTLE = 60;

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		add_action( 'admin_init', array( $this, 'maybe_run' ) );
	}

	/**
	 * Run a small backfill batch if due and enabled.
	 */
	public function maybe_run(): void {
		if ( ! Settings::get( 'metric_fallbacks', 1 ) || ! Settings::get( 'enabled', 1 ) ) {
			return;
		}

		// admin_init also fires for admin-ajax.php, which visitors use.
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_transient( 'easyfonts_metrics_lock' ) ) {
			return;
		}

		$tried    = get_transient( 'easyfonts_metrics_tried' );
		$tried    = is_array( $tried ) ? $tried : array();
		$families = $this->families_missing_metrics( self::BATCH, array_keys( $tried ) );

		if ( empty( $families ) ) {
			return;
		}

		// Short lock so concurrent admin loads don't pile on Google requests.
		set_transient( 'easyfonts_metrics_lock', 1, self::THROTTLE );

		$downloader = new Downloader();
		$reader     = new FontMetricsReader();
		$registry   = new Registry();

		// Each family gets one try a week, so one that can't be measured doesn't
		// keep the others waiting.
		set_transient( 'easyfonts_metrics_tried', $tried + array_fill_keys( array_keys( $families ), 1 ), WEEK_IN_SECONDS );

		foreach ( $families as $family => $weight ) {
			$bytes = $downloader->fetch_family_ttf( (string) $family, $weight );

			if ( ! $bytes ) {
				continue;
			}

			$metrics = $reader->read( $bytes );

			if ( $metrics ) {
				$registry->set_family_metrics( (string) $family, $metrics );
			}
		}
	}

	/**
	 * Find Google families with no metrics yet, with the weight to measure: the
	 * one nearest to normal text.
	 *
	 * @param int      $limit Max families.
	 * @param string[] $skip  Families already tried.
	 * @return array<string,string> Family => weight.
	 */
	private function families_missing_metrics( int $limit, array $skip ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'easyfonts_fonts';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT family, weight, MAX( CASE WHEN metrics IS NULL OR metrics = '' THEN 0 ELSE 1 END ) AS done FROM {$table} WHERE provider = 'google' GROUP BY family, weight", ARRAY_A );
		$out  = array();
		$done = array_fill_keys( $skip, true );

		foreach ( (array) $rows as $r ) {
			if ( (int) $r['done'] ) {
				$done[ $r['family'] ] = true;
			}
		}

		foreach ( (array) $rows as $r ) {
			$family = (string) $r['family'];

			if ( isset( $done[ $family ] ) || MetricFallbacks::is_icon_font( $family ) ) {
				continue;
			}

			// "100 900" = every weight in between.
			$range  = array_map( 'intval', explode( ' ', (string) $r['weight'] ) );
			$weight = max( $range[0], min( (int) end( $range ), 400 ) );

			if ( ! isset( $out[ $family ] ) || abs( $weight - 400 ) < abs( (int) $out[ $family ] - 400 ) ) {
				$out[ $family ] = (string) ( $weight > 0 ? $weight : 400 );
			}
		}

		return array_slice( $out, 0, $limit, true );
	}
}
