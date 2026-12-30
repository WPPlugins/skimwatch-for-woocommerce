<?php
/**
 * Admin screens: WooCommerce → SkimWatch.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
final class WPHub_SkimWatch_Admin {

	const SLUG = 'wphub-skimwatch';
	const CAP  = 'manage_woocommerce';

	/**
	 * Checkbox settings (an unticked box is not posted).
	 */
	const CHECKBOXES = array( 'alert_new', 'alert_changed', 'alert_removed', 'alert_checks', 'alert_headers', 'monitor_cart', 'monitor_product', 'monitor_thankyou', 'verify_files', 'keep_data' );

	/**
	 * Hooks (admin requests).
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'first_review_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPHUB_SKIMWATCH_FILE ), array( __CLASS__, 'action_links' ) );
		foreach ( array( 'decide', 'baseline', 'run_check', 'export', 'resolve', 'save' ) as $action ) {
			add_action( 'admin_post_wphub_skimwatch_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	/**
	 * Toolbar item on the shop's payment pages (every request, also outside wp-admin).
	 */
	public static function register_toolbar() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'toolbar' ), 100 );
	}

	/* ------------------------------------------------------------------ */
	/* Menu, assets, links                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * WooCommerce → SkimWatch.
	 */
	public static function menu() {
		$label = __( 'SkimWatch', 'skimwatch-for-woocommerce' );
		$count = get_option( 'wphub_skimwatch_baseline_done' ) ? WPHub_SkimWatch_Store::status_counts()['review'] : 0;
		if ( $count ) {
			$label .= ' <span class="awaiting-mod count-' . (int) $count . '"><span class="pending-count">' . (int) $count . '</span></span>';
		}
		add_submenu_page( 'woocommerce', __( 'SkimWatch', 'skimwatch-for-woocommerce' ), $label, self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Styles and script on our screen only.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'wphub-skimwatch-admin', WPHUB_SKIMWATCH_URL . 'assets/css/admin.css', array(), WPHUB_SKIMWATCH_VERSION );
		wp_enqueue_script( 'wphub-skimwatch-admin', WPHUB_SKIMWATCH_URL . 'assets/js/admin.js', array(), WPHUB_SKIMWATCH_VERSION, true );
		wp_localize_script(
			'wphub-skimwatch-admin',
			'wphubSkimWatch',
			array(
				'copied'      => __( 'Copied', 'skimwatch-for-woocommerce' ),
				'needReason'  => __( 'Write why (at least 3 characters): it is kept as evidence.', 'skimwatch-for-woocommerce' ),
				'pickScripts' => __( 'Select at least one script first.', 'skimwatch-for-woocommerce' ),
			)
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'overview' ) ) . '">' . esc_html__( 'Open', 'skimwatch-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Address of a screen.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	public static function url( $tab = 'overview', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Tabs.
	 *
	 * @return array tab => label
	 */
	private static function tabs() {
		$tabs = array(
			'overview' => __( 'Overview', 'skimwatch-for-woocommerce' ),
			'scripts'  => __( 'Scripts', 'skimwatch-for-woocommerce' ),
			'changes'  => __( 'Changes', 'skimwatch-for-woocommerce' ),
			'policy'   => __( 'Policy', 'skimwatch-for-woocommerce' ),
			'evidence' => __( 'Evidence', 'skimwatch-for-woocommerce' ),
			'settings' => __( 'Settings', 'skimwatch-for-woocommerce' ),
		);
		/**
		 * Filters the tabs of the SkimWatch screen. Add a tab here and render it on
		 * "wphub_skimwatch_render_tab_{tab}".
		 *
		 * @param array $tabs tab => label.
		 */
		return (array) apply_filters( 'wphub_skimwatch_admin_tabs', $tabs );
	}

	/* ------------------------------------------------------------------ */
	/* Screen                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * The screen.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to open this screen.', 'skimwatch-for-woocommerce' ) );
		}
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		echo '<div class="wrap wphub-skimwatch">';
		echo '<h1>' . esc_html__( 'SkimWatch', 'skimwatch-for-woocommerce' ) . '</h1>';
		echo '<p class="wphub-skimwatch-sub">' . esc_html__( 'Every script on your payment pages, who added it, and an email when one is new or changed.', 'skimwatch-for-woocommerce' ) . '</p>';
		echo '<hr class="wp-header-end">';
		echo '<nav class="nav-tab-wrapper wphub-skimwatch-tabs" aria-label="' . esc_attr__( 'SkimWatch sections', 'skimwatch-for-woocommerce' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$active = $key === $tab;
			$extra  = '';
			if ( 'scripts' === $key ) {
				$review = WPHub_SkimWatch_Store::status_counts()['review'];
				if ( $review ) {
					$extra = ' <span class="wphub-skimwatch-count">' . (int) $review . '</span>';
				}
			}
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s%5$s</a>',
				esc_url( self::url( $key ) ),
				$active ? ' nav-tab-active' : '',
				$active ? ' aria-current="page"' : '',
				esc_html( $label ),
				$extra // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from an integer.
			);
		}
		echo '</nav>';
		self::result_notice();

		switch ( $tab ) {
			case 'scripts':
				$id = isset( $_GET['script'] ) ? absint( $_GET['script'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$id ? self::render_script( $id ) : self::render_scripts();
				break;
			case 'changes':
				self::render_changes();
				break;
			case 'policy':
				self::render_policy();
				break;
			case 'evidence':
				self::render_evidence();
				break;
			case 'settings':
				self::render_settings();
				break;
			case 'overview':
				self::render_overview();
				break;
			default:
				/**
				 * Renders a tab added through "wphub_skimwatch_admin_tabs".
				 */
				do_action( 'wphub_skimwatch_render_tab_' . $tab );
		}
		echo '</div>';
	}

	/**
	 * Message after an action (from the redirect's query arguments).
	 */
	private static function result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$done  = isset( $_GET['wphub_sw_done'] ) ? sanitize_key( wp_unslash( $_GET['wphub_sw_done'] ) ) : '';
		$count = isset( $_GET['wphub_sw_n'] ) ? absint( $_GET['wphub_sw_n'] ) : 0;
		$error = isset( $_GET['wphub_sw_error'] ) ? sanitize_key( wp_unslash( $_GET['wphub_sw_error'] ) ) : '';
		// phpcs:enable
		$messages = array(
			/* translators: %d: number of scripts */
			'approved' => sprintf( _n( '%d script approved.', '%d scripts approved.', $count, 'skimwatch-for-woocommerce' ), $count ),
			/* translators: %d: number of scripts */
			'rejected' => sprintf( _n( '%d script rejected.', '%d scripts rejected.', $count, 'skimwatch-for-woocommerce' ), $count ),
			/* translators: %d: number of scripts */
			'review'   => sprintf( _n( '%d script moved back to review.', '%d scripts moved back to review.', $count, 'skimwatch-for-woocommerce' ), $count ),
			/* translators: %d: number of scripts */
			'baseline' => sprintf( _n( 'First review saved: %d script approved. From now on you get an email about every new or changed script.', 'First review saved: %d scripts approved. From now on you get an email about every new or changed script.', $count, 'skimwatch-for-woocommerce' ), $count ),
			'checked'  => __( 'Check finished. The result is below.', 'skimwatch-for-woocommerce' ),
			/* translators: %d: number of changes */
			'resolved' => sprintf( _n( '%d change marked as seen.', '%d changes marked as seen.', $count, 'skimwatch-for-woocommerce' ), $count ),
			'saved'    => __( 'Settings saved.', 'skimwatch-for-woocommerce' ),
		);
		$errors   = array(
			'reason'  => __( 'Nothing was changed: write why (at least 3 characters). The reason is kept as evidence.', 'skimwatch-for-woocommerce' ),
			'none'    => __( 'Nothing was changed: no script was selected.', 'skimwatch-for-woocommerce' ),
			'busy'    => __( 'A check is already running. Try again in a few minutes.', 'skimwatch-for-woocommerce' ),
			'failed'  => __( 'The check failed. The reason is below.', 'skimwatch-for-woocommerce' ),
		);
		/**
		 * Filters the messages shown after an action (key of the "wphub_sw_done" / "wphub_sw_error" query argument => text).
		 *
		 * @param array $messages Success messages.
		 * @param array $errors   Error messages.
		 * @param int   $count    Number from the "wphub_sw_n" query argument.
		 */
		$messages = (array) apply_filters( 'wphub_skimwatch_result_messages', $messages, $count );
		/** This filter is documented above. */
		$errors = (array) apply_filters( 'wphub_skimwatch_result_errors', $errors, $count );
		if ( isset( $messages[ $done ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $messages[ $done ] ) . '</p></div>';
		}
		if ( isset( $errors[ $error ] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $errors[ $error ] ) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Overview                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Overview tab.
	 */
	private static function render_overview() {
		$counts   = WPHub_SkimWatch_Store::status_counts();
		$mode     = WPHub_SkimWatch_Pages::mode_for( 'checkout' );
		$last     = get_option( 'wphub_skimwatch_last_check' );
		$reports  = WPHub_SkimWatch_Reports::totals( 24 );
		$baseline = (bool) get_option( 'wphub_skimwatch_baseline_done' );
		$total    = array_sum( $counts );

		echo '<div class="wphub-skimwatch-tiles">';
		self::tile(
			__( 'Payment pages', 'skimwatch-for-woocommerce' ),
			self::mode_label( $mode ),
			self::mode_hint( $mode ),
			'off' === $mode ? 'warn' : ( 'report' === $mode ? 'info' : 'good' ),
			self::url( 'policy' )
		);
		self::tile(
			__( 'Scripts', 'skimwatch-for-woocommerce' ),
			/* translators: %d: number of approved scripts */
			sprintf( __( '%d approved', 'skimwatch-for-woocommerce' ), $counts['approved'] ),
			$counts['review']
				/* translators: %d: number of scripts to review */
				? sprintf( _n( '%d needs your review', '%d need your review', $counts['review'], 'skimwatch-for-woocommerce' ), $counts['review'] )
				: ( $total ? __( 'Nothing waits for you', 'skimwatch-for-woocommerce' ) : __( 'Not recorded yet', 'skimwatch-for-woocommerce' ) ),
			$counts['review'] ? 'warn' : 'good',
			self::url( 'scripts', $counts['review'] ? array( 'status' => 'review' ) : array() )
		);
		if ( is_array( $last ) ) {
			$state = 'failed' === $last['status'] ? 'bad' : ( 'changes' === $last['status'] ? 'warn' : 'good' );
			self::tile( __( 'Last check', 'skimwatch-for-woocommerce' ), self::ago( (int) $last['time'] ), (string) $last['summary'], $state, self::url( 'evidence' ) );
		} else {
			self::tile( __( 'Last check', 'skimwatch-for-woocommerce' ), __( 'Not run yet', 'skimwatch-for-woocommerce' ), sprintf( /* translators: %s: how often, such as Weekly or Daily */ __( 'Runs on a schedule (%s). You can run it now on Evidence.', 'skimwatch-for-woocommerce' ), self::frequency_label() ), 'info', self::url( 'evidence' ) );
		}
		self::tile(
			__( 'Browser reports, 24 h', 'skimwatch-for-woocommerce' ),
			number_format_i18n( (int) $reports['hits'] ),
			$reports['hits']
				? __( 'Scripts a browser saw that are not on the list', 'skimwatch-for-woocommerce' )
				: __( 'No browser reported an unlisted script', 'skimwatch-for-woocommerce' ),
			$reports['hits'] ? 'warn' : 'good',
			self::url( 'changes', array( 'type' => 'violation' ) )
		);
		echo '</div>';

		if ( ! $total ) {
			echo '<div class="wphub-skimwatch-card">';
			echo '<h2>' . esc_html__( 'Waiting for the first visit', 'skimwatch-for-woocommerce' ) . '</h2>';
			echo '<p>' . esc_html__( 'SkimWatch lists the scripts when your checkout is loaded with something in the cart. Run the check to do that now (it uses a test cart, places no order and removes the cart afterwards).', 'skimwatch-for-woocommerce' ) . '</p>';
			self::run_check_button();
			echo '</div>';
		} elseif ( ! $baseline ) {
			self::render_first_review();
		}

		/**
		 * Prints more cards on the Overview tab, below the tiles.
		 */
		do_action( 'wphub_skimwatch_overview_cards' );

		// Changes that wait.
		$events = WPHub_SkimWatch_Store::events(
			array(
				'severities' => array( 'warning', 'critical' ),
				'unresolved' => true,
				'per_page'   => 8,
			)
		);
		echo '<div class="wphub-skimwatch-card">';
		echo '<h2>' . esc_html__( 'Changes that need a look', 'skimwatch-for-woocommerce' ) . '</h2>';
		if ( $events['rows'] ) {
			self::events_table( $events['rows'], false );
			echo '<p><a href="' . esc_url( self::url( 'changes', array( 'view' => 'open' ) ) ) . '">' . esc_html__( 'All open changes', 'skimwatch-for-woocommerce' ) . ' →</a></p>';
		} else {
			echo '<p class="wphub-skimwatch-empty">' . esc_html__( 'Nothing waits. New and changed scripts show up here and are emailed to you.', 'skimwatch-for-woocommerce' ) . '</p>';
		}
		echo '</div>';

		echo '<div class="wphub-skimwatch-card wphub-skimwatch-muted">';
		echo '<h2>' . esc_html__( 'What your customers see', 'skimwatch-for-woocommerce' ) . '</h2>';
		$text = __( 'Nothing. The policy is an invisible header of the page, and the lists, emails and this screen are for shop managers only. In report-only mode no script is ever blocked.', 'skimwatch-for-woocommerce' );
		/**
		 * Filters the text of the "What your customers see" card.
		 *
		 * @param string $text Text.
		 * @param string $mode Mode of the payment pages.
		 */
		echo '<p>' . esc_html( apply_filters( 'wphub_skimwatch_customers_text', $text, $mode ) ) . '</p>';
		echo '</div>';
	}

	/**
	 * First review panel (before alerts start).
	 */
	private static function render_first_review() {
		$split = WPHub_SkimWatch_Approvals::baseline_split();
		$bulk  = count( $split['bulk'] );
		$one   = count( $split['individual'] );
		$user  = wp_get_current_user();
		echo '<div class="wphub-skimwatch-card wphub-skimwatch-first">';
		echo '<h2>' . esc_html__( 'First review', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'SkimWatch has listed the scripts that are on your payment pages now. Approve them once: from then on you get an email about every script that is new or changed, and the list is your record of who approved what and why.', 'skimwatch-for-woocommerce' ) . '</p>';
		echo '<ul class="wphub-skimwatch-split">';
		/* translators: %d: number of scripts */
		echo '<li><strong>' . esc_html( sprintf( _n( '%d script can be approved together', '%d scripts can be approved together', $bulk, 'skimwatch-for-woocommerce' ), $bulk ) ) . '</strong> — ' . esc_html__( 'files and data printed through WordPress by an installed plugin or theme.', 'skimwatch-for-woocommerce' ) . '</li>';
		/* translators: %d: number of scripts */
		echo '<li><strong>' . esc_html( sprintf( _n( '%d script needs a look on its own', '%d scripts need a look on their own', $one, 'skimwatch-for-woocommerce' ), $one ) ) . '</strong> — ' . esc_html__( 'printed outside WordPress\'s script functions, from another site, stored in a setting or by an unknown source.', 'skimwatch-for-woocommerce' ) . '</li>';
		echo '</ul>';
		if ( $bulk ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wphub-skimwatch-reasonform">';
			wp_nonce_field( 'wphub_skimwatch_baseline' );
			echo '<input type="hidden" name="action" value="wphub_skimwatch_baseline">';
			echo '<label for="wphub-sw-baseline-reason">' . esc_html__( 'Reason (kept as evidence)', 'skimwatch-for-woocommerce' ) . '</label>';
			/* translators: 1: user name, 2: date */
			$default = sprintf( __( 'Scripts on the checkout when SkimWatch was installed, from installed plugins and the theme; reviewed by %1$s on %2$s.', 'skimwatch-for-woocommerce' ), $user->display_name, wp_date( get_option( 'date_format' ) ) );
			echo '<textarea id="wphub-sw-baseline-reason" name="reason" rows="3" required minlength="3">' . esc_textarea( $default ) . '</textarea>';
			/* translators: %d: number of scripts */
			echo '<p><button type="submit" class="button button-primary">' . esc_html( sprintf( _n( 'Approve %d script', 'Approve %d scripts', $bulk, 'skimwatch-for-woocommerce' ), $bulk ) ) . '</button> ';
			echo '<a class="button" href="' . esc_url( self::url( 'scripts', array( 'status' => 'review' ) ) ) . '">' . esc_html__( 'See the list first', 'skimwatch-for-woocommerce' ) . '</a></p>';
			echo '</form>';
		}
		if ( $one ) {
			echo '<h3>' . esc_html__( 'Look at these one by one', 'skimwatch-for-woocommerce' ) . '</h3>';
			echo '<p>' . esc_html__( 'Open each one to see who printed it and the start of its code. Approve only what you recognise.', 'skimwatch-for-woocommerce' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'wphub_skimwatch_decide' );
			echo '<input type="hidden" name="action" value="wphub_skimwatch_decide">';
			echo '<input type="hidden" name="back" value="' . esc_attr( self::url( 'overview' ) ) . '">';
			self::scripts_table( array_slice( $split['individual'], 0, 50 ), true );
			echo '<div class="wphub-skimwatch-spaced">';
			self::decision_bar( false, false );
			echo '</div></form>';
		}
		echo '</div>';
	}

	/**
	 * A status tile.
	 *
	 * @param string $label Label.
	 * @param string $value Big value.
	 * @param string $hint  Small line.
	 * @param string $tone  good | info | warn | bad.
	 * @param string $link  Address.
	 */
	private static function tile( $label, $value, $hint, $tone, $link ) {
		printf(
			'<a class="wphub-skimwatch-tile is-%1$s" href="%2$s"><span class="wphub-skimwatch-tile-label">%3$s</span><span class="wphub-skimwatch-tile-value">%4$s</span><span class="wphub-skimwatch-tile-hint">%5$s</span></a>',
			esc_attr( $tone ),
			esc_url( $link ),
			esc_html( $label ),
			esc_html( $value ),
			esc_html( $hint )
		);
	}

	/**
	 * Label of a mode.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	public static function mode_label( $mode ) {
		$labels = array(
			'off'    => __( 'Policy off', 'skimwatch-for-woocommerce' ),
			'report' => __( 'Report only', 'skimwatch-for-woocommerce' ),
		);
		/**
		 * Filters the short names of the modes.
		 *
		 * @param array $labels mode => label.
		 */
		$labels = (array) apply_filters( 'wphub_skimwatch_mode_labels', $labels );
		return isset( $labels[ $mode ] ) ? $labels[ $mode ] : $mode;
	}

	/**
	 * One line about a mode.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	private static function mode_hint( $mode ) {
		$hint = 'report' === $mode
			? __( 'Browsers report unlisted scripts; nothing is blocked', 'skimwatch-for-woocommerce' )
			: __( 'Scripts are listed, browsers send no reports', 'skimwatch-for-woocommerce' );
		/**
		 * Filters the line shown next to a mode.
		 *
		 * @param string $hint Text.
		 * @param string $mode Mode.
		 */
		return (string) apply_filters( 'wphub_skimwatch_mode_hint', $hint, $mode );
	}

	/**
	 * "Run the check now" button.
	 */
	private static function run_check_button() {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wphub-skimwatch-inline">';
		wp_nonce_field( 'wphub_skimwatch_run_check' );
		echo '<input type="hidden" name="action" value="wphub_skimwatch_run_check">';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Run the check now', 'skimwatch-for-woocommerce' ) . '</button>';
		echo '</form>';
	}

	/* ------------------------------------------------------------------ */
	/* Scripts                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Scripts tab: list.
	 */
	private static function render_scripts() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters only.
		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$page    = isset( $_GET['page_key'] ) ? sanitize_key( wp_unslash( $_GET['page_key'] ) ) : '';
		$source  = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '';
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$removed = ! empty( $_GET['removed'] );
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		if ( ! in_array( $status, array( '', 'review', 'approved', 'rejected' ), true ) ) {
			$status = '';
		}
		$counts = WPHub_SkimWatch_Store::status_counts();
		$list   = WPHub_SkimWatch_Store::scripts(
			array(
				'status'          => $status,
				'page_key'        => $page,
				'source'          => $source,
				'search'          => $search,
				'include_removed' => $removed,
				'orderby'         => '' === $status ? 'attention' : ( 'review' === $status ? 'first_seen' : 'source' ),
				'order'           => 'review' === $status ? 'desc' : 'asc',
				'page'            => $paged,
				'per_page'        => 50,
			)
		);

		// Status filter as small links.
		$views = array(
			''         => array( __( 'All', 'skimwatch-for-woocommerce' ), array_sum( $counts ) ),
			'review'   => array( __( 'Needs review', 'skimwatch-for-woocommerce' ), $counts['review'] ),
			'approved' => array( __( 'Approved', 'skimwatch-for-woocommerce' ), $counts['approved'] ),
			'rejected' => array( __( 'Rejected', 'skimwatch-for-woocommerce' ), $counts['rejected'] ),
		);
		echo '<ul class="subsubsub wphub-skimwatch-views">';
		$links = array();
		foreach ( $views as $key => $view ) {
			$links[] = sprintf(
				'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a></li>',
				esc_url( self::url( 'scripts', '' === $key ? array() : array( 'status' => $key ) ) ),
				$key === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $view[0] ),
				esc_html( number_format_i18n( $view[1] ) )
			);
		}
		echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo '</ul>';

		// Filters.
		echo '<form method="get" class="wphub-skimwatch-filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="scripts">';
		if ( $status ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		}
		echo '<label class="screen-reader-text" for="wphub-sw-page">' . esc_html__( 'Page', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<select id="wphub-sw-page" name="page_key"><option value="">' . esc_html__( 'All pages', 'skimwatch-for-woocommerce' ) . '</option>';
		foreach ( WPHub_SkimWatch_Pages::labels() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $page, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="wphub-sw-source">' . esc_html__( 'Added by', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<select id="wphub-sw-source" name="source"><option value="">' . esc_html__( 'Added by: anyone', 'skimwatch-for-woocommerce' ) . '</option>';
		foreach ( WPHub_SkimWatch_Store::sources() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $source, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="wphub-sw-search">' . esc_html__( 'Search scripts', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<input type="search" id="wphub-sw-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Address, handle or plugin', 'skimwatch-for-woocommerce' ) . '">';
		echo '<label class="wphub-skimwatch-check"><input type="checkbox" name="removed" value="1"' . checked( $removed, true, false ) . '> ' . esc_html__( 'Include removed', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'skimwatch-for-woocommerce' ) . '</button>';
		echo '</form>';

		if ( ! $list['rows'] ) {
			echo '<div class="wphub-skimwatch-card"><p class="wphub-skimwatch-empty">' . esc_html__( 'No scripts match.', 'skimwatch-for-woocommerce' ) . '</p></div>';
			return;
		}

		// Bulk form.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wphub-skimwatch-bulk" data-wphub-sw-bulk>';
		wp_nonce_field( 'wphub_skimwatch_decide' );
		echo '<input type="hidden" name="action" value="wphub_skimwatch_decide">';
		echo '<input type="hidden" name="back" value="' . esc_attr( self::current_url() ) . '">';
		echo '<div class="wphub-skimwatch-card wphub-skimwatch-tablecard">';
		self::scripts_table( $list['rows'], true );
		echo '</div>';
		self::decision_bar();
		self::pagination( $list['total'], 50, $paged );
		echo '</form>';
	}

	/**
	 * The approve / reject bar under a list or a script.
	 *
	 * @param bool $single Whether the bar is for one script.
	 * @param bool $review Whether to offer "Back to review".
	 */
	private static function decision_bar( $single = false, $review = true ) {
		static $n = 0;
		$id = 'wphub-sw-reason-' . ( ++$n );
		echo '<div class="wphub-skimwatch-decide">';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'Reason (kept as evidence)', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="reason" maxlength="500" placeholder="' . esc_attr__( 'For example: Stripe payment form, needed to take card payments', 'skimwatch-for-woocommerce' ) . '">';
		echo '<button type="submit" name="decision" value="approve" class="button button-primary">' . esc_html( $single ? __( 'Approve', 'skimwatch-for-woocommerce' ) : __( 'Approve selected', 'skimwatch-for-woocommerce' ) ) . '</button>';
		echo '<button type="submit" name="decision" value="reject" class="button">' . esc_html( $single ? __( 'Reject', 'skimwatch-for-woocommerce' ) : __( 'Reject selected', 'skimwatch-for-woocommerce' ) ) . '</button>';
		if ( $review ) {
			echo '<button type="submit" name="decision" value="review" class="button button-link">' . esc_html__( 'Back to review', 'skimwatch-for-woocommerce' ) . '</button>';
		}
		echo '</div>';
	}

	/**
	 * Script table.
	 *
	 * @param object[] $rows       Rows.
	 * @param bool     $checkboxes Whether rows can be selected.
	 */
	private static function scripts_table( array $rows, $checkboxes ) {
		echo '<table class="widefat striped wphub-skimwatch-table">';
		echo '<thead><tr>';
		if ( $checkboxes ) {
			echo '<td class="check-column"><label class="screen-reader-text" for="wphub-sw-all">' . esc_html__( 'Select all', 'skimwatch-for-woocommerce' ) . '</label><input type="checkbox" id="wphub-sw-all" data-wphub-sw-all></td>';
		}
		echo '<th scope="col">' . esc_html__( 'Script', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="wphub-skimwatch-wide">' . esc_html__( 'Added by', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="wphub-skimwatch-wide">' . esc_html__( 'Pages', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="wphub-skimwatch-wide">' . esc_html__( 'Last seen', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$label = WPHub_SkimWatch_Approvals::item_label( (array) $row );
			echo '<tr>';
			if ( $checkboxes ) {
				echo '<th scope="row" class="check-column"><input type="checkbox" name="ids[]" value="' . (int) $row->id . '" aria-label="' . esc_attr( $label ) . '"></th>';
			}
			$name = self::short_name( $row, $label );
			echo '<td class="wphub-skimwatch-scriptcell"><a class="wphub-skimwatch-scriptname" href="' . esc_url( self::url( 'scripts', array( 'script' => (int) $row->id ) ) ) . '">' . esc_html( $name[0] ) . '</a>';
			if ( '' !== $name[1] ) {
				echo '<span class="wphub-skimwatch-meta wphub-skimwatch-path">' . esc_html( $name[1] ) . '</span>';
			}
			echo '<span class="wphub-skimwatch-meta">' . esc_html( self::kind_label( $row ) ) . '</span>';
			echo '<span class="wphub-skimwatch-meta wphub-skimwatch-narrow">' . esc_html( WPHub_SkimWatch_Alerts::where_from( $row ) ) . '</span></td>';
			echo '<td class="wphub-skimwatch-wide">' . esc_html( '' !== (string) $row->source_label ? $row->source_label : __( 'Unknown', 'skimwatch-for-woocommerce' ) );
			if ( 'high' !== $row->confidence ) {
				echo '<span class="wphub-skimwatch-meta">' . esc_html( self::confidence_label( $row->confidence ) ) . '</span>';
			}
			echo '</td>';
			echo '<td class="wphub-skimwatch-wide">' . esc_html( self::pages_label( $row->pages ) ) . '</td>';
			echo '<td class="wphub-skimwatch-nowrap">' . self::status_pill( $row ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper.
			echo '<td class="wphub-skimwatch-nowrap wphub-skimwatch-wide">' . esc_html( self::ago( strtotime( $row->last_seen . ' UTC' ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * File name and folder of a script file (the folder without this site's address), else the label.
	 *
	 * @param object $row   Script row.
	 * @param string $label Full label.
	 * @return array { 0: name, 1: folder or '' }
	 */
	private static function short_name( $row, $label ) {
		if ( '' === (string) $row->url ) {
			return array( $label, '' );
		}
		$parts = wp_parse_url( $row->url );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$own   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$file  = basename( $path );
		$dir   = trailingslashit( dirname( $path ) );
		if ( '' === $file || '/' === $path ) {
			return array( $label, '' );
		}
		$folder = ( $host && $host !== $own ) ? $host . $dir : ltrim( $dir, '/' );
		return array( $file, $folder );
	}

	/**
	 * Scripts tab: one script.
	 *
	 * @param int $id Script id.
	 */
	private static function render_script( $id ) {
		$row = WPHub_SkimWatch_Store::script( $id );
		echo '<p><a href="' . esc_url( self::url( 'scripts' ) ) . '">← ' . esc_html__( 'All scripts', 'skimwatch-for-woocommerce' ) . '</a></p>';
		if ( ! $row ) {
			echo '<div class="wphub-skimwatch-card"><p>' . esc_html__( 'This script is not in the list (it may have been deleted by the retention setting).', 'skimwatch-for-woocommerce' ) . '</p></div>';
			return;
		}
		$detail = json_decode( (string) $row->source_detail, true );
		$detail = is_array( $detail ) ? $detail : array();
		$label  = WPHub_SkimWatch_Approvals::item_label( (array) $row );

		echo '<div class="wphub-skimwatch-card">';
		echo '<div class="wphub-skimwatch-scripthead"><h2>' . esc_html( $label ) . '</h2>' . self::status_pill( $row ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the helper.
		echo '<dl class="wphub-skimwatch-facts">';
		self::fact( __( 'Kind', 'skimwatch-for-woocommerce' ), self::kind_label( $row ) );
		self::fact( __( 'Added by', 'skimwatch-for-woocommerce' ), WPHub_SkimWatch_Alerts::where_from( $row, false ) . ( '' !== (string) $row->source_version ? ' · ' . $row->source_version : '' ) );
		self::fact( __( 'How sure', 'skimwatch-for-woocommerce' ), self::confidence_label( $row->confidence ) );
		if ( ! empty( $detail['stored_in'] ) && is_array( $detail['stored_in'] ) ) {
			$places = array();
			foreach ( $detail['stored_in'] as $hit ) {
				if ( is_array( $hit ) && ! empty( $hit['label'] ) ) {
					$places[] = $hit['label'];
				}
			}
			if ( $places ) {
				self::fact( __( 'Stored in', 'skimwatch-for-woocommerce' ), implode( '; ', $places ) );
			}
		}
		if ( ! empty( $detail['printed_at']['callback']['name'] ) ) {
			$at = $detail['printed_at'];
			self::fact(
				__( 'Printed by', 'skimwatch-for-woocommerce' ),
				/* translators: 1: function name, 2: hook name, 3: priority */
				sprintf( __( '%1$s on %2$s (priority %3$s)', 'skimwatch-for-woocommerce' ), $at['callback']['name'], $at['hook'], $at['priority'] )
			);
		}
		if ( ! empty( $detail['enqueued_by']['callback']['name'] ) ) {
			$at = $detail['enqueued_by'];
			/* translators: 1: function name, 2: hook name, 3: priority */
			self::fact( __( 'Enqueued by', 'skimwatch-for-woocommerce' ), sprintf( __( '%1$s on %2$s (priority %3$s)', 'skimwatch-for-woocommerce' ), $at['callback']['name'], $at['hook'], $at['priority'] ) );
		}
		$places = array(
			'head_before'  => __( 'In the page head, before WordPress\'s head hook (usually the theme\'s header template).', 'skimwatch-for-woocommerce' ),
			'head_after'   => __( 'Just before the end of the page head, after WordPress\'s head hook.', 'skimwatch-for-woocommerce' ),
			'body'         => __( 'In the page body outside every traced hook: a theme template, a widget or a block.', 'skimwatch-for-woocommerce' ),
			'footer_after' => __( 'At the end of the page, after WordPress\'s footer hook.', 'skimwatch-for-woocommerce' ),
		);
		if ( empty( $detail['printed_at']['callback']['name'] ) && ! empty( $detail['outside'] ) && isset( $places[ $detail['outside'] ] ) && empty( $detail['buffers'] ) ) {
			self::fact( __( 'Printed', 'skimwatch-for-woocommerce' ), $places[ $detail['outside'] ] );
		}
		if ( empty( $detail['printed_at']['callback']['name'] ) && ! empty( $detail['buffers'] ) ) {
			$names = array();
			foreach ( (array) $detail['buffers'] as $buffer ) {
				$names[] = $buffer['name'] . ( ! empty( $buffer['source_label'] ) ? ' (' . $buffer['source_label'] . ')' : '' );
			}
			self::fact(
				__( 'Printed by', 'skimwatch-for-woocommerce' ),
				/* translators: %s: list of output filter functions */
				sprintf( __( 'Outside every WordPress hook. These output filters edited the finished page: %s', 'skimwatch-for-woocommerce' ), implode( ', ', $names ) )
			);
		}
		if ( '' !== (string) $row->url ) {
			self::fact( __( 'Address', 'skimwatch-for-woocommerce' ), $row->url . ( '' !== (string) $row->version ? ' (version ' . $row->version . ')' : '' ) );
		}
		if ( '' !== (string) $row->handle ) {
			self::fact( __( 'WordPress handle', 'skimwatch-for-woocommerce' ), $row->handle );
		}
		self::fact( __( 'Pages', 'skimwatch-for-woocommerce' ), self::pages_label( $row->pages ) );
		self::fact( __( 'Checked by', 'skimwatch-for-woocommerce' ), WPHub_SkimWatch_Evidence::integrity_label( $row->integrity ) );
		$verdict = WPHub_SkimWatch_Files::verdict( $row );
		if ( '' !== $verdict ) {
			self::fact( __( 'Original', 'skimwatch-for-woocommerce' ), 'same' === $verdict ? __( 'identical to the file WordPress.org publishes for this version', 'skimwatch-for-woocommerce' ) : __( 'NOT the file WordPress.org publishes for this version', 'skimwatch-for-woocommerce' ) );
		}
		$times = (int) $row->seen_count;
		/* translators: 1: first seen, 2: last seen, 3: number of times */
		self::fact( __( 'Seen', 'skimwatch-for-woocommerce' ), sprintf( _n( 'first %1$s, last %2$s, %3$s time', 'first %1$s, last %2$s, %3$s times', $times, 'skimwatch-for-woocommerce' ), self::local( $row->first_seen ), self::local( $row->last_seen ), number_format_i18n( $times ) ) );
		if ( (int) $row->seen_browser ) {
			self::fact( __( 'Seen by', 'skimwatch-for-woocommerce' ), (int) $row->seen_server ? __( 'the page as the server built it, and shoppers\' browsers', 'skimwatch-for-woocommerce' ) : __( 'shoppers\' browsers only (added after the page arrived)', 'skimwatch-for-woocommerce' ) );
		}
		if ( $row->removed_at ) {
			self::fact( __( 'Removed', 'skimwatch-for-woocommerce' ), self::local( $row->removed_at ) );
		}
		if ( '' !== (string) $row->reason ) {
			$user = $row->decided_by ? get_userdata( (int) $row->decided_by ) : null;
			/* translators: 1: reason, 2: user, 3: date */
			self::fact( __( 'Decision', 'skimwatch-for-woocommerce' ), sprintf( __( '"%1$s" — %2$s, %3$s', 'skimwatch-for-woocommerce' ), $row->reason, $user ? $user->display_name : __( 'automatic', 'skimwatch-for-woocommerce' ), self::local( $row->decided_at ) ) );
		}
		echo '</dl>';
		$hosts = json_decode( (string) $row->hosts, true );
		$hosts = is_array( $hosts ) ? $hosts : array_filter( explode( ',', (string) $row->hosts ) );
		$own   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$hosts = array_diff( array_map( 'strtolower', $hosts ), array( $own ) );
		if ( $hosts ) {
			echo '<p class="wphub-skimwatch-meta">' . esc_html__( 'Other sites named in the code:', 'skimwatch-for-woocommerce' ) . ' <code>' . esc_html( implode( ', ', $hosts ) ) . '</code></p>';
		}
		if ( '' !== (string) $row->sample ) {
			echo '<h3>' . esc_html__( 'Start of the code', 'skimwatch-for-woocommerce' ) . '</h3>';
			echo '<pre class="wphub-skimwatch-code">' . esc_html( $row->sample ) . '</pre>';
		}
		echo '<p class="wphub-skimwatch-meta">' . esc_html__( 'Fingerprint:', 'skimwatch-for-woocommerce' ) . ' <code>' . esc_html( 'filehash' === $row->integrity ? (string) $row->exact_hash : substr( (string) $row->shape_hash, 0, 16 ) ) . '</code></p>';
		echo '</div>';

		// Decision.
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wphub-skimwatch-card">';
		wp_nonce_field( 'wphub_skimwatch_decide' );
		echo '<input type="hidden" name="action" value="wphub_skimwatch_decide">';
		echo '<input type="hidden" name="ids[]" value="' . (int) $row->id . '">';
		echo '<input type="hidden" name="back" value="' . esc_attr( self::url( 'scripts', array( 'script' => (int) $row->id ) ) ) . '">';
		echo '<h2>' . esc_html__( 'Your decision', 'skimwatch-for-woocommerce' ) . '</h2>';
		if ( WPHub_SkimWatch_Approvals::needs_individual_review( $row ) ) {
			echo '<p>' . esc_html__( 'Approve this only if you know why it is on your payment page. If you do not recognise it, reject it and find where it comes from (the "Added by" and "Stored in" lines above): a script you did not add can copy card details.', 'skimwatch-for-woocommerce' ) . '</p>';
		}
		self::decision_bar( true );
		echo '</form>';

		// History.
		$history = WPHub_SkimWatch_Store::history( (int) $row->id );
		if ( $history ) {
			echo '<div class="wphub-skimwatch-card"><h2>' . esc_html__( 'History', 'skimwatch-for-woocommerce' ) . '</h2>';
			echo '<table class="widefat striped wphub-skimwatch-table"><thead><tr><th scope="col">' . esc_html__( 'When', 'skimwatch-for-woocommerce' ) . '</th><th scope="col">' . esc_html__( 'What', 'skimwatch-for-woocommerce' ) . '</th><th scope="col">' . esc_html__( 'Who', 'skimwatch-for-woocommerce' ) . '</th><th scope="col">' . esc_html__( 'Reason', 'skimwatch-for-woocommerce' ) . '</th></tr></thead><tbody>';
			foreach ( $history as $h ) {
				$user = $h->user_id ? get_userdata( (int) $h->user_id ) : null;
				echo '<tr><td>' . esc_html( self::local( $h->created_at ) ) . '</td><td>' . esc_html( self::history_label( $h->event ) ) . '</td><td>' . esc_html( $user ? $user->display_name : '—' ) . '</td><td>' . esc_html( 'changed' === $h->event ? self::change_words( (string) $h->reason ) : (string) $h->reason ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
	}

	/**
	 * One fact line.
	 *
	 * @param string $label Label.
	 * @param string $value Value (plain text).
	 */
	private static function fact( $label, $value ) {
		echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
	}

	/* ------------------------------------------------------------------ */
	/* Changes                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Changes tab.
	 */
	private static function render_changes() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters only.
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'open';
		$type  = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$args = array(
			'page'     => $paged,
			'per_page' => 50,
		);
		if ( 'violation' === $type ) {
			$args['types'] = array( 'violation' );
		} elseif ( 'open' === $view ) {
			$args['severities'] = array( 'warning', 'critical' );
			$args['unresolved'] = true;
		}
		$list  = WPHub_SkimWatch_Store::events( $args );
		$views = array(
			'open' => __( 'Needs a look', 'skimwatch-for-woocommerce' ),
			'all'  => __( 'Everything', 'skimwatch-for-woocommerce' ),
		);
		echo '<ul class="subsubsub wphub-skimwatch-views">';
		$links = array();
		foreach ( $views as $key => $label ) {
			$current = '' === $type && $key === $view;
			$links[] = '<li><a href="' . esc_url( self::url( 'changes', array( 'view' => $key ) ) ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		$links[] = '<li><a href="' . esc_url( self::url( 'changes', array( 'type' => 'violation' ) ) ) . '"' . ( 'violation' === $type ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html__( 'Browser reports', 'skimwatch-for-woocommerce' ) . '</a></li>';
		echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo '</ul><div class="clear"></div>';

		if ( 'violation' === $type ) {
			echo '<p class="wphub-skimwatch-meta">' . esc_html__( 'A browser that loads a payment page reports each script that is not on the policy. Reports carry no customer data; repeats are counted on one line. Many reports of one address you do not know is a reason to look at that page.', 'skimwatch-for-woocommerce' ) . '</p>';
		}
		if ( ! $list['rows'] ) {
			echo '<div class="wphub-skimwatch-card"><p class="wphub-skimwatch-empty">' . esc_html__( 'Nothing here.', 'skimwatch-for-woocommerce' ) . '</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wphub_skimwatch_resolve' );
		echo '<input type="hidden" name="action" value="wphub_skimwatch_resolve">';
		echo '<input type="hidden" name="back" value="' . esc_attr( self::current_url() ) . '">';
		echo '<div class="wphub-skimwatch-card wphub-skimwatch-tablecard">';
		self::events_table( $list['rows'], true );
		echo '</div>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Mark selected as seen', 'skimwatch-for-woocommerce' ) . '</button></p>';
		self::pagination( $list['total'], 50, $paged );
		echo '</form>';
	}

	/**
	 * Events table.
	 *
	 * @param object[] $rows       Rows.
	 * @param bool     $checkboxes Whether rows can be selected.
	 */
	private static function events_table( array $rows, $checkboxes ) {
		echo '<table class="widefat striped wphub-skimwatch-table">';
		echo '<thead><tr>';
		if ( $checkboxes ) {
			echo '<td class="check-column"><label class="screen-reader-text" for="wphub-sw-all-events">' . esc_html__( 'Select all', 'skimwatch-for-woocommerce' ) . '</label><input type="checkbox" id="wphub-sw-all-events" data-wphub-sw-all></td>';
		}
		echo '<th scope="col">' . esc_html__( 'Change', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="wphub-skimwatch-wide">' . esc_html__( 'Page', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'When', 'skimwatch-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $e ) {
			$link = '';
			if ( 0 === strpos( (string) $e->object_ref, 'script:' ) ) {
				$link = self::url( 'scripts', array( 'script' => absint( substr( $e->object_ref, 7 ) ) ) );
			} elseif ( in_array( $e->type, array( 'script_new', 'script_changed', 'script_returned', 'file_differs', 'baseline_needed' ), true ) ) {
				$link = self::url( 'scripts', array( 'status' => 'review' ) );
			} elseif ( in_array( $e->type, array( 'check_failed', 'check_changes', 'check_passed', 'headers_changed' ), true ) ) {
				$link = self::url( 'evidence' );
			}
			echo '<tr' . ( $e->resolved_at ? ' class="is-resolved"' : '' ) . '>';
			if ( $checkboxes ) {
				echo '<th scope="row" class="check-column"><input type="checkbox" name="ids[]" value="' . (int) $e->id . '" aria-label="' . esc_attr( $e->summary ) . '"></th>';
			}
			echo '<td class="wphub-skimwatch-scriptcell"><span class="wphub-skimwatch-pill is-' . esc_attr( $e->severity ) . '">' . esc_html( self::severity_label( $e->severity ) ) . '</span> ';
			echo $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $e->summary ) . '</a>' : esc_html( $e->summary );
			if ( (int) $e->hits > 1 ) {
				/* translators: %s: number of times */
				echo ' <span class="wphub-skimwatch-meta">' . esc_html( sprintf( _n( '%s time', '%s times', (int) $e->hits, 'skimwatch-for-woocommerce' ), number_format_i18n( (int) $e->hits ) ) ) . '</span>';
			}
			$details = json_decode( (string) $e->details, true );
			if ( is_array( $details ) && ! empty( $details['scripts'] ) && count( $details['scripts'] ) > 1 ) {
				$names = array_slice( wp_list_pluck( $details['scripts'], 'label' ), 0, 5 );
				echo '<span class="wphub-skimwatch-meta">' . esc_html( implode( ' · ', $names ) . ( count( $details['scripts'] ) > 5 ? ' …' : '' ) ) . '</span>';
			}
			echo '</td>';
			echo '<td class="wphub-skimwatch-wide">' . esc_html( '' !== (string) $e->page ? WPHub_SkimWatch_Pages::label( $e->page ) : '—' ) . '</td>';
			echo '<td class="wphub-skimwatch-nowrap">' . esc_html( self::ago( strtotime( $e->last_at . ' UTC' ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/* ------------------------------------------------------------------ */
	/* Policy                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Policy tab.
	 */
	private static function render_policy() {
		$mode  = WPHub_SkimWatch_Pages::mode_for( 'checkout' );
		$modes = WPHub_SkimWatch_Settings::modes();
		echo '<div class="wphub-skimwatch-card">';
		echo '<h2>' . esc_html__( 'The policy your payment pages send', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'A Content Security Policy is a header of the page that tells the browser which scripts may run. Every script WordPress prints gets a one-time code (nonce) the policy names; a script injected any other way has no code. In report-only mode the browser runs everything and reports the scripts without a code to your site.', 'skimwatch-for-woocommerce' ) . '</p>';
		$preview = WPHub_SkimWatch_Policy::preview( 'checkout' );
		if ( $preview ) {
			foreach ( $preview as $h ) {
				echo '<p class="wphub-skimwatch-headername">' . esc_html( $h[0] ) . '</p>';
				echo '<div class="wphub-skimwatch-copywrap"><pre class="wphub-skimwatch-code" id="wphub-sw-h-' . esc_attr( sanitize_key( $h[0] ) ) . '">' . esc_html( $h[1] ) . '</pre>';
				echo '<button type="button" class="button button-small" data-wphub-sw-copy="wphub-sw-h-' . esc_attr( sanitize_key( $h[0] ) ) . '">' . esc_html__( 'Copy', 'skimwatch-for-woocommerce' ) . '</button></div>';
			}
		} else {
			echo '<p class="wphub-skimwatch-empty">' . esc_html__( 'The policy is off: no header is sent. Scripts are still listed.', 'skimwatch-for-woocommerce' ) . '</p>';
		}
		echo '</div>';

		/**
		 * Prints more cards on the Policy tab, below the headers.
		 */
		do_action( 'wphub_skimwatch_policy_cards' );

		echo '<div class="wphub-skimwatch-card">';
		echo '<h2>' . esc_html__( 'Modes', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<table class="widefat wphub-skimwatch-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Off', 'skimwatch-for-woocommerce' ) . '</th><td>' . esc_html__( 'No header. Scripts are still listed and changes are still emailed.', 'skimwatch-for-woocommerce' ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Report only', 'skimwatch-for-woocommerce' ) . '</th><td>' . esc_html__( 'Nothing is blocked. Browsers report scripts the policy does not name, which also shows scripts added while the page runs (for example by a tag manager).', 'skimwatch-for-woocommerce' ) . '</td></tr>';
		foreach ( array_diff( array_keys( $modes ), array( 'off', 'report' ) ) as $key ) {
			echo '<tr><th scope="row">' . esc_html( self::mode_label( $key ) ) . '</th><td>' . esc_html( self::mode_hint( $key ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		/* translators: %s: setting name */
		echo '<p>' . esc_html__( 'Current mode on payment pages:', 'skimwatch-for-woocommerce' ) . ' <strong>' . esc_html( self::mode_label( $mode ) ) . '</strong>. <a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Change it in Settings', 'skimwatch-for-woocommerce' ) . '</a></p>';
		echo '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Evidence                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * How often the scheduled check runs, as its label.
	 *
	 * @return string
	 */
	private static function frequency_label() {
		$list = WPHub_SkimWatch_Settings::frequencies();
		$key  = (string) WPHub_SkimWatch_Settings::get( 'check_frequency' );
		return isset( $list[ $key ][0] ) ? (string) $list[ $key ][0] : (string) $list['weekly'][0];
	}

	/**
	 * Evidence tab.
	 */
	private static function render_evidence() {
		echo '<div class="wphub-skimwatch-card">';
		echo '<h2>' . esc_html__( 'Scheduled check', 'skimwatch-for-woocommerce' ) . '</h2>';
		/* translators: %s: how often, such as Weekly or Daily */
		echo '<p>' . esc_html( sprintf( __( 'On a schedule (%s, Settings → Checks and recording) SkimWatch loads your checkout with a test cart, compares every script and the security headers with the list, and records the result. It places no order and removes the test cart afterwards.', 'skimwatch-for-woocommerce' ), self::frequency_label() ) ) . '</p>';
		self::run_check_button();
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( WPHub_SkimWatch_Checks::HOOK, null, WPHub_SkimWatch_Checks::GROUP ) : wp_next_scheduled( WPHub_SkimWatch_Checks::HOOK );
		if ( is_int( $next ) && $next > 0 ) {
			/* translators: %s: date and time */
			echo '<p class="wphub-skimwatch-meta">' . esc_html( sprintf( __( 'Next scheduled check: %s', 'skimwatch-for-woocommerce' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) ) ) . '</p>';
		}
		$checks = WPHub_SkimWatch_Store::checks( 20 );
		if ( $checks ) {
			echo '<table class="widefat striped wphub-skimwatch-table"><thead><tr><th scope="col">' . esc_html__( 'Result', 'skimwatch-for-woocommerce' ) . '</th><th scope="col" class="wphub-skimwatch-wide">' . esc_html__( 'Started by', 'skimwatch-for-woocommerce' ) . '</th><th scope="col">' . esc_html__( 'When', 'skimwatch-for-woocommerce' ) . '</th></tr></thead><tbody>';
			foreach ( $checks as $c ) {
				$details = json_decode( (string) $c->details, true );
				$pages   = array();
				if ( is_array( $details ) && ! empty( $details['pages'] ) ) {
					foreach ( $details['pages'] as $p ) {
						$line = WPHub_SkimWatch_Pages::label( $p['page'] );
						if ( isset( $p['scripts'] ) ) {
							/* translators: %d: number of scripts */
							$line .= ': ' . sprintf( _n( '%d script', '%d scripts', (int) $p['scripts'], 'skimwatch-for-woocommerce' ), (int) $p['scripts'] );
						}
						if ( ! empty( $p['error'] ) ) {
							$line .= ' — ' . $p['error'];
						} elseif ( ! empty( $p['warning'] ) ) {
							$line .= ' — ' . $p['warning'];
						}
						$pages[] = $line;
					}
				}
				$tone = 'failed' === $c->status ? 'critical' : ( 'changes' === $c->status ? 'warning' : 'info' );
				echo '<tr><td class="wphub-skimwatch-scriptcell"><span class="wphub-skimwatch-pill is-' . esc_attr( $tone ) . '">' . esc_html( self::check_label( $c->status ) ) . '</span> ' . esc_html( (string) $c->summary );
				foreach ( $pages as $line ) {
					echo '<span class="wphub-skimwatch-meta">' . esc_html( $line ) . '</span>';
				}
				echo '</td><td class="wphub-skimwatch-wide">' . esc_html( self::trigger_label( $c->trigger_type ) ) . '</td>';
				echo '<td class="wphub-skimwatch-nowrap">' . esc_html( self::local( $c->started_at ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';

		echo '<div class="wphub-skimwatch-card">';
		echo '<h2>' . esc_html__( 'Script register', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Every script on your payment pages with who added it, its status, who approved it, when and why. Keep a copy with your records or give it to your payment provider or assessor.', 'skimwatch-for-woocommerce' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wphub-skimwatch-inline">';
		wp_nonce_field( 'wphub_skimwatch_export' );
		echo '<input type="hidden" name="action" value="wphub_skimwatch_export">';
		echo '<label class="wphub-skimwatch-check"><input type="checkbox" name="removed" value="1"> ' . esc_html__( 'Include removed scripts', 'skimwatch-for-woocommerce' ) . '</label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Download (CSV)', 'skimwatch-for-woocommerce' ) . '</button>';
		echo '</form>';
		echo '<p class="wphub-skimwatch-meta">' . esc_html__( 'This is evidence for the payment-page script requirements of PCI DSS 4.0 (6.4.3 and 11.6.1). It does not make a shop compliant on its own; your payment provider or assessor decides what they need.', 'skimwatch-for-woocommerce' ) . '</p>';
		echo '</div>';

		/**
		 * Prints more cards on the Evidence tab.
		 */
		do_action( 'wphub_skimwatch_evidence_cards' );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Settings tab.
	 */
	private static function render_settings() {
		$s     = WPHub_SkimWatch_Settings::all();
		$modes = WPHub_SkimWatch_Settings::modes();
		$field = static function ( $key ) {
			return 'wphub_skimwatch[' . $key . ']';
		};
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wphub-skimwatch-settings">';
		wp_nonce_field( 'wphub_skimwatch_save' );
		echo '<input type="hidden" name="action" value="wphub_skimwatch_save">';

		// Policy.
		echo '<div class="wphub-skimwatch-card"><h2>' . esc_html__( 'Policy', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<fieldset class="wphub-skimwatch-field"><legend>' . esc_html__( 'Payment pages', 'skimwatch-for-woocommerce' ) . '</legend>';
		echo '<p class="description">' . esc_html__( 'Checkout, pay for order, add payment method and the extra checkout addresses below.', 'skimwatch-for-woocommerce' ) . '</p>';
		foreach ( $modes as $key => $label ) {
			echo '<label class="wphub-skimwatch-radio"><input type="radio" name="' . esc_attr( $field( 'mode' ) ) . '" value="' . esc_attr( $key ) . '"' . checked( $s['mode'], $key, false ) . '> <strong>' . esc_html( $label ) . '</strong> <span>' . esc_html( self::mode_hint( $key ) ) . '</span></label>';
		}
		echo '</fieldset>';
		echo '<div class="wphub-skimwatch-field"><label for="wphub-sw-mon">' . esc_html__( 'Cart, product and order-received pages', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<select id="wphub-sw-mon" name="' . esc_attr( $field( 'mode_monitored' ) ) . '"><option value="off"' . selected( $s['mode_monitored'], 'off', false ) . '>' . esc_html__( 'List the scripts only', 'skimwatch-for-woocommerce' ) . '</option><option value="report"' . selected( $s['mode_monitored'], 'report', false ) . '>' . esc_html__( 'List the scripts and send a report-only policy', 'skimwatch-for-woocommerce' ) . '</option></select>';
		echo '<p class="description">' . esc_html__( 'These pages take no card details.', 'skimwatch-for-woocommerce' ) . '</p></div>';
		echo '</div>';

		// Pages.
		echo '<div class="wphub-skimwatch-card"><h2>' . esc_html__( 'Pages', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<div class="wphub-skimwatch-field"><label for="wphub-sw-extra">' . esc_html__( 'Extra checkout addresses', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<textarea id="wphub-sw-extra" name="' . esc_attr( $field( 'extra_urls' ) ) . '" rows="3" placeholder="/express-checkout/">' . esc_textarea( $s['extra_urls'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Pages where customers pay that WooCommerce does not know as its checkout, for example a one-page checkout. One path per line, starting with "/"; * matches anything.', 'skimwatch-for-woocommerce' ) . '</p></div>';
		echo '<fieldset class="wphub-skimwatch-field"><legend>' . esc_html__( 'Also list the scripts of', 'skimwatch-for-woocommerce' ) . '</legend>';
		self::checkbox( $field( 'monitor_cart' ), $s['monitor_cart'], __( 'The cart page', 'skimwatch-for-woocommerce' ) );
		self::checkbox( $field( 'monitor_thankyou' ), $s['monitor_thankyou'], __( 'The order-received page', 'skimwatch-for-woocommerce' ) );
		self::checkbox( $field( 'monitor_product' ), $s['monitor_product'], __( 'Product pages', 'skimwatch-for-woocommerce' ) );
		echo '</fieldset></div>';

		// Alerts.
		echo '<div class="wphub-skimwatch-card"><h2>' . esc_html__( 'Email alerts', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<div class="wphub-skimwatch-field"><label for="wphub-sw-emails">' . esc_html__( 'Send to', 'skimwatch-for-woocommerce' ) . '</label>';
		echo '<input type="text" id="wphub-sw-emails" class="regular-text" name="' . esc_attr( $field( 'alert_emails' ) ) . '" value="' . esc_attr( $s['alert_emails'] ) . '" placeholder="' . esc_attr( get_option( 'admin_email' ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Separate several addresses with commas. Empty: the site\'s admin email address.', 'skimwatch-for-woocommerce' ) . '</p></div>';
		echo '<fieldset class="wphub-skimwatch-field"><legend>' . esc_html__( 'Email me when', 'skimwatch-for-woocommerce' ) . '</legend>';
		self::checkbox( $field( 'alert_new' ), $s['alert_new'], __( 'A new script appears on a payment page', 'skimwatch-for-woocommerce' ) );
		self::checkbox( $field( 'alert_changed' ), $s['alert_changed'], __( 'A script changes', 'skimwatch-for-woocommerce' ) );
		self::checkbox( $field( 'alert_removed' ), $s['alert_removed'], __( 'A script is no longer there', 'skimwatch-for-woocommerce' ) );
		self::checkbox( $field( 'alert_checks' ), $s['alert_checks'], __( 'The scheduled check fails', 'skimwatch-for-woocommerce' ) );
		self::checkbox( $field( 'alert_headers' ), $s['alert_headers'], __( 'The security headers of a payment page change', 'skimwatch-for-woocommerce' ) );
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Changes found together are sent in one email. Until the first review is done, scripts are not emailed one by one: you get one "review your scripts" email instead.', 'skimwatch-for-woocommerce' ) . '</p>';
		self::number( $field( 'max_emails_hour' ), $s['max_emails_hour'], __( 'At most this many emails an hour', 'skimwatch-for-woocommerce' ), 1, 60 );
		echo '</div>';

		// Checks and recording.
		echo '<div class="wphub-skimwatch-card"><h2>' . esc_html__( 'Checks and recording', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<div class="wphub-skimwatch-field"><label for="wphub-sw-freq">' . esc_html__( 'Check', 'skimwatch-for-woocommerce' ) . '</label><select id="wphub-sw-freq" name="' . esc_attr( $field( 'check_frequency' ) ) . '">';
		foreach ( WPHub_SkimWatch_Settings::frequencies() as $key => $freq ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $s['check_frequency'], $key, false ) . '>' . esc_html( $freq[0] ) . '</option>';
		}
		echo '</select></div>';
		self::number( $field( 'check_product' ), $s['check_product'], __( 'Product the check puts in its test cart (ID; 0 = pick one automatically)', 'skimwatch-for-woocommerce' ), 0, PHP_INT_MAX );
		self::number( $field( 'full_views_day' ), $s['full_views_day'], __( 'Record the first page views of each day, up to (0 = off)', 'skimwatch-for-woocommerce' ), 0, 5000 );
		self::number( $field( 'server_sample' ), $s['server_sample'], __( 'Then record this share of page views (%)', 'skimwatch-for-woocommerce' ), 1, 100 );
		self::number( $field( 'warmup_renders' ), $s['warmup_renders'], __( 'Page views recorded in full after a change', 'skimwatch-for-woocommerce' ), 1, 500 );
		echo '<p class="description">' . esc_html__( 'On a shop with fewer page views a day than the first number, every view of the watched pages is recorded: some skimmers show themselves to few visitors only. After a plugin, theme or script change views are recorded in full too. A recorded page view takes a few milliseconds longer.', 'skimwatch-for-woocommerce' ) . '</p>';
		echo '</div>';

		// Files.
		echo '<div class="wphub-skimwatch-card"><h2>' . esc_html__( 'Script files', 'skimwatch-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'The content of every script file of this site that a watched page loads is fingerprinted when the page is recorded, at every check and once a day. You are told when a file was edited without an update.', 'skimwatch-for-woocommerce' ) . '</p>';
		self::checkbox( $field( 'verify_files' ), $s['verify_files'], __( 'Compare the files of WordPress and of plugins from WordPress.org with their originals', 'skimwatch-for-woocommerce' ) );
		echo '<p class="description">' . esc_html__( 'Off until you tick it. Your site then asks WordPress.org in the background for the checksums of the installed version: only the plugin\'s name and version (or the WordPress version and language) are sent. An update that brings the original files then needs no approval, and a file that is not the original is reported.', 'skimwatch-for-woocommerce' ) . '</p>';
		echo '</div>';

		// Data.
		echo '<div class="wphub-skimwatch-card"><h2>' . esc_html__( 'Data', 'skimwatch-for-woocommerce' ) . '</h2>';
		self::number( $field( 'retention_months' ), $s['retention_months'], __( 'Keep changes and check results for (months)', 'skimwatch-for-woocommerce' ), 1, 120 );
		self::number( $field( 'violation_days' ), $s['violation_days'], __( 'Keep browser reports for (days)', 'skimwatch-for-woocommerce' ), 1, 365 );
		self::checkbox( $field( 'keep_data' ), $s['keep_data'], __( 'Keep the script list and history when the plugin is deleted', 'skimwatch-for-woocommerce' ) );
		echo '</div>';

		/**
		 * Prints more settings cards.
		 *
		 * @param array $s Current settings.
		 */
		do_action( 'wphub_skimwatch_settings_cards', $s );

		echo '<p class="wphub-skimwatch-save"><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'skimwatch-for-woocommerce' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * A checkbox line.
	 *
	 * @param string $name    Field name.
	 * @param mixed  $value   Current value.
	 * @param string $label   Label.
	 */
	private static function checkbox( $name, $value, $label ) {
		echo '<label class="wphub-skimwatch-checkline"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( ! empty( $value ), true, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	/**
	 * A number field.
	 *
	 * @param string $name  Field name.
	 * @param mixed  $value Current value.
	 * @param string $label Label.
	 * @param int    $min   Minimum.
	 * @param int    $max   Maximum.
	 */
	private static function number( $name, $value, $label, $min, $max ) {
		$id = 'wphub-sw-' . sanitize_key( $name );
		echo '<div class="wphub-skimwatch-field wphub-skimwatch-numberfield"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="number" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) (int) $value ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" class="small-text"></div>';
	}

	/* ------------------------------------------------------------------ */
	/* Handlers                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Common gate of every handler.
	 *
	 * @param string $action Nonce action.
	 */
	private static function gate( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'skimwatch-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Where to go back to (only our own screen).
	 *
	 * @param string $fallback Fallback address.
	 * @return string
	 */
	private static function back( $fallback ) {
		$back = isset( $_POST['back'] ) ? esc_url_raw( wp_unslash( $_POST['back'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in gate().
		$back = remove_query_arg( array( 'wphub_sw_done', 'wphub_sw_n', 'wphub_sw_error' ), $back );
		$back = wp_validate_redirect( $back, '' );
		return ( '' !== $back && false !== strpos( $back, 'page=' . self::SLUG ) ) ? $back : $fallback;
	}

	/**
	 * Approve / reject / back to review.
	 */
	public static function handle_decide() {
		self::gate( 'wphub_skimwatch_decide' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in gate().
		$ids      = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) ) : array();
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$reason   = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		// phpcs:enable
		$back = self::back( self::url( 'scripts' ) );
		if ( ! $ids ) {
			wp_safe_redirect( add_query_arg( 'wphub_sw_error', 'none', $back ) );
			exit;
		}
		if ( 'approve' === $decision ) {
			$done = WPHub_SkimWatch_Approvals::approve( $ids, $reason );
			$word = 'approved';
		} elseif ( 'reject' === $decision ) {
			$done = WPHub_SkimWatch_Approvals::reject( $ids, $reason );
			$word = 'rejected';
		} else {
			$done = WPHub_SkimWatch_Approvals::to_review( $ids, $reason );
			$word = 'review';
		}
		if ( is_wp_error( $done ) ) {
			wp_safe_redirect( add_query_arg( 'wphub_sw_error', 'reason', $back ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( array( 'wphub_sw_done' => $word, 'wphub_sw_n' => (int) $done ), $back ) );
		exit;
	}

	/**
	 * First review.
	 */
	public static function handle_baseline() {
		self::gate( 'wphub_skimwatch_baseline' );
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in gate().
		$done   = WPHub_SkimWatch_Approvals::baseline( $reason );
		if ( is_wp_error( $done ) ) {
			wp_safe_redirect( add_query_arg( 'wphub_sw_error', 'reason', self::url( 'overview' ) ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( array( 'wphub_sw_done' => 'baseline', 'wphub_sw_n' => (int) $done ), self::url( 'overview' ) ) );
		exit;
	}

	/**
	 * Run the check now.
	 */
	public static function handle_run_check() {
		self::gate( 'wphub_skimwatch_run_check' );
		$result = WPHub_SkimWatch_Checks::run( 'manual' );
		$args   = array( 'wphub_sw_done' => 'checked' );
		if ( 'busy' === $result['status'] ) {
			$args = array( 'wphub_sw_error' => 'busy' );
		} elseif ( 'failed' === $result['status'] ) {
			$args = array( 'wphub_sw_error' => 'failed' );
		}
		wp_safe_redirect( add_query_arg( $args, self::url( 'evidence' ) ) );
		exit;
	}

	/**
	 * CSV download.
	 */
	public static function handle_export() {
		self::gate( 'wphub_skimwatch_export' );
		$removed = ! empty( $_POST['removed'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in gate().
		$csv     = WPHub_SkimWatch_Evidence::register_csv( $removed );
		$name    = 'skimwatch-scripts-' . sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Y-m-d' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file; cells are formula-safe.
		exit;
	}

	/**
	 * Mark changes as seen.
	 */
	public static function handle_resolve() {
		self::gate( 'wphub_skimwatch_resolve' );
		$ids  = isset( $_POST['ids'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in gate().
		$back = self::back( self::url( 'changes' ) );
		if ( ! $ids ) {
			wp_safe_redirect( add_query_arg( 'wphub_sw_error', 'none', $back ) );
			exit;
		}
		$done = WPHub_SkimWatch_Store::resolve_events( $ids, 'seen' );
		wp_safe_redirect( add_query_arg( array( 'wphub_sw_done' => 'resolved', 'wphub_sw_n' => (int) $done ), $back ) );
		exit;
	}

	/**
	 * Save settings.
	 */
	public static function handle_save() {
		self::gate( 'wphub_skimwatch_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in gate().
		$in = isset( $_POST['wphub_skimwatch'] ) && is_array( $_POST['wphub_skimwatch'] ) ? map_deep( wp_unslash( $_POST['wphub_skimwatch'] ), 'sanitize_textarea_field' ) : array();
		// Addresses, one per line: sanitised as addresses, because a text field loses %-encoded letters.
		$in['extra_urls'] = isset( $_POST['wphub_skimwatch']['extra_urls'] ) && is_string( $_POST['wphub_skimwatch']['extra_urls'] )
			? implode( "\n", array_map( 'esc_url_raw', preg_grep( '#^(/|https?://)#i', array_map( 'trim', explode( "\n", wp_unslash( $_POST['wphub_skimwatch']['extra_urls'] ) ) ) ) ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every line goes through esc_url_raw().
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		foreach ( array_keys( WPHub_SkimWatch_Settings::defaults() ) as $key ) {
			if ( isset( $in[ $key ] ) && ! is_scalar( $in[ $key ] ) ) {
				unset( $in[ $key ] ); // Every setting of this form is one value.
			}
		}
		foreach ( self::CHECKBOXES as $key ) {
			$in[ $key ] = empty( $in[ $key ] ) ? 0 : 1;
		}
		/**
		 * Filters the posted settings (sanitised as text) before they are validated and saved.
		 *
		 * @param array $in Posted values.
		 */
		$in = (array) apply_filters( 'wphub_skimwatch_posted_settings', $in );
		WPHub_SkimWatch_Settings::update( $in );
		wp_safe_redirect( add_query_arg( 'wphub_sw_done', 'saved', self::url( 'settings' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Notices and toolbar                                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Reminder of the first review on the Dashboard and WooCommerce screens.
	 */
	public static function first_review_notice() {
		if ( ! current_user_can( self::CAP ) || get_option( 'wphub_skimwatch_baseline_done' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ( 'dashboard' !== $screen->id && false === strpos( (string) $screen->id, 'woocommerce' ) ) || false !== strpos( (string) $screen->id, self::SLUG ) ) {
			return;
		}
		$review = WPHub_SkimWatch_Store::status_counts()['review'];
		if ( ! $review ) {
			return;
		}
		echo '<div class="notice notice-info"><p>';
		/* translators: %d: number of scripts */
		echo esc_html( sprintf( _n( 'SkimWatch has listed %d script on your payment pages. Review the list once so it can email you about every new or changed script.', 'SkimWatch has listed %d scripts on your payment pages. Review the list once so it can email you about every new or changed script.', $review, 'skimwatch-for-woocommerce' ), $review ) );
		echo ' <a href="' . esc_url( self::url( 'overview' ) ) . '">' . esc_html__( 'Start the first review', 'skimwatch-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * Toolbar item for shop managers on watched pages: policy mode and what waits.
	 *
	 * @param WP_Admin_Bar $bar Toolbar.
	 */
	public static function toolbar( $bar ) {
		if ( is_admin() || ! current_user_can( self::CAP ) ) {
			return;
		}
		$page = WPHub_SkimWatch_Pages::current();
		if ( '' === $page ) {
			return;
		}
		$mode   = WPHub_SkimWatch_Pages::mode_for( $page );
		$review = WPHub_SkimWatch_Store::status_counts()['review'];
		$title  = __( 'SkimWatch', 'skimwatch-for-woocommerce' ) . ': ' . self::mode_label( $mode );
		if ( $review ) {
			/* translators: %d: number of scripts */
			$title .= ' · ' . sprintf( _n( '%d to review', '%d to review', $review, 'skimwatch-for-woocommerce' ), $review );
		}
		$bar->add_node(
			array(
				'id'    => 'wphub-skimwatch',
				'title' => esc_html( $title ),
				'href'  => self::url( $review ? 'scripts' : 'overview', $review ? array( 'status' => 'review', 'page_key' => $page ) : array() ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'wphub-skimwatch',
				'id'     => 'wphub-skimwatch-page',
				/* translators: %s: page kind */
				'title'  => esc_html( sprintf( __( 'Scripts of this kind of page: %s', 'skimwatch-for-woocommerce' ), WPHub_SkimWatch_Pages::label( $page ) ) ),
				'href'   => self::url( 'scripts', array( 'page_key' => $page ) ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Small helpers                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * The current screen address with its filters.
	 *
	 * @return string
	 */
	private static function current_url() {
		$keep = array();
		foreach ( array( 'tab', 'status', 'page_key', 'source', 's', 'removed', 'paged', 'view', 'type', 'script' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && '' !== $_GET[ $key ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$keep[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		return add_query_arg( array_merge( array( 'page' => self::SLUG ), $keep ), admin_url( 'admin.php' ) );
	}

	/**
	 * Page links.
	 *
	 * @param int $total    Total rows.
	 * @param int $per_page Per page.
	 * @param int $paged    Current page.
	 */
	private static function pagination( $total, $per_page, $paged ) {
		$pages = (int) ceil( $total / $per_page );
		if ( $pages < 2 ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', self::current_url() ),
				'format'    => '',
				'current'   => $paged,
				'total'     => $pages,
				'prev_text' => '‹',
				'next_text' => '›',
			)
		);
		echo '<nav class="wphub-skimwatch-pages" aria-label="' . esc_attr__( 'Pages', 'skimwatch-for-woocommerce' ) . '">' . wp_kses_post( $links ) . '</nav>';
	}

	/**
	 * Status pill of a script.
	 *
	 * @param object $row Script row.
	 * @return string HTML.
	 */
	private static function status_pill( $row ) {
		if ( $row->removed_at ) {
			return '<span class="wphub-skimwatch-pill is-removed">' . esc_html__( 'Removed', 'skimwatch-for-woocommerce' ) . '</span>';
		}
		$labels = array(
			'review'   => __( 'Needs review', 'skimwatch-for-woocommerce' ),
			'approved' => __( 'Approved', 'skimwatch-for-woocommerce' ),
			'rejected' => __( 'Rejected', 'skimwatch-for-woocommerce' ),
		);
		$label = isset( $labels[ $row->status ] ) ? $labels[ $row->status ] : $row->status;
		$html  = '<span class="wphub-skimwatch-pill is-' . esc_attr( $row->status ) . '">' . esc_html( $label ) . '</span>';
		if ( 'approved' === $row->status && $row->decision_rule && 'manual' !== $row->decision_rule && 'baseline' !== $row->decision_rule ) {
			$html .= '<span class="wphub-skimwatch-meta">' . esc_html__( 'automatic', 'skimwatch-for-woocommerce' ) . '</span>';
		}
		return $html;
	}

	/**
	 * Words for the kind of a script.
	 *
	 * @param object $row Script row.
	 * @return string
	 */
	private static function kind_label( $row ) {
		$kinds = array(
			'external'  => __( 'Script file', 'skimwatch-for-woocommerce' ),
			'inline'    => __( 'Inline script', 'skimwatch-for-woocommerce' ),
			'module'    => __( 'Module', 'skimwatch-for-woocommerce' ),
			'importmap' => __( 'Import map', 'skimwatch-for-woocommerce' ),
			'handler'   => __( 'Event handler', 'skimwatch-for-woocommerce' ),
			'jsurl'     => __( 'javascript: link', 'skimwatch-for-woocommerce' ),
			'frame'     => __( 'Frame from another site', 'skimwatch-for-woocommerce' ),
			'form'      => __( 'Form that sends to another site', 'skimwatch-for-woocommerce' ),
			'field'     => __( 'Card field', 'skimwatch-for-woocommerce' ),
		);
		$kind = isset( $kinds[ $row->kind ] ) ? $kinds[ $row->kind ] : $row->kind;
		if ( 'loaded' === $row->via ) {
			$via = __( 'loaded by another script while the page ran', 'skimwatch-for-woocommerce' );
		} else {
			$via = 'wp' === $row->via ? __( 'printed through WordPress', 'skimwatch-for-woocommerce' ) : __( 'printed outside WordPress\'s script functions', 'skimwatch-for-woocommerce' );
		}
		if ( 'loaded' === $row->via && in_array( $row->kind, array( 'frame', 'field' ), true ) ) {
			/* translators: %s: kind, e.g. "Card field" */
			return sprintf( __( '%s, found by a shopper\'s browser', 'skimwatch-for-woocommerce' ), $kind );
		}
		if ( in_array( $row->kind, array( 'handler', 'jsurl', 'frame', 'form', 'field' ), true ) ) {
			return $kind;
		}
		return $kind . ', ' . $via;
	}

	/**
	 * Words for attribution confidence.
	 *
	 * @param string $c high | medium | low.
	 * @return string
	 */
	private static function confidence_label( $c ) {
		$labels = array(
			'high'   => __( 'Certain', 'skimwatch-for-woocommerce' ),
			'medium' => __( 'Likely', 'skimwatch-for-woocommerce' ),
			'low'    => __( 'Guess', 'skimwatch-for-woocommerce' ),
		);
		return isset( $labels[ $c ] ) ? $labels[ $c ] : __( 'Unknown', 'skimwatch-for-woocommerce' );
	}

	/**
	 * Words for a page list.
	 *
	 * @param string $pages Comma list of page keys.
	 * @return string
	 */
	private static function pages_label( $pages ) {
		$out = array();
		foreach ( array_filter( explode( ',', (string) $pages ) ) as $key ) {
			$out[] = WPHub_SkimWatch_Pages::label( $key );
		}
		return $out ? implode( ', ', $out ) : '—';
	}

	/**
	 * Words for what changed ("content,version; was approved").
	 *
	 * @param string $reason Stored reason.
	 * @return string
	 */
	private static function change_words( $reason ) {
		$parts = explode( '; was ', $reason, 2 );
		$words = array(
			'shape'   => __( 'the code', 'skimwatch-for-woocommerce' ),
			'version' => __( 'the version in the address', 'skimwatch-for-woocommerce' ),
			'content' => __( 'the content of the file', 'skimwatch-for-woocommerce' ),
			'via'     => __( 'how it is printed', 'skimwatch-for-woocommerce' ),
		);
		$out   = array();
		foreach ( explode( ',', $parts[0] ) as $key ) {
			$out[] = isset( $words[ $key ] ) ? $words[ $key ] : $key;
		}
		$text = implode( ', ', $out );
		/* translators: 1: what changed, 2: earlier status, e.g. "Approved" */
		return isset( $parts[1] ) ? sprintf( __( '%1$s (before: %2$s)', 'skimwatch-for-woocommerce' ), $text, self::history_label( $parts[1] ) ) : $text;
	}

	/**
	 * Words for a history event.
	 *
	 * @param string $event Event.
	 * @return string
	 */
	private static function history_label( $event ) {
		$labels = array(
			'new'        => __( 'First seen', 'skimwatch-for-woocommerce' ),
			'changed'    => __( 'Changed', 'skimwatch-for-woocommerce' ),
			'approved'   => __( 'Approved', 'skimwatch-for-woocommerce' ),
			'rejected'   => __( 'Rejected', 'skimwatch-for-woocommerce' ),
			'review'     => __( 'Back to review', 'skimwatch-for-woocommerce' ),
			'removed'    => __( 'No longer on the page', 'skimwatch-for-woocommerce' ),
			'returned'   => __( 'Back on the page', 'skimwatch-for-woocommerce' ),
			'altered'    => __( 'Not the original file', 'skimwatch-for-woocommerce' ),
			'attributed' => __( 'Source found', 'skimwatch-for-woocommerce' ),
		);
		return isset( $labels[ $event ] ) ? $labels[ $event ] : $event;
	}

	/**
	 * Words for a severity.
	 *
	 * @param string $s Severity.
	 * @return string
	 */
	private static function severity_label( $s ) {
		$labels = array(
			'critical' => __( 'Important', 'skimwatch-for-woocommerce' ),
			'warning'  => __( 'Check', 'skimwatch-for-woocommerce' ),
			'notice'   => __( 'Note', 'skimwatch-for-woocommerce' ),
			'info'     => __( 'Info', 'skimwatch-for-woocommerce' ),
		);
		return isset( $labels[ $s ] ) ? $labels[ $s ] : $s;
	}

	/**
	 * Words for a check result.
	 *
	 * @param string $s Status.
	 * @return string
	 */
	private static function check_label( $s ) {
		$labels = array(
			'passed'  => __( 'Passed', 'skimwatch-for-woocommerce' ),
			'changes' => __( 'Changes', 'skimwatch-for-woocommerce' ),
			'failed'  => __( 'Failed', 'skimwatch-for-woocommerce' ),
			'running' => __( 'Running', 'skimwatch-for-woocommerce' ),
		);
		return isset( $labels[ $s ] ) ? $labels[ $s ] : $s;
	}

	/**
	 * Words for what started a check.
	 *
	 * @param string $t Trigger.
	 * @return string
	 */
	private static function trigger_label( $t ) {
		$labels = array(
			'schedule' => __( 'Schedule', 'skimwatch-for-woocommerce' ),
			'manual'   => __( 'You', 'skimwatch-for-woocommerce' ),
			'cli'      => __( 'WP-CLI', 'skimwatch-for-woocommerce' ),
		);
		return isset( $labels[ $t ] ) ? $labels[ $t ] : $t;
	}

	/**
	 * A stored UTC time in the site's format.
	 *
	 * @param string|null $gmt MySQL time (UTC).
	 * @return string
	 */
	private static function local( $gmt ) {
		if ( ! $gmt ) {
			return '—';
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $gmt . ' UTC' ) );
	}

	/**
	 * "5 minutes ago" for a timestamp.
	 *
	 * @param int $time Timestamp.
	 * @return string
	 */
	private static function ago( $time ) {
		if ( ! $time ) {
			return '—';
		}
		if ( abs( time() - $time ) > 7 * DAY_IN_SECONDS ) {
			return wp_date( get_option( 'date_format' ), $time );
		}
		/* translators: %s: time span such as "5 minutes" */
		return sprintf( __( '%s ago', 'skimwatch-for-woocommerce' ), human_time_diff( $time, time() ) );
	}
}
