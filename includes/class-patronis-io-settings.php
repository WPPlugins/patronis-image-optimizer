<?php
/**
 * Settings storage & sanitization.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Settings {

	const OPTION = 'patronis_io_settings';

	/** @var array|null */
	private static $cache = null;

	public static function defaults() {
		return array(
			'lang'          => 'auto',     // auto | en | el | de | fr | es | it (see Patronis_IO_I18n::LANGS)
			'format'        => 'webp',     // webp | avif | original (compression only)
			'avif_fallback' => 1,          // use WebP when AVIF is not supported by the server
			'mode'          => 'keep',     // keep | replace
			'keep_main'     => 0,          // keep mode: keep only the main original, sizes are recreated on restore
			'level'         => 'balanced', // light | balanced | strong | custom (see LEVELS)
			'q_webp'        => 82,
			'q_avif'        => 60,
			'q_jpeg'        => 82,
			'max_dim'       => 2560,       // 0 = no resize
			'auto'          => 1,          // optimize on upload
			'upload_mode'   => 'background', // background (after the upload) | sync (during the upload)
			'cron_auto'     => 0,          // hourly automatic conversion of images left behind
			'remote_news'   => 0,          // Dashboard: announcements & plugins from patronis.gr – opt-in (WordPress.org guideline 7)
			'exclude'       => '',         // one pattern per line (folders / files)
			'skip_larger'   => 1,
			'types'         => array( 'jpeg', 'png' ),
			'db_posts'      => 1,
			'db_postmeta'   => 1,
			'db_options'    => 1,
			'db_termmeta'   => 1,
			'clear_caches'  => 1,
			'batch'         => 3,
		);
	}

	/**
	 * Compression levels: quality per output format.
	 * light    = highest quality, smallest savings;
	 * balanced = recommended (same values as before 1.8.7);
	 * strong   = smallest files, artefacts possible on text / fine lines.
	 */
	const LEVELS = array(
		'light'    => array( 'q_webp' => 90, 'q_avif' => 75, 'q_jpeg' => 90 ),
		'balanced' => array( 'q_webp' => 82, 'q_avif' => 60, 'q_jpeg' => 82 ),
		'strong'   => array( 'q_webp' => 70, 'q_avif' => 45, 'q_jpeg' => 70 ),
	);

	public static function all() {
		if ( null === self::$cache ) {
			$saved = get_option( self::OPTION, array() );
			$saved = is_array( $saved ) ? $saved : array();
			if ( $saved && ! isset( $saved['level'] ) ) {
				// Saved before levels existed: own quality values stay as "Custom".
				$b = self::LEVELS['balanced'];
				$same = true;
				foreach ( $b as $k => $v ) {
					if ( isset( $saved[ $k ] ) && (int) $saved[ $k ] !== $v ) {
						$same = false;
					}
				}
				$saved['level'] = $same ? 'balanced' : 'custom';
			}
			self::$cache = wp_parse_args( $saved, self::defaults() );
		}
		return self::$cache;
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function flush_cache() {
		self::$cache = null;
	}

	public static function sanitize( $input ) {
		$d   = self::defaults();
		$in  = is_array( $input ) ? $input : array();
		$out = array();

		$out['lang']   = in_array( $in['lang'] ?? '', array( 'auto', 'en', 'el', 'de', 'fr', 'es', 'it' ), true ) ? $in['lang'] : $d['lang'];
		$out['format'] = in_array( $in['format'] ?? '', array( 'webp', 'avif', 'original' ), true ) ? $in['format'] : $d['format'];
		$out['mode']   = in_array( $in['mode'] ?? '', array( 'keep', 'replace' ), true ) ? $in['mode'] : $d['mode'];
		$out['upload_mode'] = in_array( $in['upload_mode'] ?? '', array( 'background', 'sync' ), true ) ? $in['upload_mode'] : $d['upload_mode'];

		$lines = preg_split( '/\r\n|\r|\n/', (string) ( $in['exclude'] ?? '' ) );
		$clean = array();
		foreach ( $lines as $line ) {
			$line = trim( str_replace( '\\', '/', sanitize_text_field( $line ) ) );
			if ( '' !== $line ) {
				$clean[] = $line;
			}
		}
		$out['exclude'] = implode( "\n", array_unique( $clean ) );

		$out['level']   = in_array( $in['level'] ?? '', array( 'light', 'balanced', 'strong', 'custom' ), true ) ? $in['level'] : $d['level'];
		$out['q_webp']  = min( 100, max( 1, (int) ( $in['q_webp'] ?? $d['q_webp'] ) ) );
		$out['q_avif']  = min( 100, max( 1, (int) ( $in['q_avif'] ?? $d['q_avif'] ) ) );
		$out['q_jpeg']  = min( 100, max( 1, (int) ( $in['q_jpeg'] ?? $d['q_jpeg'] ) ) );
		$out['max_dim'] = max( 0, (int) ( $in['max_dim'] ?? 0 ) );
		$out['batch']   = min( 20, max( 1, (int) ( $in['batch'] ?? $d['batch'] ) ) );

		foreach ( array( 'keep_main', 'avif_fallback', 'auto', 'cron_auto', 'remote_news', 'skip_larger', 'db_posts', 'db_postmeta', 'db_options', 'db_termmeta', 'clear_caches' ) as $flag ) {
			$out[ $flag ] = empty( $in[ $flag ] ) ? 0 : 1;
		}

		$types        = isset( $in['types'] ) && is_array( $in['types'] ) ? $in['types'] : array();
		$out['types'] = array_values( array_intersect( array( 'jpeg', 'png', 'webp' ), $types ) );
		if ( empty( $out['types'] ) ) {
			$out['types'] = array( 'jpeg' );
		}

		self::flush_cache();
		return $out;
	}

	/**
	 * Source MIME types the plugin should process, based on settings.
	 *
	 * @return string[]
	 */
	public static function source_mimes() {
		$map   = array(
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
		);
		$mimes = array();
		foreach ( (array) self::get( 'types' ) as $t ) {
			if ( isset( $map[ $t ] ) ) {
				$mimes[] = $map[ $t ];
			}
		}
		// WebP → WebP makes no sense unless we only compress.
		$target = self::target_mime();
		if ( 'image/webp' === $target ) {
			$mimes = array_diff( $mimes, array( 'image/webp' ) );
		}
		return array_values( $mimes );
	}

	/**
	 * Server capability checks.
	 */
	public static function supports( $mime ) {
		return function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports( array( 'mime_type' => $mime ) );
	}

	/**
	 * Resolved target MIME type (null = keep same format, compression only).
	 *
	 * @return string|null|false False when the selected format cannot be produced.
	 */
	public static function target_mime() {
		$format = self::get( 'format' );
		if ( 'original' === $format ) {
			return null;
		}
		if ( 'avif' === $format ) {
			if ( self::supports( 'image/avif' ) ) {
				return 'image/avif';
			}
			if ( self::get( 'avif_fallback' ) && self::supports( 'image/webp' ) ) {
				return 'image/webp';
			}
			return false;
		}
		return self::supports( 'image/webp' ) ? 'image/webp' : false;
	}

	/**
	 * Exclusion check against the file path relative to the uploads folder.
	 *
	 * Pattern rules (one per line):
	 *  - ends with "/"      → folder prefix, e.g. "2023/" or "logos/"
	 *  - contains * or ?    → wildcard on the relative path or the file name, e.g. "*logo*", "email-*.png"
	 *  - anything else      → part of the path, e.g. "newsletter"
	 *
	 * @return string|false The matching pattern, or false.
	 */
	public static function excluded( $rel_path ) {
		$rel  = ltrim( str_replace( '\\', '/', (string) $rel_path ), '/' );
		$base = wp_basename( $rel );
		$list = array_filter( array_map( 'trim', explode( "\n", (string) self::get( 'exclude' ) ) ) );
		$list = apply_filters( 'patronis_io_exclude_patterns', $list, $rel );
		foreach ( $list as $p ) {
			$p = ltrim( $p, '/' );
			if ( '' === $p ) {
				continue;
			}
			if ( '/' === substr( $p, -1 ) ) {
				if ( 0 === stripos( $rel, $p ) || false !== stripos( '/' . $rel, '/' . $p ) ) {
					return $p;
				}
			} elseif ( false !== strpbrk( $p, '*?' ) ) {
				if ( fnmatch( $p, $rel, FNM_CASEFOLD ) || fnmatch( $p, $base, FNM_CASEFOLD ) ) {
					return $p;
				}
			} elseif ( false !== stripos( $rel, $p ) ) {
				return $p;
			}
		}
		return false;
	}

	/** Quality of a format: from the chosen level, or the custom values. */
	public static function quality( $key ) {
		$level = (string) self::get( 'level' );
		if ( isset( self::LEVELS[ $level ][ $key ] ) ) {
			return (int) self::LEVELS[ $level ][ $key ];
		}
		return (int) self::get( $key );
	}

	public static function quality_for( $mime ) {
		switch ( $mime ) {
			case 'image/webp':
				return self::quality( 'q_webp' );
			case 'image/avif':
				return self::quality( 'q_avif' );
			case 'image/png':
				return 90; // PNG is lossless; quality maps to compression level.
			default:
				return self::quality( 'q_jpeg' );
		}
	}
}
