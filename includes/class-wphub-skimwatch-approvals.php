<?php
/**
 * Approving and rejecting scripts (PCI DSS 6.4.3: authorisation, with a written reason).
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decisions on scripts.
 */
final class WPHub_SkimWatch_Approvals {

	/**
	 * Shapes of scripts WordPress prints itself: wp_customize_support_script() (admin on the shop's own address, admin on
	 * another address) and the emoji script (WordPress 7.2).
	 */
	const CORE_INLINE = array(
		'22f9259a1318ce5bdfa2d75f4503a2280b33f02241482700618daf93c03d4287',
		'f59d523ab71b43456b5a376e9fb69efdd74f2cc6e8c89d222093f994333fd1c7',
		'cfbdfd419da705762d5eacdb3880dc60ce1aaec4202d0eebd572549415346b66',
	);

	/**
	 * Automatic approval rule for a newly seen script ('' = none).
	 *
	 * @param array $item   Inventory item.
	 * @param array $source Attribution.
	 * @return string
	 */
	public static function auto_rule( array $item, array $source ) {
		$rule = '';
		$file = in_array( $item['kind'], array( 'external', 'module' ), true ) && ! empty( $item['same_site'] ) && '' !== $item['url'];
		if ( $file && 'core' === $source['type'] ) {
			$rule = 'core';
		} elseif ( $file && 'plugin' === $source['type'] && 'woocommerce' === $source['slug'] ) {
			$rule = 'woocommerce';
		} elseif ( in_array( $item['kind'], array( 'inline', 'module' ), true ) && 'raw' !== $item['via'] && 'core' === $source['type'] && isset( $source['detail']['printed_at'] ) && in_array( $item['shape_hash'], self::CORE_INLINE, true ) ) {
			$rule = 'core_inline';
		}
		/**
		 * Filters the automatic approval rule of a newly seen script ('' = needs review).
		 *
		 * @param string $rule   Rule.
		 * @param array  $item   Inventory item.
		 * @param array  $source Attribution.
		 */
		return (string) apply_filters( 'wphub_skimwatch_auto_rule', $rule, $item, $source );
	}

	/**
	 * Reason text stored with an automatic approval.
	 *
	 * @param string $rule Rule.
	 * @return string
	 */
	public static function rule_reason( $rule ) {
		switch ( $rule ) {
			case 'core':
				return __( 'Automatic: a WordPress file served from this site.', 'skimwatch-for-woocommerce' );
			case 'core_inline':
				return __( 'Automatic: a script WordPress prints itself, unchanged.', 'skimwatch-for-woocommerce' );
			case 'woocommerce':
				return __( 'Automatic: a WooCommerce file served from this site.', 'skimwatch-for-woocommerce' );
			case 'wporg':
				return __( 'Automatic: approved before; the file is now identical to the original WordPress.org publishes for this version.', 'skimwatch-for-woocommerce' );
		}
		/**
		 * Filters the reason text of an automatic approval rule.
		 *
		 * @param string $reason Reason.
		 * @param string $rule   Rule.
		 */
		/* translators: %s: rule name */
		return (string) apply_filters( 'wphub_skimwatch_rule_reason', sprintf( __( 'Automatic: %s.', 'skimwatch-for-woocommerce' ), $rule ), $rule );
	}

	/**
	 * Short label of an item (address, element, start of the code).
	 *
	 * @param array $item Item or row (array).
	 * @return string
	 */
	public static function item_label( array $item ) {
		$kind = isset( $item['kind'] ) ? $item['kind'] : '';
		$url  = isset( $item['url'] ) ? (string) $item['url'] : '';
		$id   = isset( $item['element_id'] ) ? (string) $item['element_id'] : '';
		$smp  = isset( $item['sample'] ) ? (string) $item['sample'] : '';
		if ( '' !== $url ) {
			return preg_replace( '#^https?://#', '', $url );
		}
		switch ( $kind ) {
			case 'handler':
				/* translators: %s: element and attribute, e.g. "button#place_order onclick" */
				return sprintf( __( 'Event handler %s', 'skimwatch-for-woocommerce' ), $id );
			case 'jsurl':
				/* translators: %s: element and attribute */
				return sprintf( __( 'javascript: link (%s)', 'skimwatch-for-woocommerce' ), $id );
			case 'importmap':
				return __( 'Import map', 'skimwatch-for-woocommerce' );
			case 'field':
				/* translators: %s: name of the field in the page's code */
				return sprintf( __( 'Card field %s', 'skimwatch-for-woocommerce' ), $id );
		}
		if ( '' !== $id ) {
			/* translators: %s: element id */
			return sprintf( __( 'Inline script #%s', 'skimwatch-for-woocommerce' ), $id );
		}
		/* translators: %s: start of the code */
		return sprintf( __( 'Inline script: %s', 'skimwatch-for-woocommerce' ), WPHub_SkimWatch_Fingerprint::sample( $smp, 60 ) );
	}

	/**
	 * Approves scripts.
	 *
	 * @param int[]  $ids     Script ids.
	 * @param string $reason  Written reason (required).
	 * @param string $rule    manual | baseline.
	 * @return int|WP_Error Number approved.
	 */
	public static function approve( array $ids, $reason, $rule = 'manual' ) {
		return self::decide( $ids, 'approved', $reason, $rule );
	}

	/**
	 * Rejects scripts.
	 *
	 * @param int[]  $ids    Script ids.
	 * @param string $reason Written reason (required).
	 * @return int|WP_Error Number rejected.
	 */
	public static function reject( array $ids, $reason ) {
		return self::decide( $ids, 'rejected', $reason, 'manual' );
	}

	/**
	 * Sends scripts back to "needs review".
	 *
	 * @param int[]  $ids    Script ids.
	 * @param string $reason Optional note.
	 * @return int|WP_Error
	 */
	public static function to_review( array $ids, $reason = '' ) {
		return self::decide( $ids, 'review', '' !== trim( (string) $reason ) ? $reason : __( 'Sent back for review.', 'skimwatch-for-woocommerce' ), 'manual' );
	}

	/**
	 * Stores a decision.
	 *
	 * @param int[]  $ids    Script ids.
	 * @param string $status approved | rejected | review.
	 * @param string $reason Reason.
	 * @param string $rule   Rule.
	 * @return int|WP_Error
	 */
	private static function decide( array $ids, $status, $reason, $rule ) {
		$reason = trim( sanitize_textarea_field( (string) $reason ) );
		if ( 'review' !== $status && strlen( $reason ) < 3 ) {
			return new WP_Error( 'wphub_skimwatch_reason', __( 'Write a short reason. It is kept as evidence of who approved the script and why.', 'skimwatch-for-woocommerce' ) );
		}
		$reason = substr( $reason, 0, 1000 );
		$ids    = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		$now    = WPHub_SkimWatch_Store::now();
		$user   = get_current_user_id();
		$done   = 0;
		$labels = array();
		foreach ( $ids as $id ) {
			$row = WPHub_SkimWatch_Store::script( $id );
			if ( ! $row || ( $row->status === $status && 'review' !== $status ) ) {
				continue;
			}
			WPHub_SkimWatch_Store::update_script(
				$id,
				array(
					'status'        => $status,
					'reason'        => $reason,
					'decided_by'    => $user,
					'decided_at'    => $now,
					'decision_rule' => 'review' === $status ? '' : $rule,
				)
			);
			WPHub_SkimWatch_Store::add_history(
				$id,
				$status,
				array(
					'shape_hash'     => $row->shape_hash,
					'exact_hash'     => $row->exact_hash,
					'source_version' => $row->source_version,
					'reason'         => $reason,
				)
			);
			++$done;
			if ( count( $labels ) < 20 ) {
				$labels[] = array(
					'id'    => (int) $id,
					'label' => self::item_label( (array) $row ),
				);
			}
		}
		if ( $done ) {
			WPHub_SkimWatch_Store::rebuild_approved_raw_map();
			if ( 'review' !== $status ) {
				self::resolve_answered( $ids, 'decided' );
			}
			$user_obj = wp_get_current_user();
			$who      = $user_obj && $user_obj->exists() ? $user_obj->user_login : __( 'system', 'skimwatch-for-woocommerce' );
			$words    = array(
				'approved' => __( 'approved', 'skimwatch-for-woocommerce' ),
				'rejected' => __( 'rejected', 'skimwatch-for-woocommerce' ),
				'review'   => __( 'sent back for review', 'skimwatch-for-woocommerce' ),
			);
			WPHub_SkimWatch_Store::add_event(
				'decision',
				'info',
				/* translators: 1: user name, 2: approved / rejected, 3: number of scripts */
				sprintf( _n( '%1$s %2$s %3$d script', '%1$s %2$s %3$d scripts', $done, 'skimwatch-for-woocommerce' ), $who, $words[ $status ], $done ),
				array(
					'status'  => $status,
					'reason'  => $reason,
					'rule'    => $rule,
					'scripts' => $labels,
				),
				'',
				1 === $done ? 'script:' . $labels[0]['id'] : ''
			);
			if ( ! get_option( 'wphub_skimwatch_baseline_done' ) && 0 === WPHub_SkimWatch_Store::status_counts()['review'] ) {
				self::start_alerts();
			}
		}
		return $done;
	}

	/**
	 * The change items about scripts that are decided now (approved or rejected) no longer wait under "Changes that need
	 * a look". An item about several scripts of one source is answered when none of them waits for review any more.
	 *
	 * @param int[]  $ids        Scripts just decided.
	 * @param string $resolution decided | verified.
	 */
	private static function resolve_answered( array $ids, $resolution ) {
		global $wpdb;
		$ids   = array_values( array_filter( array_map( 'absint', $ids ) ) );
		$types = array( 'script_new', 'script_changed', 'script_returned', 'file_differs' );
		$refs  = array();
		foreach ( $ids as $id ) {
			$refs[] = 'script:' . $id;
		}
		WPHub_SkimWatch_Store::resolve_by_ref( $refs, $types, $resolution );
		$events  = WPHub_SkimWatch_Install::table( 'events' );
		$scripts = WPHub_SkimWatch_Install::table( 'scripts' );
		$groups  = $wpdb->get_results( "SELECT id, details FROM {$events} WHERE resolved_at IS NULL AND object_ref LIKE 'source:%' AND type IN ('script_new','script_changed','script_returned','file_differs') ORDER BY id DESC LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wanted  = array_flip( $ids );
		$done    = array();
		foreach ( $groups as $group ) {
			$details = json_decode( (string) $group->details, true );
			$list    = isset( $details['scripts'] ) && is_array( $details['scripts'] ) ? array_values( array_filter( array_map( 'absint', wp_list_pluck( $details['scripts'], 'id' ) ) ) ) : array();
			if ( ! $list || ! array_intersect_key( array_flip( $list ), $wanted ) ) {
				continue;
			}
			$in = implode( ',', $list );
			if ( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$scripts} WHERE status = 'review' AND id IN ({$in})" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$done[] = (int) $group->id;
			}
		}
		WPHub_SkimWatch_Store::resolve_events( $done, $resolution );
	}

	/**
	 * A file is identical to the original WordPress.org publishes. If it was approved before it changed (an update),
	 * the approval stands; a file nobody approved still waits for a decision.
	 *
	 * @param object $row          Script row.
	 * @param bool   $was_approved Approved before its content changed.
	 * @param array  $owner        Source.
	 */
	public static function confirm_original( $row, $was_approved, array $owner ) {
		if ( ! $was_approved || 'review' !== $row->status ) {
			return;
		}
		$reason = self::rule_reason( 'wporg' );
		WPHub_SkimWatch_Store::update_script(
			(int) $row->id,
			array(
				'status'        => 'approved',
				'reason'        => $reason,
				'decided_by'    => 0,
				'decided_at'    => WPHub_SkimWatch_Store::now(),
				'decision_rule' => 'wporg',
			)
		);
		WPHub_SkimWatch_Store::add_history(
			(int) $row->id,
			'approved',
			array(
				'shape_hash'     => $row->shape_hash,
				'exact_hash'     => $row->exact_hash,
				'source_version' => $owner['version'],
				'reason'         => $reason,
				'user_id'        => 0,
			)
		);
		self::resolve_answered( array( (int) $row->id ), 'verified' );
	}

	/**
	 * Files that are not the ones WordPress.org publishes for the installed version: back to review, one alert per
	 * plugin. Also before the first review: the shop may have been infected before SkimWatch was installed.
	 *
	 * @param object[] $rows  Script rows.
	 * @param array    $owner Source.
	 */
	public static function report_altered( array $rows, array $owner ) {
		$scripts = array();
		$refs    = array();
		foreach ( $rows as $row ) {
			if ( 'approved' === $row->status ) {
				WPHub_SkimWatch_Store::update_script(
					(int) $row->id,
					array(
						'status'        => 'review',
						'decision_rule' => '',
					)
				);
			}
			WPHub_SkimWatch_Store::add_history(
				(int) $row->id,
				'altered',
				array(
					'exact_hash'     => $row->exact_hash,
					'source_version' => $owner['version'],
					'user_id'        => 0,
				)
			);
			$refs[]    = 'script:' . (int) $row->id;
			$scripts[] = array(
				'id'      => (int) $row->id,
				'kind'    => $row->kind,
				'via'     => $row->via,
				'label'   => self::item_label( (array) $row ),
				'version' => $row->version,
			);
		}
		// The alert below says more than "changed".
		WPHub_SkimWatch_Store::resolve_by_ref( $refs, array( 'script_changed' ), 'verified' );
		$n = count( $scripts );
		WPHub_SkimWatch_Store::add_event(
			'file_differs',
			'critical',
			1 === $n
				/* translators: 1: plugin name and version, 2: file */
				? sprintf( __( 'A script file is not the original of %1$s: %2$s', 'skimwatch-for-woocommerce' ), trim( $owner['label'] . ' ' . $owner['version'] ), $scripts[0]['label'] )
				/* translators: 1: number of files, 2: plugin name and version */
				: sprintf( __( '%1$d script files are not the originals of %2$s', 'skimwatch-for-woocommerce' ), $n, trim( $owner['label'] . ' ' . $owner['version'] ) ),
			array(
				'source'  => $owner,
				'scripts' => array_slice( $scripts, 0, 100 ),
			),
			'',
			1 === $n ? $refs[0] : 'source:' . $owner['type'] . ':' . $owner['slug']
		);
	}

	/**
	 * Scripts waiting for the first review, split into those that can be approved in one go and those that
	 * must be looked at one by one.
	 *
	 * @return array { bulk: object[], individual: object[] }
	 */
	public static function baseline_split() {
		$list = WPHub_SkimWatch_Store::scripts(
			array(
				'status'   => 'review',
				'per_page' => 1000,
				'orderby'  => 'source',
				'order'    => 'asc',
			)
		);
		$out  = array(
			'bulk'       => array(),
			'individual' => array(),
		);
		foreach ( $list['rows'] as $row ) {
			$out[ self::needs_individual_review( $row ) ? 'individual' : 'bulk' ][] = $row;
		}
		return $out;
	}

	/**
	 * Whether a script must be reviewed on its own (never in the one-click first review).
	 *
	 * @param object $row Script row.
	 * @return bool
	 */
	public static function needs_individual_review( $row ) {
		if ( 'raw' === $row->via || 'loaded' === $row->via || in_array( $row->kind, array( 'handler', 'jsurl', 'frame', 'form', 'field' ), true ) ) {
			return true;
		}
		if ( 'differs' === WPHub_SkimWatch_Files::verdict( $row ) ) {
			return true; // Not the published file of its plugin.
		}
		return in_array( $row->source_type, array( 'unknown', 'setting', 'uploads', 'external', 'content' ), true );
	}

	/**
	 * First review: approves the scripts that can be approved in one go and starts the alerts.
	 *
	 * @param string $reason Reason.
	 * @return int|WP_Error Number approved.
	 */
	public static function baseline( $reason ) {
		$split = self::baseline_split();
		$ids   = wp_list_pluck( $split['bulk'], 'id' );
		$done  = $ids ? self::approve( $ids, $reason, 'baseline' ) : 0;
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		self::start_alerts();
		return $done;
	}

	/**
	 * From now on new and changed scripts are emailed.
	 */
	public static function start_alerts() {
		global $wpdb;
		if ( get_option( 'wphub_skimwatch_baseline_done' ) ) {
			return;
		}
		update_option( 'wphub_skimwatch_baseline_done', time(), false );
		WPHub_SkimWatch_Store::add_event( 'baseline_done', 'info', __( 'First review done: new and changed scripts are now reported by email.', 'skimwatch-for-woocommerce' ) );
		// The request for a first review is answered: it no longer waits under "Changes that need a look".
		$table = WPHub_SkimWatch_Install::table( 'events' );
		$open  = $wpdb->get_col( "SELECT id FROM {$table} WHERE type = 'baseline_needed' AND resolved_at IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		WPHub_SkimWatch_Store::resolve_events( array_map( 'intval', $open ), 'reviewed' );
	}
}
