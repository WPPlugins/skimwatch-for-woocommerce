<?php
/**
 * Uninstall: data is kept unless "Keep the script list and history when the plugin is deleted" is unticked in Settings.
 *
 * @package SkimWatch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( class_exists( 'WPHub_SkimWatch', false ) ) {
	return; // Another active copy of SkimWatch is using this data.
}

$wphub_skimwatch_settings = get_option( 'wphub_skimwatch_settings', array() );
if ( ! is_array( $wphub_skimwatch_settings ) || ! isset( $wphub_skimwatch_settings['keep_data'] ) || ! empty( $wphub_skimwatch_settings['keep_data'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'scripts', 'history', 'events', 'checks' ) as $wphub_skimwatch_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'wphub_skimwatch_' . $wphub_skimwatch_table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
}
// Only this plugin's own options (never a bare "wphub_" prefix: other WPHub plugins use it).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'wphub_skimwatch_' ) . '%', $wpdb->esc_like( '_transient_wphub_skimwatch_' ) . '%', $wpdb->esc_like( '_transient_timeout_wphub_skimwatch_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
foreach ( array( 'wphub_skimwatch_check', 'wphub_skimwatch_cleanup', 'wphub_skimwatch_send_alerts', 'wphub_skimwatch_attribute', 'wphub_skimwatch_forget_sessions', 'wphub_skimwatch_verify' ) as $wphub_skimwatch_hook ) {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( $wphub_skimwatch_hook ); // By hook only: with arguments or a group it would miss jobs.
	}
	wp_unschedule_hook( $wphub_skimwatch_hook ); // The WP-Cron fall-back when Action Scheduler is missing, whatever the arguments.
}
