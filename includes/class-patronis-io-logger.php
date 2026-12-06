<?php
/**
 * Diagnostics logger.
 *
 * Every plugin action is stored in {prefix}patronis_io_log and only the last 24 hours
 * are kept. The whole log + environment can be exported as JSON for AI-assisted
 * troubleshooting.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Logger {

	const DB_VERSION   = '1';
	const RETENTION    = DAY_IN_SECONDS;
	const MAX_CONTEXT  = 16000; // bytes of JSON per entry.

	/** @var string Short id that groups the entries of one request. */
	private static $request = null;

	/** @var array Stack of running operations [ name, context ] (for fatal error capture). */
	private static $ops = array();

	private static $shutdown_registered = false;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'patronis_io_log';
	}

	/* ------------------------------------------------------------------ */
	/* Install                                                             */
	/* ------------------------------------------------------------------ */

	public static function install() {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created datetime NOT NULL,
				request varchar(16) NOT NULL DEFAULT '',
				level varchar(10) NOT NULL DEFAULT 'info',
				event varchar(64) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				message text NOT NULL,
				context longtext NULL,
				PRIMARY KEY  (id),
				KEY created (created),
				KEY level (level)
			) {$charset};"
		);
		update_option( 'patronis_io_log_db', self::DB_VERSION, true );
	}

	public static function maybe_install() {
		if ( get_option( 'patronis_io_log_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Writing                                                             */
	/* ------------------------------------------------------------------ */

	public static function info( $event, $message, $context = array(), $object_id = 0 ) {
		self::log( 'info', $event, $message, $context, $object_id );
	}

	public static function warning( $event, $message, $context = array(), $object_id = 0 ) {
		self::log( 'warning', $event, $message, $context, $object_id );
	}

	public static function error( $event, $message, $context = array(), $object_id = 0 ) {
		self::log( 'error', $event, $message, $context, $object_id );
	}

	public static function log( $level, $event, $message, $context = array(), $object_id = 0 ) {
		global $wpdb;

		if ( null === self::$request ) {
			self::$request = substr( md5( uniqid( '', true ) ), 0, 10 );
		}

		$json = '';
		if ( ! empty( $context ) ) {
			$json = wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
			if ( false === $json ) {
				$json = '';
			} elseif ( strlen( $json ) > self::MAX_CONTEXT ) {
				$json = wp_json_encode(
					array(
						'_truncated' => true,
						'_bytes'     => strlen( $json ),
						'preview'    => substr( $json, 0, self::MAX_CONTEXT - 200 ),
					),
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				);
			}
		}

		$suppress = $wpdb->suppress_errors( true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own log table has no WordPress API.
			self::table(),
			array(
				'created'   => gmdate( 'Y-m-d H:i:s' ),
				'request'   => self::$request,
				'level'     => in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $level : 'info',
				'event'     => substr( (string) $event, 0, 64 ),
				'object_id' => (int) $object_id,
				'message'   => (string) $message,
				'context'   => $json,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		$wpdb->suppress_errors( $suppress );

		// Keep only the last day (checked at most every 10 minutes).
		if ( ! get_transient( 'patronis_io_log_pruned' ) ) {
			set_transient( 'patronis_io_log_pruned', 1, 10 * MINUTE_IN_SECONDS );
			self::prune();
		}
	}

	public static function prune() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created < %s', gmdate( 'Y-m-d H:i:s', time() - self::RETENTION ) ) ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
	}

	public static function clear() {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . self::table() ); // phpcs:ignore
	}

	/* ------------------------------------------------------------------ */
	/* Fatal-error capture                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Mark the start of an operation; if PHP dies (memory / timeout / fatal)
	 * before end_operation(), the error is logged with this context.
	 */
	public static function begin_operation( $name, $context = array() ) {
		self::$ops[] = array( $name, $context );
		if ( ! self::$shutdown_registered ) {
			self::$shutdown_registered = true;
			register_shutdown_function( array( __CLASS__, 'on_shutdown' ) );
		}
	}

	public static function end_operation() {
		array_pop( self::$ops );
	}

	public static function on_shutdown() {
		if ( empty( self::$ops ) ) {
			return;
		}
		list( $op, $op_ctx ) = end( self::$ops );
		$e = error_get_last();
		$fatal = $e && in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true );
		self::error(
			'php_fatal',
			$fatal ? $e['message'] : 'Request ended unexpectedly during: ' . $op,
			array(
				'operation'     => $op,
				'operation_ctx' => $op_ctx,
				'php_error'    => $fatal ? $e : null,
				'memory_peak'  => size_format( memory_get_peak_usage( true ), 1 ),
				'memory_limit' => ini_get( 'memory_limit' ),
				'max_exec'     => ini_get( 'max_execution_time' ),
			),
			(int) ( $op_ctx['id'] ?? 0 )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Reading / export                                                    */
	/* ------------------------------------------------------------------ */

	public static function entries( $level = '', $limit = 0 ) {
		global $wpdb;
		self::prune();
		$where = '';
		if ( in_array( $level, array( 'info', 'warning', 'error' ), true ) ) {
			$where = $wpdb->prepare( ' WHERE level = %s', $level );
		}
		$sql = 'SELECT * FROM ' . self::table() . $where . ' ORDER BY id DESC';
		if ( $limit > 0 ) {
			$sql .= ' LIMIT ' . (int) $limit;
		}
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( $sql ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		return (array) $rows;
	}

	public static function counts() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$rows     = $wpdb->get_results( 'SELECT level, COUNT(*) AS c FROM ' . self::table() . ' GROUP BY level', OBJECT_K ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		$out = array(
			'info'    => 0,
			'warning' => 0,
			'error'   => 0,
		);
		foreach ( (array) $rows as $k => $r ) {
			$out[ $k ] = (int) $r->c;
		}
		$out['total'] = array_sum( $out );
		return $out;
	}

	/**
	 * Full diagnostics package.
	 */
	public static function export() {
		global $wpdb;

		$plugins = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();
		foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
			$plugins[] = isset( $all[ $p ] ) ? $all[ $p ]['Name'] . ' ' . $all[ $p ]['Version'] : $p;
		}
		$mu = array();
		foreach ( get_mu_plugins() as $file => $d ) {
			$mu[] = $d['Name'] . ' ' . $d['Version'] . ' (' . $file . ')';
		}

		$gd = function_exists( 'gd_info' ) ? gd_info() : array();
		$theme = wp_get_theme();

		$entries = array();
		foreach ( array_reverse( self::entries() ) as $r ) {
			$ctx       = $r->context ? json_decode( $r->context, true ) : null;
			$entries[] = array(
				'id'        => (int) $r->id,
				'time_utc'  => $r->created,
				'request'   => $r->request,
				'level'     => $r->level,
				'event'     => $r->event,
				'object_id' => (int) $r->object_id,
				'message'   => $r->message,
				'context'   => null === $ctx ? ( $r->context ? $r->context : null ) : $ctx,
			);
		}

		return array(
			'plugin'           => 'Patronis Image Optimizer',
			'version'          => PATRONIS_IO_VERSION,
			'generated_at_utc' => gmdate( 'c' ),
			'log_window_hours' => (int) ( self::RETENTION / HOUR_IN_SECONDS ),
			'site'             => array(
				'url'       => home_url(),
				'multisite' => is_multisite(),
				'locale'    => get_locale(),
				'timezone'  => wp_timezone_string(),
			),
			'environment'      => array(
				'php'                => PHP_VERSION,
				'wordpress'          => get_bloginfo( 'version' ),
				'server'             => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
				'db'                 => $wpdb->db_server_info(),
				'image_editor'       => function_exists( '_wp_image_editor_choose' ) ? _wp_image_editor_choose( array( 'path' => '' ) ) : '',
				'imagick'            => class_exists( 'Imagick' ) ? ( method_exists( 'Imagick', 'getVersion' ) ? Imagick::getVersion()['versionString'] : true ) : false,
				'gd'                 => $gd ? array_intersect_key( $gd, array_flip( array( 'GD Version', 'JPEG Support', 'PNG Support', 'WebP Support', 'AVIF Support' ) ) ) : false,
				'webp_supported'     => Patronis_IO_Settings::supports( 'image/webp' ),
				'avif_supported'     => Patronis_IO_Settings::supports( 'image/avif' ),
				'memory_limit'       => ini_get( 'memory_limit' ),
				'wp_memory_limit'    => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
				'max_execution_time' => ini_get( 'max_execution_time' ),
				'upload_dir'         => wp_get_upload_dir()['basedir'],
				'uploads_writable'   => wp_is_writable( wp_get_upload_dir()['basedir'] ),
				'builders'           => Patronis_IO_Compat::builders(),
				'theme'              => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) . ( $theme->parent() ? ' (child of ' . $theme->parent()->get( 'Name' ) . ')' : '' ),
				'active_plugins'     => $plugins,
				'mu_plugins'         => $mu,
				'object_cache'       => wp_using_ext_object_cache(),
			),
			'settings'         => Patronis_IO_Settings::all(),
			'resolved_target'  => Patronis_IO_Settings::target_mime(),
			'stats'            => Patronis_IO_Optimizer::stats(),
			'cache_pending'    => get_option( 'patronis_io_cache_pending', null ),
			'log_counts'       => self::counts(),
			'entries'          => $entries,
		);
	}
}
