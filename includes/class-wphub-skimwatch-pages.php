<?php
/**
 * Which front-end request is a payment page or a monitored page.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Page detection. Works from template_redirect on (needs the main query).
 */
final class WPHub_SkimWatch_Pages {

	/**
	 * Request cache: page key, '' for "not ours", null for "not decided yet".
	 *
	 * @var string|null
	 */
	private static $current = null;

	/**
	 * Labels of every page key.
	 *
	 * @return array
	 */
	public static function labels() {
		return array(
			'checkout'           => __( 'Checkout', 'skimwatch-for-woocommerce' ),
			'pay'                => __( 'Pay for order', 'skimwatch-for-woocommerce' ),
			'add_payment_method' => __( 'Add payment method', 'skimwatch-for-woocommerce' ),
			'extra'              => __( 'Extra checkout URL', 'skimwatch-for-woocommerce' ),
			'cart'               => __( 'Cart', 'skimwatch-for-woocommerce' ),
			'product'            => __( 'Product page', 'skimwatch-for-woocommerce' ),
			'thankyou'           => __( 'Order received', 'skimwatch-for-woocommerce' ),
		);
	}

	/**
	 * Label of one page key.
	 *
	 * @param string $key Page key.
	 * @return string
	 */
	public static function label( $key ) {
		$labels = self::labels();
		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}
		return 'other' === $key ? __( 'Another page', 'skimwatch-for-woocommerce' ) : $key; // A browser report about a page that is not watched.
	}

	/**
	 * Payment pages: card data can be typed there.
	 *
	 * @return string[]
	 */
	public static function payment_keys() {
		return array( 'checkout', 'pay', 'add_payment_method', 'extra' );
	}

	/**
	 * Whether a page key is a payment page.
	 *
	 * @param string $key Page key.
	 * @return bool
	 */
	public static function is_payment( $key ) {
		return in_array( $key, self::payment_keys(), true );
	}

	/**
	 * The page key of the current request, or '' when the plugin does not watch it.
	 *
	 * @return string
	 */
	public static function current() {
		if ( null !== self::$current ) {
			return self::$current;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() || is_robots() || is_trackback() ) {
			return '';
		}
		if ( ! did_action( 'wp' ) ) {
			return ''; // Too early to tell; not cached.
		}
		self::$current = self::detect();
		/**
		 * Filters which watched page the current request is ('' = not watched).
		 *
		 * @param string $key checkout | pay | add_payment_method | extra | cart | product | thankyou | ''.
		 */
		self::$current = (string) apply_filters( 'wphub_skimwatch_current_page', self::$current );
		return self::$current;
	}

	/**
	 * Forgets the request cache (tests, sub-requests).
	 */
	public static function reset() {
		self::$current = null;
	}

	/**
	 * Detection order matters: the order-received and pay pages are also "checkout" for WooCommerce.
	 *
	 * @return string
	 */
	private static function detect() {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return WPHub_SkimWatch_Settings::get( 'monitor_thankyou' ) ? 'thankyou' : '';
		}
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			return 'pay';
		}
		if ( function_exists( 'is_add_payment_method_page' ) && is_add_payment_method_page() ) {
			return 'add_payment_method';
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return 'checkout';
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post && ( has_block( 'woocommerce/checkout', $post ) || has_shortcode( $post->post_content, 'woocommerce_checkout' ) ) ) {
				return 'checkout';
			}
		}
		if ( ! is_404() && self::matches_extra_url() ) {
			return 'extra'; // A mistyped or deleted address is a "not found" page, not a checkout.
		}
		if ( WPHub_SkimWatch_Settings::get( 'monitor_cart' ) && function_exists( 'is_cart' ) && is_cart() ) {
			return 'cart';
		}
		if ( WPHub_SkimWatch_Settings::get( 'monitor_product' ) && function_exists( 'is_product' ) && is_product() ) {
			return 'product';
		}
		return '';
	}

	/**
	 * Path of the current request, without the query string, with a trailing slash.
	 *
	 * @return string
	 */
	public static function request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path = wp_parse_url( (string) $uri, PHP_URL_PATH );
		$path = is_string( $path ) ? rawurldecode( $path ) : '/';
		return trailingslashit( '/' . ltrim( $path, '/' ) );
	}

	/**
	 * Short key of a page address (checkout, cart and extra pages are told apart by it; other kinds share one key).
	 *
	 * @param string|null $path Path (default: the current request).
	 * @return string 8 hex characters.
	 */
	public static function path_key( $path = null ) {
		$path = null === $path ? self::request_path() : (string) $path;
		return substr( md5( strtolower( $path ) ), 0, 8 );
	}

	/**
	 * The path of an address on this site, in the same form as request_path().
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function path_of_url( $url ) {
		$path = wp_parse_url( (string) $url, PHP_URL_PATH );
		$path = is_string( $path ) ? rawurldecode( $path ) : '/';
		return trailingslashit( '/' . ltrim( $path, '/' ) );
	}

	/**
	 * Page kinds whose scripts are tracked per address (one address per page, so the check can tell what is gone).
	 *
	 * @return string[]
	 */
	public static function tracked_by_address() {
		return array( 'checkout', 'cart', 'extra' );
	}

	/**
	 * Whether the request path matches one of the extra checkout URLs.
	 *
	 * @param string|null $path Path to test (default: the current request).
	 * @return bool
	 */
	public static function matches_extra_url( $path = null ) {
		$patterns = WPHub_SkimWatch_Settings::parse_paths( (string) WPHub_SkimWatch_Settings::get( 'extra_urls' ) );
		if ( ! $patterns ) {
			return false;
		}
		$path = trailingslashit( null === $path ? self::request_path() : $path );
		// Paths are compared below the site's own path (sub-folder installs).
		$home = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = is_string( $home ) ? trailingslashit( $home ) : '/';
		foreach ( $patterns as $pattern ) {
			$full  = ( '/' !== $home && 0 !== strpos( $pattern, $home ) ) ? untrailingslashit( $home ) . $pattern : $pattern;
			$regex = '#^' . str_replace( '\*', '.*', preg_quote( trailingslashit( $full ), '#' ) ) . '$#i';
			if ( preg_match( $regex, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Policy mode for a page key.
	 *
	 * @param string $key Page key.
	 * @return string A key of WPHub_SkimWatch_Settings::modes().
	 */
	public static function mode_for( $key ) {
		if ( '' === $key ) {
			return 'off';
		}
		if ( self::is_payment( $key ) ) {
			$mode = (string) WPHub_SkimWatch_Settings::get( 'mode' );
		} else {
			// Monitored-only pages never go beyond report-only.
			$mode = 'report' === WPHub_SkimWatch_Settings::get( 'mode_monitored' ) ? 'report' : 'off';
		}
		// A mode whose code is not installed (for example an extension was deactivated) falls back to report-only.
		$modes = WPHub_SkimWatch_Settings::modes();
		if ( ! isset( $modes[ $mode ] ) ) {
			$mode = 'report';
		}
		/**
		 * Filters the policy mode used for one page.
		 *
		 * @param string $mode Mode.
		 * @param string $key  Page key.
		 */
		$mode = (string) apply_filters( 'wphub_skimwatch_page_mode', $mode, $key );
		return isset( $modes[ $mode ] ) ? $mode : 'off';
	}
}
