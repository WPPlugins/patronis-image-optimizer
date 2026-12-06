<?php
/**
 * Database path replacer.
 *
 * Replaces references of old image files with the new ones everywhere in the
 * database, in a way that is safe for:
 *  - plain HTML / shortcodes (Gutenberg, Classic, Divi 4 shortcodes, tagDiv shortcodes)
 *  - JSON with escaped slashes (Elementor _elementor_data, Divi 5 block JSON)
 *  - URL-encoded paths (%2F)
 *  - base64-encoded shortcode attributes (tagDiv Composer tdc_css etc.)
 *  - PHP serialized data (options, theme mods, widgets, meta) — lengths stay valid
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Replacer {

	/** @var array[] [ 'pattern' => ..., 'replace' => ..., 'needle' => ... ] */
	private $rules = array();

	/** @var string[] Old basenames (used for quick checks & SQL LIKE). */
	private $needles = array();

	/** @var string[] Common stems for base64 candidate search (one per image). */
	private $stems = array();

	/** @var array Collected stats. */
	public $stats = array(
		'posts'    => 0,
		'postmeta' => 0,
		'options'  => 0,
		'termmeta' => 0,
		'skipped'  => 0,
	);

	/** @var int[] */
	public $touched_posts = array();

	/** @var array Rows that could not be rewritten safely (unknown serialized objects). */
	public $skipped_rows = array();

	/**
	 * @param array  $map  old relative path (to uploads dir) => new relative path.
	 * @param string|string[] $stem Optional stem(s) used to find base64-encoded references
	 *                              (several when a whole set of images is replaced at once).
	 */
	public function __construct( array $map, $stem = '' ) {
		foreach ( $map as $old => $new ) {
			$rule = self::build_rule( $old, $new );
			if ( $rule ) {
				$this->rules[]   = $rule;
				$this->needles[] = $rule['needle'];
			}
		}
		$this->needles = array_values( array_unique( $this->needles ) );
		$this->stems   = array_values( array_filter( array_map( 'strval', (array) $stem ), 'strlen' ) );
	}

	public function is_empty() {
		return empty( $this->rules );
	}

	/**
	 * Build a regex rule for one file.
	 *
	 * Matches "<dir>/<old_base>" where the separators can be "/", "\/" (JSON)
	 * or "%2F" (URL-encoded), preceded by a separator and not followed by a
	 * filename character (so "img.jpg" never matches "img.jpg.webp" or "bigimg.jpg").
	 */
	public static function build_rule( $old_rel, $new_rel ) {
		$old_rel = ltrim( str_replace( '\\', '/', (string) $old_rel ), '/' );
		$new_rel = ltrim( str_replace( '\\', '/', (string) $new_rel ), '/' );

		$old_base = wp_basename( $old_rel );
		$new_base = wp_basename( $new_rel );
		if ( '' === $old_base || '' === $new_base || $old_base === $new_base ) {
			return null;
		}

		$dir = dirname( $old_rel );
		$dir = ( '.' === $dir || '' === $dir ) ? '' : $dir;

		$sep    = '(?:/|\\\\/|%2F|%2f)';
		$dirpat = '';
		if ( '' !== $dir ) {
			foreach ( explode( '/', $dir ) as $seg ) {
				$dirpat .= preg_quote( $seg, '~' ) . $sep;
			}
		}

		return array(
			'pattern' => '~(?<=/|%2F|%2f)(' . $dirpat . ')' . preg_quote( $old_base, '~' ) . '(?![\w.\-])~',
			'replace' => '${1}' . str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $new_base ),
			'needle'  => $old_base,
		);
	}

	private function has_needle( $text ) {
		foreach ( $this->needles as $n ) {
			if ( false !== stripos( $text, $n ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace inside a plain (non-serialized) string.
	 */
	public function replace_text( $text, $depth = 0 ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return $text;
		}

		if ( $this->has_needle( $text ) ) {
			foreach ( $this->rules as $r ) {
				if ( false !== stripos( $text, $r['needle'] ) ) {
					$res = preg_replace( $r['pattern'], $r['replace'], $text );
					if ( null !== $res ) {
						$text = $res;
					}
				}
			}
		}

		// base64-encoded shortcode attributes (tagDiv Composer: tdc_css="eyJ...").
		if ( 0 === $depth && false !== strpos( $text, '=' ) ) {
			$self = $this;
			$res  = preg_replace_callback(
				'~(=\s*)(["\'])([A-Za-z0-9+/]{16,}={0,2})\2~',
				function ( $m ) use ( $self ) {
					$decoded = base64_decode( $m[3], true );
					if ( false === $decoded || ! $self->has_needle_public( $decoded ) ) {
						return $m[0];
					}
					$new = $self->replace_text( $decoded, 1 );
					if ( $new === $decoded ) {
						return $m[0];
					}
					return $m[1] . $m[2] . base64_encode( $new ) . $m[2];
				},
				$text
			);
			if ( null !== $res ) {
				$text = $res;
			}
		}

		return $text;
	}

	/**
	 * Replace inside a PHP value (string or nested arrays) – used for meta values
	 * before they are saved (e.g. Elementor page settings).
	 */
	public function replace_mixed( $value ) {
		if ( is_string( $value ) ) {
			return is_serialized( $value ) ? $this->replace_value( $value ) : $this->replace_text( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = $this->replace_mixed( $v );
			}
		}
		return $value;
	}

	/** @internal */
	public function has_needle_public( $text ) {
		return $this->has_needle( $text );
	}

	/**
	 * Replace inside any DB value (serialized-aware).
	 *
	 * @param string $value
	 * @param bool   $ok    Set to false when the value cannot be handled safely.
	 */
	public function replace_value( $value, &$ok = true ) {
		$ok = true;
		if ( ! is_string( $value ) ) {
			return $value;
		}
		if ( is_serialized( $value ) ) {
			$data = @unserialize( $value, array( 'allowed_classes' => array( 'stdClass' ) ) ); // phpcs:ignore
			if ( false === $data && 'b:0;' !== $value ) {
				$ok = false;
				return $value;
			}
			$new = $this->walk( $data, $ok, 0 );
			if ( ! $ok ) {
				return $value;
			}
			return ( $new === $data ) ? $value : serialize( $new ); // phpcs:ignore
		}
		return $this->replace_text( $value );
	}

	private function walk( $data, &$ok, $depth ) {
		if ( ! $ok || $depth > 64 ) {
			$ok = false;
			return $data;
		}
		if ( is_string( $data ) ) {
			if ( is_serialized( $data ) ) {
				$inner_ok = true;
				$res      = $this->replace_value( $data, $inner_ok );
				if ( ! $inner_ok ) {
					$ok = false;
				}
				return $res;
			}
			return $this->replace_text( $data );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = $this->walk( $v, $ok, $depth + 1 );
			}
			return $data;
		}
		if ( $data instanceof stdClass ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = $this->walk( $v, $ok, $depth + 1 );
			}
			return $data;
		}
		if ( is_object( $data ) ) {
			// Unknown class (__PHP_Incomplete_Class) – never rewrite it.
			$ok = false;
		}
		return $data;
	}

	/**
	 * base64 fragments of the stem for the 3 possible byte alignments,
	 * so encoded references can be found with SQL LIKE.
	 */
	public static function base64_fragments( $s ) {
		$out = array();
		if ( strlen( $s ) < 6 ) {
			return $out;
		}
		for ( $k = 0; $k < 3; $k++ ) {
			$enc   = base64_encode( str_repeat( 'A', $k ) . $s );
			$start = $k ? 4 : 0;
			$end   = intdiv( $k + strlen( $s ), 3 ) * 4;
			$frag  = substr( $enc, $start, $end - $start );
			if ( strlen( $frag ) >= 8 ) {
				$out[] = $frag;
			}
		}
		return $out;
	}

	/** Needles per query: every query below has exactly this many LIKE placeholders. */
	const CHUNK = 8;

	/**
	 * Rows of one table that contain any of the needles. The SQL is a fixed
	 * string with exactly CHUNK placeholders per column; the needles are sent in
	 * chunks of CHUNK (the last chunk is padded by repeating a needle) and every
	 * value goes through $wpdb->prepare(). Rows found by several chunks are
	 * returned once.
	 *
	 * @param string $table posts | postmeta | options | termmeta.
	 * @return object[]
	 */
	private function find_rows( $table, array $needles ) {
		global $wpdb;
		$needles = array_values( array_unique( array_filter( array_map( 'strval', $needles ), 'strlen' ) ) );
		$rows    = array();
		foreach ( array_chunk( $needles, self::CHUNK ) as $chunk ) {
			while ( count( $chunk ) < self::CHUNK ) {
				$chunk[] = $chunk[0];
			}
			$l = array();
			foreach ( $chunk as $n ) {
				$l[] = '%' . $wpdb->esc_like( $n ) . '%';
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a search across the whole database for one image; it cannot be cached.
			switch ( $table ) {
				case 'posts':
					$found = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT ID, post_type, post_content, post_excerpt FROM {$wpdb->posts}
							 WHERE post_type NOT IN ('revision','attachment')
							 AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s
							    OR post_excerpt LIKE %s OR post_excerpt LIKE %s OR post_excerpt LIKE %s OR post_excerpt LIKE %s OR post_excerpt LIKE %s OR post_excerpt LIKE %s OR post_excerpt LIKE %s OR post_excerpt LIKE %s )",
							$l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7], $l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7]
						)
					);
					$key   = 'ID';
					break;
				case 'postmeta':
					$found = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta}
							 WHERE meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes','_patronis_io','_patronis_io_status','_patronis_io_saved','_patronis_io_error','_patronis_io_key','_patronis_io_run','_patronis_io_restore_error')
							 AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )",
							$l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7]
						)
					);
					$key   = 'meta_id';
					break;
				case 'options':
					$found = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT option_id, option_name, option_value FROM {$wpdb->options}
							 WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s
							 AND ( option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s )",
							$wpdb->esc_like( '_transient' ) . '%', $wpdb->esc_like( '_site_transient' ) . '%', $wpdb->esc_like( 'patronis_io_' ) . '%',
							$l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7]
						)
					);
					$key   = 'option_id';
					break;
				case 'termmeta':
					$found = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT meta_id, term_id, meta_value FROM {$wpdb->termmeta}
							 WHERE ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )",
							$l[0], $l[1], $l[2], $l[3], $l[4], $l[5], $l[6], $l[7]
						)
					);
					$key   = 'meta_id';
					break;
				default:
					return array();
			}
			// phpcs:enable
			foreach ( (array) $found as $row ) {
				$rows[ (string) $row->$key ] = $row;
			}
		}
		return array_values( $rows );
	}

	/**
	 * Run the replacement across the database.
	 *
	 * @return array stats
	 */
	public function run() {
		global $wpdb;

		if ( $this->is_empty() ) {
			return $this->stats;
		}

		$b64 = array();
		foreach ( $this->stems as $st ) {
			$b64 = array_merge( $b64, self::base64_fragments( $st ) );
		}
		$b64     = array_values( array_unique( $b64 ) );
		$plain   = $this->needles;
		$with_64 = array_merge( $plain, $b64 );

		// 1. Posts (content of pages, builder templates, Divi layouts, tagDiv templates, custom CSS...).
		if ( Patronis_IO_Settings::get( 'db_posts' ) ) {
			$rows = $this->find_rows( 'posts', $with_64 );
			foreach ( (array) $rows as $row ) {
				$content = $this->replace_text( $row->post_content );
				$excerpt = $this->replace_text( $row->post_excerpt );
				if ( $content !== $row->post_content || $excerpt !== $row->post_excerpt ) {
					$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw update on purpose (no revisions, no save hooks); cache cleaned below.
						$wpdb->posts,
						array(
							'post_content' => $content,
							'post_excerpt' => $excerpt,
						),
						array( 'ID' => (int) $row->ID )
					);
					clean_post_cache( (int) $row->ID );
					$this->touched_posts[] = (int) $row->ID;
					$this->stats['posts']++;
					Patronis_IO_Compat::detect_from_post( $row->post_type, $row->post_content );
				}
			}
		}

		// 2. Post meta (Elementor JSON, Divi / tagDiv meta, ACF, SEO plugins...).
		if ( Patronis_IO_Settings::get( 'db_postmeta' ) ) {
			$rows = $this->find_rows( 'postmeta', $with_64 );
			foreach ( (array) $rows as $row ) {
				$ok  = true;
				$new = $this->replace_value( $row->meta_value, $ok );
				if ( ! $ok ) {
					$this->stats['skipped']++;
					$this->skipped_rows[] = array( 'table' => 'postmeta', 'post_id' => (int) $row->post_id, 'key' => $row->meta_key );
					continue;
				}
				if ( $new !== $row->meta_value ) {
					$wpdb->update( $wpdb->postmeta, array( 'meta_value' => $new ), array( 'meta_id' => (int) $row->meta_id ) ); // phpcs:ignore
					wp_cache_delete( (int) $row->post_id, 'post_meta' );
					$this->touched_posts[] = (int) $row->post_id;
					$this->stats['postmeta']++;
					Patronis_IO_Compat::detect_from_meta_key( $row->meta_key );
				}
			}
		}

		// 3. Options (theme mods, widgets, Divi et_divi, tagDiv td_011, Elementor kit...).
		if ( Patronis_IO_Settings::get( 'db_options' ) ) {
			$rows = $this->find_rows( 'options', $plain );
			foreach ( (array) $rows as $row ) {
				$ok  = true;
				$new = $this->replace_value( $row->option_value, $ok );
				if ( ! $ok ) {
					$this->stats['skipped']++;
					$this->skipped_rows[] = array( 'table' => 'options', 'key' => $row->option_name );
					continue;
				}
				if ( $new !== $row->option_value ) {
					$wpdb->update( $wpdb->options, array( 'option_value' => $new ), array( 'option_id' => (int) $row->option_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw update keeps the option's autoload; caches cleaned below.
					wp_cache_delete( $row->option_name, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					$this->stats['options']++;
					Patronis_IO_Compat::detect_from_option( $row->option_name );
				}
			}
		}

		// 4. Term meta (category images etc.).
		if ( Patronis_IO_Settings::get( 'db_termmeta' ) && ! empty( $wpdb->termmeta ) ) {
			$rows = $this->find_rows( 'termmeta', $plain );
			foreach ( (array) $rows as $row ) {
				$ok  = true;
				$new = $this->replace_value( $row->meta_value, $ok );
				if ( ! $ok ) {
					$this->stats['skipped']++;
					$this->skipped_rows[] = array( 'table' => 'termmeta', 'term_id' => (int) $row->term_id );
					continue;
				}
				if ( $new !== $row->meta_value ) {
					$wpdb->update( $wpdb->termmeta, array( 'meta_value' => $new ), array( 'meta_id' => (int) $row->meta_id ) ); // phpcs:ignore
					wp_cache_delete( (int) $row->term_id, 'term_meta' );
					$this->stats['termmeta']++;
				}
			}
		}

		$this->touched_posts = array_values( array_unique( $this->touched_posts ) );

		if ( $wpdb->last_error ) {
			$this->stats['db_error'] = $wpdb->last_error;
		}
		if ( $this->skipped_rows ) {
			$this->stats['skipped_rows'] = array_slice( $this->skipped_rows, 0, 50 );
			Patronis_IO_Logger::warning( 'db_skip', 'Some database rows contain serialized objects of unknown classes and were not rewritten; check them manually.', array( 'rows' => $this->skipped_rows, 'map' => array_slice( $this->needles, 0, 20 ) ) );
		}

		/**
		 * Lets other code (e.g. custom tables) replace too.
		 *
		 * @param Patronis_IO_Replacer $replacer
		 */
		do_action( 'patronis_io_after_db_replace', $this );

		return $this->stats;
	}
}
