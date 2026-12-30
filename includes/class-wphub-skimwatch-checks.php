<?php
/**
 * Scheduled self-check (PCI DSS 11.6.1: at least weekly).
 *
 * The request looks like a shopper's (user agent of a common browser, no header or cookie that names SkimWatch):
 * injected code often stays silent for scanners.
 *
 * Loads the checkout (plus the extra checkout addresses, and the cart and a product page when those are watched)
 * through a request to this site with a product in the cart, compares the scripts
 * and the security headers with the inventory, and records the run. It creates no order, customer or product
 * and removes the cart session it used. A check that cannot run is recorded as failed, never as passed.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks.
 */
final class WPHub_SkimWatch_Checks {

	const HOOK          = 'wphub_skimwatch_check';
	const HOOK_CLEANUP  = 'wphub_skimwatch_cleanup';
	const HOOK_SESSIONS = 'wphub_skimwatch_forget_sessions';
	const GROUP         = 'wphub-skimwatch';
	const LOCK          = 'wphub_skimwatch_check_lock';
	const HEADERS       = 'wphub_skimwatch_headers';
	const SESSIONS      = 'wphub_skimwatch_check_sessions';
	const SECURITY_HEADERS = array( 'content-security-policy', 'content-security-policy-report-only', 'x-frame-options', 'strict-transport-security', 'referrer-policy', 'permissions-policy', 'x-content-type-options', 'reporting-endpoints' );

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::HOOK_CLEANUP, array( 'WPHub_SkimWatch_Store', 'cleanup' ) );
		add_action( self::HOOK_CLEANUP, array( __CLASS__, 'forget_sessions' ) );
		add_action( self::HOOK_SESSIONS, array( __CLASS__, 'forget_sessions' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Keeps the recurring jobs scheduled at the chosen frequency.
	 */
	public static function ensure_scheduled() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$freq     = WPHub_SkimWatch_Settings::frequencies();
		$key      = (string) WPHub_SkimWatch_Settings::get( 'check_frequency' );
		$interval = isset( $freq[ $key ] ) ? (int) $freq[ $key ][1] : WEEK_IN_SECONDS;
		$current  = (int) get_option( 'wphub_skimwatch_check_interval', 0 );
		// This runs on every request: look at the queue at most once an hour (autoloaded options, so no query).
		$checked = (int) get_option( 'wphub_skimwatch_jobs_checked', 0 );
		if ( $current === $interval && $checked > time() - HOUR_IN_SECONDS && $checked <= time() ) {
			return;
		}
		if ( $current !== $interval ) {
			as_unschedule_all_actions( self::HOOK );
			update_option( 'wphub_skimwatch_check_interval', $interval, true );
		}
		update_option( 'wphub_skimwatch_jobs_checked', time(), true );
		if ( ! as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, $interval, self::HOOK, array(), self::GROUP );
		}
		if ( ! as_has_scheduled_action( self::HOOK_CLEANUP, null, self::GROUP ) ) {
			as_schedule_recurring_action( time() + 2 * HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK_CLEANUP, array(), self::GROUP );
		}
	}

	/**
	 * Whether a job is still waiting to run. A job that is running right now does not count: as_has_scheduled_action() counts it,
	 * so a job that asked for a later try of itself was never queued again.
	 *
	 * @param string     $hook Hook.
	 * @param array|null $args Arguments (null = any).
	 * @return bool
	 */
	public static function is_waiting( $hook, $args = null ) {
		$query = array(
			'hook'     => $hook,
			'group'    => self::GROUP,
			'status'   => 'pending',
			'per_page' => 1,
		);
		if ( null !== $args ) {
			$query['args'] = $args;
		}
		return (bool) as_get_scheduled_actions( $query, 'ids' );
	}

	/**
	 * Scheduled run.
	 */
	public static function run_scheduled() {
		self::run( 'schedule' );
	}

	/**
	 * Signed token that tells the page it is being checked (valid 10 minutes).
	 *
	 * @param int $check_id Check id.
	 * @return string
	 */
	public static function token( $check_id ) {
		$expires = time() + 600;
		return (int) $check_id . '.' . $expires . '.' . hash_hmac( 'sha256', (int) $check_id . '|' . $expires, wp_salt( 'auth' ) . 'wphub-skimwatch' );
	}

	/**
	 * Name of the cookie that carries the token. It looks like a WooCommerce cookie and differs from site to site, so
	 * injected code cannot look for one known name.
	 *
	 * @return string
	 */
	public static function cookie_name() {
		return 'woocommerce_rv_' . substr( hash_hmac( 'sha256', 'check-cookie', wp_salt( 'auth' ) ), 0, 12 );
	}

	/**
	 * Check id from a token (0 when invalid or expired).
	 *
	 * @param string $token Token.
	 * @return int
	 */
	public static function verify_token( $token ) {
		$parts = explode( '.', (string) $token );
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! ctype_digit( $parts[1] ) ) {
			return 0;
		}
		if ( (int) $parts[1] < time() ) {
			return 0;
		}
		$expected = hash_hmac( 'sha256', (int) $parts[0] . '|' . (int) $parts[1], wp_salt( 'auth' ) . 'wphub-skimwatch' );
		return hash_equals( $expected, $parts[2] ) ? (int) $parts[0] : 0;
	}

	/**
	 * Runs a check.
	 *
	 * @param string $trigger schedule | manual | cli.
	 * @return array { id, status, summary, pages }
	 */
	public static function run( $trigger = 'manual' ) {
		// One check at a time; a lock older than 10 minutes is stale.
		$lock = get_option( self::LOCK );
		if ( $lock && ( time() - (int) $lock ) < 600 ) {
			return array(
				'id'      => 0,
				'status'  => 'busy',
				'summary' => __( 'A check is already running.', 'skimwatch-for-woocommerce' ),
				'pages'   => array(),
			);
		}
		update_option( self::LOCK, time(), false );
		$id = WPHub_SkimWatch_Store::start_check( $trigger );
		try {
			$result = self::execute( $id );
		} catch ( \Throwable $e ) {
			$result = array(
				'status'  => 'failed',
				/* translators: %s: error message */
				'summary' => sprintf( __( 'The check stopped with an error: %s', 'skimwatch-for-woocommerce' ), $e->getMessage() ),
				'pages'   => array(),
				'session' => '',
			);
		}
		if ( ! empty( $result['session'] ) ) {
			self::forget_session( $result['session'] );
		}
		unset( $result['session'] );
		WPHub_SkimWatch_Store::finish_check( $id, $result['status'], $result['summary'], $result );
		update_option( 'wphub_skimwatch_last_check', array( 'id' => $id, 'time' => time(), 'status' => $result['status'], 'summary' => $result['summary'] ), false );
		delete_option( self::LOCK );

		if ( 'failed' === $result['status'] ) {
			WPHub_SkimWatch_Store::add_event( 'check_failed', 'critical', $result['summary'], $result, '', 'check:' . $id );
		} else {
			WPHub_SkimWatch_Store::add_event( 'check_' . $result['status'], 'info', $result['summary'], $result, '', 'check:' . $id );
		}
		$result['id'] = $id;
		return $result;
	}

	/**
	 * The check itself.
	 *
	 * @param int $id Check id.
	 * @return array
	 */
	private static function execute( $id ) {
		$pages   = array();
		$jar     = array();
		$product = self::pick_product();
		$args    = self::request_args( $id );
		$session = '';

		if ( ! $product ) {
			return array(
				'status'  => 'failed',
				'summary' => __( 'Check failed: no product could be put in the cart (choose one in Settings → Checks and recording).', 'skimwatch-for-woocommerce' ),
				'pages'   => array(),
				'session' => '',
			);
		}

		// 1. Put the product in a fresh cart (guest session).
		$add = wp_remote_get( add_query_arg( 'add-to-cart', $product->get_id(), home_url( '/' ) ), $args );
		if ( is_wp_error( $add ) ) {
			return array(
				/* translators: %s: error */
				'summary' => sprintf( __( 'Check failed: this site could not be reached from itself (%s). Loopback requests may be blocked by the host or a security plugin.', 'skimwatch-for-woocommerce' ), $add->get_error_message() ),
				'status'  => 'failed',
				'pages'   => array(),
				'session' => '',
			);
		}
		foreach ( wp_remote_retrieve_cookies( $add ) as $cookie ) {
			$jar[ $cookie->name ] = $cookie;
			if ( 0 === strpos( $cookie->name, 'wp_woocommerce_session_' ) ) {
				$session = rawurldecode( $cookie->value );
			}
		}
		if ( '' === $session ) {
			return array(
				'status'  => 'failed',
				/* translators: %s: product name */
				'summary' => sprintf( __( 'Check failed: “%s” could not be added to a cart. Choose another product in Settings → Checks and recording.', 'skimwatch-for-woocommerce' ), $product->get_name() ),
				'pages'   => array(),
				'session' => '',
			);
		}
		$args['cookies'] = array_merge( $args['cookies'], array_values( $jar ) );

		// 2. Load each watched page.
		$targets = array( 'checkout' => wc_get_checkout_url() );
		foreach ( WPHub_SkimWatch_Settings::parse_paths( (string) WPHub_SkimWatch_Settings::get( 'extra_urls' ) ) as $i => $path ) {
			if ( false === strpos( $path, '*' ) ) {
				$targets[ 'extra:' . $i ] = home_url( $path );
			}
		}
		if ( WPHub_SkimWatch_Settings::get( 'monitor_cart' ) ) {
			$targets['cart'] = wc_get_cart_url();
		}
		if ( WPHub_SkimWatch_Settings::get( 'monitor_product' ) ) {
			$targets['product'] = get_permalink( $product->get_id() );
		}

		$failed  = array();
		$changes = 0;
		foreach ( $targets as $key => $url ) {
			$page_key = 0 === strpos( $key, 'extra:' ) ? 'extra' : $key;
			$res      = wp_remote_get( $url, $args );
			$info     = array(
				'url'  => $url,
				'page' => $page_key,
			);
			if ( is_wp_error( $res ) ) {
				$info['error'] = $res->get_error_message();
				$failed[]      = $key;
				$pages[ $key ] = $info;
				continue;
			}
			$code         = (int) wp_remote_retrieve_response_code( $res );
			$info['code'] = $code;
			if ( 200 !== $code ) {
				/* translators: %d: HTTP status code */
				$info['error'] = sprintf( __( 'The page answered with HTTP %d.', 'skimwatch-for-woocommerce' ), $code );
				$failed[]      = $key;
				$pages[ $key ] = $info;
				continue;
			}
			$headers         = self::security_headers( $res );
			$info['headers'] = $headers;
			$path_key        = WPHub_SkimWatch_Pages::path_key( WPHub_SkimWatch_Pages::path_of_url( $url ) );
			$found           = self::page_result( 'wphub_skimwatch_check_' . $id . '_' . $path_key );
			if ( ! is_array( $found ) ) {
				$info['error'] = __( 'SkimWatch did not see this page being built: it was probably served from a page cache, or the page is not recognised as a checkout page. Exclude it from caching.', 'skimwatch-for-woocommerce' );
				$failed[]      = $key;
				$pages[ $key ] = $info;
				continue;
			}
			$info['scripts'] = (int) $found['count'];
			$info['new']     = (int) $found['result']['new'];
			$info['changed'] = (int) $found['result']['changed'];
			$changes        += $info['new'] + $info['changed'];
			if ( ! empty( $found['foreign_nonce'] ) ) {
				$info['warning'] = __( 'Another plugin also adds nonces to scripts on this page; two policies with different nonces can block each other.', 'skimwatch-for-woocommerce' );
			}
			// A cached page repeats the nonce: the policy would then be weaker than it looks.
			$mode = WPHub_SkimWatch_Pages::mode_for( $page_key );
			if ( 'off' !== $mode && ! empty( $found['nonce'] ) ) {
				$header = '';
				foreach ( array( 'content-security-policy-report-only', 'content-security-policy' ) as $name ) {
					$header .= isset( $headers[ $name ] ) ? ' ' . $headers[ $name ] : '';
				}
				if ( false === strpos( $header, "'nonce-" . $found['nonce'] . "'" ) ) {
					$info['error'] = __( 'The policy header of this page does not carry this page view\'s nonce: the header was changed or removed on the way (proxy, cache or another plugin).', 'skimwatch-for-woocommerce' );
					$failed[]      = $key;
				}
			}
			$changes      += self::compare_headers( $page_key, $headers );
			if ( in_array( $page_key, WPHub_SkimWatch_Pages::tracked_by_address(), true ) ) {
				$changes += self::mark_missing( $page_key, $path_key, isset( $found['identities'] ) ? (array) $found['identities'] : array() );
			}
			$pages[ $key ] = $info;
		}
		// Files read from disk too: also those of pages the check does not open, and nobody can hide them from this.
		$changes += WPHub_SkimWatch_Files::recheck();

		$labels = array();
		foreach ( $failed as $key ) {
			$label = WPHub_SkimWatch_Pages::label( $pages[ $key ]['page'] );
			if ( 'extra' === $pages[ $key ]['page'] ) {
				$label .= ' ' . WPHub_SkimWatch_Pages::path_of_url( $pages[ $key ]['url'] );
			}
			if ( ! empty( $pages[ $key ]['code'] ) && 200 !== (int) $pages[ $key ]['code'] ) {
				/* translators: %d: HTTP status code */
				$label .= ' ' . sprintf( __( '(HTTP %d)', 'skimwatch-for-woocommerce' ), (int) $pages[ $key ]['code'] );
			}
			$labels[] = $label;
		}
		if ( $failed ) {
			$status = 'failed';
			/* translators: %s: page names */
			$summary = sprintf( __( 'Check failed for: %s.', 'skimwatch-for-woocommerce' ), implode( ', ', $labels ) );
		} elseif ( $changes ) {
			$status = 'changes';
			/* translators: %d: number of changes */
			$summary = sprintf( _n( 'Check done: %d change found.', 'Check done: %d changes found.', $changes, 'skimwatch-for-woocommerce' ), $changes );
		} else {
			$status  = 'passed';
			$summary = __( 'Check passed: no new, changed or removed scripts, headers unchanged.', 'skimwatch-for-woocommerce' );
		}
		return array(
			'status'  => $status,
			'summary' => $summary,
			'pages'   => $pages,
			'product' => $product->get_id(),
			'session' => $session,
		);
	}

	/**
	 * What the page's own request recorded. It writes this after the page was sent, so on a busy server it can
	 * come a moment later than the page: wait up to 3 seconds for it.
	 *
	 * @param string $name Transient.
	 * @return array|false
	 */
	private static function page_result( $name ) {
		for ( $i = 0; $i < 13; $i++ ) {
			if ( $i ) {
				usleep( 250000 );
				wp_cache_delete( 'notoptions', 'options' ); // This request remembers that the entry was not there.
			}
			$found = get_transient( $name );
			if ( is_array( $found ) ) {
				delete_transient( $name );
				return $found;
			}
		}
		return false;
	}

	/**
	 * Request arguments for the loopback requests.
	 *
	 * @param int $id Check id.
	 * @return array
	 */
	private static function request_args( $id ) {
		return array(
			'timeout'     => 30,
			'redirection' => 0,
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			'user-agent'  => self::user_agent(),
			'headers'     => array(
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.5',
				'Referer'         => home_url( '/' ),
				'Cache-Control'   => 'no-cache',
			),
			'cookies'     => array(
				new WP_Http_Cookie(
					array(
						'name'  => self::cookie_name(),
						'value' => self::token( $id ),
					)
				),
			),
		);
	}

	/**
	 * User agent of a current Firefox or iPhone. Firefox gets a new version about every four weeks; the number here
	 * stays a little behind it, like many real browsers.
	 *
	 * @return string
	 */
	private static function user_agent() {
		$firefox = 120 + (int) floor( ( time() - 1700524800 ) / ( 31 * DAY_IN_SECONDS ) ); // Firefox 120: 21 November 2023.
		$list    = array(
			"Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:{$firefox}.0) Gecko/20100101 Firefox/{$firefox}.0",
			"Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:{$firefox}.0) Gecko/20100101 Firefox/{$firefox}.0",
			'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1',
		);
		return $list[ wp_rand( 0, count( $list ) - 1 ) ];
	}

	/**
	 * Product used for the check: the chosen one, else the first simple product that can be bought.
	 *
	 * @return WC_Product|null
	 */
	public static function pick_product() {
		$chosen = absint( WPHub_SkimWatch_Settings::get( 'check_product' ) );
		if ( $chosen ) {
			$product = wc_get_product( $chosen );
			if ( $product && $product->is_purchasable() && $product->is_in_stock() && 'publish' === $product->get_status() ) {
				return $product;
			}
		}
		$ids = wc_get_products(
			array(
				'status'       => 'publish',
				'type'         => 'simple',
				'stock_status' => 'instock',
				'limit'        => 30,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'return'       => 'ids',
			)
		);
		foreach ( (array) $ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( $product && $product->is_purchasable() && $product->is_visible() && '' !== $product->get_price() ) {
				return $product;
			}
		}
		return null;
	}

	/**
	 * Security headers of a response (lower-case names; the nonce masked).
	 *
	 * @param array $res Response.
	 * @return array name => value (several headers of one name joined with " || ").
	 */
	private static function security_headers( $res ) {
		$out = array();
		$all = wp_remote_retrieve_headers( $res );
		foreach ( self::SECURITY_HEADERS as $name ) {
			$value = isset( $all[ $name ] ) ? $all[ $name ] : null;
			if ( null === $value ) {
				continue;
			}
			$values       = is_array( $value ) ? $value : array( $value );
			$out[ $name ] = implode( ' || ', array_map( 'strval', $values ) );
		}
		return $out;
	}

	/**
	 * Compares a page's security headers with the last check.
	 *
	 * @param string $page    Page key.
	 * @param array  $headers Headers.
	 * @return int 1 when changed.
	 */
	private static function compare_headers( $page, array $headers ) {
		$masked = array();
		foreach ( $headers as $name => $value ) {
			$masked[ $name ] = preg_replace( "/'nonce-[^']+'/", "'nonce-…'", $value );
		}
		ksort( $masked );
		$stored = get_option( self::HEADERS, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$before = isset( $stored[ $page ] ) ? $stored[ $page ] : null;
		$stored[ $page ] = $masked;
		update_option( self::HEADERS, $stored, false );
		if ( null === $before || $before === $masked ) {
			return 0;
		}
		$diff = array();
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $masked ) ) ) as $name ) {
			$old = isset( $before[ $name ] ) ? $before[ $name ] : '';
			$new = isset( $masked[ $name ] ) ? $masked[ $name ] : '';
			if ( $old !== $new ) {
				$diff[ $name ] = array(
					'before' => $old,
					'after'  => $new,
				);
			}
		}
		WPHub_SkimWatch_Store::add_event(
			'headers_changed',
			WPHub_SkimWatch_Settings::get( 'alert_headers' ) ? 'warning' : 'info',
			/* translators: 1: page, 2: header names */
			sprintf( __( 'Security headers changed on %1$s: %2$s', 'skimwatch-for-woocommerce' ), WPHub_SkimWatch_Pages::label( $page ), implode( ', ', array_keys( $diff ) ) ),
			array( 'changes' => $diff ),
			$page,
			'headers:' . $page
		);
		return 1;
	}

	/**
	 * Marks scripts of a page as removed when two checks in a row did not find them and no visit saw them since.
	 *
	 * @param string   $page       Page key.
	 * @param string   $path_key   Key of the checked address.
	 * @param string[] $identities Identity hashes found now.
	 * @return int Number marked removed.
	 */
	private static function mark_missing( $page, $path_key, array $identities ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		// Only scripts seen on this very address: a script of another checkout page is not "gone".
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, identity_hash, missed_checks, last_seen, kind, url, element_id, sample, source_type, source_slug, source_label FROM {$table} WHERE removed_at IS NULL AND seen_server = 1 AND FIND_IN_SET(%s, pages) AND FIND_IN_SET(%s, paths)", $page, $path_key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$found = array_flip( $identities );
		$last  = get_option( 'wphub_skimwatch_last_check' );
		$prev  = is_array( $last ) && ! empty( $last['time'] ) ? gmdate( 'Y-m-d H:i:s', (int) $last['time'] ) : null;
		$gone  = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $found[ $row->identity_hash ] ) ) {
				continue;
			}
			$missed = (int) $row->missed_checks + 1;
			if ( $missed >= 2 && ( null === $prev || $row->last_seen < $prev ) ) {
				WPHub_SkimWatch_Store::update_script(
					(int) $row->id,
					array(
						'missed_checks' => $missed,
						'removed_at'    => WPHub_SkimWatch_Store::now(),
					)
				);
				WPHub_SkimWatch_Store::add_history( (int) $row->id, 'removed', array( 'user_id' => 0 ) );
				$gone[] = array(
					'id'    => (int) $row->id,
					'label' => WPHub_SkimWatch_Approvals::item_label( (array) $row ),
				);
			} else {
				WPHub_SkimWatch_Store::update_script( (int) $row->id, array( 'missed_checks' => $missed ) );
			}
		}
		if ( $gone ) {
			WPHub_SkimWatch_Store::add_event(
				'script_removed',
				( WPHub_SkimWatch_Settings::get( 'alert_removed' ) && get_option( 'wphub_skimwatch_baseline_done' ) ) ? 'warning' : 'info',
				/* translators: 1: number, 2: page */
				sprintf( _n( '%1$d script no longer on %2$s', '%1$d scripts no longer on %2$s', count( $gone ), 'skimwatch-for-woocommerce' ), count( $gone ), WPHub_SkimWatch_Pages::label( $page ) ),
				array( 'scripts' => $gone ),
				$page,
				1 === count( $gone ) ? 'script:' . $gone[0]['id'] : ''
			);
			WPHub_SkimWatch_Store::rebuild_approved_raw_map();
		}
		return count( $gone );
	}

	/**
	 * Removes the cart session (and any draft order) the check created. WooCommerce saves the session when a request
	 * ends, which can be after the response reached us, so the key is also kept for a second pass a few minutes later.
	 *
	 * @param string $cookie Decoded session cookie value.
	 */
	private static function forget_session( $cookie ) {
		// "key|expiry|expiring|hash" (older WooCommerce: "||" between the parts).
		$parts = preg_split( '/\|+/', (string) $cookie );
		$key   = isset( $parts[0] ) ? sanitize_key( $parts[0] ) : '';
		if ( '' === $key || 0 !== strpos( $key, 't_' ) ) {
			return; // Only guest sessions the check made.
		}
		self::delete_session( $key );
		$keys         = get_option( self::SESSIONS, array() );
		$keys         = is_array( $keys ) ? $keys : array();
		$keys[ $key ] = time();
		update_option( self::SESSIONS, $keys, false );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( ! self::is_waiting( self::HOOK_SESSIONS ) ) {
				as_schedule_single_action( time() + 3 * MINUTE_IN_SECONDS, self::HOOK_SESSIONS, array(), self::GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK_SESSIONS ) ) {
			wp_schedule_single_event( time() + 3 * MINUTE_IN_SECONDS, self::HOOK_SESSIONS );
		}
	}

	/**
	 * Second pass: deletes the sessions of earlier checks again (kept for a day in case a pass did not run).
	 */
	public static function forget_sessions() {
		$keys = get_option( self::SESSIONS, array() );
		if ( ! is_array( $keys ) || ! $keys ) {
			return;
		}
		foreach ( $keys as $key => $time ) {
			$parts = preg_split( '/\|+/', (string) $key );
			self::delete_session( sanitize_key( $parts[0] ) );
			if ( time() - (int) $time > 2 * MINUTE_IN_SECONDS ) {
				unset( $keys[ $key ] );
			}
		}
		if ( $keys ) {
			update_option( self::SESSIONS, $keys, false );
		} else {
			delete_option( self::SESSIONS );
		}
	}

	/**
	 * Deletes one guest session row and its checkout-draft order.
	 *
	 * @param string $key Session key (t_…).
	 */
	private static function delete_session( $key ) {
		global $wpdb;
		if ( 0 !== strpos( $key, 't_' ) ) {
			return;
		}
		$table = $wpdb->prefix . 'woocommerce_sessions';
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT session_value FROM {$table} WHERE session_key = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $value ) {
			$data  = maybe_unserialize( $value );
			$draft = is_array( $data ) && ! empty( $data['store_api_draft_order'] ) ? absint( $data['store_api_draft_order'] ) : 0;
			if ( $draft ) {
				$order = wc_get_order( $draft );
				if ( $order && 'checkout-draft' === $order->get_status() ) {
					$order->delete( true );
				}
			}
		}
		$wpdb->delete( $table, array( 'session_key' => $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( WC_Cache_Helper::get_cache_prefix( WC_SESSION_CACHE_GROUP ) . $key, WC_SESSION_CACHE_GROUP );
	}
}
