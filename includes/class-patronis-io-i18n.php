<?php
/**
 * Admin language, using the standard WordPress translations.
 *
 * All strings use __() with the text domain "patronis-image-optimizer" and are
 * translated on translate.wordpress.org; WordPress installs the language packs in
 * wp-content/languages/plugins/. The plugin ships no translation files.
 *
 * The administrator can choose the plugin's admin language in Settings,
 * independent of the site language:
 *  - "auto" (default): the WordPress language of each user (normal WordPress behaviour);
 *  - "en": English source strings;
 *  - a language whose pack is installed on this site (e.g. "el", "de").
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Patronis_IO_I18n {

	const DOMAIN = 'patronis-image-optimizer';

	/** Code => [ WordPress locale, native name, flag file ]. English first, then Greek. */
	const LANGS = array(
		'en' => array( 'en_US', 'English', 'gb' ),
		'el' => array( 'el', 'Ελληνικά', 'gr' ),
		'de' => array( 'de_DE', 'Deutsch', 'de' ),
		'fr' => array( 'fr_FR', 'Français', 'fr' ),
		'es' => array( 'es_ES', 'Español', 'es' ),
		'it' => array( 'it_IT', 'Italiano', 'it' ),
	);

	private static $lang   = null;
	private static $choice = null;

	/** @var string|null The language pack loaded for our text domain. */
	private static $pack = null;

	/** Path of the language pack for a WordPress locale, or '' when it is not installed. */
	public static function pack_for( $locale ) {
		$locale = (string) $locale;
		if ( '' === $locale || 'en_US' === $locale || ! defined( 'WP_LANG_DIR' ) ) {
			return '';
		}
		$mo = WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale . '.mo';
		return ( is_readable( $mo ) || is_readable( substr( $mo, 0, -3 ) . '.l10n.php' ) ) ? $mo : '';
	}

	/** Languages that can be chosen in Settings: English plus those with an installed pack. */
	public static function available() {
		$out = array();
		foreach ( self::LANGS as $code => $l ) {
			if ( 'en' === $code || self::pack_for( $l[0] ) ) {
				$out[ $code ] = $l;
			}
		}
		return $out;
	}

	/** What is saved in Settings: auto | en | a language from available(). */
	public static function choice() {
		if ( null === self::$choice ) {
			$opt          = get_option( 'patronis_io_settings', array() );
			$set          = is_array( $opt ) && ! empty( $opt['lang'] ) ? (string) $opt['lang'] : 'auto';
			self::$choice = ( 'auto' === $set || isset( self::available()[ $set ] ) ) ? $set : 'auto';
		}
		return self::$choice;
	}

	private static function user_locale() {
		return (string) ( function_exists( 'determine_locale' ) ? determine_locale() : get_locale() );
	}

	/** The language of the plugin screens: en | el | de | fr | es | it (en for other languages). */
	public static function lang() {
		if ( null === self::$lang ) {
			$set        = self::choice();
			self::$lang = 'auto' === $set ? self::auto_lang() : $set;
		}
		return self::$lang;
	}

	/** The language "auto" gives this user (shown next to the Automatic option). */
	public static function auto_lang() {
		$locale = self::user_locale();
		$code   = strtolower( substr( $locale, 0, 2 ) );
		return ( isset( self::LANGS[ $code ] ) && self::pack_for( $locale ) ) ? $code : 'en';
	}

	/** Name of the language "auto" gives this user, for the Automatic option. */
	public static function auto_name() {
		$code = self::auto_lang();
		if ( 'en' !== $code ) {
			return self::LANGS[ $code ][1];
		}
		$locale = self::user_locale();
		return self::pack_for( $locale ) ? $locale : self::LANGS['en'][1];
	}

	/** Re-read the choice (after the settings are saved) and reload the strings. */
	public static function reset() {
		self::$lang   = null;
		self::$choice = null;
		self::load();
	}

	public static function init() {
		add_filter( 'override_load_textdomain', array( __CLASS__, 'override' ), 10, 3 );
		self::load();
	}

	/** Only the pack picked by load() is used for our text domain. */
	public static function override( $override, $domain, $mofile = '' ) {
		if ( self::DOMAIN !== $domain ) {
			return $override;
		}
		if ( self::$pack && wp_normalize_path( self::$pack ) === wp_normalize_path( (string) $mofile ) ) {
			return $override;
		}
		return true;
	}

	public static function load() {
		unload_textdomain( self::DOMAIN );
		$choice     = self::choice();
		$locale     = 'auto' === $choice ? self::user_locale() : self::LANGS[ $choice ][0];
		self::$pack = self::pack_for( $locale );
		if ( self::$pack ) {
			load_textdomain( self::DOMAIN, self::$pack );
		}
	}

	/** URL of a small flag image. */
	public static function flag_url( $code ) {
		$file = 'auto' === $code ? 'auto' : ( self::LANGS[ $code ][2] ?? 'gb' );
		return PATRONIS_IO_URL . 'assets/flags/' . $file . '.svg';
	}
}
