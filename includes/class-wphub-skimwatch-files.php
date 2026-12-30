<?php
/**
 * Fingerprints of the script files on this site.
 *
 * A skimmer is often written into a file the page already loads (a theme or plugin script): the address and the
 * version stay the same, only the content changes. So every script file of this site that a watched page loads is
 * hashed when the page is recorded, at every check and once a day, and compared with the last known content.
 *
 * Files of WordPress and of plugins from WordPress.org are also compared with the published original of the same
 * version (in the background, never during a page view): an update that brings the published file needs no
 * decision, and a file that differs from its original is reported, also when it was changed before SkimWatch was
 * installed.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * File fingerprints.
 */
final class WPHub_SkimWatch_Files {

	const HOOK     = 'wphub_skimwatch_verify';
	const VERDICTS = 'wphub_skimwatch_originals'; // Script id => array( content key, verdict, time ).
	const WAITING  = 'wphub_skimwatch_was_approved'; // Script id => 1: approved before its file changed.

	/** Largest file that is hashed (bytes). */
	const MAX_BYTES = 10485760;

	/** Seconds one page view may spend on hashing files (after the page was sent). */
	const VIEW_BUDGET = 0.5;

	/**
	 * Path => hash, for this request.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Seconds spent hashing in this request.
	 *
	 * @var float
	 */
	private static $spent = 0.0;

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'verify' ) );
		add_action( WPHub_SkimWatch_Checks::HOOK_CLEANUP, array( __CLASS__, 'daily' ) );
	}

	/**
	 * Daily job: every listed file of this site, also those no recent page view loaded.
	 */
	public static function daily() {
		self::recheck();
		self::verify();
	}

	/**
	 * Forgets the request cache (tests, and a job that reads files again).
	 */
	public static function reset() {
		self::$cache = array();
		self::$spent = 0.0;
	}

	/* ------------------------------------------------------------------ */
	/* Content                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Path on disk of a script file of this site.
	 *
	 * @param string $url Address.
	 * @return string '' when it is not a readable .js / .mjs file of this site (a script made by PHP, another host).
	 */
	public static function path_for_url( $url ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path || ! WPHub_SkimWatch_Fingerprint::parse_src( (string) $url )['same_site'] ) {
			return '';
		}
		$path = rawurldecode( $path );
		if ( ! preg_match( '/\.m?js$/i', $path ) || false !== strpos( $path, "\0" ) || preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)#', $path ) ) {
			return '';
		}
		$uploads = wp_get_upload_dir();
		$bases   = array(
			array( plugins_url(), WP_PLUGIN_DIR ),
			array( WPMU_PLUGIN_URL, WPMU_PLUGIN_DIR ),
			array( get_theme_root_uri(), get_theme_root() ),
			array( $uploads['baseurl'], $uploads['basedir'] ),
			array( content_url(), WP_CONTENT_DIR ),
			array( includes_url(), ABSPATH . WPINC ),
			array( admin_url(), ABSPATH . 'wp-admin' ),
			array( site_url( '/' ), ABSPATH ),
		);
		foreach ( $bases as $base ) {
			$prefix = wp_parse_url( (string) $base[0], PHP_URL_PATH );
			$prefix = trailingslashit( is_string( $prefix ) ? $prefix : '/' );
			if ( 0 !== strpos( $path, $prefix ) ) {
				continue;
			}
			$file = trailingslashit( wp_normalize_path( $base[1] ) ) . substr( $path, strlen( $prefix ) );
			if ( is_file( $file ) && is_readable( $file ) ) {
				return $file;
			}
		}
		return '';
	}

	/**
	 * Fingerprint of a script file of this site.
	 *
	 * @param string $url     Address.
	 * @param bool   $patient True in checks and jobs: no time limit.
	 * @return string '' when it cannot be told (not a file, too large, no time left).
	 */
	public static function hash_url( $url, $patient = false ) {
		$file = self::path_for_url( $url );
		if ( '' === $file ) {
			return '';
		}
		if ( isset( self::$cache[ $file ] ) ) {
			return self::$cache[ $file ];
		}
		if ( ! $patient && self::$spent > self::VIEW_BUDGET ) {
			return '';
		}
		$start = microtime( true );
		$size  = filesize( $file );
		$raw   = ( false !== $size && $size <= self::MAX_BYTES ) ? hash_file( 'sha384', $file, true ) : false;
		$hash  = false === $raw ? '' : 'sha384-' . base64_encode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SRI format.
		self::$spent         += microtime( true ) - $start;
		self::$cache[ $file ] = $hash;
		return $hash;
	}

	/**
	 * Reads every listed file of this site again and records the ones whose content changed. Independent of page
	 * views, so it also finds a changed file on a page nobody opened, or one a visitor's browser loaded later.
	 *
	 * @return int Files changed.
	 */
	public static function recheck() {
		self::reset();
		clearstatcache();
		$found = array();
		$stop  = microtime( true ) + 20;
		foreach ( self::rows() as $row ) {
			if ( microtime( true ) > $stop ) {
				break;
			}
			$hash = self::hash_url( $row->url, true );
			if ( '' !== $hash ) {
				$found[] = array( $row, $hash );
			}
		}
		return WPHub_SkimWatch_Recorder::record_files( $found );
	}

	/**
	 * Listed script files that are still in use.
	 *
	 * @return object[]
	 */
	private static function rows() {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		return (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE kind IN ('external','module') AND url <> '' AND integrity IN ('file','filehash') AND removed_at IS NULL ORDER BY id ASC LIMIT 2000" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/* ------------------------------------------------------------------ */
	/* Published originals                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Notes that a script was approved before its file changed: if the new content is the published original, the
	 * approval is given back.
	 *
	 * @param int $id Script id.
	 */
	public static function was_approved( $id ) {
		$list        = self::option( self::WAITING );
		$list[ $id ] = 1;
		update_option( self::WAITING, array_slice( $list, -500, null, true ), false );
	}

	/**
	 * Queues the comparison with the originals (once).
	 */
	public static function schedule() {
		if ( ! WPHub_SkimWatch_Settings::get( 'verify_files' ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_get_scheduled_actions' ) ) {
			if ( ! WPHub_SkimWatch_Checks::is_waiting( self::HOOK ) ) {
				as_enqueue_async_action( self::HOOK, array(), WPHub_SkimWatch_Checks::GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/**
	 * Verdict about a script file, for the screens.
	 *
	 * @param object $row Script row.
	 * @return string same | differs | ''
	 */
	public static function verdict( $row ) {
		$all = self::option( self::VERDICTS );
		$id  = (int) $row->id;
		return isset( $all[ $id ] ) && self::key( $row ) === $all[ $id ][0] && 'unknown' !== $all[ $id ][1] ? $all[ $id ][1] : '';
	}

	/**
	 * Background job: compares the files that were not compared yet with the originals WordPress.org publishes.
	 *
	 * @return array { same: int, differs: int }
	 */
	public static function verify() {
		$out = array(
			'same'    => 0,
			'differs' => 0,
		);
		if ( ! WPHub_SkimWatch_Settings::get( 'verify_files' ) ) {
			return $out;
		}
		WPHub_SkimWatch_Attribution::forget_versions();
		$verdicts = self::option( self::VERDICTS );
		$known    = array();
		$owners   = array();
		foreach ( self::rows() as $row ) {
			$id  = (int) $row->id;
			$key = self::key( $row );
			if ( isset( $verdicts[ $id ] ) && $verdicts[ $id ][0] === $key && ( 'unknown' !== $verdicts[ $id ][1] || (int) $verdicts[ $id ][2] > time() - WEEK_IN_SECONDS ) ) {
				$known[ $id ] = $verdicts[ $id ];
				continue;
			}
			$owner = '' !== (string) $row->exact_hash ? WPHub_SkimWatch_Attribution::source_for_url( $row->url ) : null;
			if ( ! $owner || '' === $owner['version'] || ! in_array( $owner['type'], array( 'core', 'plugin' ), true ) ) {
				continue;
			}
			$owners[ $owner['type'] . ':' . $owner['slug'] ]['source'] = $owner;
			$owners[ $owner['type'] . ':' . $owner['slug'] ]['rows'][] = $row;
		}
		self::reset();
		foreach ( $owners as $group ) {
			$originals = self::originals( $group['source'] );
			$bad       = array();
			foreach ( $group['rows'] as $row ) {
				$verdict = null === $originals ? 'unknown' : self::compare( $row, $group['source'], $originals );
				if ( 'moved' === $verdict ) {
					continue; // The file changed again since it was recorded: the next record or check brings it back here.
				}
				$known[ (int) $row->id ] = array( self::key( $row ), $verdict, time() );
				if ( 'same' === $verdict ) {
					++$out['same'];
					WPHub_SkimWatch_Approvals::confirm_original( $row, isset( self::option( self::WAITING )[ (int) $row->id ] ), $group['source'] );
				} elseif ( 'differs' === $verdict ) {
					++$out['differs'];
					$bad[] = $row;
				}
			}
			if ( $bad ) {
				WPHub_SkimWatch_Approvals::report_altered( $bad, $group['source'] );
			}
		}
		update_option( self::VERDICTS, $known, false );
		$waiting = array_diff_key( self::option( self::WAITING ), $known ); // Read again: a page view may have added one meanwhile.
		if ( $waiting ) {
			update_option( self::WAITING, $waiting, false );
		} else {
			delete_option( self::WAITING );
		}
		return $out;
	}

	/**
	 * Compares one file with the list of originals.
	 *
	 * @param object $row       Script row.
	 * @param array  $owner     Source (core or a plugin).
	 * @param array  $originals Relative path => list of allowed hashes (md5 or sha256, lower case).
	 * @return string same | differs | unknown | moved
	 */
	private static function compare( $row, array $owner, array $originals ) {
		$file = self::path_for_url( $row->url );
		$base = trailingslashit( wp_normalize_path( 'core' === $owner['type'] ? ABSPATH : WP_PLUGIN_DIR . '/' . $owner['slug'] ) );
		if ( '' === $file || 0 !== strpos( $file, $base ) ) {
			return 'unknown';
		}
		if ( self::hash_url( $row->url, true ) !== $row->exact_hash ) {
			return 'moved';
		}
		$path = substr( $file, strlen( $base ) );
		if ( empty( $originals[ $path ] ) ) {
			return 'unknown'; // Not part of the published package (a file the plugin writes itself).
		}
		foreach ( $originals[ $path ] as $hash ) {
			$own = 64 === strlen( $hash ) ? hash_file( 'sha256', $file ) : md5_file( $file );
			if ( is_string( $own ) && hash_equals( $hash, $own ) ) {
				return 'same';
			}
		}
		return 'differs';
	}

	/**
	 * Checksums of the published files of one version.
	 *
	 * @param array $owner Source (core or a plugin).
	 * @return array|null Relative path => hashes; null when there is no list (not from WordPress.org, no answer).
	 */
	private static function originals( array $owner ) {
		if ( ! preg_match( '/^[0-9][0-9A-Za-z.+\-]{0,40}$/', $owner['version'] ) ) {
			return null;
		}
		if ( 'core' === $owner['type'] ) {
			global $wp_local_package;
			$locales = array_unique( array( ! empty( $wp_local_package ) ? (string) $wp_local_package : 'en_US', 'en_US' ) );
			foreach ( $locales as $locale ) {
				$data = self::fetch(
					add_query_arg(
						array(
							'version' => rawurlencode( $owner['version'] ),
							'locale'  => rawurlencode( $locale ),
						),
						'https://api.wordpress.org/core/checksums/1.0/'
					)
				);
				if ( ! empty( $data['checksums'] ) && is_array( $data['checksums'] ) ) {
					return self::hashes( $data['checksums'] );
				}
			}
			return null;
		}
		if ( ! self::from_directory( $owner['slug'] ) ) {
			return null;
		}
		$data = self::fetch( 'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $owner['slug'] ) . '/' . rawurlencode( $owner['version'] ) . '.json' );
		return ! empty( $data['files'] ) && is_array( $data['files'] ) ? self::hashes( $data['files'] ) : null;
	}

	/**
	 * One hash list per file, whichever form the list has.
	 *
	 * @param array $files Path => md5, or path => array( md5, sha256 ), each a value or a list.
	 * @return array
	 */
	private static function hashes( array $files ) {
		$out = array();
		foreach ( $files as $path => $value ) {
			if ( ! preg_match( '/\.m?js$/i', (string) $path ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$value = ! empty( $value['sha256'] ) ? $value['sha256'] : ( isset( $value['md5'] ) ? $value['md5'] : array() );
			}
			$list = array();
			foreach ( (array) $value as $hash ) {
				if ( is_string( $hash ) && preg_match( '/^([0-9a-f]{32}|[0-9a-f]{64})$/i', $hash ) ) {
					$list[] = strtolower( $hash );
				}
			}
			if ( $list ) {
				$out[ (string) $path ] = $list;
			}
		}
		return $out;
	}

	/**
	 * Whether WordPress itself updates this plugin from WordPress.org (another plugin can use the same folder name).
	 *
	 * @param string $slug Plugin folder.
	 * @return bool
	 */
	private static function from_directory( $slug ) {
		if ( ! preg_match( '/^[a-z0-9][a-z0-9_\-]*$/i', (string) $slug ) ) {
			return false;
		}
		$known = get_site_transient( 'update_plugins' );
		foreach ( array( 'response', 'no_update' ) as $list ) {
			$plugins = is_object( $known ) && isset( $known->$list ) ? (array) $known->$list : array();
			foreach ( $plugins as $file => $info ) {
				$info = (array) $info;
				if ( 0 === strpos( (string) $file, $slug . '/' ) && isset( $info['id'] ) && 'w.org/plugins/' . $slug === $info['id'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Reads a JSON list from WordPress.org. Only the plugin (or WordPress) version is in the address; the user agent
	 * does not name this site.
	 *
	 * @param string $url Address.
	 * @return array
	 */
	private static function fetch( $url ) {
		$res = wp_remote_get(
			$url,
			array(
				'timeout'             => 20,
				'user-agent'          => 'SkimWatch for WooCommerce',
				'limit_response_size' => 20971520,
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return array();
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * What a verdict is about: this content of this version.
	 *
	 * @param object $row Script row.
	 * @return string
	 */
	private static function key( $row ) {
		return substr( sha1( $row->exact_hash . '|' . $row->source_version ), 0, 12 );
	}

	/**
	 * An array option.
	 *
	 * @param string $name Name.
	 * @return array
	 */
	private static function option( $name ) {
		$value = get_option( $name, array() );
		return is_array( $value ) ? $value : array();
	}
}
