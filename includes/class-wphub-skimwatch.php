<?php
/**
 * Plugin bootstrap.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Boots every module. Each module registers its own hooks from a static register().
 */
final class WPHub_SkimWatch {

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Runs on plugins_loaded (priority 20, after WooCommerce).
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_no_woocommerce' ) );
			return;
		}

		WPHub_SkimWatch_Install::maybe_upgrade();
		WPHub_SkimWatch_Policy::register();
		WPHub_SkimWatch_Inventory::register();
		WPHub_SkimWatch_Reports::register();
		WPHub_SkimWatch_Checks::register();
		WPHub_SkimWatch_Files::register();
		WPHub_SkimWatch_Alerts::register();
		WPHub_SkimWatch_Privacy::register();

		if ( is_admin() ) {
			WPHub_SkimWatch_Admin::register();
		}
		WPHub_SkimWatch_Admin::register_toolbar();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WPHub_SkimWatch_Cli::register();
		}

		/**
		 * Fires when SkimWatch is loaded. Extensions register their modules here.
		 */
		do_action( 'wphub_skimwatch_loaded' );
	}

	/**
	 * Shown when WooCommerce is not active.
	 */
	public static function notice_no_woocommerce() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'SkimWatch for WooCommerce needs WooCommerce to be active. It does nothing until WooCommerce is activated.', 'skimwatch-for-woocommerce' ) . '</p></div>';
	}
}
