<?php
/**
 * Privacy policy text.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Suggested privacy policy text.
 */
final class WPHub_SkimWatch_Privacy {

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * Adds the text to Settings → Privacy → Policy Guide.
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'SkimWatch for WooCommerce stores no personal data of shoppers.', 'skimwatch-for-woocommerce' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'skimwatch-for-woocommerce' ) . ' </strong>'
			. esc_html__( 'To protect your payment details, our checkout pages tell your browser which scripts may run. When your browser blocks or would block a script, it may send a short report to our site: which kind of page it was, the website the script belongs to and the kind of rule. These reports contain no name, email address, IP address or payment details, are counted together with similar reports and are deleted after 90 days.', 'skimwatch-for-woocommerce' ) . '</p>';
		wp_add_privacy_policy_content( 'SkimWatch for WooCommerce', wp_kses_post( $text ) );
	}
}
