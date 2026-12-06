<?php
/**
 * Image optimizer: compression, WebP/AVIF conversion, attachment updates, restore.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Optimizer {

	const DELETE_QUEUE = 'patronis_io_delete_queue';

	private static $instance = null;

	/** @var int[] Uploads queued in this request (background mode). */
	private $queued_uploads = array();

	/** @var string|null MIME being written right now (for the quality filter). */
	private $writing_mime = null;

	/** @var array Per-image trace for diagnostics. */
	private $trace = array();

	/** @var array PHP warnings captured while encoding. */
	private $php_warnings = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'on_generate_metadata' ), 99, 3 );
		add_action( 'delete_attachment', array( $this, 'on_delete' ), 10, 1 );
	}

	/* ------------------------------------------------------------------ */
	/* Hooks                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Auto-optimize new uploads (before the upload response is sent,
	 * so the editor/builder receives the new URLs right away).
	 */
	public function on_generate_metadata( $metadata, $attachment_id, $context = 'create' ) {
		if ( 'create' !== $context || ! Patronis_IO_Settings::get( 'auto' ) || ! is_array( $metadata ) ) {
			return $metadata;
		}
		if ( ! in_array( get_post_mime_type( $attachment_id ), Patronis_IO_Settings::source_mimes(), true ) ) {
			return $metadata;
		}

		$rel     = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$pattern = Patronis_IO_Settings::excluded( $rel );
		if ( $pattern ) {
			/* translators: %s: exclusion rule from the settings. */
			$this->mark( $attachment_id, 'skipped', sprintf( __( 'Excluded by the rule "%s".', 'patronis-image-optimizer' ), $pattern ) );
			Patronis_IO_Logger::info( 'upload_excluded', 'New upload excluded from conversion.', array( 'file' => $rel, 'rule' => $pattern ), $attachment_id );
			return $metadata;
		}

		if ( self::is_animated( get_attached_file( $attachment_id, true ) ) ) {
			$this->mark( $attachment_id, 'skipped', __( 'Animated image – not converted (the animation would be lost).', 'patronis-image-optimizer' ) );
			Patronis_IO_Logger::info( 'animated_skipped', 'New animated upload skipped (the animation would be lost).', array( 'file' => $rel ), $attachment_id );
			return $metadata;
		}

		// Background mode: the upload finishes untouched; the conversion runs right after
		// it in a separate request (like Converter for Media). Any reference to the old
		// file that gets saved meanwhile is rewritten (DB pass + save-time link guard).
		if ( 'background' === Patronis_IO_Settings::get( 'upload_mode' ) ) {
			update_post_meta( $attachment_id, '_patronis_io_status', 'queued' );
			Patronis_IO_Background::enqueue_upload( $attachment_id );
			if ( ! $this->queued_uploads ) {
				add_action( 'shutdown', array( 'Patronis_IO_Background', 'dispatch_uploads' ), 20 );
			}
			$this->queued_uploads[] = (int) $attachment_id;
			Patronis_IO_Logger::info( 'upload_queued', 'New upload queued for background conversion.', array( 'file' => $rel ), $attachment_id );
			return $metadata;
		}

		$res = $this->process(
			$attachment_id,
			array(
				'meta'       => $metadata,
				'replace_db' => false, // a brand-new file is not referenced anywhere yet.
				'trigger'    => 'upload',
			)
		);
		return ( ! empty( $res['meta'] ) && is_array( $res['meta'] ) ) ? $res['meta'] : $metadata;
	}

	/**
	 * When an attachment is deleted, also delete kept originals / backups.
	 */
	public function on_delete( $attachment_id ) {
		self::remove_from_delete_queue( $attachment_id, true );
		$info = get_post_meta( $attachment_id, '_patronis_io', true );
		if ( ! is_array( $info ) ) {
			return;
		}
		$base = wp_get_upload_dir()['basedir'];
		if ( 'keep' === ( $info['mode'] ?? '' ) && ! empty( $info['map'] ) ) {
			foreach ( array_keys( $info['map'] ) as $old_rel ) {
				$this->delete_file( $base . '/' . $old_rel );
			}
		}
		if ( ! empty( $info['backups'] ) ) {
			foreach ( $info['backups'] as $path ) {
				$this->delete_file( $path );
			}
		}
		Patronis_IO_Logger::info( 'attachment_deleted', 'Attachment deleted; kept originals/backups removed.', array( 'mode' => $info['mode'] ?? '', 'map' => $info['map'] ?? array() ), $attachment_id );
	}

	public function filter_quality( $quality, $mime = '' ) {
		if ( $this->writing_mime ) {
			return Patronis_IO_Settings::quality_for( $mime ? $mime : $this->writing_mime );
		}
		return $quality;
	}

	/* ------------------------------------------------------------------ */
	/* Process                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Optimize one attachment.
	 *
	 * @param int   $id
	 * @param array $args meta (array|null), replace_db (bool), force (bool).
	 * @return array status: done|skipped|error, message, before, after, meta, db
	 */
	public function process( $id, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'meta'       => null,
				'replace_db' => true,
				'force'        => false,
				'trigger'      => 'manual',
				'defer_delete' => false, // replace mode: delete the originals later (after a final DB check).
				'run'          => '',    // conversion run this image belongs to (see run_for()).
			)
		);
		$id   = (int) $id;
		$post = get_post( $id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return $this->result( 'error', __( 'Attachment not found.', 'patronis-image-optimizer' ) );
		}
		if ( ! $args['force'] && 'done' === get_post_meta( $id, '_patronis_io_status', true ) ) {
			return $this->result( 'skipped', __( 'Already optimized.', 'patronis-image-optimizer' ) );
		}

		$mime = get_post_mime_type( $id );
		if ( ! in_array( $mime, Patronis_IO_Settings::source_mimes(), true ) ) {
			return $this->mark( $id, 'skipped', __( 'File type excluded in settings.', 'patronis-image-optimizer' ) );
		}

		$pattern = Patronis_IO_Settings::excluded( (string) get_post_meta( $id, '_wp_attached_file', true ) );
		if ( $pattern ) {
			/* translators: %s: exclusion rule from the settings. */
			return $this->mark( $id, 'skipped', sprintf( __( 'Excluded by the rule "%s".', 'patronis-image-optimizer' ), $pattern ) );
		}

		if ( self::is_animated( get_attached_file( $id, true ) ) ) {
			Patronis_IO_Logger::info( 'animated_skipped', 'Animated image skipped (the animation would be lost).', array( 'mime' => $mime ), $id );
			return $this->mark( $id, 'skipped', __( 'Animated image – not converted (the animation would be lost).', 'patronis-image-optimizer' ) );
		}

		$target = Patronis_IO_Settings::target_mime();
		if ( false === $target ) {
			return $this->result( 'error', __( 'The server cannot create the selected format (missing Imagick/GD support).', 'patronis-image-optimizer' ) );
		}
		if ( $target === $mime ) {
			return $this->mark( $id, 'skipped', __( 'Already in the target format.', 'patronis-image-optimizer' ) );
		}

		if ( ! $this->lock( $id ) ) {
			Patronis_IO_Logger::warning( 'locked', 'Image is locked by another running process.', array( 'trigger' => $args['trigger'] ), $id );
			return $this->result( 'skipped', __( 'Already being processed.', 'patronis-image-optimizer' ) );
		}

		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}

		$t0           = microtime( true );
		$this->trace  = array(
			'trigger'    => $args['trigger'],
			'mime'       => $mime,
			'target'     => $target,
			'mode'       => Patronis_IO_Settings::get( 'mode' ),
			'quality'    => null === $target ? Patronis_IO_Settings::quality_for( $mime ) : Patronis_IO_Settings::quality_for( $target ),
			'max_dim'    => (int) Patronis_IO_Settings::get( 'max_dim' ),
			'replace_db' => (bool) $args['replace_db'],
			'files'      => array(),
		);
		Patronis_IO_Logger::begin_operation( 'process', array( 'id' => $id, 'trigger' => $args['trigger'], 'mime' => $mime, 'target' => $target ) );

		try {
			$res = $this->do_process( $id, $post, $mime, $target, $args );
			if ( 'done' === $res['status'] ) {
				// Restorable images remember their run, so a whole run can be undone at once.
				$done_info = get_post_meta( $id, '_patronis_io', true );
				$keep      = is_array( $done_info ) && 'keep' === ( $done_info['mode'] ?? '' );
				update_post_meta( $id, '_patronis_io_run', $keep ? self::run_for( $args ) : '-' );
			}
		} catch ( \Throwable $e ) {
			$this->trace['exception'] = array(
				'class'   => get_class( $e ),
				'message' => $e->getMessage(),
				'file'    => $e->getFile() . ':' . $e->getLine(),
			);
			$res = $this->mark( $id, 'error', $e->getMessage() );
		}

		Patronis_IO_Logger::end_operation();
		$this->unlock( $id );

		$this->trace['duration_ms'] = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		$this->trace['memory_peak'] = size_format( memory_get_peak_usage( true ), 1 );
		$this->trace['before']      = $res['before'];
		$this->trace['after']       = $res['after'];
		if ( ! empty( $res['db'] ) ) {
			$this->trace['db'] = $res['db'];
		}
		$level = 'error' === $res['status'] ? 'error' : ( empty( $this->trace['php_warnings'] ) ? 'info' : 'warning' );
		Patronis_IO_Logger::log(
			$level,
			'optimize_' . $res['status'],
			'done' === $res['status']
				? sprintf( 'Optimized: %s → %s (%d%% smaller).', size_format( $res['before'], 1 ), size_format( $res['after'], 1 ), $res['before'] ? round( 100 - $res['after'] / $res['before'] * 100 ) : 0 )
				: (string) $res['message'],
			$this->trace,
			$id
		);
		$this->trace = array();

		return $res;
	}

	private function do_process( $id, $post, $mime, $target, $args ) {
		$compress_only = ( null === $target );
		$out_mime      = $compress_only ? $mime : $target;
		$mode          = Patronis_IO_Settings::get( 'mode' );
		$max_dim       = (int) Patronis_IO_Settings::get( 'max_dim' );
		$skip_larger   = (bool) Patronis_IO_Settings::get( 'skip_larger' );

		$file = get_attached_file( $id, true );
		if ( ! $file || ! file_exists( $file ) ) {
			return $this->mark( $id, 'error', __( 'Original file is missing on disk.', 'patronis-image-optimizer' ) );
		}
		if ( ! self::safe_path( $file ) ) {
			Patronis_IO_Logger::warning( 'unsafe_path', 'Attachment file is outside the uploads folder; not processed.', array( 'path' => $file ), $id );
			return $this->mark( $id, 'skipped', __( 'The file is outside the uploads folder and is not processed.', 'patronis-image-optimizer' ) );
		}
		// Decompression-bomb guard: refuse huge pixel counts before decoding.
		$dims       = @getimagesize( $file ); // phpcs:ignore
		$max_pixels = (int) apply_filters( 'patronis_io_max_pixels', 60000000 ); // 60 MP.
		if ( $dims && ( (int) $dims[0] * (int) $dims[1] ) > $max_pixels ) {
			/* translators: %s: image size in megapixels. */
			return $this->mark( $id, 'skipped', sprintf( __( 'Image too large to process safely (%s megapixels).', 'patronis-image-optimizer' ), number_format_i18n( $dims[0] * $dims[1] / 1000000, 1 ) ) );
		}

		$meta = is_array( $args['meta'] ) ? $args['meta'] : wp_get_attachment_metadata( $id );
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}

		$dir      = dirname( $file );
		$rel_file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$subdir   = dirname( str_replace( '\\', '/', $rel_file ) );
		$subdir   = ( '.' === $subdir ) ? '' : trim( $subdir, '/' );
		$prefix   = '' === $subdir ? '' : $subdir . '/';

		$this->trace['file'] = $rel_file;

		$full_base = wp_basename( $file );
		$orig_base = ! empty( $meta['original_image'] ) ? wp_basename( $meta['original_image'] ) : null;

		// Collect every physical file of the attachment (full first).
		$bases = array( $full_base );
		if ( $orig_base ) {
			$bases[] = $orig_base;
		}
		if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $s ) {
				if ( ! empty( $s['file'] ) ) {
					$bases[] = wp_basename( $s['file'] );
				}
			}
		}
		$bases = array_values( array_unique( $bases ) );

		// "Keep only the main original": the uploaded file (before "-scaled") is the one kept;
		// every other size is recreated from it by WordPress on restore.
		$main_base = $orig_base ? $orig_base : $full_base;
		$keep_main = ( 'keep' === $mode && Patronis_IO_Settings::get( 'keep_main' ) );

		$done     = array(); // base => [ new, path, before, after, w, h ].
		$created  = array();
		$reserved = array();

		foreach ( $bases as $base ) {
			$src = $dir . '/' . $base;
			if ( ! file_exists( $src ) ) {
				$this->trace['files'][] = array(
					'file'  => $base,
					'error' => 'missing on disk',
				);
				continue;
			}
			$is_main = ( $base === $full_base || $base === $orig_base );

			if ( $compress_only ) {
				$dest = $dir . '/' . pathinfo( $base, PATHINFO_FILENAME ) . '.patronis-io-tmp.' . pathinfo( $base, PATHINFO_EXTENSION );
			} else {
				$dest = $dir . '/' . $this->new_name( $dir, $base, $out_mime, $reserved );
			}

			if ( ! self::safe_path( $src ) || ! self::safe_path( $dest, false ) ) {
				$this->trace['files'][] = array(
					'file'  => $base,
					'error' => 'unsafe path refused',
				);
				if ( $base === $full_base ) {
					$this->cleanup( $created );
					return $this->mark( $id, 'error', __( 'Unsafe file path refused.', 'patronis-image-optimizer' ) );
				}
				continue;
			}

			$tf    = microtime( true );
			$saved = $this->encode( $src, $dest, $out_mime, $is_main ? $max_dim : 0 );
			$ftr   = array(
				'file' => $base,
				'ms'   => (int) round( ( microtime( true ) - $tf ) * 1000 ),
			);
			if ( $this->php_warnings ) {
				$ftr['php_warnings']            = $this->php_warnings;
				$this->trace['php_warnings'][] = array( $base => $this->php_warnings );
			}

			if ( is_wp_error( $saved ) ) {
				$ftr['error']           = $saved->get_error_code() . ': ' . $saved->get_error_message();
				$this->trace['files'][] = $ftr;
				if ( $base === $full_base ) {
					$this->cleanup( $created );
					return $this->mark( $id, 'error', $saved->get_error_message() );
				}
				continue; // A sub-size that fails keeps its old file.
			}

			$dest      = $saved['path'];
			$created[] = $dest;
			clearstatcache( true, $dest );
			$before = (int) filesize( $src );
			$after  = (int) filesize( $dest );

			$ftr['new']             = wp_basename( $dest );
			$ftr['before']          = $before;
			$ftr['after']           = $after;
			$ftr['dims']            = (int) ( $saved['width'] ?? 0 ) . 'x' . (int) ( $saved['height'] ?? 0 );
			$this->trace['files'][] = $ftr;

			if ( $base === $full_base && ( $skip_larger || $compress_only ) && $after >= $before ) {
				$this->cleanup( $created );
				return $this->mark( $id, 'skipped', __( 'The optimized file would be larger than the original.', 'patronis-image-optimizer' ) );
			}
			if ( $compress_only && $after >= $before ) {
				$this->cleanup( array( $dest ) );
				continue;
			}

			$done[ $base ] = array(
				'new'    => wp_basename( $dest ),
				'path'   => $dest,
				'before' => $before,
				'after'  => $after,
				'w'      => (int) ( $saved['width'] ?? 0 ),
				'h'      => (int) ( $saved['height'] ?? 0 ),
			);
		}

		if ( empty( $done[ $full_base ] ) ) {
			$this->cleanup( $created );
			return $this->mark( $id, 'skipped', __( 'Nothing to optimize.', 'patronis-image-optimizer' ) );
		}

		$before_total = array_sum( wp_list_pluck( $done, 'before' ) );
		$after_total  = array_sum( wp_list_pluck( $done, 'after' ) );

		$old_meta = $meta;
		$new_meta = $meta;
		$full     = $done[ $full_base ];

		if ( $max_dim > 0 && $full['w'] && $full['h'] && ( (int) ( $meta['width'] ?? 0 ) !== $full['w'] || (int) ( $meta['height'] ?? 0 ) !== $full['h'] ) ) {
			$new_meta['width']  = $full['w'];
			$new_meta['height'] = $full['h'];
		}
		$new_meta['filesize'] = $full['after'];

		$info = array(
			'version'  => PATRONIS_IO_VERSION,
			'time'     => time(),
			'mode'     => $mode,
			'format'   => $compress_only ? 'original' : $out_mime,
			'mime_old' => $mime,
			'mime_new' => $out_mime,
			'before'   => $before_total,
			'after'    => $after_total,
		);

		/* ---------- Compression only (same format) ---------- */
		if ( $compress_only ) {
			$backups = array();
			if ( 'keep' === $mode ) {
				$bdir = self::backup_root() . ( $subdir ? '/' . $subdir : '' );
				if ( ! wp_mkdir_p( $bdir ) ) {
					$this->cleanup( $created );
					return $this->mark( $id, 'error', __( 'Could not create the backup folder.', 'patronis-image-optimizer' ) );
				}
				$this->protect_backup_root();
				$to_backup = array_keys( $done );
				if ( $keep_main ) {
					// The main original may be unchanged on disk (not compressible): it is still backed up.
					$to_backup = array( $main_base );
				}
				foreach ( $to_backup as $base ) {
					if ( ! file_exists( $dir . '/' . $base ) ) {
						continue;
					}
					$bpath = $bdir . '/' . wp_basename( $base );
					if ( ! self::safe_path( $bpath, false ) ) {
						$this->cleanup( $created );
						return $this->mark( $id, 'error', __( 'Unsafe file path refused.', 'patronis-image-optimizer' ) );
					}
					if ( ! file_exists( $bpath ) && ! self::fs()->copy( $dir . '/' . $base, $bpath, false, self::file_mode() ) ) {
						$this->cleanup( $created );
						return $this->mark( $id, 'error', __( 'Could not back up the original file.', 'patronis-image-optimizer' ) );
					}
					$backups[ $base ] = $bpath;
				}
			}
			foreach ( $done as $base => $d ) {
				$target_path = $dir . '/' . $base;
				if ( ! self::fs()->move( $d['path'], $target_path, true ) ) {
					self::fs()->copy( $d['path'], $target_path, true, self::file_mode() );
					$this->delete_file( $d['path'] );
				}
			}
			if ( ! empty( $new_meta['sizes'] ) ) {
				foreach ( $new_meta['sizes'] as $k => $s ) {
					$b = wp_basename( $s['file'] ?? '' );
					if ( isset( $done[ $b ] ) ) {
						$new_meta['sizes'][ $k ]['filesize'] = $done[ $b ]['after'];
					}
				}
			}
			wp_update_attachment_metadata( $id, $new_meta );

			$info['backups']  = $backups;
			$info['old_meta'] = $old_meta;
			if ( $keep_main ) {
				$info['regen'] = $main_base;
			}
			update_post_meta( $id, '_patronis_io', $info );
			$this->mark( $id, 'done', '', $before_total - $after_total );

			return $this->result( 'done', '', $before_total, $after_total, $new_meta );
		}

		/* ---------- Conversion (WebP / AVIF) ---------- */
		$map = array();
		foreach ( $done as $base => $d ) {
			$map[ $prefix . $base ] = $prefix . $d['new'];
		}

		$new_meta['file'] = $prefix . $full['new'];
		if ( $orig_base && isset( $done[ $orig_base ] ) ) {
			$new_meta['original_image'] = $done[ $orig_base ]['new'];
		}
		if ( ! empty( $new_meta['sizes'] ) ) {
			foreach ( $new_meta['sizes'] as $k => $s ) {
				$b = wp_basename( $s['file'] ?? '' );
				if ( isset( $done[ $b ] ) ) {
					$new_meta['sizes'][ $k ]['file']      = $done[ $b ]['new'];
					$new_meta['sizes'][ $k ]['mime-type'] = $out_mime;
					$new_meta['sizes'][ $k ]['filesize']  = $done[ $b ]['after'];
				}
			}
		}

		$stem     = pathinfo( $orig_base ? $orig_base : $full_base, PATHINFO_FILENAME );
		$stem     = preg_replace( '/-(scaled|rotated)$/', '', $stem );
		$replacer = new Patronis_IO_Replacer( $map, $stem );

		// Attachment record.
		global $wpdb;
		update_attached_file( $id, $dir . '/' . $full['new'] );
		wp_update_attachment_metadata( $id, $new_meta );
		$new_guid = $replacer->replace_text( $post->guid, 1 );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- guid/mime of the attachment have no WordPress API; cache cleaned below.
			$wpdb->posts,
			array(
				'post_mime_type' => $out_mime,
				'guid'           => $new_guid,
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );

		$info['map']          = $map;
		$info['stem']         = $stem;
		update_post_meta( $id, '_patronis_io_key', self::key_for( $prefix . $stem ) );
		$info['old_attached'] = $rel_file;
		$info['guid_old']     = $post->guid;
		if ( 'keep' === $mode ) {
			$info['old_meta'] = $old_meta;
		}
		update_post_meta( $id, '_patronis_io', $info );

		// References everywhere in the database.
		$db      = array();
		$batched = $args['replace_db'] && self::db_batching();
		$later   = array(); // files to delete once the references point to the new files.
		if ( $args['replace_db'] && ! $batched ) {
			$db = $replacer->run();
			Patronis_IO_Compat::mark_dirty();
		}

		// Keep only the main original: the other old sizes go (now, or for new uploads
		// after the waiting period and a final DB check, like replace mode).
		if ( $keep_main ) {
			$info['regen'] = $main_base;
			$others        = array();
			foreach ( array_keys( $done ) as $base ) {
				if ( $base !== $main_base ) {
					$others[] = $prefix . $base;
				}
			}
			if ( $others ) {
				if ( $args['defer_delete'] ) {
					self::add_to_delete_queue( $id, $others, $map, $stem );
					$info['delete_pending'] = true;
				} else {
					foreach ( $others as $rel ) {
						$later[] = $dir . '/' . wp_basename( $rel );
					}
				}
			}
			update_post_meta( $id, '_patronis_io', $info );
		}

		// Replace mode: remove the old files (now, or later after a final DB check).
		if ( 'replace' === $mode ) {
			if ( $args['defer_delete'] ) {
				self::add_to_delete_queue( $id, array_keys( $map ), $map, $stem );
				$info['delete_pending'] = true;
				update_post_meta( $id, '_patronis_io', $info );
			} else {
				foreach ( array_keys( $done ) as $base ) {
					$later[] = $dir . '/' . $base;
				}
			}
		}

		if ( $batched ) {
			// The database pass for this image runs with the rest of the set.
			self::queue_db( $id, $map, $stem, $later );
		} else {
			foreach ( $later as $f ) {
				$this->delete_file( $f );
			}
		}

		$this->mark( $id, 'done', '', $before_total - $after_total );

		do_action( 'patronis_io_optimized', $id, $info, $db );

		return $this->result( 'done', '', $before_total, $after_total, $new_meta, $db );
	}

	/* ------------------------------------------------------------------ */
	/* One database pass per background set                                */
	/* ------------------------------------------------------------------ */

	const DB_PENDING = 'patronis_io_db_pending';

	/** @var array|null Images of the running set waiting for their database pass. */
	private static $db_batch = null;

	private static function db_batching() {
		return is_array( self::$db_batch );
	}

	/**
	 * Start collecting. Work left by a request that died before its pass
	 * (stored in an option) is taken over first.
	 */
	public static function begin_db_batch() {
		$left           = get_option( self::DB_PENDING, array() );
		self::$db_batch = is_array( $left ) ? $left : array();
	}

	/**
	 * Point the database references from the files in $map's keys to its values,
	 * then delete $delete: now, or with the rest of the background set (one pass).
	 */
	private function db_or_batch( $id, array $map, $stem, array $delete ) {
		if ( self::db_batching() ) {
			self::queue_db( $id, $map, $stem, $delete );
			return array();
		}
		$db = ( new Patronis_IO_Replacer( $map, $stem ) )->run();
		Patronis_IO_Compat::mark_dirty();
		foreach ( $delete as $f ) {
			$this->delete_file( $f );
		}
		return $db;
	}

	private static function queue_db( $id, array $map, $stem, array $delete ) {
		self::$db_batch[ (int) $id ] = array(
			'map'    => $map,
			'stem'   => (string) $stem,
			'delete' => array_values( $delete ),
		);
		update_option( self::DB_PENDING, self::$db_batch, false ); // survives a crash of this request.
	}

	/**
	 * Update every reference of all images of the set with one replacer (each
	 * table is scanned once for the whole set instead of once per image), then
	 * delete the files that waited for it.
	 */
	public static function finish_db_batch() {
		$batch          = self::$db_batch;
		self::$db_batch = null;
		if ( ! $batch ) {
			delete_option( self::DB_PENDING );
			return array();
		}
		$t0    = microtime( true );
		$map   = array();
		$stems = array();
		foreach ( $batch as $item ) {
			$map    += (array) $item['map'];
			$stems[] = (string) $item['stem'];
		}
		$db = ( new Patronis_IO_Replacer( $map, array_values( array_unique( $stems ) ) ) )->run();
		Patronis_IO_Compat::mark_dirty();

		$self = self::instance();
		foreach ( $batch as $item ) {
			foreach ( (array) $item['delete'] as $f ) {
				$self->delete_file( $f );
			}
		}
		delete_option( self::DB_PENDING );

		Patronis_IO_Logger::info(
			'db_set',
			sprintf( 'Database updated for %d image(s) in one pass.', count( $batch ) ),
			array(
				'ids'   => array_keys( $batch ),
				'files' => count( $map ),
				'rows'  => $db,
				'ms'    => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
			)
		);
		return $db;
	}

	/* ------------------------------------------------------------------ */
	/* Restore                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Restore, and remember a failure on the image ("Restore failed" in the list,
	 * with the reason) so it can be selected and tried again later.
	 */
	public function restore( $id ) {
		$id = (int) $id;
		$r  = $this->do_restore( $id );
		if ( 'restored' === $r['status'] ) {
			delete_post_meta( $id, '_patronis_io_restore_error' );
		} elseif ( 'done' === get_post_meta( $id, '_patronis_io_status', true ) && __( 'Already being processed.', 'patronis-image-optimizer' ) !== $r['message'] ) {
			$prev = get_post_meta( $id, '_patronis_io_restore_error', true );
			update_post_meta(
				$id,
				'_patronis_io_restore_error',
				array(
					'message'  => (string) $r['message'],
					'time'     => time(),
					'attempts' => ( is_array( $prev ) ? (int) ( $prev['attempts'] ?? 1 ) : 0 ) + 1,
				)
			);
		}
		return $r;
	}

	private function do_restore( $id ) {
		$id   = (int) $id;
		$info = get_post_meta( $id, '_patronis_io', true );

		if ( ! is_array( $info ) || 'keep' !== ( $info['mode'] ?? '' ) ) {
			Patronis_IO_Logger::warning( 'restore_denied', 'Restore not possible: originals were not kept.', array( 'mode' => is_array( $info ) ? ( $info['mode'] ?? '' ) : null ), $id );
			return $this->result( 'error', __( 'This image cannot be restored (originals were not kept).', 'patronis-image-optimizer' ) );
		}
		if ( ! $this->lock( $id ) ) {
			Patronis_IO_Logger::warning( 'locked', 'Restore skipped: image is locked by another process.', array(), $id );
			return $this->result( 'error', __( 'Already being processed.', 'patronis-image-optimizer' ) );
		}
		$t0 = microtime( true );
		Patronis_IO_Logger::begin_operation( 'restore', array( 'id' => $id ) );
		$db = array();

		$base_dir = wp_get_upload_dir()['basedir'];
		$file     = get_attached_file( $id, true );
		$dir      = dirname( $file );

		$regen = ! empty( $info['regen'] ) ? wp_basename( (string) $info['regen'] ) : '';
		if ( $regen ) {
			self::remove_from_delete_queue( $id, false );
		}

		if ( 'original' === $info['format'] ) {
			if ( $regen ) {
				$bpath  = (string) ( $info['backups'][ $regen ] ?? '' );
				$src_ok = $bpath ? self::safe_path( $bpath ) : false;
				$dst_ok = self::safe_path( $dir . '/' . $regen, false );
				if ( ! $src_ok || ! $dst_ok ) {
					Patronis_IO_Logger::end_operation();
					Patronis_IO_Logger::error( 'restore_failed', 'Backup of the main original missing, restore aborted.', array( 'backup' => $bpath ), $id );
					$this->unlock( $id );
					return $this->result( 'error', __( 'The original files are missing; restore is not possible.', 'patronis-image-optimizer' ) );
				}
				self::fs()->copy( $src_ok, $dst_ok, true, self::file_mode() );
				$sizes = $this->regenerate( $id, $dst_ok, (array) ( $info['old_meta'] ?? array() ) );
				if ( is_wp_error( $sizes ) ) {
					Patronis_IO_Logger::end_operation();
					Patronis_IO_Logger::error( 'restore_failed', 'Sizes could not be recreated from the main original.', array( 'error' => $sizes->get_error_message() ), $id );
					$this->unlock( $id );
					return $this->result( 'error', $sizes->get_error_message() );
				}
				$this->delete_file( $src_ok );
			} else {
				foreach ( (array) ( $info['backups'] ?? array() ) as $base => $bpath ) {
					$src_ok = self::safe_path( $bpath );
					$dst_ok = self::safe_path( $dir . '/' . wp_basename( $base ), false );
					if ( $src_ok && $dst_ok ) {
						self::fs()->copy( $src_ok, $dst_ok, true, self::file_mode() );
						$this->delete_file( $src_ok );
					}
				}
				if ( ! empty( $info['old_meta'] ) ) {
					wp_update_attachment_metadata( $id, $info['old_meta'] );
				}
			}
		} elseif ( $regen ) {
			$db = $this->restore_from_main( $id, $info, $regen );
			if ( is_wp_error( $db ) ) {
				Patronis_IO_Logger::end_operation();
				Patronis_IO_Logger::error( 'restore_failed', $db->get_error_message(), array( 'main' => $regen ), $id );
				$this->unlock( $id );
				return $this->result( 'error', $db->get_error_message() );
			}
		} else {
			foreach ( array_keys( (array) $info['map'] ) as $old_rel ) {
				if ( ! file_exists( $base_dir . '/' . $old_rel ) ) {
					Patronis_IO_Logger::end_operation();
					Patronis_IO_Logger::error( 'restore_failed', 'Original file missing, restore aborted.', array( 'missing' => $old_rel, 'map' => $info['map'] ), $id );
					$this->unlock( $id );
					return $this->result( 'error', __( 'The original files are missing; restore is not possible.', 'patronis-image-optimizer' ) );
				}
			}

			global $wpdb;
			if ( ! self::safe_path( $base_dir . '/' . $info['old_attached'] ) ) {
				Patronis_IO_Logger::end_operation();
				$this->unlock( $id );
				Patronis_IO_Logger::error( 'unsafe_path', 'Restore refused: stored original path is not a valid image inside uploads.', array( 'path' => (string) $info['old_attached'] ), $id );
				return $this->result( 'error', __( 'The original files are missing; restore is not possible.', 'patronis-image-optimizer' ) );
			}
			update_attached_file( $id, $base_dir . '/' . $info['old_attached'] );
			wp_update_attachment_metadata( $id, $info['old_meta'] );
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- guid/mime of the attachment have no WordPress API; cache cleaned below.
				$wpdb->posts,
				array(
					'post_mime_type' => $info['mime_old'],
					'guid'           => $info['guid_old'],
				),
				array( 'ID' => $id )
			);
			clean_post_cache( $id );

			$new_stem = preg_replace( '/-(scaled|rotated)$/', '', pathinfo( reset( $info['map'] ), PATHINFO_FILENAME ) );
			$converted = array();
			foreach ( $info['map'] as $new_rel ) {
				$converted[] = $base_dir . '/' . $new_rel;
			}
			$db = $this->db_or_batch( $id, array_flip( $info['map'] ), $new_stem, $converted );
		}

		foreach ( array( '_patronis_io', '_patronis_io_saved', '_patronis_io_error', '_patronis_io_key', '_patronis_io_run', '_patronis_io_restore_error' ) as $k ) {
			delete_post_meta( $id, $k );
		}
		// "restored": counted as pending again and converted by the next bulk optimization
		// (or "Optimize now"); only the automatic hourly run leaves it alone.
		update_post_meta( $id, '_patronis_io_status', 'restored' );
		Patronis_IO_Logger::end_operation();
		$this->unlock( $id );
		Patronis_IO_Logger::info(
			'restore_done',
			'Original restored.',
			array(
				'format'      => $info['format'],
				'map'         => $info['map'] ?? null,
				'backups'     => $info['backups'] ?? null,
				'db'          => $db,
				'duration_ms' => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
			),
			$id
		);
		do_action( 'patronis_io_restored', $id, $info );

		return $this->result( 'restored', __( 'Original restored.', 'patronis-image-optimizer' ) );
	}

	/**
	 * Recreate every size (and "-scaled") of an attachment from its main file,
	 * exactly as WordPress does after an upload.
	 *
	 * @return array|WP_Error New attachment metadata.
	 */
	private function regenerate( $id, $main_path, array $old_meta = array() ) {
		if ( ! function_exists( 'wp_create_image_subsizes' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		// Old sizes still on disk (compressed copies, or waiting to be deleted) are removed
		// first, so the recreated files get exactly their old names.
		$dir   = dirname( $main_path );
		$stale = array();
		if ( ! empty( $old_meta['file'] ) ) {
			$stale[] = wp_basename( $old_meta['file'] );
		}
		foreach ( (array) ( $old_meta['sizes'] ?? array() ) as $sz ) {
			if ( ! empty( $sz['file'] ) ) {
				$stale[] = wp_basename( $sz['file'] );
			}
		}
		foreach ( array_unique( $stale ) as $b ) {
			if ( $dir . '/' . $b !== $main_path ) {
				$this->delete_file( $dir . '/' . $b );
			}
		}
		update_attached_file( $id, $main_path );
		$meta = wp_create_image_subsizes( $main_path, $id );
		if ( empty( $meta ) || ! is_array( $meta ) ) {
			return new WP_Error( 'patronis_io_regen', __( 'The image sizes could not be recreated from the original.', 'patronis-image-optimizer' ) );
		}
		return $meta;
	}

	/**
	 * Restore of a conversion when only the main original was kept: bring back the
	 * attachment record, recreate the sizes, point every reference back to the
	 * recreated files and remove the converted files.
	 *
	 * @return array|WP_Error Database replacement statistics.
	 */
	private function restore_from_main( $id, array $info, $main ) {
		global $wpdb;
		$base_dir = wp_get_upload_dir()['basedir'];
		$sub      = dirname( (string) $info['old_attached'] );
		$prefix   = ( '.' === $sub || '' === $sub ) ? '' : trim( $sub, '/' ) . '/';
		$main_ok  = self::safe_path( $base_dir . '/' . $prefix . $main );
		if ( ! $main_ok ) {
			return new WP_Error( 'patronis_io_missing', __( 'The original files are missing; restore is not possible.', 'patronis-image-optimizer' ) );
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- guid/mime of the attachment have no WordPress API; cache cleaned below.
			$wpdb->posts,
			array(
				'post_mime_type' => $info['mime_old'],
				'guid'           => $info['guid_old'],
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );

		$meta = $this->regenerate( $id, $main_ok, (array) ( $info['old_meta'] ?? array() ) );
		if ( is_wp_error( $meta ) ) {
			return $meta;
		}

		// Where does each converted file point back to? The recreated file with the old
		// name when it exists; otherwise the same size name in the new metadata;
		// otherwise the main image.
		$old_meta  = (array) ( $info['old_meta'] ?? array() );
		$size_of   = array();
		foreach ( (array) ( $old_meta['sizes'] ?? array() ) as $k => $sz ) {
			if ( ! empty( $sz['file'] ) ) {
				$size_of[ wp_basename( $sz['file'] ) ] = $k;
			}
		}
		$now_full = $prefix . wp_basename( (string) ( $meta['file'] ?? $main ) );
		$reverse  = array();
		foreach ( (array) $info['map'] as $old_rel => $new_rel ) {
			$target = $old_rel;
			if ( ! file_exists( $base_dir . '/' . $old_rel ) ) {
				$k      = $size_of[ wp_basename( $old_rel ) ] ?? null;
				$target = ( null !== $k && ! empty( $meta['sizes'][ $k ]['file'] ) ) ? $prefix . $meta['sizes'][ $k ]['file'] : $now_full;
			}
			$reverse[ $new_rel ] = $target;
		}

		$new_stem  = preg_replace( '/-(scaled|rotated)$/', '', pathinfo( reset( $info['map'] ), PATHINFO_FILENAME ) );
		$converted = array();
		foreach ( $info['map'] as $new_rel ) {
			$converted[] = $base_dir . '/' . $new_rel;
		}
		return $this->db_or_batch( $id, $reverse, $new_stem, $converted );
	}

	/* ------------------------------------------------------------------ */
	/* Encoding                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array|WP_Error Saved info from WP_Image_Editor::save().
	 */
	private function encode( $src, $dest, $mime, $max_dim ) {
		$this->php_warnings = array();
		set_error_handler( // phpcs:ignore
			function ( $errno, $errstr, $errfile, $errline ) {
				if ( count( $this->php_warnings ) < 10 ) {
					$this->php_warnings[] = $errstr . ' (' . wp_basename( $errfile ) . ':' . $errline . ')';
				}
				return false; // Let WordPress/PHP handle it as usual.
			},
			E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE
		);
		try {
			return $this->encode_inner( $src, $dest, $mime, $max_dim );
		} finally {
			restore_error_handler();
		}
	}

	/** Swap WordPress' GD editor for the one with the faster AVIF setting. */
	public static function editors( $editors ) {
		// WordPress loads its editor classes before it applies the wp_image_editors filter.
		if ( ! class_exists( 'WP_Image_Editor_GD', false ) ) {
			return $editors;
		}
		if ( ! class_exists( 'Patronis_IO_Editor_GD', false ) ) {
			require_once PATRONIS_IO_DIR . 'includes/class-patronis-io-editor-gd.php';
		}
		return array_map(
			function ( $e ) {
				return 'WP_Image_Editor_GD' === $e ? 'Patronis_IO_Editor_GD' : $e;
			},
			(array) $editors
		);
	}

	private function encode_inner( $src, $dest, $mime, $max_dim ) {
		add_filter( 'wp_image_editors', array( __CLASS__, 'editors' ), 99 );
		$editor = wp_get_image_editor( $src );
		remove_filter( 'wp_image_editors', array( __CLASS__, 'editors' ), 99 );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}

		$src_type = wp_check_filetype( $src );
		if ( 'image/jpeg' === $src_type['type'] && method_exists( $editor, 'maybe_exif_rotate' ) ) {
			$editor->maybe_exif_rotate();
		}

		if ( $max_dim > 0 ) {
			$size = $editor->get_size();
			if ( ! empty( $size['width'] ) && max( (int) $size['width'], (int) $size['height'] ) > $max_dim ) {
				$r = $editor->resize( $max_dim, $max_dim, false );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			}
		}

		$this->strip_metadata( $editor );

		$this->writing_mime = $mime;
		add_filter( 'wp_editor_set_quality', array( $this, 'filter_quality' ), 999, 2 );
		$editor->set_quality( Patronis_IO_Settings::quality_for( $mime ) );

		$saved = $editor->save( $dest, $mime );

		remove_filter( 'wp_editor_set_quality', array( $this, 'filter_quality' ), 999 );
		$this->writing_mime = null;

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
			return new WP_Error( 'patronis_io_save', __( 'The image could not be saved.', 'patronis-image-optimizer' ) );
		}
		return $saved;
	}

	/**
	 * Strip EXIF/XMP (keeps the ICC colour profile) when Imagick is used.
	 */
	private function strip_metadata( $editor ) {
		if ( ! ( $editor instanceof WP_Image_Editor_Imagick ) || ! class_exists( 'Imagick' ) ) {
			return;
		}
		try {
			$prop = new ReflectionProperty( $editor, 'image' );
			$prop->setAccessible( true );
			$im = $prop->getValue( $editor );
			if ( $im instanceof Imagick ) {
				$icc = null;
				try {
					$icc = $im->getImageProfile( 'icc' );
				} catch ( \Exception $e ) { // phpcs:ignore
				}
				$im->stripImage();
				if ( $icc ) {
					$im->profileImage( 'icc', $icc );
				}
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
		}
	}

	/**
	 * New, collision-free file name with the new extension.
	 * img.jpg → img.webp ; if img.webp already exists → img-jpg.webp ; then unique.
	 */
	private function new_name( $dir, $base, $mime, &$reserved ) {
		$ext     = 'image/avif' === $mime ? 'avif' : 'webp';
		$name    = pathinfo( $base, PATHINFO_FILENAME );
		$old_ext = strtolower( pathinfo( $base, PATHINFO_EXTENSION ) );
		$cand    = $name . '.' . $ext;

		if ( file_exists( $dir . '/' . $cand ) || in_array( $cand, $reserved, true ) ) {
			$cand = $name . '-' . $old_ext . '.' . $ext;
			if ( file_exists( $dir . '/' . $cand ) || in_array( $cand, $reserved, true ) ) {
				$cand = wp_unique_filename( $dir, $cand );
			}
		}
		$reserved[] = $cand;
		return $cand;
	}

	/* ------------------------------------------------------------------ */
	/* Path safety                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Every file the plugin creates, copies or deletes must be an image file
	 * inside the uploads folder. Anything else (path traversal "../", absolute
	 * paths elsewhere, symlinks out of uploads, PHP files...) is refused.
	 *
	 * @param string $path      Absolute path.
	 * @param bool   $must_exist The file itself must exist (otherwise its folder).
	 */
	public static function safe_path( $path, $must_exist = true ) {
		static $cache = array();
		$dir = wp_get_upload_dir()['basedir'];
		if ( ! array_key_exists( $dir, $cache ) ) {
			$b             = realpath( $dir );
			$cache[ $dir ] = $b ? rtrim( str_replace( '\\', '/', $b ), '/' ) . '/' : false;
		}
		$base = $cache[ $dir ];
		if ( ! $base || ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) ) {
			return false;
		}
		if ( ! preg_match( '/\.(jpe?g|png|webp|avif)$/i', $path ) ) {
			return false;
		}
		$real = $must_exist ? realpath( $path ) : realpath( dirname( $path ) );
		if ( ! $real ) {
			return false;
		}
		$real = str_replace( '\\', '/', $real );
		if ( ! $must_exist ) {
			$real = rtrim( $real, '/' ) . '/' . wp_basename( $path );
		}
		return ( 0 === strpos( $real . ( is_dir( $real ) ? '/' : '' ), $base ) ) ? $real : false;
	}

	/* ------------------------------------------------------------------ */
	/* Animation detection                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Animated WebP / animated PNG (APNG) cannot be converted without losing the
	 * animation (GD/WordPress keep only one frame), so they are skipped like GIF.
	 * Only the file header is read.
	 */
	public static function is_animated( $file ) {
		if ( ! $file || ! is_readable( $file ) ) {
			return false;
		}
		$fh = @fopen( $file, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return false;
		}
		$head     = (string) fread( $fh, 32 ); // phpcs:ignore
		$animated = false;

		if ( 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			// Extended WebP: "VP8X" chunk, flags byte, animation bit = 0x02.
			if ( 'VP8X' === substr( $head, 12, 4 ) && strlen( $head ) > 20 ) {
				$animated = (bool) ( ord( $head[20] ) & 0x02 );
			}
		} elseif ( "\x89PNG\r\n\x1a\n" === substr( $head, 0, 8 ) ) {
			// APNG: an "acTL" chunk appears before the first "IDAT".
			fseek( $fh, 8 );
			for ( $i = 0; $i < 64; $i++ ) {
				$hdr = fread( $fh, 8 ); // phpcs:ignore
				if ( strlen( $hdr ) < 8 ) {
					break;
				}
				$len  = unpack( 'N', substr( $hdr, 0, 4 ) )[1];
				$type = substr( $hdr, 4, 4 );
				if ( 'acTL' === $type ) {
					$animated = true;
					break;
				}
				if ( 'IDAT' === $type || 'IEND' === $type ) {
					break;
				}
				if ( 0 !== fseek( $fh, $len + 4, SEEK_CUR ) ) {
					break;
				}
			}
		}
		fclose( $fh ); // phpcs:ignore
		return $animated;
	}

	/* ------------------------------------------------------------------ */
	/* Lookup key & deferred deletion                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Normalised lookup key of any file of an attachment:
	 * "2024/01/photo-300x200.jpg", "2024/01/photo-scaled.jpg", "2024/01/photo" → "2024/01/photo".
	 */
	public static function key_for( $rel ) {
		$rel  = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
		$dir  = dirname( $rel );
		$dir  = ( '.' === $dir ) ? '' : $dir . '/';
		$name = wp_basename( $rel );
		$name = preg_replace( '/\.(jpe?g|png|webp|avif|gif)$/i', '', $name );
		$name = preg_replace( '/-\d+x\d+$/', '', $name );
		$name = preg_replace( '/-e\d{10,}$/', '', $name );
		$name = preg_replace( '/-(scaled|rotated)$/', '', $name );
		return strtolower( $dir . $name );
	}

	public static function delete_delay() {
		return (int) apply_filters( 'patronis_io_delete_delay', DAY_IN_SECONDS );
	}

	private static function add_to_delete_queue( $id, array $old_rels, array $map, $stem ) {
		$q        = get_option( self::DELETE_QUEUE, array() );
		$q        = is_array( $q ) ? $q : array();
		$q[ $id ] = array(
			'time'  => time(),
			'files' => $old_rels,
			'map'   => $map,
			'stem'  => $stem,
		);
		update_option( self::DELETE_QUEUE, $q, false );
	}

	public static function remove_from_delete_queue( $id, $delete_files = false ) {
		$q = get_option( self::DELETE_QUEUE, array() );
		if ( ! is_array( $q ) || ! isset( $q[ $id ] ) ) {
			return;
		}
		if ( $delete_files ) {
			$base = wp_get_upload_dir()['basedir'];
			foreach ( (array) $q[ $id ]['files'] as $rel ) {
				self::safe_delete( $base . '/' . $rel );
			}
		}
		unset( $q[ $id ] );
		update_option( self::DELETE_QUEUE, $q, false );
	}

	public static function delete_queue_count() {
		$q = get_option( self::DELETE_QUEUE, array() );
		return is_array( $q ) ? count( $q ) : 0;
	}

	/**
	 * Delete originals whose waiting time has passed – after one last
	 * database pass, so nothing saved meanwhile can point to a deleted file.
	 *
	 * @param bool $all Ignore the waiting time.
	 */
	public static function process_delete_queue( $all = false ) {
		$q = get_option( self::DELETE_QUEUE, array() );
		if ( ! is_array( $q ) || ! $q ) {
			return 0;
		}
		$base    = wp_get_upload_dir()['basedir'];
		$delay   = self::delete_delay();
		$deleted = 0;
		$t0      = microtime( true );

		foreach ( $q as $id => $job ) {
			if ( ! $all && ( time() - (int) $job['time'] ) < $delay ) {
				continue;
			}
			if ( microtime( true ) - $t0 > 20 ) {
				break; // continue on the next run.
			}
			$current = (string) get_post_meta( $id, '_wp_attached_file', true );
			$db      = ( new Patronis_IO_Replacer( (array) $job['map'], (string) $job['stem'] ) )->run();
			Patronis_IO_Compat::mark_dirty();
			$files = array();
			foreach ( (array) $job['files'] as $rel ) {
				if ( $rel === $current ) {
					continue; // never delete the file in use.
				}
				if ( self::safe_delete( $base . '/' . $rel ) ) {
					$files[] = $rel;
				}
			}
			unset( $q[ $id ] );
			update_option( self::DELETE_QUEUE, $q, false );
			$info = get_post_meta( $id, '_patronis_io', true );
			if ( is_array( $info ) ) {
				unset( $info['delete_pending'] );
				update_post_meta( $id, '_patronis_io', $info );
			}
			Patronis_IO_Logger::info( 'originals_deleted', 'Originals deleted after the waiting period and a final database check.', array( 'files' => $files, 'db' => $db ), (int) $id );
			$deleted++;
		}
		return $deleted;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * WordPress filesystem API (direct method: the files are local uploads that
	 * this PHP process created or WordPress itself wrote).
	 *
	 * @return WP_Filesystem_Direct
	 */
	public static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			global $wp_filesystem;
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( 'direct' === get_filesystem_method() && WP_Filesystem() && $wp_filesystem instanceof WP_Filesystem_Direct ) {
				$fs = $wp_filesystem;
			} else {
				// The files are local uploads written by this PHP process (as WordPress itself does with uploads).
				if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
					require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
					require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
				}
				$fs = new WP_Filesystem_Direct( null );
			}
		}
		return $fs;
	}

	/** File permissions as WordPress sets them (FS_CHMOD_FILE when defined, otherwise unchanged). */
	private static function file_mode() {
		return defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : false;
	}

	/**
	 * Folder for the originals of "compress only" runs in keep mode:
	 * wp-content/uploads/patronis-io-backup/ (sites that used a version before 2.0.0
	 * keep their existing wp-content/uploads/wpatio-backup/ folder).
	 */
	public static function backup_root() {
		$base   = wp_get_upload_dir()['basedir'];
		$legacy = $base . '/wpatio-backup';
		return is_dir( $legacy ) ? $legacy : $base . '/patronis-io-backup';
	}

	/** No directory listing and no direct web access to the kept originals. */
	private function protect_backup_root() {
		$root = self::backup_root();
		$mode = self::file_mode() ? self::file_mode() : 0644; // put_contents() needs an explicit mode when FS_CHMOD_FILE is not defined.
		if ( ! file_exists( $root . '/index.php' ) ) {
			self::fs()->put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n", $mode );
		}
		if ( ! file_exists( $root . '/.htaccess' ) ) {
			self::fs()->put_contents( $root . '/.htaccess', "# Patronis Image Optimizer: originals are not served to visitors.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n", $mode );
		}
	}

	private function cleanup( array $paths ) {
		foreach ( $paths as $p ) {
			$this->delete_file( $p );
		}
	}

	private function delete_file( $path ) {
		self::safe_delete( $path );
	}

	public static function safe_delete( $path ) {
		$safe = ( $path && file_exists( $path ) ) ? self::safe_path( $path ) : false;
		if ( $safe ) {
			wp_delete_file( $safe );
			return true;
		}
		if ( $path && file_exists( $path ) ) {
			Patronis_IO_Logger::warning( 'unsafe_path', 'Refused to delete a file outside the uploads folder or with a non-image extension.', array( 'path' => (string) $path ) );
		}
		return false;
	}

	private function lock( $id ) {
		$key = 'patronis_io_lock_' . $id;
		if ( add_option( $key, time(), '', 'no' ) ) {
			return true;
		}
		$t = (int) get_option( $key );
		if ( $t && ( time() - $t ) > 600 ) {
			delete_option( $key );
			return (bool) add_option( $key, time(), '', 'no' );
		}
		return false;
	}

	private function unlock( $id ) {
		delete_option( 'patronis_io_lock_' . $id );
	}

	private function mark( $id, $status, $message = '', $saved = 0 ) {
		update_post_meta( $id, '_patronis_io_status', $status );
		if ( 'done' === $status ) {
			update_post_meta( $id, '_patronis_io_saved', max( 0, (int) $saved ) );
			delete_post_meta( $id, '_patronis_io_error' );
		} elseif ( $message ) {
			update_post_meta( $id, '_patronis_io_error', $message );
		}
		return $this->result( $status, $message );
	}

	private function result( $status, $message = '', $before = 0, $after = 0, $meta = null, $db = array() ) {
		return array(
			'status'  => $status,
			'message' => $message,
			'before'  => (int) $before,
			'after'   => (int) $after,
			'meta'    => $meta,
			'db'      => $db,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Conversion runs (for "Undo all of this run")                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Run id of a conversion: "bulk-<start time>" for a background run, otherwise
	 * "<trigger>-<Ymd>" (new uploads, single images, WP-CLI) grouped per day.
	 */
	public static function run_for( array $args ) {
		$run = isset( $args['run'] ) ? (string) $args['run'] : '';
		if ( preg_match( '/^[a-z_]{1,20}-\d{8,10}$/', $run ) ) {
			return $run;
		}
		$trigger = preg_replace( '/[^a-z_]/', '', (string) ( $args['trigger'] ?? 'manual' ) );
		$type    = 0 === strpos( $trigger, 'upload' ) ? 'uploads' : ( 'cli' === $trigger ? 'cli' : 'single' );
		return $type . '-' . wp_date( 'Ymd' );
	}

	/** Human label of a run id. */
	public static function run_label( $run ) {
		list( $type, $stamp ) = array_pad( explode( '-', (string) $run, 2 ), 2, '' );
		if ( 'bulk' === $type ) {
			$when = wp_date( 'd/m/Y H:i', (int) $stamp );
			/* translators: %s: date and time the run started. */
			return sprintf( __( 'Bulk optimization of %s', 'patronis-image-optimizer' ), $when );
		}
		$ts  = strtotime( substr( $stamp, 0, 4 ) . '-' . substr( $stamp, 4, 2 ) . '-' . substr( $stamp, 6, 2 ) . ' 12:00:00' );
		$day = $ts ? date_i18n( 'd/m/Y', $ts ) : $stamp;
		switch ( $type ) {
			case 'uploads':
				/* translators: %s: date. */
				return sprintf( __( 'New uploads of %s', 'patronis-image-optimizer' ), $day );
			case 'cli':
				/* translators: %s: date. */
				return sprintf( __( 'WP-CLI conversions of %s', 'patronis-image-optimizer' ), $day );
			case 'legacy':
				/* translators: %s: date. */
				return sprintf( __( 'Conversions of %s', 'patronis-image-optimizer' ), $day );
			default:
				/* translators: %s: date. */
				return sprintf( __( 'Single conversions of %s', 'patronis-image-optimizer' ), $day );
		}
	}

	/**
	 * Runs that still have restorable images, newest first.
	 *
	 * @return array[] [ id, label, count ]
	 */
	public static function runs() {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own post meta; live counts.
		$rows = $wpdb->get_results(
			"SELECT r.meta_value AS run, COUNT(*) AS c FROM {$wpdb->postmeta} r
			 JOIN {$wpdb->postmeta} st ON ( st.post_id = r.post_id AND st.meta_key = '_patronis_io_status' AND st.meta_value = 'done' )
			 WHERE r.meta_key = '_patronis_io_run' AND r.meta_value <> '-'
			 GROUP BY r.meta_value"
		);
		// phpcs:enable
		$out = array();
		foreach ( (array) $rows as $row ) {
			list( $type, $stamp ) = array_pad( explode( '-', (string) $row->run, 2 ), 2, '' );
			$sort  = 'bulk' === $type ? (int) $stamp : (int) strtotime( substr( $stamp, 0, 8 ) . ' 23:59:59' );
			$out[] = array(
				'id'    => (string) $row->run,
				'label' => self::run_label( $row->run ),
				'count' => (int) $row->c,
				'sort'  => $sort,
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['sort'] <=> $a['sort'];
			}
		);
		return $out;
	}

	/** View of the images whose last restore failed (selectable like a run). */
	const FAILED_VIEW = '_failed';

	public static function restore_error_text( $id ) {
		$e = get_post_meta( $id, '_patronis_io_restore_error', true );
		if ( ! is_array( $e ) ) {
			return '';
		}
		return trim( (string) ( $e['message'] ?? '' ) . ( ! empty( $e['time'] ) ? ' (' . wp_date( 'd/m/Y H:i', (int) $e['time'] ) . ')' : '' ) );
	}

	public static function run_count( $run ) {
		global $wpdb;
		if ( self::FAILED_VIEW === $run ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- live count.
			$n = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} r
				 JOIN {$wpdb->postmeta} st ON ( st.post_id = r.post_id AND st.meta_key = '_patronis_io_status' AND st.meta_value = 'done' )
				 WHERE r.meta_key = '_patronis_io_restore_error'"
			);
			// phpcs:enable
			return $n;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- live count.
		$n = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} r
				 JOIN {$wpdb->postmeta} st ON ( st.post_id = r.post_id AND st.meta_key = '_patronis_io_status' AND st.meta_value = 'done' )
				 WHERE r.meta_key = '_patronis_io_run' AND r.meta_value = %s",
				(string) $run
			)
		);
		// phpcs:enable
		return $n;
	}

	/**
	 * Next restorable images of a run, below a cursor (the queue of a background
	 * "Undo all of this run" is filled from here, 1000 at a time).
	 *
	 * @return int[]
	 */
	public static function run_ids( $run, $below_id, $limit = 1000 ) {
		global $wpdb;
		if ( self::FAILED_VIEW === $run ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- changes during the restore; not cached on purpose.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT r.post_id FROM {$wpdb->postmeta} r
					 JOIN {$wpdb->postmeta} st ON ( st.post_id = r.post_id AND st.meta_key = '_patronis_io_status' AND st.meta_value = 'done' )
					 WHERE r.meta_key = '_patronis_io_restore_error' AND r.post_id < %d
					 ORDER BY r.post_id DESC LIMIT %d",
					(int) $below_id,
					(int) $limit
				)
			);
			// phpcs:enable
			return array_map( 'intval', (array) $ids );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- changes during the restore; not cached on purpose.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT r.post_id FROM {$wpdb->postmeta} r
				 JOIN {$wpdb->postmeta} st ON ( st.post_id = r.post_id AND st.meta_key = '_patronis_io_status' AND st.meta_value = 'done' )
				 WHERE r.meta_key = '_patronis_io_run' AND r.meta_value = %s AND r.post_id < %d
				 ORDER BY r.post_id DESC LIMIT %d",
				(string) $run,
				(int) $below_id,
				(int) $limit
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Images converted before runs were recorded get a run per day of conversion
	 * ("legacy-Ymd"), a few hundred per admin page load until all are done.
	 */
	public static function backfill_runs() {
		if ( get_option( 'patronis_io_runs_done' ) ) {
			return;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-time migration in small steps.
		$ids = $wpdb->get_col(
			"SELECT m.post_id FROM {$wpdb->postmeta} m
			 LEFT JOIN {$wpdb->postmeta} r ON ( r.post_id = m.post_id AND r.meta_key = '_patronis_io_run' )
			 WHERE m.meta_key = '_patronis_io' AND r.meta_id IS NULL LIMIT 300"
		);
		// phpcs:enable
		foreach ( (array) $ids as $id ) {
			$info = get_post_meta( (int) $id, '_patronis_io', true );
			$keep = is_array( $info ) && 'keep' === ( $info['mode'] ?? '' );
			$time = is_array( $info ) && ! empty( $info['time'] ) ? (int) $info['time'] : time();
			update_post_meta( (int) $id, '_patronis_io_run', $keep ? 'legacy-' . wp_date( 'Ymd', $time ) : '-' );
		}
		if ( count( (array) $ids ) < 300 ) {
			update_option( 'patronis_io_runs_done', 1, false );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Queries / stats                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * @param int $limit 0 = all pending images.
	 */
	/**
	 * Images waiting for optimization: never processed, or restored (Undo) and
	 * therefore available again. $include_restored = false: only never-processed
	 * images (the automatic hourly run does not re-convert what an admin undid).
	 */
	public static function pending_ids( $limit = 10, $include_restored = true ) {
		global $wpdb;
		$mimes = Patronis_IO_Settings::source_mimes();
		if ( empty( $mimes ) ) {
			return array();
		}
		// Fixed SQL with exactly three MIME placeholders (jpeg, png, webp at most); unused slots repeat a type.
		$m     = array_values( array_pad( array_slice( $mimes, 0, 3 ), 3, $mimes[0] ) );
		$limit = $limit > 0 ? (int) $limit : PHP_INT_MAX;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- pending list changes during a run; not cached on purpose.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm ON ( pm.post_id = p.ID AND pm.meta_key = '_patronis_io_status' )
				 WHERE p.post_type = 'attachment' AND p.post_mime_type IN (%s, %s, %s)
				 AND ( pm.meta_id IS NULL OR pm.meta_value = %s )
				 ORDER BY p.ID DESC LIMIT %d",
				$m[0],
				$m[1],
				$m[2],
				$include_restored ? 'restored' : '-none-',
				$limit
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $ids );
	}

	public static function stats() {
		global $wpdb;
		$mimes = Patronis_IO_Settings::source_mimes();
		// Every JPEG / PNG / WebP not optimized yet (or restored), per type, whatever is selected in Settings.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- live counters; not cached on purpose.
		$rows = $wpdb->get_results(
			"SELECT p.post_mime_type AS mime, COUNT(*) AS c, SUM( CASE WHEN pm.meta_value = 'restored' THEN 1 ELSE 0 END ) AS r
			 FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm ON ( pm.post_id = p.ID AND pm.meta_key = '_patronis_io_status' )
			 WHERE p.post_type = 'attachment' AND p.post_mime_type IN ('image/jpeg','image/png','image/webp')
			 AND ( pm.meta_id IS NULL OR pm.meta_value = 'restored' )
			 GROUP BY p.post_mime_type"
		);
		// phpcs:enable
		$by_type  = array();
		$pending  = 0;
		$restored = 0;
		foreach ( array( 'image/jpeg', 'image/png', 'image/webp' ) as $mt ) {
			$by_type[ $mt ] = array(
				'count'    => 0,
				'restored' => 0,
				'selected' => in_array( $mt, (array) $mimes, true ),
			);
		}
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $by_type[ $row->mime ] ) ) {
				continue;
			}
			$by_type[ $row->mime ]['count']    = (int) $row->c;
			$by_type[ $row->mime ]['restored'] = (int) $row->r;
			if ( $by_type[ $row->mime ]['selected'] ) {
				$pending  += (int) $row->c;
				$restored += (int) $row->r;
			}
		}
		$counts = $wpdb->get_results( "SELECT meta_value AS s, COUNT(*) AS c FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_status' GROUP BY meta_value", OBJECT_K ); // phpcs:ignore
		$saved  = (int) $wpdb->get_var( "SELECT SUM(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_saved'" ); // phpcs:ignore

		return array(
			'pending'          => $pending,
			'pending_restored' => $restored,
			'pending_new'      => $pending - $restored,
			'by_type'          => $by_type,
			'done'    => isset( $counts['done'] ) ? (int) $counts['done']->c : 0,
			'skipped' => isset( $counts['skipped'] ) ? (int) $counts['skipped']->c : 0,
			'error'   => isset( $counts['error'] ) ? (int) $counts['error']->c : 0,
			'restored'=> isset( $counts['restored'] ) ? (int) $counts['restored']->c : 0,
			'saved'   => $saved,
			// Builder / page caches still to clear (a run stopped before its end-of-run clearing).
			'cache_pending' => (bool) get_option( 'patronis_io_cache_pending', false ),
		);
	}

	/**
	 * Completed conversions, newest first.
	 *
	 * @return array [ 'rows' => [...], 'total' => int ]
	 */
	public static function done_list( $page = 1, $per_page = 20, $search = '', $run = '' ) {
		global $wpdb;
		$page   = max( 1, (int) $page );
		$per_page = max( 1, min( 100, (int) $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom list of the plugin's own post meta; not cached on purpose (changes during a run).
		if ( self::FAILED_VIEW === $run ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} r
					 JOIN {$wpdb->postmeta} m ON ( m.post_id = r.post_id AND m.meta_key = '_patronis_io_status' AND m.meta_value = 'done' )
					 JOIN {$wpdb->posts} p ON p.ID = r.post_id
					 WHERE r.meta_key = '_patronis_io_restore_error' AND p.post_title LIKE %s",
					$like
				)
			);
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT r.post_id FROM {$wpdb->postmeta} r
					 JOIN {$wpdb->postmeta} m ON ( m.post_id = r.post_id AND m.meta_key = '_patronis_io_status' AND m.meta_value = 'done' )
					 JOIN {$wpdb->posts} p ON p.ID = r.post_id
					 WHERE r.meta_key = '_patronis_io_restore_error' AND p.post_title LIKE %s
					 ORDER BY r.meta_id DESC LIMIT %d OFFSET %d",
					$like,
					$per_page,
					$offset
				)
			);
		} elseif ( '' !== $run ) {
			// One conversion run (index on meta_key + the run value).
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} r
					 JOIN {$wpdb->postmeta} m ON ( m.post_id = r.post_id AND m.meta_key = '_patronis_io_status' AND m.meta_value = 'done' )
					 JOIN {$wpdb->posts} p ON p.ID = r.post_id
					 WHERE r.meta_key = '_patronis_io_run' AND r.meta_value = %s AND p.post_title LIKE %s",
					$run,
					$like
				)
			);
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT r.post_id FROM {$wpdb->postmeta} r
					 JOIN {$wpdb->postmeta} m ON ( m.post_id = r.post_id AND m.meta_key = '_patronis_io_status' AND m.meta_value = 'done' )
					 JOIN {$wpdb->posts} p ON p.ID = r.post_id
					 WHERE r.meta_key = '_patronis_io_run' AND r.meta_value = %s AND p.post_title LIKE %s
					 ORDER BY m.meta_id DESC LIMIT %d OFFSET %d",
					$run,
					$like,
					$per_page,
					$offset
				)
			);
		} elseif ( '' === $search ) {
			// Fast path: only the postmeta index on meta_key, no join with the posts table.
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_status' AND meta_value = 'done'" );
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_status' AND meta_value = 'done'
					 ORDER BY meta_id DESC LIMIT %d OFFSET %d",
					$per_page,
					$offset
				)
			);
		} else {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
					 WHERE m.meta_key = '_patronis_io_status' AND m.meta_value = 'done' AND p.post_title LIKE %s",
					$like
				)
			);
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
					 WHERE m.meta_key = '_patronis_io_status' AND m.meta_value = 'done' AND p.post_title LIKE %s
					 ORDER BY m.meta_id DESC LIMIT %d OFFSET %d",
					$like,
					$per_page,
					$offset
				)
			);
		}
		// phpcs:enable
		$ids = array_map( 'intval', (array) $ids );
		if ( $ids ) {
			// Two queries for the whole page instead of several per image.
			_prime_post_caches( $ids, false, true );
		}

		$rows = array();
		foreach ( $ids as $id ) {
			$id   = (int) $id;
			$info = get_post_meta( $id, '_patronis_io', true );
			$info = is_array( $info ) ? $info : array();
			$fmt  = $info['format'] ?? '';
			$rows[] = array(
				'id'          => $id,
				'title'       => get_the_title( $id ),
				'thumb'       => (string) wp_get_attachment_image_url( $id, 'thumbnail' ),
				'edit'        => (string) get_edit_post_link( $id, 'raw' ),
				'from'        => strtoupper( str_replace( array( 'image/', 'jpeg' ), array( '', 'jpg' ), (string) ( $info['mime_old'] ?? '' ) ) ),
				'to'          => 'original' === $fmt ? __( 'compressed', 'patronis-image-optimizer' ) : strtoupper( str_replace( 'image/', '', (string) $fmt ) ),
				'before'      => size_format( (int) ( $info['before'] ?? 0 ), 1 ),
				'after'       => size_format( (int) ( $info['after'] ?? 0 ), 1 ),
				'pct'         => ! empty( $info['before'] ) ? (int) round( 100 - $info['after'] / $info['before'] * 100 ) : 0,
				'date'        => ! empty( $info['time'] ) ? wp_date( 'd/m/Y H:i', (int) $info['time'] ) : '',
				'mode'        => $info['mode'] ?? '',
				'can_restore' => 'keep' === ( $info['mode'] ?? '' ) && current_user_can( 'edit_post', $id ),
				'restore_error' => self::restore_error_text( $id ),
			);
		}
		return array(
			'rows'  => $rows,
			'total' => $total,
			'pages' => max( 1, (int) ceil( $total / $per_page ) ),
			'page'  => $page,
		);
	}

	/**
	 * Allow skipped/error items to be processed again.
	 */
	public static function reset_status( $status ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_patronis_io_status' AND meta_value = %s", $status ) ); // phpcs:ignore
		foreach ( $ids as $pid ) {
			delete_post_meta( (int) $pid, '_patronis_io_status' );
			delete_post_meta( (int) $pid, '_patronis_io_error' );
		}
		return count( $ids );
	}
}
