<?php
/**
 * Link guard: makes sure an old (converted) image URL can never be saved into
 * a page after the conversion.
 *
 * Example: an editor inserts photo.jpg, the background conversion turns it into
 * photo.avif a few seconds later, and the editor (still open) saves the page with
 * the old URL. On save, this class finds upload URLs in the content, looks them up
 * by their normalised key (_patronis_io_key) and rewrites them to the new files.
 *
 * Covered saves: post content & excerpt (Gutenberg, Classic, Divi 4/5, tagDiv
 * Composer, Theme Builder / templates), Elementor data & page settings.
 * Everything else (options, widgets, custom fields) is covered by the database pass
 * of the conversion and, in "replace" mode, by the final pass before the originals
 * are deleted.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Guard {

	private static $instance = null;

	/** @var array key => map (per request cache). */
	private $cache = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'wp_insert_post_data', array( $this, 'filter_post_data' ), 99, 2 );
		foreach ( array( '_elementor_data', '_elementor_page_settings' ) as $key ) {
			add_filter( 'sanitize_post_meta_' . $key, array( $this, 'filter_meta' ), 99 );
		}
		foreach ( (array) apply_filters( 'patronis_io_guard_meta_keys', array() ) as $key ) {
			add_filter( 'sanitize_post_meta_' . $key, array( $this, 'filter_meta' ), 99 );
		}
	}

	public function filter_post_data( $data, $postarr = array() ) {
		if ( empty( $data['post_type'] ) || in_array( $data['post_type'], array( 'attachment', 'revision' ), true ) ) {
			return $data;
		}
		foreach ( array( 'post_content', 'post_excerpt' ) as $f ) {
			if ( ! empty( $data[ $f ] ) && is_string( $data[ $f ] ) ) {
				$raw   = wp_unslash( $data[ $f ] );
				$fixed = $this->fix( $raw, $f );
				if ( $fixed !== $raw ) {
					$data[ $f ] = wp_slash( $fixed );
				}
			}
		}
		return $data;
	}

	public function filter_meta( $value ) {
		if ( is_string( $value ) ) {
			return $this->fix( $value, current_filter() );
		}
		if ( is_array( $value ) ) {
			$json = wp_json_encode( $value );
			if ( $json && $this->find_keys( $json ) ) {
				$replacer = $this->replacer_for( $this->find_keys( $json ) );
				if ( $replacer ) {
					return $replacer->replace_mixed( $value );
				}
			}
		}
		return $value;
	}

	/**
	 * Rewrite references of converted images inside a string.
	 */
	public function fix( $text, $where = '' ) {
		if ( ! is_string( $text ) || '' === $text || false === stripos( $text, 'uploads' ) ) {
			return $text;
		}
		$keys = $this->find_keys( $text );
		if ( ! $keys ) {
			return $text;
		}
		$replacer = $this->replacer_for( $keys );
		if ( ! $replacer ) {
			return $text;
		}
		$fixed = $replacer->replace_text( $text );
		if ( $fixed !== $text ) {
			Patronis_IO_Logger::info( 'guard_fixed', 'Old image URLs were rewritten while saving.', array( 'where' => $where, 'keys' => array_keys( $keys ) ) );
		}
		return $fixed;
	}

	/**
	 * Lookup keys of upload images (jpg/jpeg/png/webp) found in the text.
	 *
	 * @return array key => true
	 */
	private function find_keys( $text ) {
		$keys = array();
		// "uploads" + path (/, \/ or %2F separators) + image extension.
		if ( ! preg_match_all( '~uploads((?:/|\\\\/|%2F)[^"\'\s()<>\[\]{},|]{1,512}?)\.(jpe?g|png|webp)(?![\w.\-])~i', $text, $m, PREG_SET_ORDER ) ) {
			return $keys;
		}
		foreach ( $m as $hit ) {
			$path = str_ireplace( array( '\\/', '%2F' ), '/', $hit[1] );
			$path = ltrim( $path, '/' );
			if ( is_multisite() ) {
				$path = preg_replace( '~^sites/\d+/~', '', $path );
			}
			$keys[ Patronis_IO_Optimizer::key_for( $path . '.' . $hit[2] ) ] = true;
		}
		return $keys;
	}

	/**
	 * Build one replacer for all converted attachments matching the keys.
	 */
	private function replacer_for( array $keys ) {
		global $wpdb;
		$missing = array_diff( array_keys( $keys ), array_keys( $this->cache ) );
		if ( $missing ) {
			foreach ( $missing as $k ) {
				$this->cache[ $k ] = array();
			}
			$in   = implode( ',', array_map( array( $wpdb, 'prepare' ), array_fill( 0, count( $missing ), '%s' ), $missing ) );
			$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_key' AND meta_value IN ({$in})" ); // phpcs:ignore
			foreach ( (array) $rows as $row ) {
				$info = get_post_meta( (int) $row->post_id, '_patronis_io', true );
				if ( is_array( $info ) && ! empty( $info['map'] ) ) {
					$this->cache[ strtolower( $row->meta_value ) ] += $info['map'];
				}
			}
		}
		$map = array();
		foreach ( array_keys( $keys ) as $k ) {
			if ( ! empty( $this->cache[ $k ] ) ) {
				$map += $this->cache[ $k ];
			}
		}
		return $map ? new Patronis_IO_Replacer( $map ) : null;
	}

	/**
	 * One-time: add lookup keys to images converted by versions before 1.4.0.
	 * Runs in chunks (admin requests) until done.
	 */
	public static function backfill_keys() {
		if ( get_option( 'patronis_io_keys_done' ) ) {
			return;
		}
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore
			"SELECT m.post_id FROM {$wpdb->postmeta} m
			 LEFT JOIN {$wpdb->postmeta} k ON ( k.post_id = m.post_id AND k.meta_key = '_patronis_io_key' )
			 WHERE m.meta_key = '_patronis_io' AND k.meta_id IS NULL LIMIT 300"
		);
		foreach ( $ids as $id ) {
			$info = get_post_meta( (int) $id, '_patronis_io', true );
			if ( is_array( $info ) && ! empty( $info['map'] ) ) {
				$first = (string) array_key_first( $info['map'] );
				$dir   = dirname( $first );
				$dir   = '.' === $dir ? '' : $dir . '/';
				$stem  = ! empty( $info['stem'] ) ? $info['stem'] : pathinfo( $first, PATHINFO_FILENAME );
				update_post_meta( (int) $id, '_patronis_io_key', Patronis_IO_Optimizer::key_for( $dir . $stem ) );
			} else {
				update_post_meta( (int) $id, '_patronis_io_key', '' ); // compression only: nothing to map.
			}
		}
		if ( count( $ids ) < 300 ) {
			update_option( 'patronis_io_keys_done', 1, false );
		}
	}
}
