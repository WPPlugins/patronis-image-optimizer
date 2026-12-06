<?php
/**
 * Patronis Web Services feed (Dashboard announcements & plugin presentations).
 *
 * Security model – remote content is treated as untrusted:
 *  - published by WPat Plugin Licences (≥ 1.1.35) on patronis.gr: its "Ειδοποιήσεις" and
 *    the public data of its WooCommerce products, through an anonymous, read-only endpoint. This plugin sends
 *    no installation ID, domain, version or licence data – it only reads;
 *  - fetched ONLY from https://patronis.gr (host allow-list, also for every link/image),
 *    with wp_safe_remote_get(), 5s timeout, max 256 KB, max 2 redirects;
 *  - fetched in the background (WP-Cron, every 12h) – never while an admin page loads;
 *  - nothing about the site is sent (generic User-Agent, no site URL, no tracking);
 *  - only plain text is kept (no HTML from the feed is ever rendered), lengths and
 *    counts are capped, everything is escaped again on output;
 *  - if the feed is unavailable or invalid, the bundled copy (assets/feed.json) is used;
 *  - can be switched off in Settings (then no request is ever made).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_Feed {

	const URL          = 'https://patronis.gr/wp-json/wpat-plugin-licences/v2/feed/wpat_image_optimizer';
	const CACHE_OPTION = 'patronis_io_feed';
	const TTL          = 12 * HOUR_IN_SECONDS;
	const RETRY        = HOUR_IN_SECONDS;
	const MAX_BYTES    = 262144;

	/** Hosts allowed for the feed itself and for every link / image in it. */
	public static function allowed_hosts() {
		return array( 'patronis.gr', 'www.patronis.gr' );
	}

	public static function enabled() {
		return (bool) Patronis_IO_Settings::get( 'remote_news' );
	}

	/**
	 * Called by the hourly cron: refresh when the cached copy is older than 12h.
	 */
	public static function maybe_refresh() {
		if ( ! self::enabled() ) {
			return;
		}
		if ( self::is_local() ) {
			return; // this site is patronis.gr itself: read directly, no request.
		}
		if ( self::is_stale() ) {
			self::refresh();
		}
	}

	public static function refresh() {
		if ( ! self::enabled() || self::is_local() ) { // opt-in: no request until the administrator turns it on.
			return;
		}
		$response = wp_safe_remote_get(
			self::URL,
			array(
				'timeout'             => 5,
				'redirection'         => 2,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => 'Patronis-Image-Optimizer/' . PATRONIS_IO_VERSION,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);

		$cache = get_option( self::CACHE_OPTION, array() );
		$cache = is_array( $cache ) ? $cache : array();
		$cache['checked'] = time();
		$cache['ok']      = false;
		$cache['url']     = self::URL;
		$cache['error']   = '';

		if ( is_wp_error( $response ) ) {
			$cache['error'] = $response->get_error_message();
			Patronis_IO_Logger::warning( 'feed_error', 'Patronis feed could not be fetched; the cached or bundled copy is used.', array( 'error' => $response->get_error_message(), 'url' => self::URL ) );
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = (string) wp_remote_retrieve_body( $response );
			$data = ( 200 === $code && strlen( $body ) < self::MAX_BYTES ) ? json_decode( $body, true, 8 ) : null;
			$clean = is_array( $data ) ? self::sanitize( $data ) : null;
			if ( $clean ) {
				$cache['data']    = $clean;
				$cache['fetched'] = time();
				$cache['ok']      = true;
				Patronis_IO_Logger::info( 'feed_updated', 'Patronis feed updated.', array( 'announcements' => count( $clean['announcements'] ), 'plugins' => count( $clean['plugins'] ) ) );
			} else {
				$cache['error'] = 'HTTP ' . $code;
				Patronis_IO_Logger::warning( 'feed_invalid', 'Patronis feed returned an invalid response; the cached or bundled copy is used.', array( 'http_code' => $code, 'bytes' => strlen( $body ) ) );
			}
		}
		update_option( self::CACHE_OPTION, $cache, false );
	}

	/**
	 * Data for the Dashboard (never triggers a request).
	 */
	public static function get() {
		if ( self::enabled() ) {
			if ( self::is_local() ) {
				$local = self::sanitize( json_decode( (string) wp_json_encode( WPat_Public_Feed::build( 'wpat_image_optimizer' ) ), true, 8 ) );
				if ( $local ) {
					return $local;
				}
			}
			$c = get_option( self::CACHE_OPTION, array() );
			if ( is_array( $c ) && ! empty( $c['data'] ) && is_array( $c['data'] ) && ( $c['url'] ?? '' ) === self::URL ) {
				$clean = self::sanitize( $c['data'] ); // re-validated on every read.
				if ( $clean ) {
					return $clean;
				}
			}
		}
		return self::bundled();
	}

	/**
	 * This site runs WPat Plugin Licences (it is patronis.gr): read its data directly,
	 * without an HTTP request to itself.
	 */
	public static function is_local() {
		return class_exists( 'WPat_Public_Feed' ) && method_exists( 'WPat_Public_Feed', 'build' );
	}

	public static function is_stale() {
		$c = get_option( self::CACHE_OPTION, array() );
		$c = is_array( $c ) ? $c : array();
		if ( ( $c['url'] ?? '' ) !== self::URL ) {
			return true; // never fetched from the current address.
		}
		$fresh_until = (int) ( $c['checked'] ?? 0 ) + ( ! empty( $c['ok'] ) ? self::TTL : self::RETRY );
		return time() >= $fresh_until;
	}

	/**
	 * Where the Dashboard data comes from (for the line under the plugin list).
	 *
	 * @return array source: local|remote|bundled|off, time, error
	 */
	public static function status() {
		if ( ! self::enabled() ) {
			return array( 'source' => 'off', 'time' => 0, 'error' => '' );
		}
		if ( self::is_local() ) {
			return array( 'source' => 'local', 'time' => time(), 'error' => '' );
		}
		$c = get_option( self::CACHE_OPTION, array() );
		$c = is_array( $c ) ? $c : array();
		$has = ! empty( $c['data'] ) && ( $c['url'] ?? '' ) === self::URL;
		return array(
			'source' => $has ? 'remote' : 'bundled',
			'time'   => $has ? (int) ( $c['fetched'] ?? 0 ) : 0,
			'error'  => ( $c['url'] ?? '' ) === self::URL ? sanitize_text_field( (string) ( $c['error'] ?? '' ) ) : '',
		);
	}

	/**
	 * Opening the Dashboard with old data: fetch in the background right away
	 * (never during the page load).
	 */
	public static function schedule_if_stale() {
		if ( self::enabled() && ! self::is_local() && self::is_stale() && ! wp_next_scheduled( 'patronis_io_feed_refresh' ) ) {
			wp_schedule_single_event( time(), 'patronis_io_feed_refresh' );
		}
	}

	public static function bundled() {
		$file = PATRONIS_IO_DIR . 'assets/feed.json';
		$data = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true, 8 ) : null; // phpcs:ignore
		$clean = is_array( $data ) ? self::sanitize( $data ) : null;
		return $clean ? $clean : array(
			'announcements' => array(),
			'plugins'       => array(),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Validation                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Strict whitelist sanitizer. Returns null if the structure is not valid.
	 */
	public static function sanitize( array $data ) {
		if ( ! isset( $data['plugins'] ) || ! is_array( $data['plugins'] ) ) {
			return null; // an empty list is valid (bundled copy has no plugins).
		}
		$out = array(
			'announcements' => array(),
			'plugins'       => array(),
		);

		foreach ( array_slice( (array) ( $data['announcements'] ?? array() ), 0, 20 ) as $a ) {
			if ( ! is_array( $a ) ) {
				continue;
			}
			$item = array(
				'id'            => substr( sanitize_key( (string) ( $a['id'] ?? '' ) ), 0, 64 ),
				'type'          => in_array( $a['type'] ?? '', array( 'info', 'new', 'offer', 'promotion', 'security' ), true ) ? ( 'promotion' === $a['type'] ? 'offer' : $a['type'] ) : 'info',
				'title'         => self::text( $a['title'] ?? '', 200 ),
				'text'          => self::text( $a['text'] ?? '', 600 ),
				'body'          => self::safe_html( is_string( $a['body'] ?? null ) ? $a['body'] : '' ),
				'button'        => self::text( $a['button'] ?? '', 40 ),
				'url'           => self::url( $a['url'] ?? '' ),
				'start'         => self::datetime( $a['start'] ?? '' ),
				'end'           => self::datetime( $a['end'] ?? '' ),
				'min_version'   => self::version( $a['min_version'] ?? '' ),
				'below_version' => self::version( $a['below_version'] ?? '' ),
			);
			if ( '' !== $item['id'] && ( $item['title']['el'] || $item['title']['en'] ) ) {
				$out['announcements'][] = $item;
			}
		}

		foreach ( array_slice( $data['plugins'], 0, 40 ) as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$item = array(
				'slug'       => substr( sanitize_key( (string) ( $p['slug'] ?? '' ) ), 0, 64 ),
				'name'       => substr( sanitize_text_field( (string) ( $p['name'] ?? '' ) ), 0, 80 ),
				'category'   => self::text( $p['category'] ?? '', 60 ),
				'tagline'    => self::text( $p['tagline'] ?? '', 140 ),
				'desc'       => self::text( $p['desc'] ?? '', 400 ),
				'features'   => self::lines( $p['features'] ?? array() ),
				'price'      => self::text( $p['price'] ?? '', 60 ),
				'free_label' => self::text( $p['free_label'] ?? '', 90 ),
				'url'        => self::url( $p['url'] ?? '' ),
				'free_url'   => self::url( $p['free_url'] ?? '' ),
				'image'      => self::url( $p['image'] ?? '', true ),
			);
			if ( '' !== $item['slug'] && '' !== $item['name'] && '' !== $item['url'] ) {
				$out['plugins'][] = $item;
			}
		}
		return $out;
	}

	/**
	 * Bilingual plain text: "text" or { "el": "...", "en": "..." }.
	 */
	private static function text( $v, $max ) {
		$clean = function ( $s ) use ( $max ) {
			$s = sanitize_text_field( wp_strip_all_tags( (string) $s ) );
			return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
		};
		if ( is_array( $v ) ) {
			return array(
				'el' => $clean( $v['el'] ?? '' ),
				'en' => $clean( $v['en'] ?? '' ),
			);
		}
		$s = $clean( is_scalar( $v ) ? $v : '' );
		return array(
			'el' => $s,
			'en' => $s,
		);
	}

	/**
	 * Notification text from WPat Licences (HTML written by the Patronis admin) –
	 * reduced to a minimal safe set: formatting, lists, http/https links in a new tab.
	 */
	public static function safe_html( $html ) {
		if ( '' === $html ) {
			return '';
		}
		$html    = substr( $html, 0, 20000 );
		$allowed = array(
			'a'      => array( 'href' => true ),
			'strong' => array(),
			'b'      => array(),
			'em'     => array(),
			'i'      => array(),
			'br'     => array(),
			'p'      => array(),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
		);
		$clean = wp_kses( $html, $allowed, array( 'http', 'https' ) );
		return (string) preg_replace( '/<a\s+href=/i', '<a target="_blank" rel="noopener noreferrer" href=', $clean );
	}

	/** Feature bullets: { "el": [..], "en": [..] } or a plain list; max 6 × 140 chars. */
	private static function lines( $v ) {
		$one = function ( $list ) {
			$out = array();
			foreach ( array_slice( is_array( $list ) ? $list : array(), 0, 6 ) as $x ) {
				$t = self::text( is_scalar( $x ) ? $x : '', 140 )['el'];
				if ( '' !== $t ) {
					$out[] = $t;
				}
			}
			return $out;
		};
		if ( is_array( $v ) && ( isset( $v['el'] ) || isset( $v['en'] ) ) ) {
			return array(
				'el' => $one( $v['el'] ?? array() ),
				'en' => $one( $v['en'] ?? array() ),
			);
		}
		$l = $one( $v );
		return array(
			'el' => $l,
			'en' => $l,
		);
	}

	private static function datetime( $v ) {
		$v = (string) $v;
		return preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $v ) ? $v : '';
	}

	private static function version( $v ) {
		$v = (string) $v;
		return preg_match( '/^\d+(\.\d+){0,3}$/', $v ) ? $v : '';
	}

	/**
	 * Announcements to show now on this site – decided locally (dates, this
	 * plugin's version, per-user dismissals). Nothing is sent anywhere.
	 */
	public static function visible_announcements( array $feed ) {
		$now       = gmdate( 'Y-m-d H:i:s' );
		$dismissed = self::dismissed();
		$out       = array();
		foreach ( $feed['announcements'] as $a ) {
			if ( ( $a['start'] && $a['start'] > $now ) || ( $a['end'] && $a['end'] < $now ) ) {
				continue;
			}
			if ( $a['min_version'] && version_compare( PATRONIS_IO_VERSION, $a['min_version'], '<' ) ) {
				continue;
			}
			if ( $a['below_version'] && ! version_compare( PATRONIS_IO_VERSION, $a['below_version'], '<' ) ) {
				continue;
			}
			if ( in_array( $a['id'], $dismissed, true ) ) { // every message can be dismissed (WordPress.org guideline 11).
				continue;
			}
			$out[] = $a;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return ( 'security' === $b['type'] ) <=> ( 'security' === $a['type'] );
			}
		);
		return $out;
	}

	/**
	 * Manual "Refresh" from the Dashboard (admins, at most once a minute).
	 */
	public static function manual_refresh() {
		if ( ! self::enabled() ) {
			return array( 'ok' => false, 'error' => '' );
		}
		if ( self::is_local() ) {
			return array( 'ok' => true, 'error' => '' );
		}
		if ( get_transient( 'patronis_io_feed_manual' ) ) {
			return array( 'ok' => false, 'error' => __( 'Please wait a minute before refreshing again.', 'patronis-image-optimizer' ) );
		}
		set_transient( 'patronis_io_feed_manual', 1, MINUTE_IN_SECONDS );
		self::refresh();
		$c = get_option( self::CACHE_OPTION, array() );
		return array(
			'ok'    => ! empty( $c['ok'] ),
			'error' => sanitize_text_field( (string) ( $c['error'] ?? '' ) ),
		);
	}

	/**
	 * Only https URLs on an allowed host (images: also an image extension).
	 */
	private static function url( $v, $image = false ) {
		$u = esc_url_raw( trim( (string) $v ), array( 'https' ) );
		if ( '' === $u || strlen( $u ) > 500 ) {
			return '';
		}
		$parts = wp_parse_url( $u );
		if ( empty( $parts['scheme'] ) || 'https' !== $parts['scheme'] || empty( $parts['host'] ) || ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) || ! empty( $parts['port'] ) ) {
			return '';
		}
		if ( ! in_array( strtolower( $parts['host'] ), self::allowed_hosts(), true ) ) {
			return '';
		}
		if ( $image && ! preg_match( '/\.(webp|png|jpe?g|avif)$/i', (string) ( $parts['path'] ?? '' ) ) ) {
			return '';
		}
		return $u;
	}

	/**
	 * Pick the admin language with fallback.
	 */
	public static function t( $pair ) {
		if ( ! is_array( $pair ) ) {
			return (string) $pair;
		}
		$l = Patronis_IO_I18n::lang();
		if ( '' !== (string) ( $pair[ $l ] ?? '' ) ) {
			return (string) $pair[ $l ];
		}
		// Languages the patronis.gr list does not have: English, then Greek.
		return '' !== (string) ( $pair['en'] ?? '' ) ? (string) $pair['en'] : (string) ( $pair['el'] ?? '' );
	}

	/* ------------------------------------------------------------------ */
	/* Per-user dismissed announcements                                    */
	/* ------------------------------------------------------------------ */

	public static function dismissed( $user_id = 0 ) {
		$d = get_user_meta( $user_id ? $user_id : get_current_user_id(), 'patronis_io_dismissed', true );
		return is_array( $d ) ? $d : array();
	}

	public static function dismiss( $id ) {
		$id = substr( sanitize_key( (string) $id ), 0, 64 );
		if ( '' === $id ) {
			return;
		}
		$d   = self::dismissed();
		$d[] = $id;
		update_user_meta( get_current_user_id(), 'patronis_io_dismissed', array_slice( array_values( array_unique( $d ) ), -100 ) );
	}
}
