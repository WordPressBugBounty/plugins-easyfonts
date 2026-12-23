<?php
/**
 * Font metrics reader.
 *
 * Parses the head / hhea / OS-2 tables out of a real font binary so we can
 * compute size-adjust + *-override values for a metric-matched fallback face
 * (the technique that drives layout shift to ~0 during font swap).
 *
 * TTF/OTF (sfnt) parse directly. WOFF is zlib-per-table, decompressed inline.
 * WOFF2 is Brotli and cannot be decoded in stock PHP, so we return null and let
 * the caller fetch a TTF copy purely for metric extraction.
 *
 * @package EasyFonts
 */

namespace EasyFonts\Parser;

defined( 'ABSPATH' ) || exit;

/**
 * Reads vertical + horizontal metrics from font binaries.
 */
class FontMetricsReader {

	/**
	 * Lowercase letters and spaces about as often as text has them: what the
	 * average character width is measured over.
	 */
	const SAMPLE = 'aaabcdeeeefghiijklmnnoopqrrssttuvwxyz      ';

	/**
	 * Detect the container and extract metrics.
	 *
	 * @param string $bytes Raw font bytes.
	 * @return array<string,float|int>|null
	 */
	public function read( string $bytes ): ?array {
		if ( strlen( $bytes ) < 12 ) {
			return null;
		}

		$sig = substr( $bytes, 0, 4 );

		if ( 'wOF2' === $sig ) {
			return null; // Brotli — not decodable here.
		}

		if ( 'wOFF' === $sig ) {
			$bytes = $this->woff_to_tables( $bytes );

			return $bytes ? $this->parse_tables( $bytes ) : null;
		}

		// 0x00010000 (TrueType) or 'OTTO' (CFF/OpenType) or 'true'/'typ1'.
		return $this->parse_sfnt( $bytes );
	}

	/**
	 * Parse a raw sfnt (TTF/OTF) buffer.
	 *
	 * @param string $bytes sfnt bytes.
	 * @return array<string,float|int>|null
	 */
	private function parse_sfnt( string $bytes ): ?array {
		$num_tables = $this->u16( $bytes, 4 );

		if ( $num_tables <= 0 || $num_tables > 4096 ) {
			return null;
		}

		$tables = array();
		$cursor = 12;

		for ( $i = 0; $i < $num_tables; $i++ ) {
			$tag    = substr( $bytes, $cursor, 4 );
			$offset = $this->u32( $bytes, $cursor + 8 );
			$length = $this->u32( $bytes, $cursor + 12 );

			$tables[ $tag ] = substr( $bytes, $offset, $length );
			$cursor        += 16;
		}

		return $this->extract( $tables );
	}

	/**
	 * Convenience wrapper used by the WOFF path (tables already keyed).
	 *
	 * @param array<string,string> $tables Tag => bytes.
	 * @return array<string,float|int>|null
	 */
	private function parse_tables( array $tables ): ?array {
		return $this->extract( $tables );
	}

	/**
	 * Decompress a WOFF container into a tag => bytes map.
	 *
	 * @param string $bytes WOFF bytes.
	 * @return array<string,string>|null
	 */
	private function woff_to_tables( string $bytes ): ?array {
		$num_tables = $this->u16( $bytes, 12 );

		if ( $num_tables <= 0 || $num_tables > 4096 ) {
			return null;
		}

		$tables = array();
		$cursor = 44; // WOFF header length.

		for ( $i = 0; $i < $num_tables; $i++ ) {
			$tag      = substr( $bytes, $cursor, 4 );
			$offset   = $this->u32( $bytes, $cursor + 4 );
			$comp_len = $this->u32( $bytes, $cursor + 8 );
			$orig_len = $this->u32( $bytes, $cursor + 12 );

			$chunk = substr( $bytes, $offset, $comp_len );

			if ( $comp_len < $orig_len ) {
				$chunk = @gzuncompress( $chunk );

				if ( false === $chunk ) {
					$cursor += 20;
					continue;
				}
			}

			$tables[ $tag ] = $chunk;
			$cursor        += 20;
		}

		return $tables;
	}

	/**
	 * Extract the numbers we care about from parsed tables.
	 *
	 * @param array<string,string> $tables Tag => bytes.
	 * @return array<string,float|int>|null
	 */
	private function extract( array $tables ): ?array {
		if ( empty( $tables['head'] ) ) {
			return null;
		}

		$head         = $tables['head'];
		$units_per_em = $this->u16( $head, 18 );

		if ( $units_per_em <= 0 ) {
			return null;
		}

		$ascent  = 0;
		$descent = 0;
		$line_gap = 0;
		$x_avg    = 0;
		$cap      = 0;
		$x_height = 0;

		if ( ! empty( $tables['OS/2'] ) ) {
			$os2     = $tables['OS/2'];
			$version = $this->u16( $os2, 0 );

			// Browsers take the line height from here only when the font says so
			// (USE_TYPO_METRICS), otherwise from hhea below.
			if ( $this->u16( $os2, 62 ) & 0x80 ) {
				$ascent   = $this->s16( $os2, 68 );  // sTypoAscender
				$descent  = $this->s16( $os2, 70 );  // sTypoDescender
				$line_gap = $this->s16( $os2, 72 );  // sTypoLineGap
			}

			if ( $version >= 2 && strlen( $os2 ) >= 90 ) {
				$x_height = $this->s16( $os2, 86 );
				$cap      = $this->s16( $os2, 88 );
			}
		}

		if ( ( 0 === $ascent || 0 === $descent ) && ! empty( $tables['hhea'] ) ) {
			$hhea     = $tables['hhea'];
			$ascent   = $this->s16( $hhea, 4 );
			$descent  = $this->s16( $hhea, 6 );
			$line_gap = $this->s16( $hhea, 8 );
		}

		$x_avg = $this->average_width( $tables );

		if ( 0 === $ascent || $x_avg <= 0 ) {
			return null;
		}

		return array(
			'unitsPerEm'    => $units_per_em,
			'ascent'        => $ascent,
			'descent'       => $descent,
			'lineGap'       => $line_gap,
			'xAvgCharWidth' => $x_avg,
			'capHeight'     => $cap,
			'xHeight'       => $x_height,
		);
	}

	/**
	 * Average advance width of the sample text.
	 *
	 * @param array<string,string> $tables Tag => bytes.
	 * @return float 0 when the font lacks a letter or can't be read.
	 */
	private function average_width( array $tables ): float {
		$cmap = $tables['cmap'] ?? '';
		$hmtx = $tables['hmtx'] ?? '';
		$many = isset( $tables['hhea'] ) ? $this->u16( $tables['hhea'], 34 ) : 0; // numberOfHMetrics

		// Find a format 4 subtable (every font with Latin letters has one).
		$map = 0;

		for ( $i = 0, $n = $this->u16( $cmap, 2 ); $i < $n && $i < 64; $i++ ) {
			$at = $this->u32( $cmap, 8 + 8 * $i );

			if ( $at > 0 && 4 === $this->u16( $cmap, $at ) ) {
				$map = $at;
				break;
			}
		}

		if ( 0 === $map || 0 === $many ) {
			return 0;
		}

		$segments = $this->u16( $cmap, $map + 6 ) >> 1;
		$total    = 0;

		foreach ( str_split( self::SAMPLE ) as $char ) {
			$code  = ord( $char );
			$glyph = 0;

			for ( $s = 0; $s < $segments; $s++ ) {
				if ( $code > $this->u16( $cmap, $map + 14 + 2 * $s ) ) {
					continue;
				}

				$start  = $this->u16( $cmap, $map + 16 + 2 * $segments + 2 * $s );
				$delta  = $this->u16( $cmap, $map + 16 + 4 * $segments + 2 * $s );
				$offset = $map + 16 + 6 * $segments + 2 * $s;
				$range  = $this->u16( $cmap, $offset );

				if ( $code >= $start ) {
					$glyph = 0 === $range ? $code : $this->u16( $cmap, $offset + $range + 2 * ( $code - $start ) );
					$glyph = 0 === $glyph ? 0 : ( $glyph + $delta ) & 0xFFFF;
				}
				break;
			}

			if ( 0 === $glyph ) {
				return 0;
			}

			$total += $this->u16( $hmtx, 4 * min( $glyph, $many - 1 ) );
		}

		return $total / strlen( self::SAMPLE );
	}

	/**
	 * System fonts to size as fallbacks, with their average width over the same
	 * sample, per em.
	 *
	 * @return array<string,array{stack:string,ratio:float}>
	 */
	public static function system_fallbacks(): array {
		return array(
			'sans-serif' => array(
				'stack' => 'Arial, "Helvetica Neue", Helvetica, sans-serif',
				'local' => 'Arial',
				'ratio' => 0.4563, // Arial
			),
			'serif'      => array(
				'stack' => 'Georgia, "Times New Roman", Times, serif',
				'local' => 'Georgia',
				'ratio' => 0.4533, // Georgia
			),
			'monospace'  => array(
				'stack' => '"Courier New", Courier, monospace',
				'local' => 'Courier New',
				'ratio' => 0.6001, // Courier New
			),
		);
	}

	/**
	 * Read an unsigned 16-bit big-endian integer.
	 *
	 * @param string $bin    Binary string.
	 * @param int    $offset Byte offset.
	 * @return int
	 */
	private function u16( string $bin, int $offset ): int {
		if ( $offset + 2 > strlen( $bin ) ) {
			return 0;
		}

		$parts = unpack( 'n', substr( $bin, $offset, 2 ) );

		return $parts ? (int) $parts[1] : 0;
	}

	/**
	 * Read a signed 16-bit big-endian integer.
	 *
	 * @param string $bin    Binary string.
	 * @param int    $offset Byte offset.
	 * @return int
	 */
	private function s16( string $bin, int $offset ): int {
		$value = $this->u16( $bin, $offset );

		return $value >= 0x8000 ? $value - 0x10000 : $value;
	}

	/**
	 * Read an unsigned 32-bit big-endian integer.
	 *
	 * @param string $bin    Binary string.
	 * @param int    $offset Byte offset.
	 * @return int
	 */
	private function u32( string $bin, int $offset ): int {
		if ( $offset + 4 > strlen( $bin ) ) {
			return 0;
		}

		$parts = unpack( 'N', substr( $bin, $offset, 4 ) );

		return $parts ? (int) $parts[1] : 0;
	}
}
