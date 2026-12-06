<?php
/**
 * GD image editor with a faster AVIF encoder setting.
 *
 * WordPress calls imageavif() without the "speed" argument, so libavif uses its
 * slow default (6). This editor passes a higher speed (default 8): encoding is
 * several times faster for the same quality setting, files are a few percent
 * larger. Used only while this plugin converts an image.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Editor_GD extends WP_Image_Editor_GD {

	protected function make_image( $filename, $callback, $arguments ) {
		if ( 'imageavif' === $callback && 3 === count( $arguments ) ) {
			/**
			 * AVIF encoder speed for GD, 0 (slowest, smallest) – 10 (fastest).
			 * WordPress / libavif default: 6.
			 */
			$arguments[] = max( 0, min( 10, (int) apply_filters( 'patronis_io_avif_speed', 8 ) ) );
		}
		return parent::make_image( $filename, $callback, $arguments );
	}
}
