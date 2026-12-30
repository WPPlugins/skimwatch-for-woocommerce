<?php
/**
 * Server-side script inventory of payment pages.
 *
 * On a watched page the finished HTML is read once (output buffer) to find every script, event handler,
 * javascript: link and off-site frame or form, then recorded after the page has been sent.
 * Any error leaves the page exactly as it was (fail open).
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collects and records scripts.
 */
final class WPHub_SkimWatch_Inventory {

	const DAY_COUNT      = 'wphub_skimwatch_views_today'; // "Ymd:number" of the views recorded in full today.
	const HOOK_ATTRIBUTE = 'wphub_skimwatch_attribute';
	const MARKER         = 'wphubsw';
	const MAX_HTML_BYTES = 4194304;
	const MAX_ITEMS      = 400;

	/**
	 * Page key of this request ('' = not watched).
	 *
	 * @var string
	 */
	private static $page = '';

	/**
	 * Whether this request is being processed (nonces added, buffer running).
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Whether this render is recorded in the inventory.
	 *
	 * @var bool
	 */
	private static $sampling = false;

	/**
	 * Check id when this render was requested by the scheduled check.
	 *
	 * @var int
	 */
	private static $check_id = 0;

	/**
	 * Policy mode of this page.
	 *
	 * @var string
	 */
	private static $mode = 'off';

	/**
	 * Marker id => segment description (hook, priority, callbacks).
	 *
	 * @var array
	 */
	private static $segments = array();

	/**
	 * Script handle => the callback that registered or enqueued it (segment shape), on recorded renders.
	 *
	 * @var array
	 */
	private static $handle_owner = array();

	/**
	 * Handles queued / registered when the previous callback started, and that callback.
	 *
	 * @var array|null
	 */
	private static $handles_seen = null;

	/**
	 * The traced callback that is running now (null = none or unknown).
	 *
	 * @var array|null
	 */
	private static $running = null;

	/**
	 * Output-buffer level of WordPress's template buffer (0 = not started).
	 *
	 * @var int
	 */
	private static $buffer_level = 0;

	/**
	 * Output filters other plugins or the theme started on top of ours: name => description.
	 * They edit the finished page before we read it, so a script they add has no hook of its own.
	 *
	 * @var array
	 */
	private static $inner_buffers = array();

	/**
	 * Element ids printed through WordPress functions => true.
	 *
	 * @var array
	 */
	private static $wp_ids = array();

	/**
	 * Element ids printed through WordPress whose nonce was held back (by an extension) => true.
	 *
	 * @var array
	 */
	private static $held_ids = array();

	/**
	 * Items found in the last processed page.
	 *
	 * @var array
	 */
	private static $items = array();

	/**
	 * Whether this is one of the first views of the day, which are all recorded.
	 *
	 * @var bool
	 */
	private static $full_day = false;

	/**
	 * Whether another plugin had already put a nonce on a script.
	 *
	 * @var bool
	 */
	private static $foreign_nonce = false;

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), PHP_INT_MAX - 1 );
		add_filter( 'wp_script_attributes', array( __CLASS__, 'script_attributes' ), 999 );
		add_filter( 'wp_inline_script_attributes', array( __CLASS__, 'inline_script_attributes' ), 999, 2 );
		add_action( self::HOOK_ATTRIBUTE, array( 'WPHub_SkimWatch_Attribution', 'run_queue' ) );

		// Something changed on the site: record the next renders in full.
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'upgrader_process_complete', 'update_option_' . WPHub_SkimWatch_Settings::OPTION ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'reset_warmup' ) );
		}
	}

	/**
	 * Read-only view of the request state (tests, policy).
	 *
	 * @return array
	 */
	public static function state() {
		return array(
			'page'     => self::$page,
			'active'   => self::$active,
			'sampling' => self::$sampling,
			'check_id' => self::$check_id,
			'mode'     => self::$mode,
			'full_day' => self::$full_day,
		);
	}

	/**
	 * Whether nonces go on the scripts of this request.
	 *
	 * @return bool
	 */
	public static function is_active() {
		return self::$active;
	}

	/**
	 * Decides what this request does. Runs just before the policy headers are sent.
	 */
	public static function start() {
		self::$page = WPHub_SkimWatch_Pages::current();
		if ( '' === self::$page ) {
			return;
		}
		self::$mode     = WPHub_SkimWatch_Pages::mode_for( self::$page );
		self::$check_id = self::check_request_id();
		self::$sampling = self::$check_id > 0 || self::should_sample();
		$policy_on      = 'off' !== self::$mode;

		if ( ! $policy_on && ! self::$sampling ) {
			return;
		}
		self::$active = true;

		$need_buffer = self::$sampling || ( $policy_on && WPHub_SkimWatch_Store::approved_raw_map() );
		/**
		 * Filters whether the page HTML is read on this request.
		 *
		 * @param bool   $need_buffer Default decision.
		 * @param string $page        Page key.
		 * @param string $mode        Policy mode.
		 */
		$need_buffer = (bool) apply_filters( 'wphub_skimwatch_need_buffer', $need_buffer, self::$page, self::$mode );
		if ( ! $need_buffer ) {
			return;
		}
		if ( self::$sampling ) {
			self::add_markers();
		}
		// WordPress buffers the template and closes that buffer itself; it does so because this filter is added.
		add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'filter_page' ), PHP_INT_MAX );
		add_action( 'wp_template_enhancement_output_buffer_started', array( __CLASS__, 'note_buffer' ) );
		add_action( 'wp_before_include_template', array( __CLASS__, 'require_buffer' ), PHP_INT_MAX );
		if ( self::$sampling ) {
			// Before WordPress closes the buffers at shutdown (priority 1), and at the end of the footer.
			add_action( 'wp_footer', array( __CLASS__, 'note_inner_buffers' ), PHP_INT_MAX );
			add_action( 'shutdown', array( __CLASS__, 'note_inner_buffers' ), 0 );
		}
	}

	/**
	 * WordPress started its template buffer.
	 */
	public static function note_buffer() {
		self::$buffer_level = ob_get_level();
	}

	/**
	 * The template is about to print, but the site switched WordPress's template buffer off: the page is not read.
	 */
	public static function require_buffer() {
		if ( self::$buffer_level < 1 ) {
			self::$sampling = false;
			self::page_not_read();
		}
	}

	/**
	 * Tells other code that this page is served as it is, without having been read.
	 */
	private static function page_not_read() {
		/**
		 * Fires when a watched page could not be read. Headers can still be changed at this point.
		 *
		 * @param string $page Page key.
		 */
		do_action( 'wphub_skimwatch_page_not_read', self::$page );
	}

	/**
	 * Notes the output filters stacked on top of ours (callbacks we can trace to a plugin or theme).
	 */
	public static function note_inner_buffers() {
		if ( self::$buffer_level < 1 || ob_get_level() <= self::$buffer_level ) {
			return;
		}
		$handlers = ob_list_handlers();
		foreach ( array_slice( $handlers, self::$buffer_level ) as $name ) {
			$name = (string) $name;
			if ( isset( self::$inner_buffers[ $name ] ) || 'default output handler' === $name ) {
				continue; // A buffer without a filter function does not change the page.
			}
			// PHP names a closure only "Closure::__invoke": its owner cannot be told, but it is still an output filter,
			// so no other filter is credited alone for what it may have added.
			$desc = 0 === strpos( $name, 'Closure' ) ? array() : WPHub_SkimWatch_Attribution::describe_callback( $name );
			if ( ! empty( $desc['source_type'] ) && 'core' === $desc['source_type'] ) {
				continue;
			}
			if ( empty( $desc['source_type'] ) ) {
				$desc = array(
					'name'         => $name,
					'source_type'  => 'unknown',
					'source_slug'  => '',
					'source_label' => '',
				);
			}
			self::$inner_buffers[ $name ] = $desc;
		}
	}

	/**
	 * Whether this render is recorded: every render during the warm-up after a change, the first renders of each day
	 * (on a small shop that is every one: some skimmers show themselves to few visitors only), then a share.
	 *
	 * @return bool
	 */
	private static function should_sample() {
		$limit = (int) WPHub_SkimWatch_Settings::get( 'full_views_day' );
		if ( $limit > 0 ) {
			$today = gmdate( 'Ymd' );
			$count = explode( ':', (string) get_option( self::DAY_COUNT, '' ) );
			$seen  = 2 === count( $count ) && $today === $count[0] ? (int) $count[1] : 0;
			if ( $seen < $limit ) {
				update_option( self::DAY_COUNT, $today . ':' . ( $seen + 1 ), false );
				self::$full_day = true;
			}
		}
		$left = (int) get_option( 'wphub_skimwatch_warmup', 0 );
		if ( $left > 0 ) {
			update_option( 'wphub_skimwatch_warmup', $left - 1, false );
			return true;
		}
		if ( self::$full_day ) {
			return true;
		}
		$share = (int) WPHub_SkimWatch_Settings::get( 'server_sample' );
		/**
		 * Filters whether this render is recorded in the inventory.
		 *
		 * @param bool   $sample Default decision.
		 * @param string $page   Page key.
		 */
		return (bool) apply_filters( 'wphub_skimwatch_sample', wp_rand( 1, 100 ) <= $share, self::$page );
	}

	/**
	 * Records the next renders in full (after a plugin, theme or settings change, or a new script).
	 */
	public static function reset_warmup() {
		update_option( 'wphub_skimwatch_warmup', (int) WPHub_SkimWatch_Settings::get( 'warmup_renders' ), false );
	}

	/**
	 * Check id from the signed cookie of the scheduled check (0 when absent or invalid).
	 *
	 * @return int
	 */
	private static function check_request_id() {
		$name = WPHub_SkimWatch_Checks::cookie_name();
		if ( empty( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
			return 0;
		}
		$token = sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
		return WPHub_SkimWatch_Checks::verify_token( $token );
	}

	/**
	 * wp_script_attributes: nonce on scripts printed through WordPress.
	 *
	 * @param array $attributes Attributes.
	 * @return array
	 */
	public static function script_attributes( $attributes ) {
		return self::mark_wp_script( $attributes );
	}

	/**
	 * wp_inline_script_attributes: nonce on inline scripts printed through WordPress.
	 *
	 * @param array  $attributes Attributes.
	 * @param string $data       Script content.
	 * @return array
	 */
	public static function inline_script_attributes( $attributes, $data = '' ) {
		unset( $data );
		return self::mark_wp_script( $attributes );
	}

	/**
	 * Adds the nonce and remembers the element id.
	 *
	 * @param array $attributes Attributes.
	 * @return array
	 */
	private static function mark_wp_script( $attributes ) {
		if ( ! self::$active || ! is_array( $attributes ) ) {
			return $attributes;
		}
		if ( isset( $attributes['nonce'] ) && WPHub_SkimWatch_Policy::nonce() !== $attributes['nonce'] ) {
			self::$foreign_nonce = true;
			return $attributes;
		}
		/**
		 * Filters whether a script printed through WordPress gets the nonce (an extension can hold back
		 * scripts that are not approved yet).
		 *
		 * @param bool  $trust      Default true: printed through WordPress = trusted, and reported when new.
		 * @param array $attributes Script attributes.
		 */
		if ( ! apply_filters( 'wphub_skimwatch_trust_wp_script', true, $attributes ) ) {
			// Printed through WordPress without the nonce: the page reader must not take it for a raw script.
			if ( ! empty( $attributes['id'] ) ) {
				self::$held_ids[ (string) $attributes['id'] ] = true;
			}
			return $attributes;
		}
		$attributes['nonce'] = WPHub_SkimWatch_Policy::nonce();
		if ( ! empty( $attributes['id'] ) ) {
			self::$wp_ids[ (string) $attributes['id'] ] = true;
		}
		return $attributes;
	}

	/**
	 * Hooks whose callbacks get markers on recorded renders.
	 *
	 * @return string[]
	 */
	public static function marker_hooks() {
		$hooks = array(
			'wp_head',
			'wp_body_open',
			'wp_before_admin_bar_render',
			'wp_footer',
			'wp_print_scripts',
			'wp_print_footer_scripts',
			'woocommerce_before_checkout_form',
			'woocommerce_checkout_before_customer_details',
			'woocommerce_checkout_after_customer_details',
			'woocommerce_review_order_before_payment',
			'woocommerce_review_order_after_payment',
			'woocommerce_after_checkout_form',
			'woocommerce_pay_order_before_submit',
			'woocommerce_pay_order_after_submit',
			'woocommerce_before_cart',
			'woocommerce_after_cart',
			'woocommerce_thankyou',
			'woocommerce_before_single_product',
			'woocommerce_after_single_product',
		);
		/**
		 * Filters the hooks whose callbacks are traced on recorded renders.
		 *
		 * @param string[] $hooks Hook names (actions only).
		 */
		return (array) apply_filters( 'wphub_skimwatch_marker_hooks', $hooks );
	}

	/**
	 * Puts an HTML comment marker before every callback of a few output hooks, so a script can be traced to the
	 * exact function that printed it, including hooks that run inside other hooks. Only on recorded renders.
	 * Existing callbacks keep their keys and order (remove_action() still finds them); the markers take no arguments.
	 */
	private static function add_markers() {
		self::$segments     = array();
		self::$handle_owner = array();
		self::$handles_seen = null;
		self::$running      = null;
		foreach ( self::marker_hooks() as $hook ) {
			$start = self::MARKER . ':s:' . $hook;
			// At the start of the hook (not now): callbacks added later during the page build are traced too.
			add_action(
				$hook,
				static function () use ( $hook, $start ) {
					self::track_handles( null );
					if ( self::$buffer_level > 0 ) {
						echo '<!--' . esc_html( $start ) . '-->';
					}
					self::instrument_hook( $hook, true );
				},
				PHP_INT_MIN
			);
			add_action( $hook, self::marker_callback( self::MARKER . ':x:' . $hook ), PHP_INT_MAX );
		}
		// Hooks that print nothing but put scripts in WordPress's queue: traced without markers.
		foreach ( array( 'wp_enqueue_scripts', 'enqueue_block_assets' ) as $hook ) {
			add_action(
				$hook,
				static function () use ( $hook ) {
					self::track_handles( null );
					self::instrument_hook( $hook, false );
				},
				PHP_INT_MIN
			);
			add_action( $hook, self::marker_callback( '', null, false ), PHP_INT_MAX );
		}
	}

	/**
	 * Credits the script handles that appeared in WordPress's queue or registry since the last call to the callback that
	 * was running, then notes the next callback. A script file from another site is credited to the plugin that enqueued it.
	 *
	 * @param array|null $next The callback about to run (segment shape), or null.
	 */
	private static function track_handles( $next ) {
		if ( ! did_action( 'init' ) || ! isset( $GLOBALS['wp_scripts'] ) || ! ( $GLOBALS['wp_scripts'] instanceof WP_Scripts ) ) {
			self::$running = $next;
			return;
		}
		$ws    = $GLOBALS['wp_scripts'];
		$queue = array_fill_keys( (array) $ws->queue, true );
		if ( null !== self::$handles_seen && null !== self::$running ) {
			$added = array_keys( array_diff_key( $queue, self::$handles_seen['queue'] ) + array_diff_key( $ws->registered, self::$handles_seen['registered'] ) );
			foreach ( $added as $handle ) {
				if ( ! isset( self::$handle_owner[ $handle ] ) ) {
					self::$handle_owner[ $handle ] = self::$running;
				}
			}
		}
		self::$handles_seen = array(
			'queue'      => $queue,
			'registered' => $ws->registered,
		);
		self::$running      = $next;
	}

	/**
	 * The callback that registered or enqueued a handle (or a queued script that needs it).
	 *
	 * @param string $handle Script handle.
	 * @return array|null Segment shape.
	 */
	private static function owner_of_handle( $handle ) {
		if ( isset( self::$handle_owner[ $handle ] ) ) {
			return self::$handle_owner[ $handle ];
		}
		if ( ! isset( $GLOBALS['wp_scripts'] ) || ! ( $GLOBALS['wp_scripts'] instanceof WP_Scripts ) ) {
			return null;
		}
		foreach ( self::$handle_owner as $other => $owner ) {
			$dep = isset( $GLOBALS['wp_scripts']->registered[ $other ] ) ? (array) $GLOBALS['wp_scripts']->registered[ $other ]->deps : array();
			if ( in_array( $handle, $dep, true ) ) {
				return $owner;
			}
		}
		return null;
	}

	/**
	 * Puts a marker before every callback of a hook that is about to run (priorities after the current one).
	 *
	 * @param string $hook Hook name.
	 */
	private static function instrument_hook( $hook, $print = true ) {
		global $wp_filter;
		static $n = 0;
		if ( empty( $wp_filter[ $hook ] ) || ! ( $wp_filter[ $hook ] instanceof WP_Hook ) ) {
			return;
		}
		$hook_obj = $wp_filter[ $hook ];
		foreach ( $hook_obj->callbacks as $priority => $callbacks ) {
			if ( PHP_INT_MIN === $priority ) {
				continue; // Running now.
			}
			$rebuilt = array();
			foreach ( $callbacks as $key => $cb ) {
				if ( 0 === strpos( (string) $key, self::MARKER . ':' ) ) {
					continue; // A marker from an earlier run of this hook.
				}
				if ( $cb['function'] instanceof Closure && self::is_own_marker( $cb['function'] ) ) {
					$rebuilt[ $key ] = $cb;
					continue;
				}
				$id      = self::MARKER . ':b:' . ( ++$n );
				$segment = array(
					'hook'     => $hook,
					'priority' => $priority,
					'callback' => WPHub_SkimWatch_Attribution::describe_callback( $cb['function'] ),
				);
				if ( $print ) {
					self::$segments[ $id ] = $segment;
				}
				$rebuilt[ $id ]  = array(
					'function'      => self::marker_callback( $id, $segment, $print ),
					'accepted_args' => 0,
				);
				$rebuilt[ $key ] = $cb;
			}
			$hook_obj->callbacks[ $priority ] = $rebuilt;
		}
	}

	/**
	 * Whether a closure is one of this class's marker closures.
	 *
	 * @param Closure $fn Closure.
	 * @return bool
	 */
	private static function is_own_marker( $fn ) {
		try {
			$ref = new \ReflectionFunction( $fn );
			return __FILE__ === $ref->getFileName();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * A callback that notes the next traced callback and prints one marker.
	 *
	 * @param string     $id      Marker id.
	 * @param array|null $segment The callback that runs next (null at the end of a hook).
	 * @param bool       $print   Whether to print the marker.
	 * @return Closure
	 */
	private static function marker_callback( $id, $segment = null, $print = true ) {
		return static function () use ( $id, $segment, $print ) {
			self::track_handles( $segment );
			if ( $print && self::$buffer_level > 0 ) {
				echo '<!--' . esc_html( $id ) . '-->';
			}
		};
	}

	/**
	 * wp_template_enhancement_output_buffer: the finished page.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	public static function filter_page( $html ) {
		$html = (string) $html;
		try {
			return self::process( $html );
		} catch ( \Throwable $e ) {
			self::log_error( 'buffer', $e );
			self::page_not_read();
			return self::strip_markers( $html );
		}
	}

	/**
	 * Reads the page, adds nonces to approved raw scripts, returns the page.
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	public static function process( $html ) {
		if ( false === stripos( substr( $html, 0, 20000 ), '<html' ) && false === stripos( $html, '<body' ) ) {
			return self::strip_markers( $html ); // Not a page (JSON, a file): nothing to read.
		}
		if ( strlen( $html ) > self::MAX_HTML_BYTES ) {
			// Too big to read in time: approved raw scripts get no nonce, so other code is told.
			self::log_error( 'page size', new \RuntimeException( 'the page is larger than 4 MB' ) );
			self::page_not_read();
			return self::strip_markers( $html );
		}
		/**
		 * Filters how long reading one page may take, in seconds; after that the page is served unchanged.
		 *
		 * @param float $seconds Default 1.
		 */
		$deadline  = microtime( true ) + max( 0.01, (float) apply_filters( 'wphub_skimwatch_time_budget', 1.0 ) );
		$policy_on = 'off' !== self::$mode;
		$nonce     = WPHub_SkimWatch_Policy::nonce();
		$approved  = $policy_on ? WPHub_SkimWatch_Store::approved_raw_map() : array();
		$p         = new WP_HTML_Tag_Processor( $html );
		$region    = 'head';
		$stack     = array(); // Outer segments while a hook runs inside another hook.
		$items     = array();
		$seen      = array();
		$segment   = null;
		$hooks     = array(); // Page hooks that started (s) and ended (x): where a script outside every hook sits.

		while ( $p->next_token() ) {
			if ( microtime( true ) > $deadline ) {
				self::log_error( 'time budget', new \RuntimeException( 'reading the page took longer than its time budget' ) );
				self::page_not_read();
				return self::strip_markers( $html );
			}
			$type = $p->get_token_type();
			if ( '#comment' === $type ) {
				$text = trim( $p->get_modifiable_text() );
				if ( 0 !== strpos( $text, self::MARKER . ':' ) ) {
					continue;
				}
				$kind = substr( $text, strlen( self::MARKER ) + 1, 1 );
				if ( 's' === $kind || 'x' === $kind ) {
					$hooks[ $text ] = true;
				}
				if ( 's' === $kind ) {
					$stack[] = $segment;
					$segment = null;
					if ( self::MARKER . ':s:wp_footer' === $text ) {
						$region = 'footer';
					}
				} elseif ( 'x' === $kind ) {
					$segment = $stack ? array_pop( $stack ) : null;
				} elseif ( 'b' === $kind && isset( self::$segments[ $text ] ) ) {
					$segment = self::$segments[ $text ];
				}
				continue;
			}
			if ( '#tag' !== $type || $p->is_tag_closer() ) {
				continue;
			}
			$tag = $p->get_tag();
			if ( 'BODY' === $tag ) {
				$region = 'body';
			}

			if ( 'SCRIPT' === $tag ) {
				$item = self::script_item( $p, $nonce, $region );
				if ( null === $item ) {
					continue;
				}
				// The same identity twice on one page: the second copy is a different script.
				$base = $item['identity'];
				$k    = 2;
				while ( isset( $seen[ $item['identity'] ] ) ) {
					$item['identity'] = $base . '#' . $k++;
				}
				$seen[ $item['identity'] ]  = true;
				$item['identity_hash']      = WPHub_SkimWatch_Store::identity_hash( $item['identity'] );
				if ( $policy_on && 'raw' === $item['via'] && isset( $approved[ $item['identity_hash'] ] ) && hash_equals( $approved[ $item['identity_hash'] ], $item['shape_hash'] ) ) {
					$p->set_attribute( 'nonce', $nonce );
					$item['nonce_added'] = true;
				}
				if ( self::$sampling && count( $items ) < self::MAX_ITEMS ) {
					$item['segment'] = $segment;
					if ( '' !== $item['handle'] ) {
						$owner = self::owner_of_handle( $item['handle'] );
						if ( $owner ) {
							$item['enqueued_by'] = $owner;
						}
					}
					if ( null === $segment && 'raw' === $item['via'] ) {
						$item['outside'] = self::outside_place( $region, $hooks );
						if ( self::$inner_buffers ) {
							$item['buffers'] = array_values( self::$inner_buffers );
						}
					}
					$items[] = $item;
				}
				continue;
			}

			if ( ! self::$sampling || count( $items ) >= self::MAX_ITEMS ) {
				continue;
			}
			foreach ( self::other_items( $p, $tag, $region ) as $item ) {
				$base = $item['identity'];
				$k    = 2;
				while ( isset( $seen[ $item['identity'] ] ) ) {
					$item['identity'] = $base . '#' . $k++;
				}
				$seen[ $item['identity'] ] = true;
				$item['identity_hash']     = WPHub_SkimWatch_Store::identity_hash( $item['identity'] );
				$item['segment']           = $segment;
				if ( null === $segment ) {
					$item['outside'] = self::outside_place( $region, $hooks );
				}
				$items[]                   = $item;
			}
		}

		$out = self::strip_markers( $p->get_updated_html() );
		if ( self::$sampling ) {
			self::$items = $items;
			if ( ! has_action( 'shutdown', array( __CLASS__, 'record_items' ) ) ) {
				add_action( 'shutdown', array( __CLASS__, 'record_items' ), 100 );
			}
		}
		return $out;
	}

	/**
	 * Inventory item for a SCRIPT tag (null for data blocks that never run).
	 *
	 * @param WP_HTML_Tag_Processor $p      Processor on the SCRIPT tag.
	 * @param string                $nonce  This request's nonce.
	 * @param string                $region head | body | footer.
	 * @return array|null
	 */
	private static function script_item( $p, $nonce, $region ) {
		$type = strtolower( trim( (string) $p->get_attribute( 'type' ) ) );
		if ( '' !== $type && ! self::is_executable_type( $type ) ) {
			return null;
		}
		$src = $p->get_attribute( 'src' );
		if ( ! is_string( $src ) || '' === $src ) {
			// Scripts delayed by optimisation plugins keep their address in a data attribute.
			foreach ( array( 'data-src', 'data-rocket-src', 'data-litespeed-src', 'data-cfasync-src', 'data-wpmeteor-src' ) as $alt ) {
				$value = $p->get_attribute( $alt );
				if ( is_string( $value ) && '' !== $value ) {
					$src = $value;
					break;
				}
			}
		}
		$id       = $p->get_attribute( 'id' );
		$id       = is_string( $id ) ? substr( $id, 0, 180 ) : '';
		$given    = $p->get_attribute( 'nonce' );
		$via      = ( is_string( $given ) && '' !== $given && hash_equals( $nonce, $given ) ) ? 'wp' : 'raw';
		if ( 'raw' === $via && ( ! is_string( $given ) || '' === $given ) && '' !== $id && isset( self::$held_ids[ $id ] ) ) {
			$via = 'wp'; // Printed through WordPress; an extension held its nonce back.
		}
		$is_mod   = 'module' === $type;
		$kind     = 'importmap' === $type ? 'importmap' : ( $is_mod ? 'module' : ( is_string( $src ) && '' !== $src ? 'external' : 'inline' ) );
		$item     = array(
			'kind'        => $kind,
			'via'         => $via,
			'type'        => $type,
			'region'      => $region,
			'element_id'  => $id,
			'handle'      => self::handle_from_id( $id ),
			'url'         => '',
			'host'        => '',
			'version'     => '',
			'shape_hash'  => '',
			'exact_hash'  => '',
			'sample'      => '',
			'hosts'       => array(),
			'flags'       => array(),
			'snippet'     => '',
			'same_site'   => false,
			'segment'     => null,
		);
		if ( is_string( $src ) && '' !== $src ) {
			$parts             = WPHub_SkimWatch_Fingerprint::parse_src( $src );
			$item['url']       = $parts['url'];
			$item['host']      = $parts['host'];
			$item['version']   = $parts['version'];
			$item['same_site'] = $parts['same_site'];
			$item['hosts']     = array( $parts['host'] );
			$item['shape_hash'] = hash( 'sha256', $parts['identity'] );
			$item['identity']  = ( $is_mod ? 'mod|' : 'ext|' ) . $parts['identity'];
			$item['sample']    = $parts['url'];
			if ( ! $parts['same_site'] && '' !== $parts['host'] ) {
				$item['snippet'] = $parts['host'];
			}
			return $item;
		}
		$text               = $p->get_modifiable_text();
		$shape              = WPHub_SkimWatch_Fingerprint::shape( $text );
		$item['shape_hash'] = $shape['hash'];
		$item['exact_hash'] = WPHub_SkimWatch_Fingerprint::exact( $text );
		$item['hosts']      = $shape['hosts'];
		$item['flags']      = $shape['flags'];
		$item['sample']     = WPHub_SkimWatch_Fingerprint::sample( $text );
		if ( 'raw' === $via ) {
			$item['snippet'] = WPHub_SkimWatch_Fingerprint::search_snippet( $text );
		}
		$prefix = 'importmap' === $kind ? 'imp|' : ( $is_mod ? 'mod|' : 'inl|' );
		// WordPress gives its inline scripts stable ids ("wc-checkout-js-extra"); others are known by their shape.
		$item['identity'] = '' !== $id ? $prefix . $id : $prefix . $region . '|' . substr( $shape['hash'], 0, 24 );
		return $item;
	}

	/**
	 * Script types that run (or that an optimisation plugin will make run later).
	 *
	 * @param string $type Lower-case type attribute.
	 * @return bool
	 */
	private static function is_executable_type( $type ) {
		if ( preg_match( '#^(text|application)/(x-)?(java|ecma)script$#', $type ) || in_array( $type, array( 'module', 'importmap', 'speculationrules', 'text/jscript', 'text/livescript' ), true ) ) {
			return true;
		}
		// Data blocks: JSON, templates, plain text never run.
		if ( false !== strpos( $type, 'json' ) || preg_match( '#^text/(html|plain|template|x-template|x-handlebars|x-tmpl|x-jquery-tmpl|x-mustache|x-underscore|css|markdown)#', $type ) ) {
			return false;
		}
		// Anything else is most likely a script delayed by an optimisation plugin (type="rocketlazyloadscript").
		return true;
	}

	/**
	 * WordPress handle from an element id ("wc-checkout-js-extra" => "wc-checkout").
	 *
	 * @param string $id Element id.
	 * @return string
	 */
	private static function handle_from_id( $id ) {
		if ( '' === $id ) {
			return '';
		}
		if ( preg_match( '/^(.+?)-js(?:-(?:extra|before|after|translations))?$/', $id, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '/^(.+?)-js-module$/', $id, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Event handlers, javascript: links and off-site frames and forms on one tag.
	 *
	 * @param WP_HTML_Tag_Processor $p      Processor.
	 * @param string                $tag    Tag name.
	 * @param string                $region Region.
	 * @return array Items.
	 */
	private static function other_items( $p, $tag, $region ) {
		$items = array();
		$names = $p->get_attribute_names_with_prefix( 'on' );
		if ( $names ) {
			$el_id = $p->get_attribute( 'id' );
			$el_nm = $p->get_attribute( 'name' );
			$where = strtolower( $tag ) . ( is_string( $el_id ) && '' !== $el_id ? '#' . substr( $el_id, 0, 60 ) : ( is_string( $el_nm ) && '' !== $el_nm ? '[name=' . substr( $el_nm, 0, 60 ) . ']' : '' ) );
			foreach ( $names as $name ) {
				$code = (string) $p->get_attribute( $name );
				if ( '' === trim( $code ) ) {
					continue;
				}
				$shape   = WPHub_SkimWatch_Fingerprint::shape( $code );
				$items[] = self::simple_item( 'handler', 'evt|' . $where . '|' . $name . '|' . substr( $shape['hash'], 0, 16 ), $region, $shape, $code, $where . ' ' . $name );
			}
		}
		$url_attrs = array(
			'A'      => 'href',
			'AREA'   => 'href',
			'FORM'   => 'action',
			'BUTTON' => 'formaction',
			'INPUT'  => 'formaction',
			'IFRAME' => 'src',
			'EMBED'  => 'src',
			'OBJECT' => 'data',
		);
		if ( isset( $url_attrs[ $tag ] ) ) {
			$value = $p->get_attribute( $url_attrs[ $tag ] );
			if ( is_string( $value ) && '' !== $value ) {
				$plain = preg_replace( '/[\s\x00-\x1f]+/', '', strtolower( html_entity_decode( $value, ENT_QUOTES ) ) );
				if ( 0 === strpos( $plain, 'javascript:' ) ) {
					$shape   = WPHub_SkimWatch_Fingerprint::shape( substr( $value, 11 ) );
					$items[] = self::simple_item( 'jsurl', 'jsu|' . strtolower( $tag ) . '|' . substr( $shape['hash'], 0, 16 ), $region, $shape, $value, strtolower( $tag ) . ' ' . $url_attrs[ $tag ] );
				} elseif ( in_array( $tag, array( 'FORM', 'IFRAME', 'EMBED', 'OBJECT' ), true ) && preg_match( '#^(https?:)?//#i', trim( $value ) ) ) {
					$parts = WPHub_SkimWatch_Fingerprint::parse_src( $value );
					if ( ! $parts['same_site'] && '' !== $parts['host'] ) {
						$kind    = 'FORM' === $tag ? 'form' : 'frame';
						$item    = self::simple_item( $kind, ( 'form' === $kind ? 'frm|' : 'ifr|' ) . $parts['host'] . $parts['path'], $region, null, $parts['url'], strtolower( $tag ) );
						$item['url']     = $parts['url'];
						$item['host']    = $parts['host'];
						$item['hosts']   = array( $parts['host'] );
						$item['snippet'] = $parts['host'];
						$item['shape_hash'] = hash( 'sha256', $parts['host'] . $parts['path'] );
						$items[] = $item;
					}
				}
			}
		}
		return $items;
	}

	/**
	 * Item for a handler / javascript: link / frame / form.
	 *
	 * @param string     $kind     Kind.
	 * @param string     $identity Identity.
	 * @param string     $region   Region.
	 * @param array|null $shape    Shape result.
	 * @param string     $code     Code or address.
	 * @param string     $where    Where on the page (tag + attribute).
	 * @return array
	 */
	private static function simple_item( $kind, $identity, $region, $shape, $code, $where ) {
		return array(
			'kind'        => $kind,
			'via'         => 'raw',
			'type'        => '',
			'region'      => $region,
			'element_id'  => substr( $where, 0, 180 ),
			'handle'      => '',
			'url'         => '',
			'host'        => '',
			'version'     => '',
			'shape_hash'  => $shape ? $shape['hash'] : '',
			'exact_hash'  => WPHub_SkimWatch_Fingerprint::exact( $code ),
			'sample'      => WPHub_SkimWatch_Fingerprint::sample( $code ),
			'hosts'       => $shape ? $shape['hosts'] : array(),
			'flags'       => $shape ? $shape['flags'] : array(),
			'snippet'     => $shape ? WPHub_SkimWatch_Fingerprint::search_snippet( $code ) : '',
			'same_site'   => false,
			'segment'     => null,
			'identity'    => substr( $identity, 0, 240 ),
		);
	}

	/**
	 * Where on the page an item printed outside every traced hook sits. Output filters add their code just before
	 * </head> or </body> (after wp_head / wp_footer); the page body is the theme's layout (templates, widgets, blocks).
	 *
	 * @param string $region Region.
	 * @param array  $hooks  Markers of hooks that started (s) or ended (x) so far.
	 * @return string head_before | head_after | body | footer_after
	 */
	private static function outside_place( $region, array $hooks ) {
		if ( 'head' === $region ) {
			return isset( $hooks[ self::MARKER . ':x:wp_head' ] ) ? 'head_after' : 'head_before';
		}
		if ( 'footer' === $region && isset( $hooks[ self::MARKER . ':x:wp_footer' ] ) ) {
			return 'footer_after';
		}
		return 'body';
	}

	/**
	 * Removes the marker comments.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function strip_markers( $html ) {
		if ( false === strpos( $html, '<!--' . self::MARKER . ':' ) ) {
			return $html;
		}
		return (string) preg_replace( '/<!--' . self::MARKER . ':[a-z]:[A-Za-z0-9_:\-]+-->/', '', $html );
	}

	/**
	 * Records the items of this render. Runs on shutdown, after the page was sent.
	 */
	public static function record_items() {
		$items = self::$items;
		self::$items = array();
		try {
			$path_key = in_array( self::$page, WPHub_SkimWatch_Pages::tracked_by_address(), true ) ? WPHub_SkimWatch_Pages::path_key() : '';
			$result   = WPHub_SkimWatch_Recorder::record( self::$page, $items, 'server', $path_key );
			if ( self::$check_id ) {
				set_transient(
					'wphub_skimwatch_check_' . self::$check_id . '_' . WPHub_SkimWatch_Pages::path_key(),
					array(
						'identities'    => wp_list_pluck( $items, 'identity_hash' ),
						'count'         => count( $items ),
						'nonce'         => WPHub_SkimWatch_Policy::nonce(),
						'foreign_nonce' => self::$foreign_nonce,
						'result'        => $result,
					),
					HOUR_IN_SECONDS
				);
			}
		} catch ( \Throwable $e ) {
			self::log_error( 'record', $e );
		}
	}

	/**
	 * Items of the last processed page (tests).
	 *
	 * @return array
	 */
	public static function last_items() {
		return self::$items;
	}

	/**
	 * Resets the request state (tests and sub-requests).
	 */
	public static function reset() {
		self::$page           = '';
		self::$active         = false;
		self::$sampling       = false;
		self::$check_id       = 0;
		self::$mode           = 'off';
		self::$segments       = array();
		self::$buffer_level   = 0;
		self::$inner_buffers  = array();
		self::$handle_owner   = array();
		self::$handles_seen   = null;
		self::$running        = null;
		self::$wp_ids         = array();
		self::$held_ids       = array();
		self::$items          = array();
		self::$foreign_nonce  = false;
		self::$full_day       = false;
	}

	/**
	 * Sets the request state directly (tests).
	 *
	 * @param string $page     Page key.
	 * @param string $mode     Mode.
	 * @param bool   $sampling Sampling.
	 */
	public static function simulate( $page, $mode, $sampling ) {
		self::$page     = $page;
		self::$mode     = $mode;
		self::$sampling = $sampling;
		self::$active   = true;
	}

	/**
	 * Logs an internal error once per hour per place (never breaks the page).
	 *
	 * @param string     $where Place.
	 * @param \Throwable $e     Error.
	 */
	public static function log_error( $where, $e ) {
		$key = 'wphub_skimwatch_err_' . md5( $where . get_class( $e ) );
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, HOUR_IN_SECONDS );
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'SkimWatch (' . $where . '): ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug log only.
		}
		// One row per place and day (repeats add to its count), so at most one email per place a day.
		WPHub_SkimWatch_Store::add_event(
			'internal_error',
			'warning',
			/* translators: 1: part of the plugin, 2: error message */
			sprintf( __( 'SkimWatch could not read a payment page (%1$s): %2$s. The page was served unchanged.', 'skimwatch-for-woocommerce' ), $where, substr( $e->getMessage(), 0, 300 ) ),
			array(),
			(string) self::$page,
			'',
			'internal_error:' . $where . ':' . gmdate( 'Y-m-d' )
		);
	}
}
