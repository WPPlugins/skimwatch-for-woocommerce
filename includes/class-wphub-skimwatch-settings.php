<?php
/**
 * Settings: one option, defaults and sanitising.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and validates the plugin settings.
 */
final class WPHub_SkimWatch_Settings {

	const OPTION = 'wphub_skimwatch_settings';

	/**
	 * Request cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// Script policy per page group: off | report (an extension can add modes).
			'mode'               => 'report',
			'mode_monitored'     => 'off',
			// Alerts.
			'alert_emails'       => '',
			'alert_new'          => 1,
			'alert_changed'      => 1,
			'alert_removed'      => 1,
			'alert_checks'       => 1,
			'alert_headers'      => 1,
			'max_emails_hour'    => 6,
			// Pages.
			'extra_urls'         => '',
			'monitor_cart'       => 1,
			'monitor_product'    => 0,
			'monitor_thankyou'   => 1,
			// Inventory sampling: every render for the first warmup renders after a change, then this share (percent).
			'server_sample'      => 10,
			// ... but the first views of each day are all recorded, so a small shop misses none (0 = off).
			'full_views_day'     => 200,
			'warmup_renders'     => 20,
			// Scheduled check.
			'check_frequency'    => 'weekly',
			'check_product'      => 0,
			// Compare plugin and WordPress files with the originals on WordPress.org: contacts WordPress.org, so only when ticked.
			'verify_files'       => 0,
			// Retention.
			'retention_months'   => 12,
			'violation_days'     => 90,
			'keep_data'          => 1,
		);
	}

	/**
	 * All settings, merged with the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Forget the request cache (after a save, or in tests).
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Saves a set of values (merged into the stored settings, sanitised).
	 *
	 * @param array $values Values to change.
	 * @return array The stored settings.
	 */
	public static function update( array $values ) {
		$clean = self::sanitize( array_merge( self::all(), $values ) );
		update_option( self::OPTION, $clean, true );
		self::flush();
		return $clean;
	}

	/**
	 * Policy modes.
	 *
	 * @return array mode => label
	 */
	public static function modes() {
		$modes = array(
			'off'    => __( 'Off', 'skimwatch-for-woocommerce' ),
			'report' => __( 'Report only (learning)', 'skimwatch-for-woocommerce' ),
		);
		/**
		 * Filters the policy modes that can be chosen.
		 *
		 * @param array $modes mode => label.
		 */
		return (array) apply_filters( 'wphub_skimwatch_modes', $modes );
	}

	/**
	 * How often the scheduled check can run.
	 *
	 * @return array key => array( label, seconds )
	 */
	public static function frequencies() {
		return array(
			'weekly'      => array( __( 'Weekly', 'skimwatch-for-woocommerce' ), WEEK_IN_SECONDS ),
			'daily'       => array( __( 'Daily', 'skimwatch-for-woocommerce' ), DAY_IN_SECONDS ),
			'twice_daily' => array( __( 'Twice a day', 'skimwatch-for-woocommerce' ), 12 * HOUR_IN_SECONDS ),
			'hourly'      => array( __( 'Every hour', 'skimwatch-for-woocommerce' ), HOUR_IN_SECONDS ),
		);
	}

	/**
	 * Sanitises a full settings array.
	 *
	 * @param array $in Raw values.
	 * @return array
	 */
	public static function sanitize( array $in ) {
		$d   = self::defaults();
		$out = array();

		$modes             = self::modes();
		$out['mode']       = isset( $in['mode'], $modes[ $in['mode'] ] ) ? $in['mode'] : ( isset( $modes['report'] ) ? 'report' : 'off' );
		$monitored         = isset( $in['mode_monitored'] ) ? $in['mode_monitored'] : 'off';
		$out['mode_monitored'] = in_array( $monitored, array( 'off', 'report' ), true ) ? $monitored : 'off';

		$out['alert_emails'] = implode( ', ', self::parse_emails( isset( $in['alert_emails'] ) ? (string) $in['alert_emails'] : '' ) );

		foreach ( array( 'alert_new', 'alert_changed', 'alert_removed', 'alert_checks', 'alert_headers', 'monitor_cart', 'monitor_product', 'monitor_thankyou', 'verify_files', 'keep_data' ) as $key ) {
			$out[ $key ] = empty( $in[ $key ] ) ? 0 : 1;
		}

		$out['max_emails_hour']  = self::int_between( $in, 'max_emails_hour', 1, 60, $d['max_emails_hour'] );
		$out['server_sample']    = self::int_between( $in, 'server_sample', 1, 100, $d['server_sample'] );
		$out['full_views_day']   = self::int_between( $in, 'full_views_day', 0, 5000, $d['full_views_day'] );
		$out['warmup_renders']   = self::int_between( $in, 'warmup_renders', 1, 500, $d['warmup_renders'] );
		$out['retention_months'] = self::int_between( $in, 'retention_months', 1, 120, $d['retention_months'] );
		$out['violation_days']   = self::int_between( $in, 'violation_days', 1, 365, $d['violation_days'] );
		$out['check_product']    = isset( $in['check_product'] ) ? absint( $in['check_product'] ) : 0;

		$freq                   = self::frequencies();
		$out['check_frequency'] = isset( $in['check_frequency'], $freq[ $in['check_frequency'] ] ) ? $in['check_frequency'] : $d['check_frequency'];

		$out['extra_urls'] = implode( "\n", self::parse_paths( isset( $in['extra_urls'] ) ? (string) $in['extra_urls'] : '' ) );

		// Settings another plugin stored through the filter below stay as they were stored. Posted values with an unknown
		// name are never taken over from here: the plugin that owns them validates them in that filter.
		$stored = get_option( self::OPTION, array() );
		foreach ( is_array( $stored ) ? $stored : array() as $key => $value ) {
			if ( ! array_key_exists( $key, $d ) ) {
				$out[ $key ] = $value;
			}
		}

		/**
		 * Filters the sanitised settings before they are stored.
		 *
		 * @param array $out Sanitised values.
		 * @param array $in  Raw values.
		 */
		return (array) apply_filters( 'wphub_skimwatch_sanitize_settings', $out, $in );
	}

	/**
	 * Integer within bounds, else the default.
	 *
	 * @param array  $in      Values.
	 * @param string $key     Key.
	 * @param int    $min     Minimum.
	 * @param int    $max     Maximum.
	 * @param int    $default Default.
	 * @return int
	 */
	private static function int_between( array $in, $key, $min, $max, $default ) {
		if ( ! isset( $in[ $key ] ) || ! is_numeric( $in[ $key ] ) ) {
			return $default;
		}
		$v = (int) $in[ $key ];
		return ( $v < $min || $v > $max ) ? $default : $v;
	}

	/**
	 * Valid, unique email addresses from a comma / newline separated list.
	 *
	 * @param string $raw Raw list.
	 * @return string[]
	 */
	public static function parse_emails( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', $raw ) as $part ) {
			$part = trim( $part );
			// Validate the raw value: sanitize_email() "repairs" some invalid strings into another valid address.
			if ( '' !== $part && is_email( $part ) && strlen( $part ) <= 190 ) {
				$out[ strtolower( $part ) ] = $part;
			}
		}
		return array_values( array_slice( $out, 0, 20 ) );
	}

	/**
	 * Alert recipients: the saved list, else the site admin email.
	 *
	 * @return string[]
	 */
	public static function recipients() {
		$list = self::parse_emails( (string) self::get( 'alert_emails' ) );
		if ( ! $list ) {
			$admin = get_option( 'admin_email' );
			if ( is_email( $admin ) ) {
				$list = array( $admin );
			}
		}
		return $list;
	}

	/**
	 * Extra checkout paths: one per line, starting with "/", "*" allowed as a wildcard.
	 *
	 * @param string $raw Raw text.
	 * @return string[]
	 */
	public static function parse_paths( $raw ) {
		$out = array();
		foreach ( preg_split( '/[\r\n]+/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			// A full URL is reduced to its path.
			if ( preg_match( '#^https?://#i', $line ) ) {
				$path = wp_parse_url( $line, PHP_URL_PATH );
				$line = is_string( $path ) ? $path : '';
			}
			$line = preg_replace( '#[^A-Za-z0-9/_\-.*%~]#', '', $line );
			if ( '' === $line || '/' !== $line[0] || strlen( $line ) > 200 ) {
				continue;
			}
			$out[ $line ] = $line;
		}
		return array_values( array_slice( $out, 0, 50 ) );
	}
}
