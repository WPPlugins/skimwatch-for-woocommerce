<?php
/**
 * Content Security Policy headers on payment pages.
 *
 * Trap (found in testing): WooCommerce calls core's send_frame_options_header() on checkout and account pages
 * at template_redirect, which sends "Content-Security-Policy: frame-ancestors 'self'" with PHP's replace flag
 * and so deletes any CSP header sent before it. The headers here are sent at the very end of
 * template_redirect and never replace another header; several CSP headers all apply.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds and sends the policy.
 */
final class WPHub_SkimWatch_Policy {

	const REPORT_GROUP = 'wphub-skimwatch';

	/**
	 * This response's nonce.
	 *
	 * @var string
	 */
	private static $nonce = '';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'template_redirect', array( __CLASS__, 'send_headers' ), PHP_INT_MAX );
	}

	/**
	 * A new random nonce for every response (128+ bits). Never a WordPress nonce: those are predictable.
	 *
	 * @return string
	 */
	public static function nonce() {
		if ( '' === self::$nonce ) {
			self::$nonce = rtrim( strtr( base64_encode( random_bytes( 18 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- random nonce.
		}
		return self::$nonce;
	}

	/**
	 * Forgets this response's nonce (tests).
	 */
	public static function reset() {
		self::$nonce = '';
	}

	/**
	 * Address of the report endpoint.
	 *
	 * @param string $page Page key the report is about (optional).
	 * @return string
	 */
	public static function report_url( $page = '' ) {
		$url = rest_url( 'wphub-skimwatch/v1/report' );
		// The page key the server chose: a page with the checkout block on another address is still the checkout.
		return '' !== $page ? add_query_arg( 'page', rawurlencode( sanitize_key( $page ) ), $url ) : $url;
	}

	/**
	 * The script policy directives.
	 *
	 * @param string $nonce Nonce.
	 * @return array directive => value
	 */
	public static function script_directives( $nonce ) {
		$directives = array(
			// "https:" and 'unsafe-inline' are ignored by browsers that understand nonces and 'strict-dynamic';
			// they only keep very old browsers working.
			'script-src' => "'nonce-" . $nonce . "' 'strict-dynamic' https: 'unsafe-inline'",
			'object-src' => "'none'",
			'base-uri'   => "'none'",
		);
		/**
		 * Filters the script policy directives.
		 *
		 * @param array  $directives directive => value.
		 * @param string $nonce      This response's nonce.
		 */
		return (array) apply_filters( 'wphub_skimwatch_script_directives', $directives, $nonce );
	}

	/**
	 * Turns directives into a header value with the report destinations.
	 *
	 * @param array  $directives Directives.
	 * @param string $page       Page key, added to the report address (optional).
	 * @return string
	 */
	public static function build( array $directives, $page = '' ) {
		$parts = array();
		foreach ( $directives as $name => $value ) {
			$name = preg_replace( '/[^a-z\-]/', '', strtolower( (string) $name ) );
			if ( '' !== $name ) {
				$parts[] = trim( $name . ' ' . preg_replace( '/[;\r\n]/', '', (string) $value ) );
			}
		}
		$parts[] = 'report-uri ' . self::report_url( $page );
		$parts[] = 'report-to ' . self::REPORT_GROUP;
		return implode( '; ', $parts );
	}

	/**
	 * The headers of a watched page. The policy is report-only: the browser reports, nothing is blocked.
	 *
	 * @param string $page  Page key.
	 * @param string $mode  Mode of the page.
	 * @param string $nonce Nonce.
	 * @return array List of array( name, value ).
	 */
	public static function headers( $page, $mode, $nonce ) {
		$list = array(
			array( 'Content-Security-Policy-Report-Only', self::build( self::script_directives( $nonce ), $page ) ),
			array( 'Reporting-Endpoints', self::REPORT_GROUP . '="' . esc_url_raw( self::report_url( $page ) ) . '"' ),
		);
		/**
		 * Filters the headers of a watched page.
		 *
		 * @param array  $list  List of array( name, value ).
		 * @param string $page  Page key.
		 * @param string $mode  Mode of the page.
		 * @param string $nonce This response's nonce.
		 */
		return (array) apply_filters( 'wphub_skimwatch_headers', $list, $page, $mode, $nonce );
	}

	/**
	 * Sends the headers on watched pages. Runs at the very end of template_redirect.
	 */
	public static function send_headers() {
		$state = WPHub_SkimWatch_Inventory::state();
		if ( '' === $state['page'] || 'off' === $state['mode'] || headers_sent() ) {
			return;
		}
		$list = self::headers( $state['page'], $state['mode'], self::nonce() );
		foreach ( $list as $h ) {
			header( $h[0] . ': ' . $h[1], false );
		}
		/**
		 * Fires after the headers were sent.
		 *
		 * @param array  $list List of array( name, value ).
		 * @param string $page Page key.
		 */
		do_action( 'wphub_skimwatch_headers_sent', $list, $state['page'] );
	}

	/**
	 * The headers a payment page gets with the current settings (nonce shown as a placeholder).
	 *
	 * @param string $page Page key.
	 * @return array List of array( name, value ).
	 */
	public static function preview( $page = 'checkout' ) {
		$mode = WPHub_SkimWatch_Pages::mode_for( $page );
		if ( 'off' === $mode ) {
			return array();
		}
		return self::headers( $page, $mode, '{random-per-page-view}' );
	}
}
