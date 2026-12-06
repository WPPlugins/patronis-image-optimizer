<?php
/**
 * Plugin Name:       Patronis Image Optimizer
 * Plugin URI:        https://wordpress.org/plugins/patronis-image-optimizer/
 * Description:       Compress images and convert them to WebP or AVIF in the background. Image URLs in your content, including Elementor, Divi and tagDiv Composer data, are updated automatically.
 * Version:           2.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Patronis
 * Author URI:        https://patronis.gr
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       patronis-image-optimizer
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WPat Image Optimizer (the premium edition, sold on patronis.gr) is active:
// never convert the same images twice, ask to keep only one of them.
if ( defined( 'WPATIO_VERSION' ) ) {
	add_action(
		'admin_notices',
		function () {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
				return;
			}
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Patronis Image Optimizer does not run while WPat Image Optimizer is active. Please keep only one of them; converted images are kept.', 'patronis-image-optimizer' ) . '</p></div>';
		}
	);
	return;
}

define( 'PATRONIS_IO_VERSION', '2.0.0' );
define( 'PATRONIS_IO_FILE', __FILE__ );
define( 'PATRONIS_IO_DIR', plugin_dir_path( __FILE__ ) );
define( 'PATRONIS_IO_URL', plugin_dir_url( __FILE__ ) );

require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-i18n.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-settings.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-logger.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-replacer.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-compat.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-optimizer.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-background.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-guard.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-feed.php';
require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-admin.php';

/**
 * One-time migration from versions before 2.0.0, which used the "wpatio" prefix:
 * options, per-image data, user choices and the log table get the new
 * "patronis_io" names. Images and original files are not touched.
 */
function patronis_io_migrate() {
	if ( get_option( 'patronis_io_migrated' ) ) {
		return;
	}
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-time rename of this plugin's own rows; no caching applies.
	$legacy = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", 'wpatio_settings' ) );
	if ( $legacy ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name = %s", $wpdb->esc_like( 'wpatio_lock_' ) . '%', 'wpatio_installation_id' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE IGNORE {$wpdb->options} SET option_name = CONCAT(%s, SUBSTRING(option_name, 8)) WHERE option_name LIKE %s", 'patronis_io_', $wpdb->esc_like( 'wpatio_' ) . '%' ) );
		foreach ( array( '', '_status', '_saved', '_error', '_key', '_run', '_restore_error' ) as $suffix ) {
			$wpdb->update( $wpdb->postmeta, array( 'meta_key' => '_patronis_io' . $suffix ), array( 'meta_key' => '_wpatio' . $suffix ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
		foreach ( array( 'dismissed', 'promo_hidden' ) as $suffix ) {
			$wpdb->update( $wpdb->usermeta, array( 'meta_key' => 'patronis_io_' . $suffix ), array( 'meta_key' => 'wpatio_' . $suffix ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
		// The old diagnostics log only holds the last 24 hours; a new, empty one is created.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wpatio_log" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed table name.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'wpatio_' ) . '%', $wpdb->esc_like( '_transient_' ) . '%' . $wpdb->esc_like( 'wpatio_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' . $wpdb->esc_like( 'wpatio_' ) . '%' ) );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_flush(); // persistent object cache: drop the cached rows of the old names (runs once).
		}
	}
	// phpcs:enable
	delete_option( 'wpat_client_wpat_image_optimizer' );
	delete_transient( 'wpat_client_lock_wpat_image_optimizer' );
	wp_clear_scheduled_hook( 'wpatio_bg_cron' );
	wp_clear_scheduled_hook( 'wpatio_feed_refresh' );
	update_option( 'patronis_io_migrated', 1, true );
}

/**
 * Bootstrap.
 */
function patronis_io_init() {
	patronis_io_migrate();
	Patronis_IO_Logger::maybe_install();

	Patronis_IO_Compat::instance();
	Patronis_IO_Optimizer::instance();
	Patronis_IO_Background::instance();
	Patronis_IO_Guard::instance();
	add_action( 'admin_init', array( 'Patronis_IO_Guard', 'backfill_keys' ) );
	add_action( 'admin_init', array( 'Patronis_IO_Optimizer', 'backfill_runs' ) );
	add_action( 'patronis_io_feed_refresh', array( 'Patronis_IO_Feed', 'refresh' ) );

	if ( is_admin() ) {
		Patronis_IO_Admin::instance();
	}

	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-cli.php';
		WP_CLI::add_command( 'patronis-io', 'Patronis_IO_CLI' );
	}
}
add_action( 'plugins_loaded', 'patronis_io_init' );
add_action( 'init', array( 'Patronis_IO_I18n', 'init' ), 0 );

register_activation_hook(
	__FILE__,
	function () {
		if ( false === get_option( Patronis_IO_Settings::OPTION ) ) {
			add_option( Patronis_IO_Settings::OPTION, Patronis_IO_Settings::defaults() );
		}
		Patronis_IO_Logger::install();
		Patronis_IO_Logger::info( 'activated', 'Plugin activated.', array( 'version' => PATRONIS_IO_VERSION ) );
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'patronis_io_bg_cron' );
		wp_clear_scheduled_hook( 'patronis_io_feed_refresh' );
		$bg = get_option( 'patronis_io_bg' );
		if ( is_array( $bg ) && 'running' === ( $bg['status'] ?? '' ) ) {
			$bg['status'] = 'paused';
			update_option( 'patronis_io_bg', $bg, false );
		}
		Patronis_IO_Logger::info( 'deactivated', 'Plugin deactivated (a running background job was paused).', array( 'version' => PATRONIS_IO_VERSION ) );
	}
);

/**
 * Log every settings change (old → new) for diagnostics.
 */
add_action(
	'update_option_patronis_io_settings',
	function ( $old, $new ) {
		$old     = is_array( $old ) ? $old : array();
		$new     = is_array( $new ) ? $new : array();
		$changes = array();
		foreach ( $new as $k => $v ) {
			if ( ! array_key_exists( $k, $old ) || $old[ $k ] !== $v ) {
				$changes[ $k ] = array(
					'from' => $old[ $k ] ?? null,
					'to'   => $v,
				);
			}
		}
		Patronis_IO_Settings::flush_cache();
		Patronis_IO_I18n::reset();
		if ( $changes ) {
			Patronis_IO_Logger::info( 'settings_saved', 'Settings changed.', array( 'changes' => $changes, 'user' => get_current_user_id() ) );
		}
	},
	10,
	2
);

