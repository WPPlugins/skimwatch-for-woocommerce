<?php
/**
 * Plugin Name: SkimWatch for WooCommerce
 * Plugin URI: https://wpexpertshub.com/plugins/skimwatch-for-woocommerce/
 * Description: Lists every script on your WooCommerce checkout, shows which plugin or setting added it, and emails you when one appears or changes.
 * Author: WpExperts Hub
 * Version: 1.0.0
 * Author URI: https://wpexpertshub.com/
 * Text Domain: skimwatch-for-woocommerce
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * WC tested up to: 11.4
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

define( 'WPHUB_SKIMWATCH_VERSION', '1.0.0' );
define( 'WPHUB_SKIMWATCH_DB_VERSION', '1.0.0' );
define( 'WPHUB_SKIMWATCH_FILE', __FILE__ );
define( 'WPHUB_SKIMWATCH_DIR', __DIR__ );
define( 'WPHUB_SKIMWATCH_URL', plugin_dir_url( __FILE__ ) );

/**
 * Class loader: WPHub_SkimWatch_Foo_Bar => includes/class-wphub-skimwatch-foo-bar.php
 *
 * @param string $class_name Class being loaded.
 */
function wphub_skimwatch_autoload( $class_name ) {
	if ( 0 !== strpos( $class_name, 'WPHub_SkimWatch' ) ) {
		return;
	}
	$file = WPHUB_SKIMWATCH_DIR . '/includes/class-' . str_replace( '_', '-', strtolower( $class_name ) ) . '.php';
	if ( is_file( $file ) ) {
		require_once $file;
	}
}
spl_autoload_register( 'wphub_skimwatch_autoload' );

register_activation_hook( __FILE__, array( 'WPHub_SkimWatch_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPHub_SkimWatch_Install', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'WPHub_SkimWatch', 'boot' ), 20 );
