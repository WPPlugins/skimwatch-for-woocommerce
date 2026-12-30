<?php
/**
 * Endpoint for the browsers' policy violation reports.
 *
 * Public (browsers send without a login), so: size limit, structure check, rate limits, aggregation.
 * Reports can be forged by anyone: they are hints for review and never approve or reject anything.
 * They never keep card data: query strings are cut off and runs of 12+ digits removed before storing.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * CSP reports.
 */
final class WPHub_SkimWatch_Reports {

	const MAX_BODY      = 65536;
	const MAX_PER_BODY  = 20;
	const LIMIT_ADDRESS = 30;  // Reports per minute from one address.
	const LIMIT_SITE    = 600; // Reports per minute in total.

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * REST route.
	 */
	public static function routes() {
		register_rest_route(
			'wphub-skimwatch/v1',
			'/report',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Browsers send reports without a login; validated below.
			)
		);
	}

	/**
	 * Receives a report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		$body = (string) $request->get_body();
		if ( '' === $body ) {
			return new WP_REST_Response( null, 400 );
		}
		if ( strlen( $body ) > self::MAX_BODY ) {
			return new WP_REST_Response( null, 413 );
		}
		if ( ! self::allow_rate() ) {
			return new WP_REST_Response( null, 429 );
		}
		$reports = self::parse( $body, (string) $request->get_param( 'page' ) );
		$stored  = 0;
		foreach ( $reports as $report ) {
			if ( self::store( $report ) ) {
				++$stored;
			}
		}
		return new WP_REST_Response( null, $stored || ! $reports ? 204 : 400 );
	}

	/**
	 * Reports in a body: the old report-uri format ({"csp-report": {...}}) or the Reporting API list.
	 *
	 * @param string $body Raw body.
	 * @param string $page Page key from the report address (checked; optional).
	 * @return array Normalised reports.
	 */
	public static function parse( $body, $page = '' ) {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$raw = array();
		if ( isset( $data['csp-report'] ) && is_array( $data['csp-report'] ) ) {
			$raw[] = $data['csp-report'];
		} elseif ( array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
			foreach ( $data as $entry ) {
				if ( is_array( $entry ) && isset( $entry['type'], $entry['body'] ) && 'csp-violation' === $entry['type'] && is_array( $entry['body'] ) ) {
					$raw[] = $entry['body'];
				}
				if ( count( $raw ) >= self::MAX_PER_BODY ) {
					break;
				}
			}
		}
		$out = array();
		foreach ( $raw as $r ) {
			$n = self::normalise( $r, $page );
			if ( $n ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/**
	 * One report in a fixed form (null when it is not about this site). Only what cannot hold personal data is kept:
	 * no page address (its page key instead), no code sample, and of other addresses the host (see address()).
	 *
	 * @param array  $r    Raw report body.
	 * @param string $page Page key from the report address; used when it is a known key.
	 * @return array|null
	 */
	public static function normalise( array $r, $page = '' ) {
		$get = static function ( array $keys ) use ( $r ) {
			foreach ( $keys as $k ) {
				if ( isset( $r[ $k ] ) && is_scalar( $r[ $k ] ) ) {
					return (string) $r[ $k ];
				}
			}
			return '';
		};
		$document = $get( array( 'document-uri', 'documentURL' ) );
		$doc      = wp_parse_url( $document );
		$home     = wp_parse_url( home_url( '/' ) );
		if ( empty( $doc['host'] ) || empty( $home['host'] ) || strtolower( $doc['host'] ) !== strtolower( $home['host'] ) ) {
			return null;
		}
		$directive = strtolower( $get( array( 'effective-directive', 'effectiveDirective', 'violated-directive', 'violatedDirective' ) ) );
		$directive = preg_replace( '/[^a-z\-].*$/', '', $directive );
		if ( '' === $directive ) {
			return null;
		}
		$disposition = strtolower( $get( array( 'disposition' ) ) );
		$path        = isset( $doc['path'] ) ? $doc['path'] : '/';
		return array(
			'directive'   => substr( $directive, 0, 40 ),
			'blocked'     => self::address( $get( array( 'blocked-uri', 'blockedURL' ) ) ),
			'source'      => self::address( $get( array( 'source-file', 'sourceFile' ) ) ),
			'line'        => self::position( $get( array( 'line-number', 'lineNumber' ) ) ),
			'column'      => self::position( $get( array( 'column-number', 'columnNumber' ) ) ),
			'disposition' => 'enforce' === $disposition ? 'enforce' : 'report',
			'page'        => in_array( $page, array_keys( WPHub_SkimWatch_Pages::labels() ), true ) ? $page : self::page_for_path( $path ),
		);
	}

	/**
	 * Line or column number of a report. Real positions are short; a long number could be a card number.
	 *
	 * @param string $value Reported value.
	 * @return int
	 */
	public static function position( $value ) {
		$n = absint( $value );
		return $n > 99999999 ? 0 : $n;
	}

	/**
	 * What is kept of an address in a report: the scheme and host only, because a path can hold personal data. A script
	 * that is on the shop's own list is named with the address already listed. Keywords ("inline", "eval") stay.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function address( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		if ( preg_match( '/^[a-z\-]{1,20}$/i', $url ) ) {
			return strtolower( $url ); // inline, eval, wasm-eval, data, blob, self...
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( in_array( $scheme, array( 'data', 'blob', 'filesystem' ), true ) ) {
			return $scheme;
		}
		$host = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( '' === $host || ! in_array( $scheme, array( 'http', 'https', 'ws', 'wss' ), true ) ) {
			return ''; // For example a browser extension.
		}
		$known = self::listed_address( $url );
		if ( '' !== $known ) {
			return $known;
		}
		return substr( WPHub_SkimWatch_Fingerprint::scrub_digits( sanitize_text_field( $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) ) ), 0, 200 );
	}

	/**
	 * Address of a script on the shop's own list, without its query string ('' when it is not listed).
	 *
	 * @param string $url Reported address.
	 * @return string
	 */
	private static function listed_address( $url ) {
		global $wpdb;
		$parts = WPHub_SkimWatch_Fingerprint::parse_src( $url );
		if ( empty( $parts['identity'] ) ) {
			return '';
		}
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT url FROM {$table} WHERE identity_hash IN ( %s, %s ) LIMIT 1", WPHub_SkimWatch_Store::identity_hash( 'ext|' . $parts['identity'] ), WPHub_SkimWatch_Store::identity_hash( 'mod|' . $parts['identity'] ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return is_string( $found ) ? substr( (string) strtok( $found, '?#' ), 0, 200 ) : '';
	}

	/**
	 * Page key of a path on this site.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function page_for_path( $path ) {
		$path = trailingslashit( '/' . ltrim( (string) $path, '/' ) );
		$map  = array();
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$map['checkout'] = wp_parse_url( wc_get_page_permalink( 'checkout' ), PHP_URL_PATH );
			$map['cart']     = wp_parse_url( wc_get_page_permalink( 'cart' ), PHP_URL_PATH );
		}
		if ( isset( $map['checkout'] ) && is_string( $map['checkout'] ) && '/' !== $map['checkout'] ) {
			$checkout = trailingslashit( $map['checkout'] );
			if ( 0 === strpos( $path, $checkout ) ) {
				if ( false !== strpos( $path, '/' . get_option( 'woocommerce_checkout_pay_endpoint', 'order-pay' ) . '/' ) ) {
					return 'pay';
				}
				if ( false !== strpos( $path, '/' . get_option( 'woocommerce_checkout_order_received_endpoint', 'order-received' ) . '/' ) ) {
					return 'thankyou';
				}
				return 'checkout';
			}
		}
		if ( false !== strpos( $path, '/' . get_option( 'woocommerce_myaccount_add_payment_method_endpoint', 'add-payment-method' ) . '/' ) ) {
			return 'add_payment_method';
		}
		if ( WPHub_SkimWatch_Pages::matches_extra_url( $path ) ) {
			return 'extra';
		}
		if ( isset( $map['cart'] ) && is_string( $map['cart'] ) && trailingslashit( $map['cart'] ) === $path ) {
			return 'cart';
		}
		return 'other';
	}

	/**
	 * Stores one report as an aggregated violation event.
	 *
	 * @param array $n Normalised report.
	 * @return bool
	 */
	public static function store( array $n ) {
		$what = '' !== $n['blocked'] ? $n['blocked'] : $n['directive'];
		$page = WPHub_SkimWatch_Pages::label( $n['page'] );
		if ( 'inline' === $n['blocked'] && 'script-src-attr' === $n['directive'] ) {
			/* translators: %s: page */
			$summary = sprintf( __( 'Inline event handler (such as onclick) on %s', 'skimwatch-for-woocommerce' ), $page );
		} elseif ( 'inline' === $n['blocked'] ) {
			/* translators: %s: page */
			$summary = sprintf( __( 'Inline script without the nonce on %s', 'skimwatch-for-woocommerce' ), $page );
		} elseif ( 'eval' === $n['blocked'] ) {
			/* translators: %s: page */
			$summary = sprintf( __( 'Code built from text (eval) on %s', 'skimwatch-for-woocommerce' ), WPHub_SkimWatch_Pages::label( $n['page'] ) );
		} else {
			/* translators: 1: what was blocked, 2: directive, 3: page */
			$summary = sprintf( __( '%1$s (%2$s) on %3$s', 'skimwatch-for-woocommerce' ), $what, $n['directive'], WPHub_SkimWatch_Pages::label( $n['page'] ) );
		}
		$key = implode( '|', array( $n['directive'], $n['blocked'], $n['source'], $n['line'], $n['page'], $n['disposition'] ) );
		WPHub_SkimWatch_Store::add_event( 'violation', 'info', $summary, $n, $n['page'], 'violation', $key );
		/**
		 * Fires after a browser report was stored.
		 *
		 * @param array $n Normalised, scrubbed report.
		 */
		do_action( 'wphub_skimwatch_report_stored', $n );
		return true;
	}

	/**
	 * Rate limits (per address, and for the whole site). Uses the object cache when there is a persistent one.
	 *
	 * @return bool
	 */
	private static function allow_rate() {
		$minute = (int) floor( time() / 60 );
		$ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		// Short-lived, salted hash: the address itself is never stored.
		$addr = 'wphub_skimwatch_rl_' . substr( hash_hmac( 'sha256', $ip . '|' . $minute, wp_salt( 'nonce' ) ), 0, 16 );
		$site = 'wphub_skimwatch_rl_site_' . $minute;
		return self::bump( $addr ) <= self::LIMIT_ADDRESS && self::bump( $site ) <= self::LIMIT_SITE;
	}

	/**
	 * Increments a one-minute counter.
	 *
	 * @param string $key Key.
	 * @return int New value.
	 */
	private static function bump( $key ) {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'wphub_skimwatch', 120 );
			return (int) wp_cache_incr( $key, 1, 'wphub_skimwatch' );
		}
		$n = (int) get_transient( $key ) + 1;
		set_transient( $key, $n, 120 );
		return $n;
	}

	/**
	 * Violation totals for the screens.
	 *
	 * @param int $hours Look-back.
	 * @return array { events: int, hits: int }
	 */
	public static function totals( $hours = 24 ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'events' );
		$since = gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS events, COALESCE(SUM(hits),0) AS hits FROM {$table} WHERE type = 'violation' AND last_at >= %s", $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'events' => $row ? (int) $row->events : 0,
			'hits'   => $row ? (int) $row->hits : 0,
		);
	}
}
