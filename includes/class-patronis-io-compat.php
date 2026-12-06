<?php
/**
 * Page-builder & cache compatibility (Elementor, Divi, tagDiv Composer, page caches).
 *
 * Path rewriting itself is done by Patronis_IO_Replacer, which understands the storage
 * formats of all three builders:
 *  - Elementor: JSON in _elementor_data with escaped slashes, serialized page/kit settings.
 *  - Divi 4: shortcodes in post_content; Divi 5: block JSON; Theme Builder layouts
 *    (et_template / et_*_layout / et_pb_layout posts); et_divi options.
 *  - tagDiv Composer: shortcodes in post_content with base64-encoded attributes
 *    (tdc_css etc.), tdb_templates posts, td_011 theme options.
 * This class only tracks what was touched and clears the builders' generated CSS
 * so the new URLs are used immediately.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Compat {

	private static $instance = null;

	private static $dirty = array(
		'any'       => false,
		'elementor' => false,
		'divi'      => false,
		'tagdiv'    => false,
	);

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 1 );
	}

	public static function builders() {
		return array(
			'elementor' => defined( 'ELEMENTOR_VERSION' ),
			'divi'      => defined( 'ET_BUILDER_VERSION' ) || defined( 'ET_CORE_VERSION' ) || function_exists( 'et_setup_theme' ),
			'tagdiv'    => defined( 'TD_COMPOSER' ) || class_exists( 'tdc_state' ) || defined( 'TD_THEME_NAME' ),
		);
	}

	/** @var bool When true (bulk run), cache clearing is postponed until the run ends. */
	private static $defer = false;

	const PENDING_OPTION = 'patronis_io_cache_pending';

	public static function defer() {
		self::$defer = true;
	}

	public static function mark_dirty() {
		self::$dirty['any'] = true;
	}

	public static function detect_from_post( $post_type, $content ) {
		self::$dirty['any'] = true;
		if ( 0 === strpos( (string) $post_type, 'et_' ) || false !== strpos( $content, '[et_pb_' ) || false !== strpos( $content, 'wp:divi/' ) ) {
			self::$dirty['divi'] = true;
		}
		if ( 'tdb_templates' === $post_type || false !== strpos( $content, 'tdc_css' ) || false !== strpos( $content, '[tdc_zone' ) || false !== strpos( $content, '[vc_row' ) ) {
			self::$dirty['tagdiv'] = true;
		}
	}

	public static function detect_from_meta_key( $key ) {
		self::$dirty['any'] = true;
		if ( 0 === strpos( $key, '_elementor' ) ) {
			self::$dirty['elementor'] = true;
		} elseif ( 0 === strpos( $key, '_et_' ) || 0 === strpos( $key, 'et_' ) ) {
			self::$dirty['divi'] = true;
		} elseif ( 0 === strpos( $key, 'td_' ) || 0 === strpos( $key, '_td' ) || 0 === strpos( $key, 'tdc' ) ) {
			self::$dirty['tagdiv'] = true;
		}
	}

	public static function detect_from_option( $name ) {
		self::$dirty['any'] = true;
		if ( false !== strpos( $name, 'elementor' ) ) {
			self::$dirty['elementor'] = true;
		} elseif ( 0 === strpos( $name, 'et_' ) ) {
			self::$dirty['divi'] = true;
		} elseif ( 0 === strpos( $name, 'td_' ) || 0 === strpos( $name, 'tdc' ) ) {
			self::$dirty['tagdiv'] = true;
		}
	}

	/**
	 * Runs once per request (shutdown), only if something was rewritten.
	 */
	public static function flush() {
		if ( ! self::$dirty['any'] ) {
			return;
		}
		$dirty       = self::$dirty;
		self::$dirty = array_map( '__return_false', self::$dirty );

		// Bulk run: remember what needs clearing, clear once at the end.
		if ( self::$defer ) {
			$pending = get_option( self::PENDING_OPTION, array() );
			$pending = is_array( $pending ) ? $pending : array();
			foreach ( $dirty as $k => $v ) {
				$pending[ $k ] = ! empty( $pending[ $k ] ) || $v;
			}
			update_option( self::PENDING_OPTION, $pending, false );
			return;
		}

		if ( Patronis_IO_Settings::get( 'clear_caches' ) ) {
			self::clear_all( $dirty );
		}
	}

	/**
	 * Clear caches postponed during a bulk run (called when the run ends or is stopped).
	 *
	 * @return array|false Flags that were cleared, false if nothing was pending.
	 */
	public static function flush_pending() {
		$pending = get_option( self::PENDING_OPTION, false );
		if ( ! is_array( $pending ) || empty( $pending['any'] ) ) {
			delete_option( self::PENDING_OPTION );
			return false;
		}
		delete_option( self::PENDING_OPTION );
		if ( Patronis_IO_Settings::get( 'clear_caches' ) ) {
			self::clear_all( $pending );
		} else {
			Patronis_IO_Logger::info( 'cache_skip', 'Postponed cache clear skipped (disabled in settings).', $pending );
		}
		return $pending;
	}

	/**
	 * Clear builder CSS & page caches.
	 *
	 * @param array|null $which Null = everything available.
	 */
	public static function clear_all( $which = null ) {
		$all  = null === $which;
		$done = array();
		$t0   = microtime( true );

		// Elementor: regenerates post CSS files & element cache on next view.
		if ( ( $all || ! empty( $which['elementor'] ) ) && class_exists( '\Elementor\Plugin' ) ) {
			try {
				$el = \Elementor\Plugin::$instance;
				if ( $el && isset( $el->files_manager ) && method_exists( $el->files_manager, 'clear_cache' ) ) {
					$el->files_manager->clear_cache();
					$done[] = 'elementor_css';
				}
			} catch ( \Throwable $e ) {
				Patronis_IO_Logger::warning( 'cache_error', 'Elementor cache clear failed: ' . $e->getMessage() );
			}
		}

		// Divi: static CSS / dynamic assets in /et-cache.
		if ( ( $all || ! empty( $which['divi'] ) ) && class_exists( 'ET_Core_PageResource' ) && method_exists( 'ET_Core_PageResource', 'remove_static_resources' ) ) {
			try {
				ET_Core_PageResource::remove_static_resources( 'all', 'all', true );
				$done[] = 'divi_et_cache';
			} catch ( \Throwable $e ) {
				Patronis_IO_Logger::warning( 'cache_error', 'Divi cache clear failed: ' . $e->getMessage() );
			}
		}

		// tagDiv Composer renders CSS from tdc_css at runtime; clear its cached templates if available.
		if ( $all || ! empty( $which['tagdiv'] ) ) {
			if ( class_exists( 'td_remote_cache' ) && method_exists( 'td_remote_cache', 'clear_all' ) ) {
				try {
					td_remote_cache::clear_all();
					$done[] = 'tagdiv_remote_cache';
				} catch ( \Throwable $e ) {
					Patronis_IO_Logger::warning( 'cache_error', 'tagDiv cache clear failed: ' . $e->getMessage() );
				}
			}
			do_action( 'patronis_io_clear_tagdiv_cache' );
		}

		// Page caches.
		foreach ( array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'sg_cachepress_purge_cache' ) as $fn ) {
			if ( function_exists( $fn ) ) {
				try {
					$fn();
					$done[] = $fn;
				} catch ( \Throwable $e ) {
					Patronis_IO_Logger::warning( 'cache_error', $fn . ' failed: ' . $e->getMessage() );
				}
			}
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge hook.
		do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze's own purge hook.

		/**
		 * Hook for WPat Cache or any other page cache.
		 */
		do_action( 'patronis_io_purge_page_cache' );

		Patronis_IO_Logger::info(
			'cache_clear',
			'Caches cleared.',
			array(
				'requested' => $all ? 'all' : $which,
				'executed'  => $done,
				'hooks'     => array( 'litespeed_purge_all', 'breeze_clear_all_cache', 'patronis_io_purge_page_cache' ),
				'ms'        => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
			)
		);
	}
}
