<?php
/**
 * Admin UI: settings, bulk optimization, Media Library integration, AJAX.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Admin {

	private static $instance = null;

	const SLUG          = 'patronis-image-optimizer';           // Dashboard.
	const SETTINGS_SLUG = 'patronis-image-optimizer-settings';
	const DIAG_SLUG     = 'patronis-image-optimizer-diagnostics';

	/** Banner edition: change it when a future version brings a new banner, so it is shown again once. */
	const PROMO_ID = 'wpat-plugins-1';

	/** @var string[] Hook suffixes of our pages. */
	private $hooks = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PATRONIS_IO_FILE ), array( $this, 'action_links' ) );

		// Media Library.
		add_filter( 'manage_media_columns', array( $this, 'media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'media_column_content' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'attachment_field' ), 10, 2 );

		// AJAX.
		add_action( 'wp_ajax_patronis_io_bg', array( $this, 'ajax_bg' ) );
		add_action( 'wp_ajax_patronis_io_done_list', array( $this, 'ajax_done_list' ) );
		add_action( 'wp_ajax_patronis_io_single', array( $this, 'ajax_single' ) );
		add_action( 'wp_ajax_patronis_io_reset', array( $this, 'ajax_reset' ) );
		add_action( 'wp_ajax_patronis_io_clear_caches', array( $this, 'ajax_clear_caches' ) );
		add_action( 'wp_ajax_patronis_io_stats', array( $this, 'ajax_stats' ) );
		add_action( 'wp_ajax_patronis_io_diag_json', array( $this, 'ajax_diag_json' ) );
		add_action( 'wp_ajax_patronis_io_dismiss', array( $this, 'ajax_dismiss' ) );
		add_action( 'wp_ajax_patronis_io_promo_hide', array( $this, 'ajax_promo_hide' ) );
		add_action( 'wp_ajax_patronis_io_feed_refresh', array( $this, 'ajax_feed_refresh' ) );
		add_action( 'wp_ajax_patronis_io_feed_optin', array( $this, 'ajax_feed_optin' ) );

		// Diagnostics download / clear.
		add_action( 'admin_post_patronis_io_diag_download', array( $this, 'diag_download' ) );
		add_action( 'admin_post_patronis_io_diag_clear', array( $this, 'diag_clear' ) );
	}

	private function page_url( $tab = '' ) {
		return admin_url( 'admin.php?page=' . self::SETTINGS_SLUG . ( $tab ? '&tab=' . $tab : '' ) );
	}

	/* ------------------------------------------------------------------ */

	public function menu() {
		$this->hooks[] = add_menu_page(
			'Patronis Image Optimizer',
			__( 'Image Optimizer', 'patronis-image-optimizer' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-format-image',
			81
		);
		$this->hooks[] = add_submenu_page(
			self::SLUG,
			'Patronis Image Optimizer – ' . __( 'Dashboard', 'patronis-image-optimizer' ),
			__( 'Dashboard', 'patronis-image-optimizer' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_dashboard' )
		);
		$this->hooks[] = add_submenu_page(
			self::SLUG,
			'Patronis Image Optimizer – ' . __( 'Settings', 'patronis-image-optimizer' ),
			__( 'Settings', 'patronis-image-optimizer' ),
			'manage_options',
			self::SETTINGS_SLUG,
			array( $this, 'render' )
		);
		$this->hooks[] = add_submenu_page(
			self::SLUG,
			'Patronis Image Optimizer – ' . __( 'Diagnostics', 'patronis-image-optimizer' ),
			__( 'Diagnostics', 'patronis-image-optimizer' ),
			'manage_options',
			self::DIAG_SLUG,
			array( $this, 'render_diagnostics' )
		);
	}

	private function is_our_screen( $hook_or_id ) {
		foreach ( $this->hooks as $h ) {
			if ( $h && $h === $hook_or_id ) {
				return true;
			}
		}
		return false;
	}

	private function render_header( $subtitle ) {
		?>
		<div class="patronis-io-header">
			<img class="patronis-io-logo" src="<?php echo esc_url( PATRONIS_IO_URL . 'assets/logo.png' ); ?>" alt="" width="44" height="44">
			<div class="patronis-io-header-text">
				<h1 class="patronis-io-title">Patronis Image Optimizer <span class="patronis-io-free">Free</span> <span class="patronis-io-ver">v<?php echo esc_html( PATRONIS_IO_VERSION ); ?></span></h1>
				<p class="patronis-io-sub"><?php echo esc_html( $subtitle ); ?></p>
			</div>
		</div>
		<hr class="wp-header-end">
		<?php
	}

	public function register() {
		register_setting(
			'patronis_io',
			Patronis_IO_Settings::OPTION,
			array( 'sanitize_callback' => array( 'Patronis_IO_Settings', 'sanitize' ) )
		);
	}

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html( __( 'Dashboard', 'patronis-image-optimizer' ) ) . '</a>', '<a href="' . esc_url( $this->page_url() ) . '">' . esc_html( __( 'Settings', 'patronis-image-optimizer' ) ) . '</a>', '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::DIAG_SLUG ) ) . '">' . esc_html( __( 'Diagnostics', 'patronis-image-optimizer' ) ) . '</a>' );
		return $links;
	}

	public function assets( $hook ) {
		$ours = $this->is_our_screen( $hook );
		if ( ! $ours && ! in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		if ( ! $ours && ! current_user_can( self::single_cap() ) ) {
			return; // no plugin actions (and no nonce) for users who cannot use them.
		}
		wp_enqueue_style( 'patronis-io-admin', PATRONIS_IO_URL . 'assets/admin.css', array(), PATRONIS_IO_VERSION );
		wp_enqueue_script( 'patronis-io-admin', PATRONIS_IO_URL . 'assets/admin.js', array( 'jquery' ), PATRONIS_IO_VERSION, true );
		wp_localize_script(
			'patronis-io-admin',
			'PATRONIS_IO',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'patronis_io' ),
				'mode'  => Patronis_IO_Settings::get( 'mode' ),
				'bg'    => $ours ? Patronis_IO_Background::public_state() : null,
				'tips'  => array(
					'.patronis-io-lang' => __( 'Language of all plugin screens and messages. It does not change the language of your site. "Automatic" follows your WordPress language when its translation is installed, otherwise English.', 'patronis-image-optimizer' ),
					'n:remote_news' => __( 'Off by default. When on, the plugin\'s Dashboard shows Patronis announcements and the other WPat plugins. Only when you open that Dashboard and the saved copy is older than 12 hours, the site reads a public list from patronis.gr, and the browser loads the plugin images from patronis.gr. Nothing about your site is sent.', 'patronis-image-optimizer' ),
					'n:format=webp' => __( 'WebP: much smaller files, supported by all modern browsers. The safest choice.', 'patronis-image-optimizer' ),
					'n:format=avif' => __( 'AVIF: even smaller files than WebP, but slower to create and needs server support (see the Server tab).', 'patronis-image-optimizer' ),
					'n:format=original' => __( 'Keeps JPEG/PNG and only reduces their file size. No change of format or addresses.', 'patronis-image-optimizer' ),
					'n:avif_fallback' => __( 'If the server cannot create AVIF, images are converted to WebP instead of failing.', 'patronis-image-optimizer' ),
					'n:mode=keep' => __( 'The site uses the new files; the originals stay on disk, so any image can be undone. Uses more disk space.', 'patronis-image-optimizer' ),
					'n:keep_main' => __( 'Saves disk space: of each image only the uploaded file is kept, not its thumbnails and other sizes (usually 30–60% of the space). On restore WordPress recreates all sizes from it, with the same names, as after an upload. Applies to images optimized from now on.', 'patronis-image-optimizer' ),
					'n:mode=replace' => __( 'The originals are deleted after the conversion to save disk space. Undo is not possible – take a full backup first.', 'patronis-image-optimizer' ),
					'n:exclude' => __( 'Images matching these rules are never converted. Examples: 2023/ (a whole folder), *logo* (any file with “logo” in its name), email-*.png.', 'patronis-image-optimizer' ),
					'n:types[]=jpeg' => __( 'Photos. Usually the biggest savings.', 'patronis-image-optimizer' ),
					'n:types[]=png' => __( 'Graphics, logos, screenshots. Transparency is kept. Animated PNGs are skipped.', 'patronis-image-optimizer' ),
					'n:types[]=webp' => __( 'Existing WebP files are processed only when the output is AVIF or “Compression only”. Animated WebP are skipped.', 'patronis-image-optimizer' ),
					'n:level=light' => __( 'WebP 90, AVIF 75, JPEG 90. Choose it when image quality matters more than size, or when images contain text and thin lines.', 'patronis-image-optimizer' ),
					'n:level=balanced' => __( 'WebP 82, AVIF 60, JPEG 82. The usual choice: big savings without a visible difference at normal size.', 'patronis-image-optimizer' ),
					'n:level=strong' => __( 'WebP 70, AVIF 45, JPEG 70. Maximum speed. Check pages with text-in-image, logos and gradients after the conversion.', 'patronis-image-optimizer' ),
					'n:level=custom' => __( 'Set the quality of each format yourself. Higher number = better quality and bigger file.', 'patronis-image-optimizer' ),
					'n:q_webp' => __( 'WebP quality 1–100. Higher = sharper but bigger. 80–85 keeps photos sharp with much smaller files.', 'patronis-image-optimizer' ),
					'n:q_avif' => __( 'AVIF quality 1–100. 55–65 looks like JPEG 80–85. Use about 70 for images with text or sharp edges.', 'patronis-image-optimizer' ),
					'n:q_jpeg' => __( 'Used only in “Compression only” mode for JPEG files. 80–85 recommended.', 'patronis-image-optimizer' ),
					'n:max_dim' => __( 'Very large originals are resized to this width/height before the conversion, e.g. 2560. 0 = keep the original size.', 'patronis-image-optimizer' ),
					'n:auto' => __( 'New images uploaded to the Media Library are converted automatically.', 'patronis-image-optimizer' ),
					'n:upload_mode=background' => __( 'The upload finishes immediately and the conversion runs right after it, in the background. Old addresses inserted meanwhile are fixed automatically.', 'patronis-image-optimizer' ),
					'n:upload_mode=sync' => __( 'The conversion happens during the upload, so the upload takes a few seconds longer.', 'patronis-image-optimizer' ),
					'n:cron_auto' => __( 'Once an hour, images that were not converted (imports, FTP, uploads while the plugin was off) start converting in the background.', 'patronis-image-optimizer' ),
					'n:skip_larger' => __( 'If the converted file would be larger than the original, the image is left as it is.', 'patronis-image-optimizer' ),
					'n:db_posts' => __( 'Updates image addresses in posts, pages, products and Elementor / Divi / tagDiv templates.', 'patronis-image-optimizer' ),
					'n:db_postmeta' => __( 'Updates image addresses stored in post meta: Elementor data, custom fields, SEO plugins.', 'patronis-image-optimizer' ),
					'n:db_options' => __( 'Updates image addresses in theme settings, widgets, logo and Divi / tagDiv options.', 'patronis-image-optimizer' ),
					'n:db_termmeta' => __( 'Updates category and tag images.', 'patronis-image-optimizer' ),
					'n:clear_caches' => __( 'After changes, clears Elementor / Divi / tagDiv CSS and page caches so visitors see the new images. In bulk runs this happens once, at the end.', 'patronis-image-optimizer' ),
					'n:batch' => __( 'How many images are converted per request in the background. Lower it to 1–2 if the server is slow or times out (AVIF is slow).', 'patronis-image-optimizer' ),
					'#patronis-io-bg-start' => __( 'Converts all pending images on the server, one set at a time. You can close this page.', 'patronis-image-optimizer' ),
					'#patronis-io-bg-pause' => __( 'Stops after the current set and clears the caches. Continue whenever you want.', 'patronis-image-optimizer' ),
					'#patronis-io-bg-resume' => __( 'Continues from where it stopped.', 'patronis-image-optimizer' ),
					'#patronis-io-restore-selected' => __( 'Tick the images to undo (the selection is kept while you change page). One image is restored at once; more images are restored in the background in sets, with a progress bar. Only images converted with "Keep originals" can be selected.', 'patronis-image-optimizer' ),
					'#patronis-io-run-filter' => __( 'Shows only the images of one conversion run: a bulk optimization (with its start time), or the new uploads / single conversions of a day.', 'patronis-image-optimizer' ),
					'.patronis-io-sel-run' => __( 'Selects every image of the chosen run, on all pages (e.g. all 5,000), without paging through them. "Undo selected" then restores them in the background in sets, with the progress bar; you can close the tab.', 'patronis-image-optimizer' ),
					'[data-stat=types]' => __( 'Images not optimized yet, per type. Restored images (Undo) count here again and are converted by the next bulk optimization; the automatic hourly run leaves them alone. Greyed types are not selected in Settings.', 'patronis-image-optimizer' ),
					'#patronis-io-bg-cancel' => __( 'Ends the run. Images already converted stay converted.', 'patronis-image-optimizer' ),
					'.patronis-io-reset[data-status=error]' => __( 'Puts images that failed back to the pending list.', 'patronis-image-optimizer' ),
					'.patronis-io-reset[data-status=skipped]' => __( 'Puts skipped images back to the pending list, e.g. after changing exclusions or file types.', 'patronis-image-optimizer' ),
					'#patronis-io-clear' => __( 'Clears Elementor / Divi / tagDiv CSS and page caches now.', 'patronis-image-optimizer' ),
					'#patronis-io-done-search' => __( 'Find a converted image by its title.', 'patronis-image-optimizer' ),
					'.patronis-io-done-head h3' => __( 'Undo restores the original file and all database references. Available only for images converted with “Keep originals”.', 'patronis-image-optimizer' ),
					'[data-stat=pending]' => __( 'Images waiting to be converted.', 'patronis-image-optimizer' ),
					'[data-stat=done]' => __( 'Images converted successfully.', 'patronis-image-optimizer' ),
					'[data-stat=skipped]' => __( 'Images not converted on purpose (excluded, animated, would be larger…). The reason is shown in the Media Library.', 'patronis-image-optimizer' ),
					'[data-stat=error]' => __( 'Images whose conversion failed. Details in Diagnostics.', 'patronis-image-optimizer' ),
					'[data-stat=saved]' => __( 'Total disk space saved by the conversions.', 'patronis-image-optimizer' ),
					'a[href*="patronis_io_diag_download"]' => __( 'Downloads all records of the last 24 hours with technical details of the site, for troubleshooting (e.g. with an AI model).', 'patronis-image-optimizer' ),
					'#patronis-io-diag-copy' => __( 'Copies the same data to the clipboard.', 'patronis-image-optimizer' ),
					'#patronis-io-diag-clear' => __( 'Deletes all diagnostic records.', 'patronis-image-optimizer' ),
					'.patronis-io-feed-refresh' => __( 'Reads the latest announcements and plugins from patronis.gr now.', 'patronis-image-optimizer' ),
				),
				'i18n'  => array(
					'confirmReplace' => __( 'Replace mode is active: the original files will be DELETED and cannot be restored. Make sure you have a full backup (files + database). Continue?', 'patronis-image-optimizer' ),
					'confirmRestore' => __( 'Undo the conversion? The original image will be restored and all database references reverted.', 'patronis-image-optimizer' ),
					'running'        => __( 'Optimizing…', 'patronis-image-optimizer' ),
					'bgStatus'       => array(
						'idle'     => __( 'Ready', 'patronis-image-optimizer' ),
						'running'  => __( 'Running in the background', 'patronis-image-optimizer' ),
						'paused'   => __( 'Paused', 'patronis-image-optimizer' ),
						'finished' => __( 'Completed', 'patronis-image-optimizer' ),
						'error'    => __( 'Stopped with error', 'patronis-image-optimizer' ),
					),
					'eta'            => __( 'Estimated time left', 'patronis-image-optimizer' ),
					'lastActivity'   => __( 'Last activity', 'patronis-image-optimizer' ),
					'secondsAgo'     => __( 's ago', 'patronis-image-optimizer' ),
					'thisRun'        => __( 'This run', 'patronis-image-optimizer' ),
					'stalledHint'    => __( 'No activity for over 2 minutes. The REST request chain may be blocked (security plugin, firewall or password protection); while this page stays open it keeps converting.', 'patronis-image-optimizer' ),
					'cronOff'        => __( 'WP-Cron is disabled (DISABLE_WP_CRON): make sure a server cron job calls wp-cron.php every minute.', 'patronis-image-optimizer' ),
					'h'              => __( 'h', 'patronis-image-optimizer' ),
					'm'              => __( 'min', 'patronis-image-optimizer' ),
					'undo'           => __( 'Undo', 'patronis-image-optimizer' ),
					'uploadsWaiting' => __( 'New uploads waiting', 'patronis-image-optimizer' ),
					'deleteWaiting'  => __( 'Originals waiting for deletion', 'patronis-image-optimizer' ),
					'uploadTag'      => __( 'upload', 'patronis-image-optimizer' ),
					'noUndo'         => __( 'Originals not kept', 'patronis-image-optimizer' ),
					'noDone'         => __( 'No completed conversions yet.', 'patronis-image-optimizer' ),
					'undone'         => __( 'Undone: the original image is back in use.', 'patronis-image-optimizer' ),
					'page'           => __( 'Page', 'patronis-image-optimizer' ),
					'of'             => __( 'of', 'patronis-image-optimizer' ),
					'items'          => __( 'images', 'patronis-image-optimizer' ),
					'info'           => __( 'Information', 'patronis-image-optimizer' ),
					'confirmCancel'  => __( 'Cancel the background optimization? Already optimized images stay optimized.', 'patronis-image-optimizer' ),
					'confirmCancelRestore' => __( 'Cancel the background restore? Images already restored stay restored.', 'patronis-image-optimizer' ),
					/* translators: %d: number of selected images. */
					'confirmRestoreMany'   => __( 'Undo the conversion of %d images? The originals will be restored in the background and all database references reverted.', 'patronis-image-optimizer' ),
					'restoreSelected'      => __( 'Undo selected', 'patronis-image-optimizer' ),
					'allRuns'              => __( 'All conversions', 'patronis-image-optimizer' ),
					'notSelectedType'      => __( 'Not selected in Settings → File types to process', 'patronis-image-optimizer' ),
					/* translators: %s: number of restored images. */
					'inclRestored'         => __( 'incl. %s restored', 'patronis-image-optimizer' ),
					'failedView'           => __( 'Failed restores', 'patronis-image-optimizer' ),
					'restoreFailed'        => __( 'Restore failed', 'patronis-image-optimizer' ),
					'selectAllView'        => __( 'Select all of this list', 'patronis-image-optimizer' ),
					'selectAllRun'         => __( 'Select all of this conversion', 'patronis-image-optimizer' ),
					'clearSelection'       => __( 'Clear selection', 'patronis-image-optimizer' ),
					'selected'             => __( 'selected', 'patronis-image-optimizer' ),
					'restoreRunning'       => __( 'Restoring in the background', 'patronis-image-optimizer' ),
					'restoreFinished'      => __( 'Restore completed', 'patronis-image-optimizer' ),
					'restoreRun'           => __( 'Restore', 'patronis-image-optimizer' ),
					'restoreStarted'       => __( 'The restore runs in the background; you can follow it in the progress bar.', 'patronis-image-optimizer' ),
					'working'        => __( 'Working…', 'patronis-image-optimizer' ),
					'done'           => __( 'Done', 'patronis-image-optimizer' ),
					'saved'          => __( 'saved', 'patronis-image-optimizer' ),
					'cachesCleared'  => __( 'Caches cleared.', 'patronis-image-optimizer' ),
					'copied'         => __( 'JSON copied to the clipboard.', 'patronis-image-optimizer' ),
					'copyFailed'     => __( 'Copy failed. Use the download button.', 'patronis-image-optimizer' ),
					'confirmClear'   => __( 'Delete all diagnostic entries?', 'patronis-image-optimizer' ),
					'status'         => array(
						'done'     => __( 'Optimized', 'patronis-image-optimizer' ),
						'skipped'  => __( 'Skipped', 'patronis-image-optimizer' ),
						'error'    => __( 'Error', 'patronis-image-optimizer' ),
						'restored' => __( 'Restored', 'patronis-image-optimizer' ),
					),
				),
			)
		);
	}

	public function notices() {
		$screen = get_current_screen();
		if ( ! $screen || ! $this->is_our_screen( $screen->id ) ) {
			return; // notices only on the plugin's own screens.
		}
		$pending = get_option( Patronis_IO_Compat::PENDING_OPTION );
		if ( is_array( $pending ) && ! empty( $pending['any'] ) ) {
			echo '<div class="notice notice-info is-dismissible"><p><strong>Patronis Image Optimizer:</strong> ' . esc_html( __( 'A bulk run was interrupted before the caches were cleared. Click "Clear builder & page caches" so visitors see the new images.', 'patronis-image-optimizer' ) ) . '</p></div>';
		}
		if ( false === Patronis_IO_Settings::target_mime() ) {
			echo '<div class="notice notice-error is-dismissible"><p><strong>Patronis Image Optimizer:</strong> ' . esc_html( __( 'The server cannot create the selected format (missing Imagick/GD support).', 'patronis-image-optimizer' ) ) . '</p></div>';
		} elseif ( 'avif' === Patronis_IO_Settings::get( 'format' ) && 'image/webp' === Patronis_IO_Settings::target_mime() ) {
			echo '<div class="notice notice-warning is-dismissible"><p><strong>Patronis Image Optimizer:</strong> ' . esc_html( __( 'AVIF is not supported by this server; WebP will be used instead.', 'patronis-image-optimizer' ) ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen parameter.
		$tabs = array(
			'settings' => __( 'Settings', 'patronis-image-optimizer' ),
			'bulk'     => __( 'Bulk optimization', 'patronis-image-optimizer' ),
			'server'   => __( 'Server & compatibility', 'patronis-image-optimizer' ),
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'settings';
		}
		?>
		<div class="wrap patronis-io-wrap">
			<?php $this->render_header( __( 'Compress images and convert them to WebP / AVIF. Database paths are updated automatically (Elementor, Divi, tagDiv Composer compatible).', 'patronis-image-optimizer' ) ); ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a class="nav-tab <?php echo $k === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $this->page_url( $k ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<div class="patronis-io-panel">
				<?php
				if ( 'settings' === $tab ) {
					$this->render_settings();
				} elseif ( 'server' === $tab ) {
					$this->render_server();
				} else {
					$this->render_bulk();
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * "JPG 900 · PNG 300 · WebP 40" under the Pending number: every image not
	 * optimized yet (restored ones included), per type; types not selected in
	 * Settings are shown greyed out.
	 */
	private function types_html( array $stats ) {
		$names = array(
			'image/jpeg' => 'JPG',
			'image/png'  => 'PNG',
			'image/webp' => 'WebP',
		);
		$parts = array();
		foreach ( $names as $mt => $label ) {
			$t = $stats['by_type'][ $mt ] ?? array( 'count' => 0, 'selected' => false );
			if ( ! $t['count'] && ! $t['selected'] ) {
				continue;
			}
			$cls     = $t['selected'] ? 'patronis-io-type' : 'patronis-io-type is-off';
			$title   = $t['selected'] ? '' : __( 'Not selected in Settings → File types to process', 'patronis-image-optimizer' );
			$parts[] = '<span class="' . esc_attr( $cls ) . '" title="' . esc_attr( $title ) . '">' . esc_html( $label . ' ' . number_format_i18n( (int) $t['count'] ) ) . '</span>';
		}
		return implode( ' · ', $parts );
	}

	private function types_note( array $stats ) {
		if ( empty( $stats['pending_restored'] ) ) {
			return '';
		}
		/* translators: %s: number of restored images. */
		return sprintf( __( 'incl. %s restored', 'patronis-image-optimizer' ), number_format_i18n( (int) $stats['pending_restored'] ) );
	}

	private function level_label() {
		$labels = array(
			'light'    => __( 'Light – highest quality', 'patronis-image-optimizer' ),
			'balanced' => __( 'Balanced – recommended', 'patronis-image-optimizer' ),
			'strong'   => __( 'Strong – smallest files', 'patronis-image-optimizer' ),
		);
		$level = (string) Patronis_IO_Settings::get( 'level' );
		if ( isset( $labels[ $level ] ) ) {
			return $labels[ $level ];
		}
		/* translators: 1: WebP quality, 2: AVIF quality, 3: JPEG quality. */
		return sprintf( __( 'Custom (WebP %1$d, AVIF %2$d, JPEG %3$d)', 'patronis-image-optimizer' ), Patronis_IO_Settings::quality( 'q_webp' ), Patronis_IO_Settings::quality( 'q_avif' ), Patronis_IO_Settings::quality( 'q_jpeg' ) );
	}

	private function render_bulk() {
		$s      = Patronis_IO_Optimizer::stats();
		$target = Patronis_IO_Settings::target_mime();
		$fmt    = null === $target ? __( 'Compression only (same format)', 'patronis-image-optimizer' ) : ( $target ? strtoupper( str_replace( 'image/', '', $target ) ) : '—' );
		$mode   = 'replace' === Patronis_IO_Settings::get( 'mode' ) ? __( 'Replace originals', 'patronis-image-optimizer' ) : __( 'Keep originals', 'patronis-image-optimizer' );
		?>
		<div class="patronis-io-cards">
			<div class="patronis-io-card"><span class="patronis-io-num" data-stat="pending"><?php echo esc_html( number_format_i18n( $s['pending'] ) ); ?></span><span><?php echo esc_html( __( 'Pending', 'patronis-image-optimizer' ) ); ?></span><span class="patronis-io-types"><span data-stat="types"><?php echo wp_kses( $this->types_html( $s ), array( 'span' => array( 'class' => true, 'title' => true ) ) ); ?></span><span class="patronis-io-type-note" data-stat="types-note"><?php echo esc_html( $this->types_note( $s ) ); ?></span></span></div>
			<div class="patronis-io-card ok"><span class="patronis-io-num" data-stat="done"><?php echo esc_html( number_format_i18n( $s['done'] ) ); ?></span><span><?php echo esc_html( __( 'Optimized', 'patronis-image-optimizer' ) ); ?></span></div>
			<div class="patronis-io-card"><span class="patronis-io-num" data-stat="skipped"><?php echo esc_html( number_format_i18n( $s['skipped'] ) ); ?></span><span><?php echo esc_html( __( 'Skipped', 'patronis-image-optimizer' ) ); ?></span></div>
			<div class="patronis-io-card err"><span class="patronis-io-num" data-stat="error"><?php echo esc_html( number_format_i18n( $s['error'] ) ); ?></span><span><?php echo esc_html( __( 'Errors', 'patronis-image-optimizer' ) ); ?></span></div>
			<div class="patronis-io-card ok"><span class="patronis-io-num" data-stat="saved"><?php echo esc_html( size_format( $s['saved'], 1 ) ? size_format( $s['saved'], 1 ) : '0 B' ); ?></span><span><?php echo esc_html( __( 'Space saved', 'patronis-image-optimizer' ) ); ?></span></div>
		</div>

		<p class="patronis-io-summary">
			<?php echo esc_html( __( 'Output format', 'patronis-image-optimizer' ) ); ?>: <strong><?php echo esc_html( $fmt ); ?></strong> &nbsp;·&nbsp;
			<?php echo esc_html( __( 'Originals', 'patronis-image-optimizer' ) ); ?>: <strong><?php echo esc_html( $mode ); ?></strong> &nbsp;·&nbsp;
			<?php echo esc_html( __( 'Compression level', 'patronis-image-optimizer' ) ); ?>: <strong><?php echo esc_html( $this->level_label() ); ?></strong>
			&nbsp;·&nbsp;<a href="<?php echo esc_url( $this->page_url( 'settings' ) ); ?>"><?php echo esc_html( __( 'Change', 'patronis-image-optimizer' ) ); ?></a>
		</p>

		<?php if ( 'replace' === Patronis_IO_Settings::get( 'mode' ) ) : ?>
			<div class="patronis-io-alert"><?php echo esc_html( __( 'Replace mode: originals are deleted after conversion and cannot be restored. Take a full backup first.', 'patronis-image-optimizer' ) ); ?></div>
		<?php else : ?>
			<div class="patronis-io-info"><?php echo esc_html( __( 'Tip: take a database backup before the first bulk run.', 'patronis-image-optimizer' ) ); ?></div>
		<?php endif; ?>

		<div class="patronis-io-bg" id="patronis-io-bg">
			<div class="patronis-io-bg-head">
				<span class="patronis-io-badge skip" id="patronis-io-bg-status"><?php echo esc_html( __( 'Ready', 'patronis-image-optimizer' ) ); ?></span>
				<span class="patronis-io-bg-count"><strong id="patronis-io-bg-processed">0</strong> / <span id="patronis-io-bg-total">0</span> <?php echo esc_html( __( 'images', 'patronis-image-optimizer' ) ); ?></span>
				<span class="patronis-io-bg-pct" id="patronis-io-bg-pct">0%</span>
			</div>
			<div class="patronis-io-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
				<div class="patronis-io-bar" style="width:0%"></div>
			</div>
			<div class="patronis-io-bg-meta" id="patronis-io-bg-meta"></div>
			<p class="patronis-io-state" id="patronis-io-bg-msg"></p>
		</div>

		<p class="patronis-io-actions">
			<button type="button" class="button button-primary button-hero" id="patronis-io-bg-start" data-act="start" <?php disabled( false === $target ); ?>><?php echo esc_html( __( 'Start background optimization', 'patronis-image-optimizer' ) ); ?></button>
			<button type="button" class="button button-hero" id="patronis-io-bg-pause" data-act="pause"><?php echo esc_html( __( 'Pause', 'patronis-image-optimizer' ) ); ?></button>
			<button type="button" class="button button-hero" id="patronis-io-bg-resume" data-act="resume"><?php echo esc_html( __( 'Resume', 'patronis-image-optimizer' ) ); ?></button>
			<button type="button" class="button button-hero patronis-io-danger" id="patronis-io-bg-cancel" data-act="cancel"><?php echo esc_html( __( 'Cancel', 'patronis-image-optimizer' ) ); ?></button>
		</p>
		<p class="description"><?php echo esc_html( __( 'The conversion runs on the server one set per request; you can close this tab and come back later. Caches are cleared once at the end.', 'patronis-image-optimizer' ) ); ?></p>

		<p class="patronis-io-actions-small">
			<button type="button" class="button patronis-io-reset" data-status="error" <?php disabled( empty( $s['error'] ) ); ?>><?php echo esc_html( __( 'Retry errors', 'patronis-image-optimizer' ) ); ?> (<span data-count="error"><?php echo esc_html( number_format_i18n( (int) $s['error'] ) ); ?></span>)</button>
			<button type="button" class="button patronis-io-reset" data-status="skipped" <?php disabled( empty( $s['skipped'] ) ); ?>><?php echo esc_html( __( 'Retry skipped', 'patronis-image-optimizer' ) ); ?> (<span data-count="skipped"><?php echo esc_html( number_format_i18n( (int) $s['skipped'] ) ); ?></span>)</button>
			<button type="button" class="button" id="patronis-io-clear" <?php disabled( empty( $s['done'] ) && empty( $s['cache_pending'] ) ); ?>><?php echo esc_html( __( 'Clear builder & page caches', 'patronis-image-optimizer' ) ); ?></button>
		</p>

		<div class="patronis-io-done">
			<div class="patronis-io-done-head">
				<h3><?php echo esc_html( __( 'Completed conversions', 'patronis-image-optimizer' ) ); ?> <span class="patronis-io-meta" id="patronis-io-done-total"></span></h3>
				<input type="search" id="patronis-io-done-search" class="regular-text" placeholder="<?php echo esc_attr( __( 'Search by title…', 'patronis-image-optimizer' ) ); ?>">
			</div>
			<p class="description"><?php echo esc_html( __( 'Undo restores the original file and reverts all database references. It is available only for images converted with "Keep originals".', 'patronis-image-optimizer' ) ); ?></p>
			<div class="patronis-io-done-bulk">
				<label for="patronis-io-run-filter" class="screen-reader-text"><?php echo esc_html( __( 'Conversion run', 'patronis-image-optimizer' ) ); ?></label>
				<select id="patronis-io-run-filter">
					<option value=""><?php echo esc_html( __( 'All conversions', 'patronis-image-optimizer' ) ); ?></option>
				</select>
				<label class="patronis-io-sel-run" hidden><input type="checkbox" id="patronis-io-sel-run"> <span id="patronis-io-sel-run-label"><?php echo esc_html( __( 'Select all of this conversion', 'patronis-image-optimizer' ) ); ?></span> (<span id="patronis-io-sel-run-count">0</span>)</label>
				<button type="button" class="button" id="patronis-io-restore-selected" disabled><?php echo esc_html( __( 'Undo selected', 'patronis-image-optimizer' ) ); ?> (<span id="patronis-io-sel-count">0</span>)</button>
				<button type="button" class="button-link" id="patronis-io-sel-clear" hidden><?php echo esc_html( __( 'Clear selection', 'patronis-image-optimizer' ) ); ?></button>
			</div>
			<table class="widefat striped patronis-io-done-table">
				<thead><tr>
					<td class="check-column"><input type="checkbox" id="patronis-io-sel-page" aria-label="<?php echo esc_attr( __( 'Select all on this page', 'patronis-image-optimizer' ) ); ?>"></td>
					<th class="col-thumb"></th>
					<th><?php echo esc_html( __( 'Image', 'patronis-image-optimizer' ) ); ?></th>
					<th><?php echo esc_html( __( 'Conversion', 'patronis-image-optimizer' ) ); ?></th>
					<th><?php echo esc_html( __( 'Size', 'patronis-image-optimizer' ) ); ?></th>
					<th><?php echo esc_html( __( 'Date', 'patronis-image-optimizer' ) ); ?></th>
					<th class="col-act"></th>
				</tr></thead>
				<tbody id="patronis-io-done-body"><tr><td colspan="7"><?php echo esc_html( __( 'Loading…', 'patronis-image-optimizer' ) ); ?></td></tr></tbody>
			</table>
			<div class="tablenav"><div class="tablenav-pages" id="patronis-io-done-pages"></div></div>
		</div>

		<details class="patronis-io-recent">
			<summary><?php echo esc_html( __( 'Latest activity (all statuses)', 'patronis-image-optimizer' ) ); ?></summary>
			<table class="widefat striped patronis-io-log">
				<thead><tr><th>ID</th><th><?php echo esc_html( __( 'Image', 'patronis-image-optimizer' ) ); ?></th><th><?php echo esc_html( __( 'Status', 'patronis-image-optimizer' ) ); ?></th><th><?php echo esc_html( __( 'Result', 'patronis-image-optimizer' ) ); ?></th></tr></thead>
				<tbody id="patronis-io-recent-body"></tbody>
			</table>
		</details>
		<?php
	}

	private function render_settings() {
		$o   = Patronis_IO_Settings::all();
		$n   = Patronis_IO_Settings::OPTION;
		$webp = Patronis_IO_Settings::supports( 'image/webp' );
		$avif = Patronis_IO_Settings::supports( 'image/avif' );
		?>
		<form method="post" action="options.php" class="patronis-io-form">
			<?php settings_fields( 'patronis_io' ); ?>

			<h2><?php echo esc_html( __( 'General', 'patronis-image-optimizer' ) ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Admin language', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<?php
						$choice  = Patronis_IO_I18n::choice();
						$options = array(
							/* translators: %s: language name, e.g. "Deutsch". */
							'auto' => sprintf( __( 'Automatic (WordPress language: %s)', 'patronis-image-optimizer' ), Patronis_IO_I18n::auto_name() ),
						);
						foreach ( Patronis_IO_I18n::available() as $code => $l ) {
							$options[ $code ] = $l[1];
						}
						?>
						<div class="patronis-io-lang" data-name="<?php echo esc_attr( $n ); ?>[lang]">
							<select name="<?php echo esc_attr( $n ); ?>[lang]" id="patronis-io-lang-select" class="patronis-io-lang-native">
								<?php foreach ( $options as $code => $label ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>" data-flag="<?php echo esc_url( Patronis_IO_I18n::flag_url( 'auto' === $code ? 'auto' : $code ) ); ?>" <?php selected( $choice, $code ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<p class="description"><?php echo esc_html( __( 'Language of the plugin screens, messages and Media Library labels. Translations come from translate.wordpress.org; a language appears here once its translation is installed on this site (Dashboard > Updates).', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Dashboard', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[remote_news]" value="1" <?php checked( $o['remote_news'], 1 ); ?>> <?php echo esc_html( __( 'Show news and plugins from Patronis Web Services', 'patronis-image-optimizer' ) ); ?></label>
						<p class="description"><?php echo esc_html( __( 'When you open the plugin\'s Dashboard and the saved copy is older than 12 hours, the plugin reads a small public file from patronis.gr in the background. No information about your site is sent. When disabled, no request is made and the list included in the plugin is shown.', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php echo esc_html( __( 'Conversion', 'patronis-image-optimizer' ) ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Output format', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[format]" value="webp" <?php checked( $o['format'], 'webp' ); ?>> WebP <?php echo $webp ? '' : '<em class="patronis-io-no">(' . esc_html( __( 'not supported', 'patronis-image-optimizer' ) ) . ')</em>'; ?></label><br>
						<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[format]" value="avif" <?php checked( $o['format'], 'avif' ); ?>> AVIF <?php echo $avif ? '' : '<em class="patronis-io-no">(' . esc_html( __( 'not supported', 'patronis-image-optimizer' ) ) . ')</em>'; ?></label><br>
						<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[format]" value="original" <?php checked( $o['format'], 'original' ); ?>> <?php echo esc_html( __( 'Compression only (same format)', 'patronis-image-optimizer' ) ); ?></label>
						<p class="description"><?php echo esc_html( __( 'WebP is supported by all modern browsers. AVIF gives smaller files but is slower to encode.', 'patronis-image-optimizer' ) ); ?></p>
						<label class="patronis-io-mt"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[avif_fallback]" value="1" <?php checked( $o['avif_fallback'], 1 ); ?>> <?php echo esc_html( __( 'Use WebP if the server does not support AVIF', 'patronis-image-optimizer' ) ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Original files', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[mode]" value="keep" <?php checked( $o['mode'], 'keep' ); ?>> <strong><?php echo esc_html( __( 'Keep originals', 'patronis-image-optimizer' ) ); ?></strong> — <?php echo esc_html( __( 'the site uses the new files, the originals stay on disk and can be restored at any time.', 'patronis-image-optimizer' ) ); ?></label>
						<p class="patronis-io-sub-option<?php echo esc_attr( 'keep' !== $o['mode'] ? ' is-disabled' : '' ); ?>">
							<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[keep_main]" value="1" <?php checked( ! empty( $o['keep_main'] ) && 'keep' === $o['mode'] ); ?> <?php disabled( 'keep' !== $o['mode'] ); ?>> <?php echo esc_html( __( 'Keep only the main original (the other sizes are recreated from it on restore)', 'patronis-image-optimizer' ) ); ?></label>
						</p>
						<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[mode]" value="replace" <?php checked( $o['mode'], 'replace' ); ?>> <strong><?php echo esc_html( __( 'Replace originals', 'patronis-image-optimizer' ) ); ?></strong> — <?php echo esc_html( __( 'the originals are deleted to save disk space (no restore).', 'patronis-image-optimizer' ) ); ?></label>
						<p class="description"><?php echo esc_html( __( 'In both modes all references in the database (content, builders, theme options, widgets) are updated to the new files.', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Excluded folders / files', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<textarea name="<?php echo esc_attr( $n ); ?>[exclude]" rows="5" class="large-text code" placeholder="2023/&#10;logos/&#10;*logo*&#10;email-*.png"><?php echo esc_textarea( $o['exclude'] ); ?></textarea>
						<p class="description"><?php echo esc_html( __( 'One rule per line, relative to the uploads folder. "folder/" = everything in that folder, * and ? = wildcards on the path or file name, plain text = any path that contains it. Excluded images are never converted (after changing the rules use "Retry skipped").', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'File types to process', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<?php
						$types = array(
							'jpeg' => 'JPEG',
							'png'  => 'PNG',
							'webp' => __( 'WebP (only for AVIF or compression) – animated WebP are skipped', 'patronis-image-optimizer' ),
						);
						foreach ( $types as $k => $label ) :
							?>
							<label class="patronis-io-inline"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[types][]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, (array) $o['types'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php echo esc_html( __( 'GIF files, animated WebP and animated PNG (APNG) are never converted, because the animation would be lost: they are detected automatically and marked as skipped.', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php echo esc_html( __( 'Compression', 'patronis-image-optimizer' ) ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Compression level', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<?php
						$levels = array(
							'light'    => array(
								__( 'Light – highest quality', 'patronis-image-optimizer' ),
								__( 'For product photos with fine detail, portfolios, images with text, logos or thin lines. The difference from the original cannot be seen even when zooming in.', 'patronis-image-optimizer' ),
								__( 'Files about 20–40% smaller', 'patronis-image-optimizer' ),
							),
							'balanced' => array(
								__( 'Balanced – recommended', 'patronis-image-optimizer' ),
								__( 'For most sites, blogs and e-shops. At normal viewing size the images look the same as the originals; a trained eye may notice tiny differences only at 200% zoom.', 'patronis-image-optimizer' ),
								__( 'Files about 40–70% smaller', 'patronis-image-optimizer' ),
							),
							'strong'   => array(
								__( 'Strong – smallest files', 'patronis-image-optimizer' ),
								__( 'For large background / hero photos and galleries where speed matters most. Fine detail softens; text, sharp edges and smooth gradients (sky, shadows) may show visible artefacts or banding.', 'patronis-image-optimizer' ),
								__( 'Files about 60–85% smaller', 'patronis-image-optimizer' ),
							),
						);
						foreach ( $levels as $key => $l ) :
							$q = Patronis_IO_Settings::LEVELS[ $key ];
							?>
							<label class="patronis-io-level">
								<input type="radio" name="<?php echo esc_attr( $n ); ?>[level]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $o['level'], $key ); ?>>
								<span class="patronis-io-level-body">
									<strong><?php echo esc_html( $l[0] ); ?></strong>
									<span class="patronis-io-level-save"><?php echo esc_html( $l[2] ); ?></span>
									<span class="patronis-io-level-text"><?php echo esc_html( $l[1] ); ?></span>
									<span class="patronis-io-meta">WebP <?php echo (int) $q['q_webp']; ?> · AVIF <?php echo (int) $q['q_avif']; ?> · JPEG <?php echo (int) $q['q_jpeg']; ?></span>
								</span>
							</label>
						<?php endforeach; ?>
						<div class="patronis-io-level">
							<input type="radio" id="patronis-io-level-custom" name="<?php echo esc_attr( $n ); ?>[level]" value="custom" <?php checked( $o['level'], 'custom' ); ?>>
							<span class="patronis-io-level-body">
								<label for="patronis-io-level-custom"><strong><?php echo esc_html( __( 'Custom', 'patronis-image-optimizer' ) ); ?></strong></label>
								<span class="patronis-io-level-text"><?php echo esc_html( __( 'Your own quality per format (1–100).', 'patronis-image-optimizer' ) ); ?></span>
								<span class="patronis-io-q patronis-io-q-custom">
									<label>WebP <input type="number" min="1" max="100" name="<?php echo esc_attr( $n ); ?>[q_webp]" value="<?php echo esc_attr( $o['q_webp'] ); ?>"></label>
									<label>AVIF <input type="number" min="1" max="100" name="<?php echo esc_attr( $n ); ?>[q_avif]" value="<?php echo esc_attr( $o['q_avif'] ); ?>"></label>
									<label>JPEG <input type="number" min="1" max="100" name="<?php echo esc_attr( $n ); ?>[q_jpeg]" value="<?php echo esc_attr( $o['q_jpeg'] ); ?>"></label>
								</span>
							</span>
						</div>
						<p class="description"><?php echo esc_html( __( 'Savings depend on each image: photos shrink much more than graphics that are already small. Try a level on a few images first ("Optimize now" in the Media Library) and compare them on the page. A new level applies to images optimized from now on; to apply it to images already optimized, undo them and optimize again.', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Maximum dimension (px)', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<input type="number" min="0" step="1" name="<?php echo esc_attr( $n ); ?>[max_dim]" value="<?php echo esc_attr( $o['max_dim'] ); ?>" class="small-text">
						<p class="description"><?php echo esc_html( __( 'Larger originals are resized to this width/height. 0 = no resizing.', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Options', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[auto]" value="1" <?php checked( $o['auto'], 1 ); ?>> <?php echo esc_html( __( 'Optimize new uploads automatically', 'patronis-image-optimizer' ) ); ?></label>
						<div class="patronis-io-sub-options">
							<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[upload_mode]" value="background" <?php checked( $o['upload_mode'], 'background' ); ?>> <?php echo esc_html( __( 'In the background, right after the upload (faster uploads)', 'patronis-image-optimizer' ) ); ?></label><br>
							<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[upload_mode]" value="sync" <?php checked( $o['upload_mode'], 'sync' ); ?>> <?php echo esc_html( __( 'During the upload', 'patronis-image-optimizer' ) ); ?></label>
							<p class="description"><?php echo esc_html( __( 'In the background, an image inserted into a page before its conversion finishes is fixed automatically: the database is updated after the conversion and every save of a page rewrites old image URLs. In "Replace originals" mode the originals of new uploads are deleted 24 hours later, after a final database check.', 'patronis-image-optimizer' ) ); ?></p>
						</div>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[cron_auto]" value="1" <?php checked( $o['cron_auto'], 1 ); ?>> <?php echo esc_html( __( 'Automatic hourly conversion of images left behind (imports, FTP, uploads made while the plugin was off)', 'patronis-image-optimizer' ) ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[skip_larger]" value="1" <?php checked( $o['skip_larger'], 1 ); ?>> <?php echo esc_html( __( 'Skip an image if the result is larger than the original', 'patronis-image-optimizer' ) ); ?></label>
					</td>
				</tr>
			</table>

			<h2><?php echo esc_html( __( 'Database & compatibility', 'patronis-image-optimizer' ) ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Update paths in', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[db_posts]" value="1" <?php checked( $o['db_posts'], 1 ); ?>> <?php echo esc_html( __( 'Content (posts, pages, products, builder templates)', 'patronis-image-optimizer' ) ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[db_postmeta]" value="1" <?php checked( $o['db_postmeta'], 1 ); ?>> <?php echo esc_html( __( 'Post meta (Elementor data, custom fields, SEO)', 'patronis-image-optimizer' ) ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[db_options]" value="1" <?php checked( $o['db_options'], 1 ); ?>> <?php echo esc_html( __( 'Options (theme settings, widgets, Divi & tagDiv options)', 'patronis-image-optimizer' ) ); ?></label><br>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[db_termmeta]" value="1" <?php checked( $o['db_termmeta'], 1 ); ?>> <?php echo esc_html( __( 'Term meta (category images)', 'patronis-image-optimizer' ) ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Caches', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[clear_caches]" value="1" <?php checked( $o['clear_caches'], 1 ); ?>> <?php echo esc_html( __( 'Clear Elementor / Divi / tagDiv CSS and page caches after changes', 'patronis-image-optimizer' ) ); ?></label>
						<p class="description"><?php echo esc_html( __( 'During bulk optimization the caches are cleared once, when the run finishes, is paused or cancelled.', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo esc_html( __( 'Images per set', 'patronis-image-optimizer' ) ); ?></th>
					<td>
						<input type="number" min="1" max="20" name="<?php echo esc_attr( $n ); ?>[batch]" value="<?php echo esc_attr( $o['batch'] ); ?>" class="small-text">
						<p class="description"><?php echo esc_html( __( 'Lower it if the server times out (AVIF is slow).', 'patronis-image-optimizer' ) ); ?></p>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save settings', 'patronis-image-optimizer' ) ); ?>
		</form>
		<?php
	}

	private function render_server() {
		$editor   = function_exists( '_wp_image_editor_choose' ) ? _wp_image_editor_choose( array( 'path' => '' ) ) : '';
		$uploads  = wp_get_upload_dir();
		$builders = Patronis_IO_Compat::builders();
		$yes      = '<span class="patronis-io-yes">✔ ' . esc_html( __( 'Yes', 'patronis-image-optimizer' ) ) . '</span>';
		$no       = '<span class="patronis-io-no">✖ ' . esc_html( __( 'No', 'patronis-image-optimizer' ) ) . '</span>';

		$rows = array(
			'PHP'                                      => esc_html( PHP_VERSION ),
			'WordPress'                                => esc_html( get_bloginfo( 'version' ) ),
			__( 'Image library', 'patronis-image-optimizer' )                => esc_html( $editor ? $editor : '—' ),
			'Imagick'                                  => class_exists( 'Imagick' ) ? $yes : $no,
			'GD'                                       => function_exists( 'gd_info' ) ? $yes : $no,
			__( 'WebP support', 'patronis-image-optimizer' )                 => Patronis_IO_Settings::supports( 'image/webp' ) ? $yes : $no,
			__( 'AVIF support', 'patronis-image-optimizer' )                 => Patronis_IO_Settings::supports( 'image/avif' ) ? $yes : $no . ' <small>' . esc_html( __( '(requires WordPress 6.5+ and Imagick/GD with AVIF)', 'patronis-image-optimizer' ) ) . '</small>',
			__( 'Memory limit', 'patronis-image-optimizer' )                 => esc_html( ini_get( 'memory_limit' ) ),
			__( 'Uploads folder writable', 'patronis-image-optimizer' )      => wp_is_writable( $uploads['basedir'] ) ? $yes : $no,
			'Elementor'                                => $builders['elementor'] ? $yes . ' ' . esc_html( __( 'detected', 'patronis-image-optimizer' ) ) : '—',
			'Divi'                                     => $builders['divi'] ? $yes . ' ' . esc_html( __( 'detected', 'patronis-image-optimizer' ) ) : '—',
			'tagDiv Composer'                          => $builders['tagdiv'] ? $yes . ' ' . esc_html( __( 'detected', 'patronis-image-optimizer' ) ) : '—',
			__( 'Background endpoint (REST)', 'patronis-image-optimizer' )   => '<code>' . esc_html( Patronis_IO_Background::rest_url() ) . '</code>',
			__( 'Next hourly cron run', 'patronis-image-optimizer' )         => ( $next = wp_next_scheduled( Patronis_IO_Background::CRON_HOOK ) ) ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'd/m/Y H:i' ) ) : $no,
			'WP-Cron'                                  => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? esc_html( __( 'disabled (a server cron job is needed)', 'patronis-image-optimizer' ) ) : $yes,
			__( 'New uploads waiting', 'patronis-image-optimizer' )          => esc_html( (string) Patronis_IO_Background::upload_queue_count() ),
			__( 'Originals waiting for deletion', 'patronis-image-optimizer' ) => esc_html( (string) Patronis_IO_Optimizer::delete_queue_count() ),
		);
		?>
		<table class="widefat striped patronis-io-server">
			<tbody>
			<?php foreach ( $rows as $k => $v ) : ?>
				<tr><th><?php echo esc_html( $k ); ?></th><td><?php echo wp_kses_post( $v ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php echo esc_html( __( 'How builder compatibility works', 'patronis-image-optimizer' ) ); ?></h2>
		<ul class="patronis-io-list">
			<li><strong>Elementor:</strong> <?php echo esc_html( __( 'updates the JSON in _elementor_data (escaped URLs), page & kit settings, and regenerates the Elementor CSS files.', 'patronis-image-optimizer' ) ); ?></li>
			<li><strong>Divi:</strong> <?php echo esc_html( __( 'updates shortcodes (Divi 4), block JSON (Divi 5), Theme Builder layouts, Divi theme options and clears the et-cache.', 'patronis-image-optimizer' ) ); ?></li>
			<li><strong>tagDiv Composer:</strong> <?php echo esc_html( __( 'updates shortcodes, base64-encoded attributes (tdc_css backgrounds), Cloud Library templates and theme options.', 'patronis-image-optimizer' ) ); ?></li>
		</ul>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Media Library                                                       */
	/* ------------------------------------------------------------------ */

	public function media_column( $cols ) {
		if ( ! current_user_can( self::single_cap() ) ) {
			return $cols;
		}
		$cols['patronis_io'] = 'Patronis Optimizer';
		return $cols;
	}

	public function media_column_content( $col, $id ) {
		if ( 'patronis_io' === $col ) {
			echo $this->status_html( $id ); // phpcs:ignore
		}
	}

	public function attachment_field( $fields, $post ) {
		if ( ! current_user_can( self::single_cap() ) ) {
			return $fields;
		}
		if ( wp_attachment_is_image( $post->ID ) || get_post_meta( $post->ID, '_patronis_io', true ) ) {
			$fields['patronis_io'] = array(
				'label' => 'Patronis Optimizer',
				'input' => 'html',
				'html'  => $this->status_html( $post->ID ),
			);
		}
		return $fields;
	}

	public function status_html( $id ) {
		$id     = (int) $id;
		$status = get_post_meta( $id, '_patronis_io_status', true );
		$info   = get_post_meta( $id, '_patronis_io', true );
		$out    = '<div class="patronis-io-status" data-id="' . esc_attr( $id ) . '">';

		if ( 'done' === $status && is_array( $info ) ) {
			$fmt = 'original' === $info['format'] ? __( 'compressed', 'patronis-image-optimizer' ) : '→ ' . strtoupper( str_replace( 'image/', '', $info['format'] ) );
			$pct = $info['before'] > 0 ? round( 100 - ( $info['after'] / $info['before'] * 100 ) ) : 0;
			$out .= '<span class="patronis-io-badge ok">✔ ' . esc_html( $fmt ) . '</span> ';
			$out .= '<span class="patronis-io-meta">−' . esc_html( $pct ) . '% (' . esc_html( size_format( max( 0, $info['before'] - $info['after'] ), 1 ) ) . ')</span>';
			if ( ! empty( $info['delete_pending'] ) ) {
				$out .= '<br><span class="patronis-io-meta">' . esc_html( __( 'Original will be deleted after the 24h check', 'patronis-image-optimizer' ) ) . '</span>';
			}
			if ( 'keep' === $info['mode'] && current_user_can( self::single_cap() ) && current_user_can( 'edit_post', $id ) ) {
				$out .= '<br><button type="button" class="button-link patronis-io-btn" data-act="restore" data-id="' . esc_attr( $id ) . '">' . esc_html( __( 'Restore original', 'patronis-image-optimizer' ) ) . '</button>';
			}
		} else {
			$mime = get_post_mime_type( $id );
			$can  = in_array( $mime, Patronis_IO_Settings::source_mimes(), true );
			if ( 'queued' === $status || 'processing' === $status ) {
				$out .= '<span class="patronis-io-badge warn">' . esc_html( 'queued' === $status ? __( 'Queued', 'patronis-image-optimizer' ) : __( 'Converting…', 'patronis-image-optimizer' ) ) . '</span> <span class="patronis-io-meta">' . esc_html( __( 'background conversion', 'patronis-image-optimizer' ) ) . '</span></div>';
				return $out;
			} elseif ( 'restored' === $status ) {
				$out .= '<span class="patronis-io-badge skip">' . esc_html( __( 'Restored', 'patronis-image-optimizer' ) ) . '</span> <span class="patronis-io-meta">' . esc_html( __( 'original in use', 'patronis-image-optimizer' ) ) . '</span>';
			} elseif ( 'skipped' === $status || 'error' === $status ) {
				$msg  = (string) get_post_meta( $id, '_patronis_io_error', true );
				$cls  = 'error' === $status ? 'err' : 'skip';
				$lbl  = 'error' === $status ? __( 'Error', 'patronis-image-optimizer' ) : __( 'Skipped', 'patronis-image-optimizer' );
				$out .= '<span class="patronis-io-badge ' . $cls . '">' . esc_html( $lbl ) . '</span> <span class="patronis-io-meta">' . esc_html( $msg ) . '</span>';
			} elseif ( $can ) {
				$out .= '<span class="patronis-io-meta">' . esc_html( __( 'Not optimized', 'patronis-image-optimizer' ) ) . '</span>';
			} else {
				$out .= '<span class="patronis-io-meta">—</span>';
			}
			if ( $can && current_user_can( self::single_cap() ) && current_user_can( 'edit_post', $id ) ) {
				$out .= '<br><button type="button" class="button button-small patronis-io-btn" data-act="optimize" data-id="' . esc_attr( $id ) . '">' . esc_html( __( 'Optimize now', 'patronis-image-optimizer' ) ) . '</button>';
			}
		}
		$out .= '</div>';
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * "Optimize now" / "Undo" rewrite references across the whole database, so
	 * by default only administrators may run them.
	 */
	public static function single_cap() {
		return (string) apply_filters( 'patronis_io_single_capability', 'manage_options' );
	}

	private function check( $cap = 'manage_options' ) {
		check_ajax_referer( 'patronis_io', 'nonce' );
		if ( ! current_user_can( $cap ) ) {
			Patronis_IO_Logger::warning( 'permission_denied', 'AJAX request without permission.', array( 'action' => current_action(), 'user' => get_current_user_id() ) );
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'patronis-image-optimizer' ) ), 403 );
		}
	}

	public function ajax_done_list() {
		$this->check();
		$page   = isset( $_POST['page'] ) ? (int) $_POST['page'] : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		$search = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		$run    = isset( $_POST['run'] ) ? sanitize_text_field( wp_unslash( $_POST['run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		$run    = ( Patronis_IO_Optimizer::FAILED_VIEW === $run || preg_match( '/^[a-z_]{1,20}-\d{8,10}$/', $run ) ) ? $run : '';
		$data   = Patronis_IO_Optimizer::done_list( $page, 20, $search, $run );
		$data['run']    = $run;
		$data['runs']   = Patronis_IO_Optimizer::runs();
		$data['failed'] = Patronis_IO_Optimizer::run_count( Patronis_IO_Optimizer::FAILED_VIEW );
		wp_send_json_success( $data );
	}

	public function ajax_bg() {
		$this->check();
		$act = isset( $_POST['act'] ) ? sanitize_key( wp_unslash( $_POST['act'] ) ) : 'status'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		$res = null;
		switch ( $act ) {
			case 'start':
				$res = Patronis_IO_Background::start();
				break;
			case 'pause':
				$res = Patronis_IO_Background::pause();
				break;
			case 'resume':
				$res = Patronis_IO_Background::resume();
				break;
			case 'cancel':
				$res = Patronis_IO_Background::cancel();
				break;
			case 'restore':
				$ids = isset( $_POST['ids'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in check(); every value is cast to int.
				$ids = array_slice( $ids, 0, 5000 );
				$res = Patronis_IO_Background::start_restore( $ids );
				break;
			case 'restore_run':
				$run = isset( $_POST['run'] ) ? sanitize_text_field( wp_unslash( $_POST['run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check().
				$res = Patronis_IO_Background::start_restore_run( $run );
				break;
			case 'tick':
				// Sent by the open admin page next to (not inside) the status poll:
				// a stalled run may convert a set here, so the status reply never waits for it.
				Patronis_IO_Background::nudge();
				wp_send_json_success();
				break;
			default:
				// status: read only, answers immediately.
				break;
		}
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$stats              = Patronis_IO_Optimizer::stats();
		$stats['saved_fmt'] = size_format( $stats['saved'], 1 ) ? size_format( $stats['saved'], 1 ) : '0 B';
		wp_send_json_success(
			array(
				'bg'    => Patronis_IO_Background::public_state(),
				'stats' => $stats,
			)
		);
	}

	public function ajax_single() {
		check_ajax_referer( 'patronis_io', 'nonce' );
		$id  = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		$act = isset( $_POST['act'] ) && 'restore' === $_POST['act'] ? 'restore' : 'optimize'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		if ( ! $id || 'attachment' !== get_post_type( $id ) || ! current_user_can( self::single_cap() ) || ! current_user_can( 'edit_post', $id ) ) {
			Patronis_IO_Logger::warning( 'permission_denied', 'Single action without permission.', array( 'act' => $act, 'user' => get_current_user_id() ), $id );
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'patronis-image-optimizer' ) ), 403 );
		}

		if ( 'restore' === $act ) {
			$r = Patronis_IO_Optimizer::instance()->restore( $id );
		} else {
			$r = Patronis_IO_Optimizer::instance()->process( $id, array( 'trigger' => 'single' ) );
		}
		if ( 'error' === $r['status'] ) {
			wp_send_json_error(
				array(
					'message' => $r['message'],
					'html'    => $this->status_html( $id ),
				)
			);
		}
		wp_send_json_success(
			array(
				'status'  => $r['status'],
				'message' => $r['message'],
				'html'    => $this->status_html( $id ),
			)
		);
	}

	public function ajax_reset() {
		$this->check();
		$status = isset( $_POST['status'] ) && 'skipped' === $_POST['status'] ? 'skipped' : 'error'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		$n      = Patronis_IO_Optimizer::reset_status( $status );
		Patronis_IO_Logger::info( 'reset_status', sprintf( 'Reset %d %s image(s) for retry.', $n, $status ) );
		$stats  = Patronis_IO_Optimizer::stats();
		$stats['saved_fmt'] = size_format( $stats['saved'], 1 ) ? size_format( $stats['saved'], 1 ) : '0 B';
		wp_send_json_success(
			array(
				'count' => $n,
				'stats' => $stats,
			)
		);
	}

	public function ajax_clear_caches() {
		$this->check();
		delete_option( Patronis_IO_Compat::PENDING_OPTION );
		Patronis_IO_Compat::clear_all();
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ */
	/* Dashboard                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Banner for the WPat plugins, bundled with this version (no remote content):
	 * text, colours and artwork are all local; only the link goes to patronis.gr.
	 * Update it with a new plugin release.
	 */
	private function render_promo_banner() {
		if ( $this->promo_hidden() ) {
			return;
		}
		$url   = add_query_arg(
			array(
				'utm_source'   => 'patronis-image-optimizer',
				'utm_medium'   => 'plugin-banner',
				'utm_campaign' => 'wpat-plugins',
			),
			'https://patronis.gr/plugins/'
		);
		$items = array(
			array( 'WPat Cache', 'cache' ),
			array( 'WPat Advanced Search', 'search' ),
			array( 'WPat Geo Access Control', 'shield' ),
			array( 'WPat B2B', 'b2b' ),
			array( 'WPat Banners', 'banner' ),
			array( 'WPat Find and Replace', 'replace' ),
			array( 'WPat Design Improver', 'design' ),
			array( 'WPat Variation Swatches', 'swatch' ),
		);
		$icons = array(
			'cache'   => '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
			'search'  => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/>',
			'shield'  => '<path d="M12 2 4 5v6c0 5 3.4 9.4 8 11 4.6-1.6 8-6 8-11V5z"/><path d="m8.5 12 2.5 2.5 4.5-5"/>',
			'b2b'     => '<path d="M3 21V8l6-4v17M9 21V4l12 5v12M3 21h18"/><path d="M13 12h4M13 16h4"/>',
			'banner'  => '<rect x="3" y="5" width="18" height="11" rx="1.5"/><path d="M7 20h10M9 9l2.5 2.5L15 8"/>',
			'replace' => '<path d="M4 7h11l-3-3M20 17H9l3 3"/>',
			'design'  => '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="5" rx="1.5"/><rect x="13" y="10" width="8" height="11" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/>',
			'swatch'  => '<circle cx="7" cy="12" r="3.5"/><circle cx="17" cy="7" r="3.5"/><circle cx="17" cy="17" r="3.5"/>',
		);
		?>
		<div class="patronis-io-promo" lang="<?php echo esc_attr( Patronis_IO_I18n::lang() ); ?>">
		<a class="patronis-io-promo-link" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer">
			<span class="patronis-io-promo-text">
				<span class="patronis-io-promo-eyebrow"><?php echo esc_html( __( 'From the makers of Patronis Image Optimizer', 'patronis-image-optimizer' ) ); ?></span>
				<span class="patronis-io-promo-title"><?php echo esc_html( __( 'Faster, safer WordPress & WooCommerce sites with WPat plugins', 'patronis-image-optimizer' ) ); ?></span>
				<span class="patronis-io-promo-sub"><?php echo esc_html( __( 'Full-page caching, live product search, geo & IP protection, B2B wholesale, banners, site-wide find & replace and more. Most come with a free version.', 'patronis-image-optimizer' ) ); ?></span>
				<span class="patronis-io-promo-cta"><?php echo esc_html( __( 'Explore WPat plugins', 'patronis-image-optimizer' ) ); ?> <span aria-hidden="true">→</span></span>
			</span>
			<span class="patronis-io-promo-grid" aria-hidden="true">
				<?php foreach ( $items as $it ) : ?>
					<span class="patronis-io-promo-tile">
						<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><?php echo $icons[ $it[1] ]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG markup defined above. ?></svg>
						<span><?php echo esc_html( preg_replace( '/^WPat /', '', $it[0] ) ); ?></span>
					</span>
				<?php endforeach; ?>
			</span>
			<span class="screen-reader-text"><?php echo esc_html( __( '(opens in a new tab)', 'patronis-image-optimizer' ) ); ?></span>
		</a>
		<button type="button" class="patronis-io-promo-close" title="<?php echo esc_attr( __( 'Hide this banner. It stays hidden for your user account.', 'patronis-image-optimizer' ) ); ?>" aria-label="<?php echo esc_attr( __( 'Hide this banner', 'patronis-image-optimizer' ) ); ?>"><span aria-hidden="true">&times;</span></button>
		</div>
		<?php
	}

	/** Whether the current user has hidden the WPat banner. */
	private function promo_hidden() {
		return self::PROMO_ID === get_user_meta( get_current_user_id(), 'patronis_io_promo_hidden', true );
	}

	public function ajax_promo_hide() {
		$this->check();
		update_user_meta( get_current_user_id(), 'patronis_io_promo_hidden', self::PROMO_ID );
		wp_send_json_success();
	}

	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		Patronis_IO_Feed::schedule_if_stale();
		$feed          = Patronis_IO_Feed::get();
		$feed_status   = Patronis_IO_Feed::status();
		$announcements = Patronis_IO_Feed::visible_announcements( $feed );
		$stats         = Patronis_IO_Optimizer::stats();
		$bg            = Patronis_IO_Background::public_state();
		$target        = Patronis_IO_Settings::target_mime();
		$installed     = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			$installed[] = strtolower( dirname( $file ) );
		}
		$t = array( 'Patronis_IO_Feed', 't' );
		?>
		<div class="wrap patronis-io-wrap">
			<?php $this->render_header( __( 'Free image optimization by Patronis Web Services.', 'patronis-image-optimizer' ) ); ?>

			<div class="patronis-io-dash-hero">
				<div class="patronis-io-cards patronis-io-cards-4">
					<div class="patronis-io-card ok"><span class="patronis-io-num"><?php echo esc_html( number_format_i18n( $stats['done'] ) ); ?></span><span><?php echo esc_html( __( 'Optimized', 'patronis-image-optimizer' ) ); ?></span></div>
					<div class="patronis-io-card"><span class="patronis-io-num"><?php echo esc_html( number_format_i18n( $stats['pending'] ) ); ?></span><span><?php echo esc_html( __( 'Pending', 'patronis-image-optimizer' ) ); ?></span><span class="patronis-io-types"><span><?php echo wp_kses( $this->types_html( $stats ), array( 'span' => array( 'class' => true, 'title' => true ) ) ); ?></span><span class="patronis-io-type-note"><?php echo esc_html( $this->types_note( $stats ) ); ?></span></span></div>
					<div class="patronis-io-card ok"><span class="patronis-io-num"><?php echo esc_html( size_format( $stats['saved'], 1 ) ? size_format( $stats['saved'], 1 ) : '0 B' ); ?></span><span><?php echo esc_html( __( 'Space saved', 'patronis-image-optimizer' ) ); ?></span></div>
					<div class="patronis-io-card"><span class="patronis-io-num patronis-io-num-sm"><?php echo esc_html( null === $target ? __( 'Compression only (same format)', 'patronis-image-optimizer' ) : ( $target ? strtoupper( str_replace( 'image/', '', $target ) ) : '—' ) ); ?></span><span><?php echo esc_html( __( 'Output format', 'patronis-image-optimizer' ) ); ?></span></div>
				</div>
				<p class="patronis-io-actions">
					<a class="button button-primary" href="<?php echo esc_url( $this->page_url( 'bulk' ) ); ?>"><?php echo esc_html( 'running' === $bg['status'] ? __( 'Running in the background', 'patronis-image-optimizer' ) . ' – ' . $bg['pct'] . '%' : __( 'Bulk optimization', 'patronis-image-optimizer' ) ); ?></a>
					<a class="button" href="<?php echo esc_url( $this->page_url( 'settings' ) ); ?>"><?php echo esc_html( __( 'Settings', 'patronis-image-optimizer' ) ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::DIAG_SLUG ) ); ?>">Diagnostics</a>
				</p>
			</div>

			<?php $this->render_promo_banner(); ?>

			<?php if ( ! Patronis_IO_Feed::enabled() ) : ?>
				<div class="patronis-io-optin">
					<h2><?php echo esc_html( __( 'News and more WPat plugins', 'patronis-image-optimizer' ) ); ?></h2>
					<p><?php echo esc_html( __( 'Would you like to see announcements from Patronis Web Services and our other WordPress plugins here?', 'patronis-image-optimizer' ) ); ?></p>
					<p class="patronis-io-meta"><?php echo esc_html( __( 'If you turn this on, this site downloads a public list (announcements, plugin names, descriptions and images) from patronis.gr when you open this Dashboard, at most once every 12 hours. Nothing about your site or its visitors is sent. You can turn it off at any time in Settings.', 'patronis-image-optimizer' ) ); ?></p>
					<p class="patronis-io-actions">
						<button type="button" class="button button-primary" id="patronis-io-optin"><?php echo esc_html( __( 'Yes, show them', 'patronis-image-optimizer' ) ); ?></button>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $announcements ) : ?>
				<h2 class="patronis-io-dash-h"><?php echo esc_html( __( 'Announcements', 'patronis-image-optimizer' ) ); ?> <span class="patronis-io-meta">Patronis Web Services</span></h2>
				<div class="patronis-io-news">
					<?php foreach ( $announcements as $a ) : ?>
						<div class="patronis-io-news-item type-<?php echo esc_attr( 'security' === $a['type'] ? 'warning' : $a['type'] ); ?>">
							<button type="button" class="patronis-io-dismiss" aria-label="<?php echo esc_attr( __( 'Dismiss', 'patronis-image-optimizer' ) ); ?>" data-id="<?php echo esc_attr( $a['id'] ); ?>">×</button>
							<?php if ( 'security' === $a['type'] ) : ?>
								<span class="patronis-io-badge warn"><?php echo esc_html( __( 'Important', 'patronis-image-optimizer' ) ); ?></span>
							<?php endif; ?>
							<h3><?php echo esc_html( call_user_func( $t, $a['title'] ) ); ?></h3>
							<?php if ( '' !== trim( wp_strip_all_tags( $a['body'] ) ) ) : ?>
								<div class="patronis-io-news-body"><?php echo wp_kses_post( $a['body'] ); // already reduced by Patronis_IO_Feed::safe_html(). ?></div>
							<?php elseif ( call_user_func( $t, $a['text'] ) ) : ?>
								<p><?php echo esc_html( call_user_func( $t, $a['text'] ) ); ?></p>
							<?php endif; ?>
							<?php if ( $a['url'] ) : ?>
								<a class="button" href="<?php echo esc_url( $a['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( call_user_func( $t, $a['button'] ) ? call_user_func( $t, $a['button'] ) : __( 'Read more', 'patronis-image-optimizer' ) ); ?></a>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php
			$plugins = array_filter(
				$feed['plugins'],
				function ( $p ) {
					return 'patronis-image-optimizer' !== $p['slug']; // the paid WPat Image Optimizer is shown (upgrade path).
				}
			);
			if ( $plugins ) :
				?>
				<h2 class="patronis-io-dash-h"><?php echo esc_html( __( 'More WPat plugins', 'patronis-image-optimizer' ) ); ?>
					<a class="patronis-io-meta" href="https://patronis.gr/plugins/" target="_blank" rel="noopener noreferrer">patronis.gr/plugins</a>
					<?php if ( Patronis_IO_Feed::enabled() ) : ?>
						<button type="button" class="button-link patronis-io-feed-refresh"><?php echo esc_html( __( 'Refresh', 'patronis-image-optimizer' ) ); ?></button>
					<?php endif; ?>
				</h2>
				<div class="patronis-io-plugins">
					<?php foreach ( $plugins as $p ) : ?>
						<?php
						$base         = preg_replace( '/-pro$/', '', $p['slug'] );
						$is_installed = (bool) array_intersect( array( $p['slug'], $base, $base . '-pro' ), $installed );
						$fl           = Patronis_IO_I18n::lang();
						$features     = ! empty( $p['features'][ $fl ] ) ? $p['features'][ $fl ] : ( ! empty( $p['features']['en'] ) ? $p['features']['en'] : (array) ( $p['features']['el'] ?? array() ) );
						$free_label   = call_user_func( $t, $p['free_label'] );
						?>
						<div class="patronis-io-plugin">
							<?php if ( $p['image'] ) : ?>
								<a class="patronis-io-plugin-img" href="<?php echo esc_url( $p['url'] ); ?>" target="_blank" rel="noopener noreferrer" tabindex="-1">
									<img src="<?php echo esc_url( $p['image'] ); ?>" alt="<?php echo esc_attr( $p['name'] ); ?>" loading="lazy" referrerpolicy="no-referrer">
								</a>
							<?php endif; ?>
							<div class="patronis-io-plugin-body">
								<?php if ( call_user_func( $t, $p['category'] ) ) : ?>
									<span class="patronis-io-plugin-cat"><?php echo esc_html( call_user_func( $t, $p['category'] ) ); ?></span>
								<?php endif; ?>
								<h3><?php echo esc_html( $p['name'] ); ?>
									<?php if ( $is_installed ) : ?>
										<span class="patronis-io-badge ok"><?php echo esc_html( __( 'Installed', 'patronis-image-optimizer' ) ); ?></span>
									<?php endif; ?>
								</h3>
								<?php if ( call_user_func( $t, $p['tagline'] ) ) : ?>
									<p class="patronis-io-plugin-tag"><?php echo esc_html( call_user_func( $t, $p['tagline'] ) ); ?></p>
								<?php endif; ?>
								<?php if ( call_user_func( $t, $p['desc'] ) ) : ?>
									<p class="patronis-io-plugin-desc"><?php echo esc_html( call_user_func( $t, $p['desc'] ) ); ?></p>
								<?php endif; ?>
								<?php if ( $features ) : ?>
									<ul class="patronis-io-plugin-features">
										<?php foreach ( $features as $f ) : ?>
											<li><?php echo esc_html( $f ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>
								<?php if ( call_user_func( $t, $p['price'] ) ) : ?>
									<p class="patronis-io-plugin-price"><?php echo esc_html( call_user_func( $t, $p['price'] ) ); ?></p>
								<?php endif; ?>
								<p class="patronis-io-plugin-buttons">
									<a class="button button-primary" href="<?php echo esc_url( $p['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( __( 'View plugin', 'patronis-image-optimizer' ) ); ?></a>
									<?php if ( $p['free_url'] ) : ?>
										<a class="button" href="<?php echo esc_url( $p['free_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( 'Free version available' === $free_label || '' === $free_label ? __( 'Free version available', 'patronis-image-optimizer' ) : $free_label ); ?></a>
									<?php endif; ?>
								</p>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<p class="patronis-io-feed-source patronis-io-meta">
				<?php
				if ( 'remote' === $feed_status['source'] ) {
					/* translators: %s: date and time of the last update. */
					echo esc_html( sprintf( __( 'Updated from patronis.gr: %s', 'patronis-image-optimizer' ), wp_date( 'd/m/Y H:i', $feed_status['time'] ) ) );
				} elseif ( 'local' === $feed_status['source'] ) {
					echo esc_html( __( 'Read directly from WPat Plugin Licences on this site.', 'patronis-image-optimizer' ) );
				} elseif ( 'bundled' === $feed_status['source'] ) {
					echo esc_html( __( 'Showing the copy included in the plugin: patronis.gr has not been read yet.', 'patronis-image-optimizer' ) );
					if ( $feed_status['error'] ) {
						echo ' ' . esc_html( __( 'Last error', 'patronis-image-optimizer' ) . ': ' . $feed_status['error'] );
					}
				}
				?>
			</p>
			<p class="patronis-io-dash-foot">© Patronis Web Services · <a href="https://patronis.gr/" target="_blank" rel="noopener noreferrer">patronis.gr</a></p>
		</div>
		<?php
	}

	public function ajax_feed_refresh() {
		$this->check();
		wp_send_json_success( Patronis_IO_Feed::manual_refresh() );
	}

	/** The administrator's explicit consent for the patronis.gr list (opt-in). */
	public function ajax_feed_optin() {
		$this->check();
		update_option( Patronis_IO_Settings::OPTION, array_merge( Patronis_IO_Settings::all(), array( 'remote_news' => 1 ) ) );
		Patronis_IO_Settings::flush_cache();
		Patronis_IO_Logger::info( 'feed_optin', 'Announcements from patronis.gr turned on by the administrator.', array( 'user' => get_current_user_id() ) );
		if ( ! Patronis_IO_Feed::is_local() ) {
			Patronis_IO_Feed::refresh();
		}
		wp_send_json_success();
	}

	public function ajax_dismiss() {
		$this->check();
		Patronis_IO_Feed::dismiss( isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check() / check_ajax_referer().
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ */
	/* Diagnostics                                                         */
	/* ------------------------------------------------------------------ */

	public function render_diagnostics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$level   = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen parameter.
		$counts  = Patronis_IO_Logger::counts();
		$entries = Patronis_IO_Logger::entries( $level, 300 );
		$base    = admin_url( 'admin.php?page=' . self::DIAG_SLUG );
		$levels  = array(
			''        => __( 'All', 'patronis-image-optimizer' ) . ' (' . $counts['total'] . ')',
			'error'   => __( 'Errors', 'patronis-image-optimizer' ) . ' (' . $counts['error'] . ')',
			'warning' => __( 'Warnings', 'patronis-image-optimizer' ) . ' (' . $counts['warning'] . ')',
			'info'    => 'Info (' . $counts['info'] . ')',
		);
		?>
		<div class="wrap patronis-io-wrap">
			<?php $this->render_header( __( 'Diagnostics: every action of the plugin from the last 24 hours. Export the JSON and give it to an AI model to find the cause of a problem.', 'patronis-image-optimizer' ) ); ?>

			<?php if ( isset( $_GET['cleared'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only. ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( __( 'Diagnostic entries deleted.', 'patronis-image-optimizer' ) ); ?></p></div>
			<?php endif; ?>

			<div class="patronis-io-panel patronis-io-panel-top">
				<div class="patronis-io-cards patronis-io-cards-3">
					<div class="patronis-io-card"><span class="patronis-io-num"><?php echo esc_html( number_format_i18n( $counts['total'] ) ); ?></span><span><?php echo esc_html( __( 'Entries (24h)', 'patronis-image-optimizer' ) ); ?></span></div>
					<div class="patronis-io-card err"><span class="patronis-io-num"><?php echo esc_html( number_format_i18n( $counts['error'] ) ); ?></span><span><?php echo esc_html( __( 'Errors', 'patronis-image-optimizer' ) ); ?></span></div>
					<div class="patronis-io-card warn"><span class="patronis-io-num"><?php echo esc_html( number_format_i18n( $counts['warning'] ) ); ?></span><span><?php echo esc_html( __( 'Warnings', 'patronis-image-optimizer' ) ); ?></span></div>
				</div>

				<p class="patronis-io-actions">
					<a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=patronis_io_diag_download' ), 'patronis_io_diag' ) ); ?>"><?php echo esc_html( __( 'Download JSON', 'patronis-image-optimizer' ) ); ?></a>
					<button type="button" class="button" id="patronis-io-diag-copy"><?php echo esc_html( __( 'Copy JSON', 'patronis-image-optimizer' ) ); ?></button>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="patronis-io-inline-form" id="patronis-io-diag-clear-form">
						<input type="hidden" name="action" value="patronis_io_diag_clear">
						<?php wp_nonce_field( 'patronis_io_diag' ); ?>
						<button type="submit" class="button patronis-io-danger" id="patronis-io-diag-clear"><?php echo esc_html( __( 'Clear entries', 'patronis-image-optimizer' ) ); ?></button>
					</form>
					<span class="patronis-io-state"></span>
				</p>
				<p class="description"><?php echo esc_html( __( 'The JSON contains the environment (PHP, WordPress, GD/Imagick, active plugins, theme), the plugin settings, statistics and all entries. Only the last 24 hours are kept.', 'patronis-image-optimizer' ) ); ?> <strong><?php echo esc_html( __( 'It contains technical details of the site: share it only with people or tools you trust, never publicly.', 'patronis-image-optimizer' ) ); ?></strong></p>

				<ul class="subsubsub patronis-io-filter">
					<?php
					$i = 0;
					foreach ( $levels as $k => $label ) :
						?>
						<li><?php echo $i++ ? ' | ' : ''; ?><a class="<?php echo $k === $level ? 'current' : ''; ?>" href="<?php echo esc_url( $k ? add_query_arg( 'level', $k, $base ) : $base ); ?>"><?php echo esc_html( $label ); ?></a></li>
					<?php endforeach; ?>
				</ul>

				<table class="widefat striped patronis-io-diag">
					<thead><tr>
						<th class="col-time"><?php echo esc_html( __( 'Time', 'patronis-image-optimizer' ) ); ?></th>
						<th class="col-level"><?php echo esc_html( __( 'Level', 'patronis-image-optimizer' ) ); ?></th>
						<th class="col-event"><?php echo esc_html( __( 'Event', 'patronis-image-optimizer' ) ); ?></th>
						<th class="col-obj">ID</th>
						<th><?php echo esc_html( __( 'Message', 'patronis-image-optimizer' ) ); ?></th>
					</tr></thead>
					<tbody>
					<?php if ( ! $entries ) : ?>
						<tr><td colspan="5"><?php echo esc_html( __( 'No entries in the last 24 hours.', 'patronis-image-optimizer' ) ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $entries as $e ) : ?>
						<?php
						$cls  = 'error' === $e->level ? 'err' : ( 'warning' === $e->level ? 'warn' : 'ok' );
						$ctx  = $e->context ? json_decode( $e->context, true ) : null;
						$time = get_date_from_gmt( $e->created, 'd/m H:i:s' );
						?>
						<tr>
							<td class="col-time"><?php echo esc_html( $time ); ?></td>
							<td class="col-level"><span class="patronis-io-badge <?php echo esc_attr( $cls ); ?>"><?php echo esc_html( $e->level ); ?></span></td>
							<td class="col-event"><code><?php echo esc_html( $e->event ); ?></code></td>
							<td class="col-obj">
								<?php if ( (int) $e->object_id ) : ?>
									<a href="<?php echo esc_url( (string) get_edit_post_link( (int) $e->object_id ) ); ?>">#<?php echo (int) $e->object_id; ?></a>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( $e->message ); ?>
								<?php if ( $e->context ) : ?>
									<details><summary><?php echo esc_html( __( 'Details', 'patronis-image-optimizer' ) ); ?></summary><pre><?php echo esc_html( null === $ctx ? $e->context : wp_json_encode( $ctx, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?></pre></details>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( count( $entries ) >= 300 ) : ?>
					<p class="description"><?php echo esc_html( __( 'Showing the latest 300 entries. The JSON export contains all of them.', 'patronis-image-optimizer' ) ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private function diag_json_string() {
		return wp_json_encode( Patronis_IO_Logger::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	public function ajax_diag_json() {
		$this->check();
		wp_send_json_success( array( 'json' => $this->diag_json_string() ) );
	}

	public function diag_download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( __( 'Permission denied.', 'patronis-image-optimizer' ) ), 403 );
		}
		check_admin_referer( 'patronis_io_diag' );
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$name = 'patronis-io-diagnostics-' . sanitize_file_name( (string) $host ) . '-' . gmdate( 'Ymd-His' ) . '.json';
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo $this->diag_json_string(); // phpcs:ignore
		exit;
	}

	public function diag_clear() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( __( 'Permission denied.', 'patronis-image-optimizer' ) ), 403 );
		}
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '' ) ) {
			wp_die( esc_html( __( 'Permission denied.', 'patronis-image-optimizer' ) ), 405 );
		}
		check_admin_referer( 'patronis_io_diag' );
		Patronis_IO_Logger::clear();
		Patronis_IO_Logger::info( 'log_cleared', 'Diagnostic entries cleared by user.', array( 'user' => get_current_user_id() ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::DIAG_SLUG . '&cleared=1' ) );
		exit;
	}

	public function ajax_stats() {
		$this->check();
		$stats              = Patronis_IO_Optimizer::stats();
		$stats['saved_fmt'] = size_format( $stats['saved'], 1 ) ? size_format( $stats['saved'], 1 ) : '0 B';
		wp_send_json_success( array( 'stats' => $stats ) );
	}
}
