<?php
/**
 * Activation, database tables, upgrades and deactivation.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the plugin's tables. Runs once per database version.
 */
final class WPHub_SkimWatch_Install {

	const OPTION_DB_VERSION = 'wphub_skimwatch_db_version';

	/**
	 * Table names (with the site prefix).
	 *
	 * @param string $which scripts|history|events|checks.
	 * @return string
	 */
	public static function table( $which ) {
		global $wpdb;
		$names = array(
			'scripts' => 'wphub_skimwatch_scripts',
			'history' => 'wphub_skimwatch_history',
			'events'  => 'wphub_skimwatch_events',
			'checks'  => 'wphub_skimwatch_checks',
		);
		return $wpdb->prefix . $names[ $which ];
	}

	/**
	 * Activation hook.
	 */
	public static function activate() {
		self::create_tables();
		update_option( self::OPTION_DB_VERSION, WPHUB_SKIMWATCH_DB_VERSION, false );
		if ( false === get_option( WPHub_SkimWatch_Settings::OPTION, false ) ) {
			add_option( WPHub_SkimWatch_Settings::OPTION, WPHub_SkimWatch_Settings::defaults(), '', true );
		}
		if ( false === get_option( 'wphub_skimwatch_warmup', false ) ) {
			// A new install records its first page views in full (then only a share), so the list fills straight away.
			update_option( 'wphub_skimwatch_warmup', (int) WPHub_SkimWatch_Settings::get( 'warmup_renders' ), false );
		}
	}

	/**
	 * Deactivation hook: removes the plugin's scheduled jobs. Data stays.
	 */
	public static function deactivate() {
		if ( class_exists( 'WooCommerce' ) ) {
			WPHub_SkimWatch_Checks::forget_sessions(); // No test cart is left behind.
		}
		foreach ( array( WPHub_SkimWatch_Checks::HOOK, WPHub_SkimWatch_Alerts::HOOK, WPHub_SkimWatch_Inventory::HOOK_ATTRIBUTE, WPHub_SkimWatch_Checks::HOOK_CLEANUP, WPHub_SkimWatch_Checks::HOOK_SESSIONS, WPHub_SkimWatch_Files::HOOK ) as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook ); // By hook only: passing an empty args array would cancel only jobs WITHOUT arguments.
			}
			wp_unschedule_hook( $hook ); // The WP-Cron fall-back, whatever the arguments.
		}
		delete_option( 'wphub_skimwatch_check_interval' ); // Re-activation schedules the check again.
		delete_option( 'wphub_skimwatch_jobs_checked' );
		delete_option( WPHub_SkimWatch_Checks::LOCK ); // A check or an email cut off by the deactivation never blocks the next one.
		delete_option( WPHub_SkimWatch_Alerts::LOCK );
	}

	/**
	 * Creates or updates the tables when the stored version differs (once per version, cheap otherwise).
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::OPTION_DB_VERSION ) === WPHUB_SKIMWATCH_DB_VERSION ) {
			return;
		}
		self::create_tables();
		update_option( self::OPTION_DB_VERSION, WPHUB_SKIMWATCH_DB_VERSION, false );
		if ( false === get_option( WPHub_SkimWatch_Settings::OPTION, false ) ) {
			add_option( WPHub_SkimWatch_Settings::OPTION, WPHub_SkimWatch_Settings::defaults(), '', true );
		}
	}

	/**
	 * dbDelta schema. Keep the two spaces after PRIMARY KEY: dbDelta needs them.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$scripts = self::table( 'scripts' );
		$history = self::table( 'history' );
		$events  = self::table( 'events' );
		$checks  = self::table( 'checks' );

		$sql = "CREATE TABLE {$scripts} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  identity_hash char(40) NOT NULL,
  identity varchar(255) NOT NULL DEFAULT '',
  kind varchar(20) NOT NULL DEFAULT '',
  via varchar(10) NOT NULL DEFAULT '',
  pages varchar(191) NOT NULL DEFAULT '',
  paths varchar(191) NOT NULL DEFAULT '',
  url text NULL,
  host varchar(191) NOT NULL DEFAULT '',
  version varchar(50) NOT NULL DEFAULT '',
  handle varchar(191) NOT NULL DEFAULT '',
  element_id varchar(191) NOT NULL DEFAULT '',
  region varchar(10) NOT NULL DEFAULT '',
  shape_hash char(64) NOT NULL DEFAULT '',
  exact_hash varchar(100) NOT NULL DEFAULT '',
  sample text NULL,
  hosts text NULL,
  source_type varchar(20) NOT NULL DEFAULT '',
  source_slug varchar(191) NOT NULL DEFAULT '',
  source_label varchar(255) NOT NULL DEFAULT '',
  source_version varchar(50) NOT NULL DEFAULT '',
  source_detail text NULL,
  confidence varchar(10) NOT NULL DEFAULT '',
  integrity varchar(20) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'review',
  reason text NULL,
  decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
  decided_at datetime NULL DEFAULT NULL,
  decision_rule varchar(40) NOT NULL DEFAULT '',
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  seen_count bigint(20) unsigned NOT NULL DEFAULT 0,
  seen_server tinyint(1) NOT NULL DEFAULT 0,
  seen_browser tinyint(1) NOT NULL DEFAULT 0,
  missed_checks smallint(5) unsigned NOT NULL DEFAULT 0,
  removed_at datetime NULL DEFAULT NULL,
  attributed tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY identity_hash (identity_hash),
  KEY status (status),
  KEY last_seen (last_seen)
) {$charset};
CREATE TABLE {$history} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  script_id bigint(20) unsigned NOT NULL,
  event varchar(30) NOT NULL DEFAULT '',
  shape_hash char(64) NOT NULL DEFAULT '',
  exact_hash varchar(100) NOT NULL DEFAULT '',
  sample text NULL,
  source_version varchar(50) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  reason text NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY script_id (script_id)
) {$charset};
CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(40) NOT NULL DEFAULT '',
  severity varchar(10) NOT NULL DEFAULT 'info',
  page varchar(50) NOT NULL DEFAULT '',
  summary text NULL,
  details longtext NULL,
  object_ref varchar(191) NOT NULL DEFAULT '',
  agg_key char(40) NULL DEFAULT NULL,
  hits bigint(20) unsigned NOT NULL DEFAULT 1,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  alerted_at datetime NULL DEFAULT NULL,
  resolved_at datetime NULL DEFAULT NULL,
  resolved_by bigint(20) unsigned NOT NULL DEFAULT 0,
  resolution varchar(40) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  last_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY agg_key (agg_key),
  KEY type (type),
  KEY created_at (created_at),
  KEY alerted (alerted_at, severity)
) {$charset};
CREATE TABLE {$checks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  trigger_type varchar(20) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT '',
  summary text NULL,
  details longtext NULL,
  started_at datetime NOT NULL,
  finished_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY started_at (started_at)
) {$charset};";
		dbDelta( $sql );
	}
}
