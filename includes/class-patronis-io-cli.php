<?php
/**
 * WP-CLI commands.
 *
 *   wp patronis_io stats
 *   wp patronis_io optimize --all [--limit=500]
 *   wp patronis_io optimize --ids=12,15,18
 *   wp patronis_io restore --ids=12,15
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_CLI {

	/**
	 * Show statistics.
	 */
	public function stats() {
		$s = Patronis_IO_Optimizer::stats();
		WP_CLI::log( sprintf( 'Pending: %d | Optimized: %d | Skipped: %d | Errors: %d | Saved: %s', $s['pending'], $s['done'], $s['skipped'], $s['error'], size_format( $s['saved'], 1 ) ) );
	}

	/**
	 * Optimize images.
	 *
	 * ## OPTIONS
	 *
	 * [--ids=<ids>]
	 * : Comma separated attachment IDs.
	 *
	 * [--all]
	 * : Process every pending image.
	 *
	 * [--limit=<n>]
	 * : Max images with --all.
	 */
	public function optimize( $args, $assoc ) {
		$ids = array();
		if ( ! empty( $assoc['ids'] ) ) {
			$ids = array_filter( array_map( 'intval', explode( ',', $assoc['ids'] ) ) );
		} elseif ( ! empty( $assoc['all'] ) ) {
			$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : PHP_INT_MAX;
			$count = 0;
			while ( $count < $limit ) {
				$batch = Patronis_IO_Optimizer::pending_ids( min( 50, $limit - $count ) );
				if ( ! $batch ) {
					break;
				}
				$progress = false;
				foreach ( $batch as $id ) {
					$this->one( $id );
					$progress = $progress || '' !== get_post_meta( $id, '_patronis_io_status', true );
					$count++;
				}
				if ( ! $progress ) {
					WP_CLI::warning( 'No progress, stopping.' );
					break;
				}
			}
			Patronis_IO_Compat::flush();
			WP_CLI::success( "Processed {$count} images." );
			return;
		} else {
			WP_CLI::error( 'Use --ids=… or --all' );
		}

		foreach ( $ids as $id ) {
			$this->one( $id );
		}
		Patronis_IO_Compat::flush();
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Restore originals (only for images processed in "keep" mode).
	 *
	 * ## OPTIONS
	 *
	 * --ids=<ids>
	 * : Comma separated attachment IDs.
	 */
	public function restore( $args, $assoc ) {
		$ids = array_filter( array_map( 'intval', explode( ',', (string) ( $assoc['ids'] ?? '' ) ) ) );
		foreach ( $ids as $id ) {
			$r = Patronis_IO_Optimizer::instance()->restore( $id );
			WP_CLI::log( "#{$id}: {$r['status']} {$r['message']}" );
		}
		Patronis_IO_Compat::flush();
	}

	private function one( $id ) {
		$r   = Patronis_IO_Optimizer::instance()->process( $id, array( 'trigger' => 'cli' ) );
		$msg = 'done' === $r['status'] ? size_format( max( 0, $r['before'] - $r['after'] ), 1 ) . ' saved' : $r['message'];
		WP_CLI::log( "#{$id}: {$r['status']} {$msg}" );
	}
}
