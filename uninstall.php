<?php
/**
 * Uninstall: removes the plugin's settings, transients, scheduled events,
 * user choices and the diagnostics log table.
 *
 * Images are never touched: converted images, kept originals and the
 * wp-content/uploads/patronis-io-backup/ folder stay as they are. The per-image
 * data (_patronis_io post meta) is kept too, so a later reinstall still knows
 * which originals belong to which image. Define PATRONIS_IO_REMOVE_ALL_DATA as
 * true in wp-config.php to remove that data as well.
 *
 * @package Patronis_Image_Optimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes the plugin's data from the current site.
 */
function patronis_io_uninstall_site() {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall: bulk removal of this plugin's own rows.
	$like = $wpdb->esc_like( 'patronis_io_' ) . '%';
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$like,
			$wpdb->esc_like( '_transient_patronis_io_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_patronis_io_' ) . '%',
			$wpdb->esc_like( '_site_transient_' ) . '%' . $wpdb->esc_like( 'patronis_io_' ) . '%'
		)
	);
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s)", 'patronis_io_dismissed', 'patronis_io_promo_hidden' ) );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}patronis_io_log" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed table name.

	if ( defined( 'PATRONIS_IO_REMOVE_ALL_DATA' ) && PATRONIS_IO_REMOVE_ALL_DATA ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_patronis_io' ) . '%' ) );
	}
	// phpcs:enable

	foreach ( array( 'patronis_io_bg_cron', 'patronis_io_feed_refresh' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
	delete_site_transient( 'patronis_io_bg_locked' );
	delete_site_transient( 'patronis_io_bg_request_id' );
	wp_cache_delete( 'alloptions', 'options' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $patronis_io_site_id ) {
		switch_to_blog( $patronis_io_site_id );
		patronis_io_uninstall_site();
		restore_current_blog();
	}
} else {
	patronis_io_uninstall_site();
}
