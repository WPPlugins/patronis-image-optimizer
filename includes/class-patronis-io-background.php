<?php
/**
 * Background bulk optimization – same architecture as Converter for Media 6.7.4
 * (CronInitiator / CronStatusManager / CronConversionEndpoint / CronEventGenerator):
 *
 *  - Queue: the pending images are stored in a queue, filled in chunks of 1000
 *    (refilled when empty).
 *  - Request chain: every request takes ONE unit from the queue (here: one set,
 *    "Images per set"), removes it from the queue BEFORE converting (a crashing
 *    image never blocks the queue), converts it, then fires a non-blocking POST
 *    to its own REST endpoint for the next unit.
 *  - Security: each chained request carries a one-time request id in the
 *    "Patronis-Io-Nonce" header, stored in a 60s transient and renewed on every
 *    dispatch; the endpoint accepts only the current id (so only one chain runs).
 *    HTTP Basic Auth of the current request is forwarded (password-protected staging).
 *  - Lock: a transient lock prevents parallel workers.
 *  - Uploads: new uploads are put in their own queue and converted right after the
 *    upload by the same request chain (they go before the bulk queue).
 *  - Cron: an hourly WP-Cron event (filter "patronis_io_bg_cron_interval"), always
 *    scheduled, restarts a broken chain, deletes originals whose waiting time passed
 *    and, with "Automatic hourly conversion", starts a run for images left behind.
 * Additions for this plugin: pause / resume / cancel, progress counters, images that
 * crashed mid-conversion are marked as errors, and the open admin page restarts a
 * broken chain right away. Caches are cleared once at the end, on pause or cancel.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Background {

	const REST_NAMESPACE   = 'patronis-image-optimizer/v1';
	const REST_ROUTE       = 'bg-conversion';
	const NONCE_HEADER     = 'Patronis-Io-Nonce';

	const STATE_OPTION     = 'patronis_io_bg';
	const QUEUE_OPTION     = 'patronis_io_bg_queue';
	const UPLOAD_QUEUE     = 'patronis_io_upload_queue';
	const LOCK_TRANSIENT   = 'patronis_io_bg_locked';
	const REQUEST_TRANSIENT = 'patronis_io_bg_request_id';
	const CRON_HOOK        = 'patronis_io_bg_cron';
	const CRON_SCHEDULE    = 'patronis_io_bg_cron';

	const QUEUE_LIMIT      = 1000; // like CronStatusManager::CRON_PATHS_LIMIT.
	const LOCK_TTL         = 300;  // a set of AVIF images can take a while.
	const SET_MAX          = 60;   // never more images than this in one request.
	const REQUEST_TTL      = 60;
	const RECENT_MAX       = 30;

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( $this, 'cron_tick' ) );
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( 'init', array( $this, 'add_cron_event' ) );
	}

	/**
	 * Hourly event, always scheduled while the plugin is active
	 * (like CronEventGenerator::add_cron_event()).
	 */
	public function add_cron_event() {
		// Events created by older versions used another recurrence.
		if ( wp_next_scheduled( self::CRON_HOOK ) && wp_get_schedule( self::CRON_HOOK ) !== self::CRON_SCHEDULE ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Cron & REST registration                                            */
	/* ------------------------------------------------------------------ */

	public function cron_schedules( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => (int) apply_filters( 'patronis_io_bg_cron_interval', HOUR_IN_SECONDS ),
			'display'  => 'Patronis Image Optimizer',
		);
		return $schedules;
	}

	public function register_route() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'permission_callback' => array( $this, 'rest_permission' ),
				'callback'            => array( $this, 'rest_callback' ),
			)
		);
	}

	public function rest_permission( $request ) {
		$header = $request->get_header( self::NONCE_HEADER );
		if ( null === $header ) {
			return new WP_Error( 'patronis_io_rest_token_not_found', 'Sorry, you do not have permission to do that.', array( 'status' => rest_authorization_required_code() ) );
		}
		$saved = self::get_request_id();
		if ( null === $saved || ! is_string( $header ) || strlen( $header ) > 128 || ! hash_equals( $saved, $header ) ) {
			return new WP_Error( 'patronis_io_rest_token_invalid', 'Sorry, you do not have permission to do that.', array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	public function rest_callback( $request ) {
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'Patronis Image Optimizer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook: keeps this REST response out of its cache.
		ignore_user_abort( true );
		$this->init_conversion( (string) $request->get_header( self::NONCE_HEADER ), 'chain' );
		return new WP_REST_Response( null, 200 );
	}

	public static function rest_url() {
		return get_rest_url( null, user_trailingslashit( self::REST_NAMESPACE . '/' . self::REST_ROUTE ) );
	}

	/* ------------------------------------------------------------------ */
	/* Status manager (transients, like CronStatusManager)                 */
	/* ------------------------------------------------------------------ */

	private static function get_request_id() {
		$id = get_site_transient( self::REQUEST_TRANSIENT );
		return $id ? (string) $id : null;
	}

	private static function refresh_request_id() {
		// Cryptographically secure, single-use (renewed on every dispatch).
		$id = bin2hex( random_bytes( 24 ) );
		set_site_transient( self::REQUEST_TRANSIENT, $id, self::REQUEST_TTL );
		return $id;
	}

	private static function reset_request_id() {
		delete_site_transient( self::REQUEST_TRANSIENT );
	}

	public static function is_locked() {
		return 'yes' === get_site_transient( self::LOCK_TRANSIENT );
	}

	private static function set_locked( $locked ) {
		if ( $locked ) {
			set_site_transient( self::LOCK_TRANSIENT, 'yes', self::LOCK_TTL );
			self::reset_request_id();
		} else {
			delete_site_transient( self::LOCK_TRANSIENT );
		}
	}

	private static function get_queue() {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		$q = get_option( self::QUEUE_OPTION, array() );
		return is_array( $q ) ? array_values( array_map( 'intval', $q ) ) : array();
	}

	private static function set_queue( array $ids ) {
		update_option( self::QUEUE_OPTION, array_values( $ids ), false );
	}

	private static function get_upload_queue() {
		wp_cache_delete( self::UPLOAD_QUEUE, 'options' );
		$q = get_option( self::UPLOAD_QUEUE, array() );
		return is_array( $q ) ? array_values( array_unique( array_map( 'intval', $q ) ) ) : array();
	}

	private static function set_upload_queue( array $ids ) {
		update_option( self::UPLOAD_QUEUE, array_values( $ids ), false );
	}

	/**
	 * New upload → conversion right after the upload (add_paths_to_conversion()).
	 */
	public static function enqueue_upload( $id ) {
		$q   = self::get_upload_queue();
		$q[] = (int) $id;
		self::set_upload_queue( array_unique( $q ) );
	}

	/**
	 * Shutdown of the upload request: start the conversion request
	 * (init_async_conversion( true )). If a worker is busy, it will pick the
	 * uploads up first when its set ends.
	 */
	public static function dispatch_uploads() {
		if ( self::get_upload_queue() && ! self::is_locked() ) {
			self::init_async_conversion();
		}
	}

	public static function upload_queue_count() {
		return count( self::get_upload_queue() );
	}

	/**
	 * Fill the queue with the next chunk of pending images (max 1000).
	 */
	private static function refill_queue() {
		$ids = Patronis_IO_Optimizer::pending_ids( self::QUEUE_LIMIT, ! empty( self::state()['with_restored'] ) );
		self::set_queue( $ids );
		return $ids;
	}

	/* ------------------------------------------------------------------ */
	/* Progress state                                                      */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'status'    => 'idle', // idle | running | paused | finished | error
			'job'       => 'convert', // convert | restore
			'run'       => '',        // restore of a whole conversion run: its id
			'cursor'    => 0,         // ... and the next image below this ID
			'with_restored' => 1,     // bulk run: also images that were restored (Undo)
			'started'   => 0,
			'finished'  => 0,
			'last'      => 0,
			'active'    => 0.0,
			'total'     => 0,
			'processed' => 0,
			'done'      => 0,
			'skipped'   => 0,
			'error'     => 0,
			'saved'     => 0,
			'requests'  => 0,
			'message'   => '',
			'recent'    => array(),
		);
	}

	public static function state() {
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$s = get_option( self::STATE_OPTION, array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	private static function save( array $s ) {
		update_option( self::STATE_OPTION, $s, false );
	}

	/* ------------------------------------------------------------------ */
	/* Controls                                                            */
	/* ------------------------------------------------------------------ */

	public static function start( $trigger = 'admin' ) {
		if ( false === Patronis_IO_Settings::target_mime() ) {
			return new WP_Error( 'patronis_io_target', __( 'The server cannot create the selected format (missing Imagick/GD support).', 'patronis-image-optimizer' ) );
		}
		// The automatic hourly run never re-converts images an administrator restored.
		$with_restored = 'cron_auto' !== $trigger;
		$stats         = Patronis_IO_Optimizer::stats();
		$pending       = (int) ( $with_restored ? $stats['pending'] : $stats['pending_new'] );
		if ( ! $pending ) {
			return new WP_Error( 'patronis_io_empty', __( 'There are no pending images.', 'patronis-image-optimizer' ) );
		}

		$s                  = self::defaults();
		$s['with_restored'] = $with_restored ? 1 : 0;
		$s['status']  = 'running';
		$s['started'] = time();
		$s['last']    = time();
		$s['total']   = $pending;
		self::save( $s );
		self::refill_queue();

		Patronis_IO_Logger::info(
			'bg_start',
			sprintf( 'Background optimization started: %d image(s).', $pending ),
			array(
				'total'    => $pending,
				'batch'    => (int) Patronis_IO_Settings::get( 'batch' ),
				'target'   => Patronis_IO_Settings::target_mime(),
				'mode'     => Patronis_IO_Settings::get( 'mode' ),
				'endpoint' => self::rest_url(),
				'trigger'  => $trigger,
				'wp_cron'  => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled (server cron expected)' : 'enabled',
				'user'     => get_current_user_id(),
			)
		);

		self::init_async_conversion();
		return $s;
	}

	public static function pause() {
		$s = self::state();
		if ( 'running' !== $s['status'] ) {
			return $s;
		}
		$s['status'] = 'paused';
		self::save( $s );
		self::reset_request_id();
		Patronis_IO_Logger::info( 'bg_pause', 'Background optimization paused.', array( 'processed' => $s['processed'], 'total' => $s['total'] ) );
		self::flush_caches();
		return $s;
	}

	public static function resume() {
		$s = self::state();
		if ( ! in_array( $s['status'], array( 'paused', 'error' ), true ) ) {
			return $s;
		}
		$s['status']  = 'running';
		$s['message'] = '';
		$s['last']    = time();
		$s['total']   = max( (int) $s['total'], (int) $s['processed'] + count( self::get_queue() ) );
		self::save( $s );
		Patronis_IO_Logger::info( 'bg_resume', 'Background optimization resumed.', array( 'processed' => $s['processed'], 'total' => $s['total'] ) );
		self::init_async_conversion();
		return $s;
	}

	public static function cancel() {
		$s           = self::state();
		$was         = $s['status'];
		$s['status'] = 'idle';
		self::save( $s );
		self::set_queue( array() );
		self::reset_request_id();
		Patronis_IO_Logger::info( 'bg_cancel', 'Background optimization cancelled.', array( 'previous' => $was, 'processed' => $s['processed'], 'total' => $s['total'] ) );
		self::flush_caches();
		return $s;
	}

	/**
	 * Background restore of the selected images (Undo for more than one image):
	 * same request chain, sets and progress bar as the bulk optimization.
	 *
	 * @param int[] $ids Attachment IDs chosen in "Completed conversions".
	 * @return array|WP_Error
	 */
	public static function start_restore( array $ids ) {
		$s = self::state();
		if ( in_array( $s['status'], array( 'running', 'paused' ), true ) ) {
			return new WP_Error( 'patronis_io_busy', __( 'Another background run is in progress. Wait for it to finish or cancel it first.', 'patronis-image-optimizer' ) );
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$ok  = array();
		foreach ( $ids as $id ) {
			$info = get_post_meta( $id, '_patronis_io', true );
			if ( 'attachment' === get_post_type( $id ) && is_array( $info ) && 'keep' === ( $info['mode'] ?? '' ) && current_user_can( 'edit_post', $id ) ) {
				$ok[] = $id;
			}
		}
		if ( ! $ok ) {
			return new WP_Error( 'patronis_io_empty', __( 'None of the selected images can be restored.', 'patronis-image-optimizer' ) );
		}

		$s            = self::defaults();
		$s['status']  = 'running';
		$s['job']     = 'restore';
		$s['started'] = time();
		$s['last']    = time();
		$s['total']   = count( $ok );
		self::save( $s );
		self::set_queue( $ok );

		Patronis_IO_Logger::info(
			'restore_bulk_start',
			sprintf( 'Background restore started: %d image(s).', count( $ok ) ),
			array(
				'ids'     => $ok,
				'refused' => array_values( array_diff( $ids, $ok ) ),
				'user'    => get_current_user_id(),
			)
		);
		self::init_async_conversion();
		return $s;
	}

	/**
	 * Background restore of every restorable image of one conversion run
	 * ("Undo all of this run"): the queue is filled from the database 1000 at a
	 * time, so even tens of thousands of images need no list from the browser.
	 *
	 * @return array|WP_Error
	 */
	public static function start_restore_run( $run ) {
		$s = self::state();
		if ( in_array( $s['status'], array( 'running', 'paused' ), true ) ) {
			return new WP_Error( 'patronis_io_busy', __( 'Another background run is in progress. Wait for it to finish or cancel it first.', 'patronis-image-optimizer' ) );
		}
		$run = (string) $run;
		if ( Patronis_IO_Optimizer::FAILED_VIEW !== $run && ! preg_match( '/^[a-z_]{1,20}-\d{8,10}$/', $run ) ) {
			return new WP_Error( 'patronis_io_run', __( 'Unknown conversion run.', 'patronis-image-optimizer' ) );
		}
		$total = Patronis_IO_Optimizer::run_count( $run );
		if ( ! $total ) {
			return new WP_Error( 'patronis_io_empty', __( 'None of the selected images can be restored.', 'patronis-image-optimizer' ) );
		}
		$ids = Patronis_IO_Optimizer::run_ids( $run, PHP_INT_MAX, self::QUEUE_LIMIT );

		$s            = self::defaults();
		$s['status']  = 'running';
		$s['job']     = 'restore';
		$s['run']     = $run;
		$s['cursor']  = $ids ? min( $ids ) : 0;
		$s['started'] = time();
		$s['last']    = time();
		$s['total']   = $total;
		self::save( $s );
		self::set_queue( $ids );

		Patronis_IO_Logger::info(
			'restore_run_start',
			sprintf( 'Background restore of a whole run started: %d image(s).', $total ),
			array(
				'run'   => $run,
				'label' => Patronis_IO_Optimizer::FAILED_VIEW === $run ? 'failed restores' : Patronis_IO_Optimizer::run_label( $run ),
				'user'  => get_current_user_id(),
			)
		);
		self::init_async_conversion();
		return $s;
	}

	/**
	 * Fire the next request of the chain (non-blocking), like
	 * CronInitiator::init_async_conversion().
	 */
	public static function init_async_conversion() {
		$headers = array(
			self::NONCE_HEADER => self::refresh_request_id(),
		);
		// Password-protected staging: forward HTTP Basic Auth, but ONLY to this
		// site's own host (never to a host changed by a filter / proxy / CDN).
		$target_host = strtolower( (string) wp_parse_url( self::rest_url(), PHP_URL_HOST ) );
		$own_host    = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( $target_host && $target_host === $own_host && isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic Auth header for the site's own loopback request (credentials must not be altered).
		}
		wp_remote_post(
			self::rest_url(),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter for loopback requests (same as WP-Cron).
				'headers'   => $headers,
			)
		);
	}

	/**
	 * Hourly cron:
	 *  1. images left in "processing" by a crash become errors,
	 *  2. originals waiting for deletion are deleted (after a final DB check),
	 *  3. a broken request chain is restarted,
	 *  4. "Automatic hourly conversion": images left behind start a new run.
	 */
	public function cron_tick() {
		if ( ! self::is_locked() ) {
			$this->mark_crashed();
			self::requeue_stray_uploads();
			// A set that died before its database pass, with no set after it: finish it here.
			if ( get_option( Patronis_IO_Optimizer::DB_PENDING ) ) {
				Patronis_IO_Optimizer::begin_db_batch();
				Patronis_IO_Optimizer::finish_db_batch();
			}
		}

		Patronis_IO_Feed::maybe_refresh();

		$deleted = Patronis_IO_Optimizer::process_delete_queue();
		if ( $deleted ) {
			Patronis_IO_Compat::flush();
			Patronis_IO_Compat::flush_pending();
		}

		$s       = self::state();
		$uploads = self::get_upload_queue();

		if ( ( 'running' === $s['status'] || $uploads ) && ! self::is_locked() && null === self::get_request_id() ) {
			Patronis_IO_Logger::warning( 'bg_restart', 'Request chain was not running; restarted by WP-Cron.', array( 'bulk' => $s['status'], 'uploads_waiting' => count( $uploads ) ) );
			$this->init_conversion( null, 'cron' );
			return;
		}

		if ( Patronis_IO_Settings::get( 'cron_auto' ) && ! in_array( $s['status'], array( 'running', 'paused' ), true ) && Patronis_IO_Settings::target_mime() ) {
			$pending = (int) Patronis_IO_Optimizer::stats()['pending_new'];
			if ( $pending > 0 ) {
				self::start( 'cron_auto' );
			}
		}
	}

	/**
	 * Uploads marked "queued" but missing from the queue (e.g. a lost request)
	 * are put back.
	 */
	private static function requeue_stray_uploads() {
		global $wpdb;
		$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_status' AND meta_value = 'queued'" ) ); // phpcs:ignore
		$q   = self::get_upload_queue();
		$add = array_diff( $ids, $q );
		if ( $add ) {
			self::set_upload_queue( array_merge( $q, $add ) );
			Patronis_IO_Logger::warning( 'upload_requeued', 'Queued uploads were missing from the queue and were added again.', array( 'ids' => array_values( $add ) ) );
		}
	}

	/**
	 * Called by the status polling of the open plugin page.
	 */
	public static function nudge() {
		$s = self::state();
		$idle = time() - (int) $s['last'];
		if ( 'running' !== $s['status'] || self::is_locked() || null !== self::get_request_id() || $idle <= self::REQUEST_TTL ) {
			if ( self::get_upload_queue() && ! self::is_locked() && null === self::get_request_id() ) {
				self::init_async_conversion();
			}
			return;
		}
		if ( $idle > 3 * self::REQUEST_TTL ) {
			// Loopback/REST looks blocked (security plugin, firewall, Basic Auth...):
			// convert one set inside this admin request so the run still moves forward.
			Patronis_IO_Logger::warning( 'bg_inline', 'REST request chain is not working; converting a set from the open admin page.', array( 'idle_seconds' => $idle, 'endpoint' => self::rest_url() ) );
			self::instance()->init_conversion( null, 'admin_page' );
			return;
		}
		Patronis_IO_Logger::warning( 'bg_restart', 'Request chain was broken; restarted from the open admin page.', array( 'idle_seconds' => $idle ) );
		self::init_async_conversion();
	}

	/* ------------------------------------------------------------------ */
	/* Worker: one set per request (CronInitiator::init_conversion)        */
	/* ------------------------------------------------------------------ */

	public function init_conversion( $request_id = null, $via = 'chain' ) {
		$saved = self::get_request_id();
		if ( self::is_locked() || ( null !== $saved && $request_id !== $saved ) ) {
			return;
		}
		$s       = self::state();
		$bulk    = ( 'running' === $s['status'] );
		$uploads = self::get_upload_queue();
		if ( ! $bulk && ! $uploads ) {
			self::reset_request_id();
			return;
		}

		self::set_locked( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::LOCK_TTL ); // phpcs:ignore
		}
		Patronis_IO_Compat::defer();

		$batch = max( 1, (int) Patronis_IO_Settings::get( 'batch' ) );

		if ( $uploads ) {
			// New uploads first: they are the ones editors are working with right now.
			$kind = 'upload';
			$ids  = array_slice( $uploads, 0, $batch );
			self::set_upload_queue( array_slice( $uploads, $batch ) );
		} else {
			$kind  = 'restore' === $s['job'] ? 'restore' : 'bulk';
			$queue = self::get_queue();
			if ( ! $queue && 'bulk' === $kind ) {
				$queue = self::refill_queue();
			} elseif ( ! $queue && 'restore' === $kind && '' !== $s['run'] && $s['cursor'] > 0 ) {
				// Whole run: next 1000 images below the cursor (failed ones are never re-read).
				$queue = Patronis_IO_Optimizer::run_ids( $s['run'], (int) $s['cursor'], self::QUEUE_LIMIT );
				if ( $queue ) {
					self::set_queue( $queue );
					$fresh           = self::state();
					$fresh['cursor'] = min( $queue );
					self::save( $fresh );
				}
			}
			if ( ! $queue ) {
				$this->finish();
				self::set_locked( false );
				if ( self::get_upload_queue() ) {
					self::init_async_conversion();
				}
				return;
			}
			// Take one set and remove it from the queue BEFORE converting.
			$ids = array_slice( $queue, 0, $batch );
			self::set_queue( array_slice( $queue, $batch ) );
		}

		// Marked "processing": if PHP dies on an image it will not be picked up again.
		foreach ( $ids as $id ) {
			if ( 'restore' !== $kind && 'done' !== get_post_meta( $id, '_patronis_io_status', true ) ) {
				update_post_meta( $id, '_patronis_io_status', 'processing' );
			}
		}

		Patronis_IO_Logger::begin_operation( 'background_' . $kind . '_' . $via, array( 'ids' => $ids ) );
		$t0      = microtime( true );
		$results = array();

		// Speed: a set is not a fixed number of images but a time budget. After the
		// configured minimum, more images are taken from the queue while the next one
		// is expected to fit (fewer requests = less WordPress start-up overhead), and
		// all database references of the set are updated in ONE pass at the end.
		$budget = self::time_budget();
		$done_n = 0;
		Patronis_IO_Optimizer::begin_db_batch(); // conversions and restores: one database pass per set
		while ( $ids ) {
			$id = (int) array_shift( $ids );
			$ti = microtime( true );
			// "processing" stays while converting; if PHP dies here the image is NOT
			// picked again (it becomes an error at the end of the run).
			if ( 'upload' === $kind ) {
				// Full DB pass (anything inserted meanwhile is rewritten); in replace
				// mode the originals are deleted later, after a final DB check.
				$r = Patronis_IO_Optimizer::instance()->process(
					$id,
					array(
						'trigger'      => 'upload_background',
						'replace_db'   => true,
						'defer_delete' => true,
					)
				);
			} elseif ( 'restore' === $kind ) {
				$r = Patronis_IO_Optimizer::instance()->restore( $id );
				if ( 'restored' === $r['status'] ) {
					$r['status'] = 'done';
				}
			} else {
				$r = Patronis_IO_Optimizer::instance()->process(
					$id,
					array(
						'trigger' => 'background',
						'run'     => 'bulk-' . (int) $s['started'],
					)
				);
			}
			if ( 'processing' === get_post_meta( $id, '_patronis_io_status', true ) ) {
				delete_post_meta( $id, '_patronis_io_status' ); // not converted (e.g. locked): stays pending.
			}
			$results[] = array( $id, $r );
			$done_n++;
			// Progress bar and counters move together with every image, not per set.
			self::record( $kind, $id, $r, microtime( true ) - $ti );
			set_site_transient( self::LOCK_TRANSIENT, 'yes', self::LOCK_TTL ); // keep the lock alive.

			// Minimum reached and the set is still young: take one more image.
			if ( ! $ids && $done_n >= $batch && $done_n < self::SET_MAX ) {
				$elapsed = microtime( true ) - $t0;
				$avg     = $elapsed / $done_n;
				$slowest = max( $avg, microtime( true ) - $ti );
				if ( $elapsed + 1.5 * $slowest < $budget && ! self::memory_tight() && 'running' === self::state()['status'] ) {
					$ids = self::take_more( $kind );
				}
			}
		}
		Patronis_IO_Optimizer::finish_db_batch();

		Patronis_IO_Logger::end_operation();

		// Progress was saved after every image (see record()); only the request count here.
		if ( 'upload' !== $kind ) {
			$s             = self::state();
			$s['requests'] = (int) $s['requests'] + 1;
			self::save( $s );
		}

		Patronis_IO_Logger::info(
			'bg_set',
			sprintf( 'Set of %d image(s) %s (%s, %s).', count( $results ), 'restore' === $kind ? 'restored' : 'converted', $kind, $via ),
			array(
				'kind'        => $kind,
				'via'         => $via,
				'ids'         => wp_list_pluck( $results, 0 ),
				'budget_s'    => self::time_budget(),
				'statuses'    => array_combine( wp_list_pluck( $results, 0 ), wp_list_pluck( wp_list_pluck( $results, 1 ), 'status' ) ),
				'seconds'     => round( microtime( true ) - $t0, 1 ),
				'memory_peak' => size_format( memory_get_peak_usage( true ), 1 ),
				'processed'   => $s['processed'],
				'total'       => $s['total'],
				'queue_left'  => count( self::get_queue() ),
				'uploads_left'=> count( self::get_upload_queue() ),
			)
		);

		self::set_locked( false );
		Patronis_IO_Compat::flush(); // stores what must be cleared (deferred).

		if ( 'running' === self::state()['status'] || self::get_upload_queue() ) {
			self::init_async_conversion();
		}
	}

	/**
	 * Seconds one request may spend converting: about half of PHP's
	 * max_execution_time (20 s when unlimited), between 8 and 25 s.
	 */
	private static function time_budget() {
		$max = (int) ini_get( 'max_execution_time' );
		$b   = $max > 0 ? $max * 0.5 : 20;
		return (float) apply_filters( 'patronis_io_set_time_budget', max( 8, min( 25, $b ) ) );
	}

	/** True when PHP memory is above 70% of its limit. */
	private static function memory_tight() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage( true ) > 0.7 * $limit;
	}

	/**
	 * Save the result of one image in the run state right away (re-read first:
	 * the admin may have paused meanwhile), so the progress bar, the counters and
	 * "Latest activity" change at the same moment as the statistics above them.
	 */
	private static function record( $kind, $id, array $r, $seconds ) {
		$s = self::state();
		if ( 'upload' !== $kind ) {
			$s['processed']++;
			if ( in_array( $r['status'], array( 'done', 'skipped', 'error' ), true ) ) {
				$s[ $r['status'] ]++;
			}
			if ( 'done' === $r['status'] && 'bulk' === $kind ) {
				$s['saved'] += max( 0, $r['before'] - $r['after'] );
			}
			$s['active'] = (float) $s['active'] + (float) $seconds;
			$s['last']   = time();
			$s['total']  = max( (int) $s['total'], (int) $s['processed'] );
		}
		array_unshift(
			$s['recent'],
			array(
				'id'      => $id,
				'title'   => get_the_title( $id ),
				'status'  => 'restore' === $kind && 'done' === $r['status'] ? 'restored' : $r['status'],
				'message' => $r['message'],
				'pct'     => $r['before'] ? (int) round( 100 - $r['after'] / $r['before'] * 100 ) : 0,
				'saved'   => $r['before'] ? size_format( max( 0, $r['before'] - $r['after'] ), 1 ) : '',
				'time'    => time(),
				'upload'  => 'upload' === $kind,
			)
		);
		$s['recent'] = array_slice( $s['recent'], 0, self::RECENT_MAX );
		self::save( $s );
	}

	/** One more image for the running set (removed from its queue and marked "processing"). */
	private static function take_more( $kind ) {
		if ( 'upload' === $kind ) {
			$q = self::get_upload_queue();
			if ( ! $q ) {
				return array();
			}
			$id = (int) array_shift( $q );
			self::set_upload_queue( $q );
		} else {
			$q = self::get_queue();
			if ( ! $q ) {
				return array(); // the next request refills the queue (or finishes).
			}
			$id = (int) array_shift( $q );
			self::set_queue( $q );
		}
		if ( 'restore' !== $kind && 'done' !== get_post_meta( $id, '_patronis_io_status', true ) ) {
			update_post_meta( $id, '_patronis_io_status', 'processing' );
		}
		return array( $id );
	}

	private function finish() {
		$s             = self::state();
		$s['status']   = 'finished';
		$s['finished'] = time();
		$s['last']     = time();

		// Images left in "processing" crashed PHP (memory / timeout / fatal).
		$crashed = $this->mark_crashed();
		if ( $crashed ) {
			$s['error'] += count( $crashed );
		}
		self::save( $s );
		self::reset_request_id();

		Patronis_IO_Logger::info(
			'restore' === $s['job'] ? 'restore_bulk_finish' : 'bg_finish',
			'restore' === $s['job'] ? 'Background restore finished.' : 'Background optimization finished.',
			array(
				'processed' => $s['processed'],
				'done'      => $s['done'],
				'skipped'   => $s['skipped'],
				'error'     => $s['error'],
				'crashed'   => $crashed,
				'saved'     => size_format( $s['saved'], 1 ),
				'requests'  => $s['requests'],
				'minutes'   => round( ( time() - (int) $s['started'] ) / 60, 1 ),
			)
		);
		self::flush_caches();
	}

	private function mark_crashed() {
		global $wpdb;
		$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_status' AND meta_value = 'processing'" ) ); // phpcs:ignore
		foreach ( $ids as $id ) {
			update_post_meta( $id, '_patronis_io_status', 'error' );
			update_post_meta( $id, '_patronis_io_error', __( 'Conversion was interrupted (PHP crash, memory or timeout). See Diagnostics.', 'patronis-image-optimizer' ) );
		}
		if ( $ids ) {
			Patronis_IO_Logger::error( 'bg_crashed', 'Images whose conversion crashed PHP were marked as errors.', array( 'ids' => $ids ) );
		}
		return $ids;
	}

	private static function flush_caches() {
		Patronis_IO_Compat::flush();
		Patronis_IO_Compat::flush_pending();
	}

	/* ------------------------------------------------------------------ */
	/* For the admin UI                                                    */
	/* ------------------------------------------------------------------ */

	public static function public_state() {
		$s         = self::state();
		$remaining = max( 0, (int) $s['total'] - (int) $s['processed'] );
		$s['pct']  = $s['total'] ? min( 100, round( $s['processed'] / $s['total'] * 100, 1 ) ) : ( 'finished' === $s['status'] ? 100 : 0 );
		$s['eta']  = ( $s['processed'] > 0 && $s['active'] > 0 && 'running' === $s['status'] ) ? (int) round( $s['active'] / $s['processed'] * $remaining ) : null;
		$s['idle'] = $s['last'] ? time() - (int) $s['last'] : null;
		$s['saved_fmt']     = size_format( (int) $s['saved'], 1 ) ? size_format( (int) $s['saved'], 1 ) : '0 B';
		$s['cron_disabled'] = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$s['locked']        = self::is_locked();
		$s['uploads_queue'] = count( self::get_upload_queue() );
		$s['delete_queue']  = Patronis_IO_Optimizer::delete_queue_count();
		return $s;
	}
}
