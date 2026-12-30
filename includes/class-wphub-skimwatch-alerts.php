<?php
/**
 * Email alerts: several changes become one email, with a limit per hour.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Alerts.
 */
final class WPHub_SkimWatch_Alerts {

	const HOOK      = 'wphub_skimwatch_send_alerts';
	const SENT      = 'wphub_skimwatch_sent_times';
	const DELAY     = 90;
	const LOCK      = 'wphub_skimwatch_alert_lock';

	/**
	 * Hooks.
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'send' ) );
		add_action( 'update_option_' . WPHub_SkimWatch_Settings::OPTION, array( __CLASS__, 'settings_changed' ), 10, 2 );
	}

	/**
	 * Queues one sending run (debounced).
	 *
	 * @param int $delay Seconds.
	 */
	public static function queue( $delay = self::DELAY ) {
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_get_scheduled_actions' ) ) {
			if ( ! WPHub_SkimWatch_Checks::is_waiting( self::HOOK ) ) {
				as_schedule_single_action( time() + $delay, self::HOOK, array(), WPHub_SkimWatch_Checks::GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}

	/**
	 * Event types that are emailed, from the settings.
	 *
	 * @return string[]
	 */
	public static function emailed_types() {
		$types = array( 'baseline_needed', 'settings_changed', 'internal_error' );
		if ( WPHub_SkimWatch_Settings::get( 'alert_new' ) ) {
			$types[] = 'script_new';
			$types[] = 'script_returned';
		}
		if ( WPHub_SkimWatch_Settings::get( 'alert_changed' ) ) {
			$types[] = 'script_changed';
			$types[] = 'file_differs';
		}
		if ( WPHub_SkimWatch_Settings::get( 'alert_removed' ) ) {
			$types[] = 'script_removed';
		}
		if ( WPHub_SkimWatch_Settings::get( 'alert_checks' ) ) {
			$types[] = 'check_failed';
		}
		if ( WPHub_SkimWatch_Settings::get( 'alert_headers' ) ) {
			$types[] = 'headers_changed';
		}
		/**
		 * Filters the event types that are emailed.
		 *
		 * @param string[] $types Event types.
		 */
		return (array) apply_filters( 'wphub_skimwatch_emailed_types', $types );
	}

	/**
	 * Sends the pending alerts in one email (one sender at a time: two queue runners must not send the same alert twice).
	 *
	 * @param bool $may_wait Whether a later try is possible (false while the plugin is being deactivated).
	 * @return int Events emailed.
	 */
	public static function send( $may_wait = true ) {
		global $wpdb;
		// add_option() is one INSERT on a unique key: only one process gets the lock. A lock older than 5 minutes is stale.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			if ( (int) get_option( self::LOCK ) > time() - 5 * MINUTE_IN_SECONDS ) {
				if ( $may_wait ) {
					self::queue( 5 * MINUTE_IN_SECONDS ); // The other sender may have read the list before the newest change.
				}
				return 0;
			}
			delete_option( self::LOCK );
			if ( ! add_option( self::LOCK, time(), '', false ) ) {
				return 0;
			}
		}
		try {
			return self::send_now( $may_wait );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Sends the pending alerts (lock held).
	 *
	 * @param bool $may_wait Whether a later try is possible.
	 * @return int Events emailed.
	 */
	private static function send_now( $may_wait ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'events' );
		$types = self::emailed_types();
		if ( ! $types ) {
			return 0;
		}
		/**
		 * Filters the severities emailed right away.
		 *
		 * @param string[] $severities Default warning and critical.
		 */
		// An update that brought the files WordPress.org publishes needs no email: find out before writing one.
		if ( get_option( WPHub_SkimWatch_Files::WAITING ) ) {
			WPHub_SkimWatch_Files::verify();
		}
		$severities = array_values( array_intersect( (array) apply_filters( 'wphub_skimwatch_emailed_severities', array( 'warning', 'critical' ) ), array( 'warning', 'critical' ) ) );
		if ( ! $severities ) {
			return 0;
		}
		$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sin    = implode( ',', array_fill( 0, count( $severities ), '%s' ) );
		$since  = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$events = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE alerted_at IS NULL AND resolution <> 'verified' AND severity IN ({$sin}) AND created_at >= %s AND type IN ({$in}) ORDER BY id ASC LIMIT 100", array_merge( $severities, array( $since ), $types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders
		if ( ! $events ) {
			return 0;
		}

		// Give the background search a few minutes so the email can say where a script is stored.
		$waiting = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . WPHub_SkimWatch_Install::table( 'scripts' ) . ' WHERE attributed = 0' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$oldest  = strtotime( $events[0]->created_at . ' UTC' );
		if ( $may_wait && $waiting && ( time() - $oldest ) < 10 * MINUTE_IN_SECONDS ) {
			WPHub_SkimWatch_Attribution::schedule();
			self::queue( 2 * MINUTE_IN_SECONDS );
			return 0;
		}

		// Limit per hour: the remaining events wait for the next email.
		$sent = array_filter(
			(array) get_option( self::SENT, array() ),
			static function ( $t ) {
				return (int) $t > time() - HOUR_IN_SECONDS;
			}
		);
		if ( $may_wait && count( $sent ) >= (int) WPHub_SkimWatch_Settings::get( 'max_emails_hour' ) ) {
			self::queue( 15 * MINUTE_IN_SECONDS );
			return 0;
		}

		$to = WPHub_SkimWatch_Settings::recipients();
		if ( ! $to ) {
			return 0;
		}
		$mail = self::compose( $events );
		// A plain-text part next to the HTML (mail filters trust HTML-only mail less), for this email only.
		$alt  = static function ( $phpmailer ) use ( $mail ) {
			$phpmailer->AltBody = $mail['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		};
		add_action( 'phpmailer_init', $alt );
		$ok = wp_mail( $to, $mail['subject'], $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
		remove_action( 'phpmailer_init', $alt );
		if ( ! $ok ) {
			if ( $may_wait ) {
				self::queue( HOUR_IN_SECONDS ); // The changes stay pending: try again later (for 7 days, see $since).
			}
			return 0;
		}
		$sent[] = time();
		update_option( self::SENT, array_values( $sent ), false );
		$ids = array_map( 'intval', wp_list_pluck( $events, 'id' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET alerted_at = %s WHERE id IN (" . implode( ',', $ids ) . ')', WPHub_SkimWatch_Store::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return count( $ids );
	}

	/**
	 * Few words for the subject of a one-event email.
	 *
	 * @param object $event Event row.
	 * @return string
	 */
	private static function short_subject( $event ) {
		$details = json_decode( (string) $event->details, true );
		$n       = is_array( $details ) && ! empty( $details['scripts'] ) ? count( $details['scripts'] ) : 1;
		$subjects = array(
			'baseline_needed'  => __( 'review the scripts on your checkout', 'skimwatch-for-woocommerce' ),
			// "a ..." for exactly one; a counted plural otherwise (some languages use the singular form for 21, 31...).
			'script_new'       => 1 === $n ? __( 'a new script on your checkout', 'skimwatch-for-woocommerce' )
				/* translators: %d: number of scripts (2 or more) */
				: sprintf( _n( '%d new script on your checkout', '%d new scripts on your checkout', $n, 'skimwatch-for-woocommerce' ), $n ),
			'script_returned'  => 1 === $n ? __( 'a removed script is back on your checkout', 'skimwatch-for-woocommerce' )
				/* translators: %d: number of scripts (2 or more) */
				: sprintf( _n( '%d removed script is back on your checkout', '%d removed scripts are back on your checkout', $n, 'skimwatch-for-woocommerce' ), $n ),
			'script_changed'   => 1 === $n ? __( 'a script on your checkout changed', 'skimwatch-for-woocommerce' )
				/* translators: %d: number of scripts (2 or more) */
				: sprintf( _n( '%d script on your checkout changed', '%d scripts on your checkout changed', $n, 'skimwatch-for-woocommerce' ), $n ),
			'file_differs'     => __( 'a script file is not the original', 'skimwatch-for-woocommerce' ),
			'script_removed'   => 1 === $n ? __( 'a script is no longer on your checkout', 'skimwatch-for-woocommerce' )
				/* translators: %d: number of scripts (2 or more) */
				: sprintf( _n( '%d script is no longer on your checkout', '%d scripts are no longer on your checkout', $n, 'skimwatch-for-woocommerce' ), $n ),
			'check_failed'     => __( 'the scheduled check failed', 'skimwatch-for-woocommerce' ),
			'headers_changed'  => __( 'the security headers of your checkout changed', 'skimwatch-for-woocommerce' ),
			'settings_changed' => __( 'protection settings were lowered', 'skimwatch-for-woocommerce' ),
			'internal_error'   => __( 'it could not read a payment page', 'skimwatch-for-woocommerce' ),
		);
		return isset( $subjects[ $event->type ] ) ? $subjects[ $event->type ] : __( 'a change on your checkout', 'skimwatch-for-woocommerce' );
	}

	/**
	 * Subject and HTML body.
	 *
	 * @param array $events Events.
	 * @return array { subject, html }
	 */
	public static function compose( array $events ) {
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$critical = 0;
		foreach ( $events as $e ) {
			if ( 'critical' === $e->severity ) {
				++$critical;
			}
		}
		$n          = count( $events );
		$only_first = 1 === $n && 'baseline_needed' === $events[0]->type;
		if ( 1 === $n ) {
			/* translators: 1: site name, 2: what happened */
			$subject = sprintf( __( '[%1$s] SkimWatch: %2$s', 'skimwatch-for-woocommerce' ), $site, self::short_subject( $events[0] ) );
		} else {
			/* translators: 1: site name, 2: number of changes */
			$subject = sprintf( __( '[%1$s] SkimWatch: %2$d changes on your checkout', 'skimwatch-for-woocommerce' ), $site, $n );
		}
		$subject = mb_substr( $subject, 0, 180 );

		$link   = admin_url( 'admin.php?page=wphub-skimwatch&tab=' . ( $only_first ? 'overview' : 'changes' ) );
		$rows   = '';
		$text   = array();
		$colors = array(
			'critical' => '#b32d2e',
			'warning'  => '#996800',
		);
		foreach ( $events as $e ) {
			$details = json_decode( (string) $e->details, true );
			$extra   = self::advice( $e );
			if ( is_array( $details ) && ! empty( $details['scripts'] ) ) {
				$items = array();
				foreach ( array_slice( $details['scripts'], 0, 8 ) as $s ) {
					$script = ! empty( $s['id'] ) ? WPHub_SkimWatch_Store::script( (int) $s['id'] ) : null;
					$line   = '<code style="word-break:break-all">' . esc_html( $s['label'] ) . '</code>';
					if ( $script ) {
						$line .= '<br><span style="color:#50575e">' . esc_html( self::where_from( $script ) ) . '</span>';
						$line .= ' &middot; <a href="' . esc_url( admin_url( 'admin.php?page=wphub-skimwatch&tab=scripts&script=' . (int) $script->id ) ) . '">' . esc_html__( 'Review', 'skimwatch-for-woocommerce' ) . '</a>';
					}
					$items[] = '<li style="margin:0 0 8px">' . $line . '</li>';
				}
				if ( count( $details['scripts'] ) > 8 ) {
					/* translators: %d: number of more scripts */
					$items[] = '<li>' . esc_html( sprintf( __( '…and %d more', 'skimwatch-for-woocommerce' ), count( $details['scripts'] ) - 8 ) ) . '</li>';
				}
				$extra .= '<ul style="margin:8px 0 0;padding-left:18px">' . implode( '', $items ) . '</ul>';
			} elseif ( 'check_failed' === $e->type ) {
				$extra = '<p style="margin:6px 0 0"><a href="' . esc_url( admin_url( 'admin.php?page=wphub-skimwatch&tab=evidence' ) ) . '">' . esc_html__( 'See the check', 'skimwatch-for-woocommerce' ) . '</a></p>';
			} elseif ( is_array( $details ) && ! empty( $details['changes'] ) && 'headers_changed' === $e->type ) {
				$items = array();
				foreach ( $details['changes'] as $name => $c ) {
					$items[] = '<li><strong>' . esc_html( $name ) . '</strong><br>' . esc_html__( 'Before:', 'skimwatch-for-woocommerce' ) . ' <code>' . esc_html( '' !== $c['before'] ? $c['before'] : '—' ) . '</code><br>' . esc_html__( 'Now:', 'skimwatch-for-woocommerce' ) . ' <code>' . esc_html( '' !== $c['after'] ? $c['after'] : '—' ) . '</code></li>';
				}
				$extra = '<ul style="margin:8px 0 0;padding-left:18px;word-break:break-all">' . implode( '', $items ) . '</ul>';
			}
			$text[] = '* ' . wp_strip_all_tags( (string) $e->summary ) . ' (' . get_date_from_gmt( $e->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) . ')';
			if ( is_array( $details ) && ! empty( $details['scripts'] ) ) {
				foreach ( array_slice( $details['scripts'], 0, 8 ) as $s ) {
					$text[] = '  - ' . $s['label'] . ( ! empty( $s['id'] ) ? ': ' . admin_url( 'admin.php?page=wphub-skimwatch&tab=scripts&script=' . (int) $s['id'] ) : '' );
				}
			}
			$color = isset( $colors[ $e->severity ] ) ? $colors[ $e->severity ] : '#2271b1';
			$rows .= '<tr><td style="border-left:4px solid ' . esc_attr( $color ) . ';padding:12px 14px;background:#fff;border-bottom:1px solid #eee">'
				. '<div style="font-weight:600">' . esc_html( $e->summary ) . '</div>'
				. '<div style="color:#646970;font-size:12px;margin-top:2px">' . esc_html( get_date_from_gmt( $e->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</div>'
				. $extra . '</td></tr>';
		}

		if ( $only_first ) {
			$intro = __( 'SkimWatch has listed every script on your payment pages. Approve the ones you recognise once: from then on you get an email like this one whenever a script is added or changed.', 'skimwatch-for-woocommerce' );
		} elseif ( $critical ) {
			$intro = __( 'SkimWatch found changes on your payment pages that need your attention. A script you did not add yourself can copy card details: check each one below.', 'skimwatch-for-woocommerce' );
		} else {
			$intro = __( 'SkimWatch found changes on your payment pages.', 'skimwatch-for-woocommerce' );
		}
		$button = $only_first ? __( 'Review the scripts', 'skimwatch-for-woocommerce' ) : __( 'Open SkimWatch', 'skimwatch-for-woocommerce' );
		$html  = '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#f0f0f1;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1d2327;font-size:14px;line-height:1.5">'
			. '<table role="presentation" style="max-width:640px;width:100%;margin:0 auto;border-collapse:collapse"><tr><td style="background:#1d2327;color:#fff;padding:16px 18px;border-radius:6px 6px 0 0;font-weight:600">'
			. esc_html__( 'SkimWatch', 'skimwatch-for-woocommerce' ) . ' &middot; ' . esc_html( $site ) . '</td></tr>'
			. '<tr><td style="background:#fff;padding:16px 18px">' . esc_html( $intro ) . '</td></tr>'
			. $rows
			. '<tr><td style="background:#fff;padding:16px 18px;border-radius:0 0 6px 6px"><a href="' . esc_url( $link ) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;padding:9px 16px;border-radius:4px">' . esc_html( $button ) . '</a>'
			. '<p style="color:#646970;font-size:12px;margin:14px 0 0">' . esc_html__( 'You get this email because your address is in WooCommerce → SkimWatch → Settings. The links need you to be signed in.', 'skimwatch-for-woocommerce' ) . '</p></td></tr>'
			. '</table></body></html>';
		$plain = $intro . "\n\n" . implode( "\n", $text ) . "\n\n" . $button . ': ' . $link . "\n\n"
			. __( 'You get this email because your address is in WooCommerce → SkimWatch → Settings. The links need you to be signed in.', 'skimwatch-for-woocommerce' );
		return array(
			'subject' => $subject,
			'html'    => $html,
			'text'    => wp_specialchars_decode( $plain, ENT_QUOTES ),
		);
	}

	/**
	 * One line on what an alert means and what to do, for the kinds that need it.
	 *
	 * @param object $event Event row.
	 * @return string HTML.
	 */
	private static function advice( $event ) {
		$details = json_decode( (string) $event->details, true );
		$first   = is_array( $details ) && ! empty( $details['scripts'][0] ) ? $details['scripts'][0] : array();
		$text    = '';
		if ( 'file_differs' === $event->type ) {
			$text = __( 'The file on your site is not the one WordPress.org publishes for this version. If nobody edited it on purpose, install the plugin (or WordPress) again and find out who changed it.', 'skimwatch-for-woocommerce' );
		} elseif ( 'script_changed' === $event->type && ! empty( $first['edited'] ) ) {
			$text = __( 'The content of the file changed, but its plugin or theme was not updated. If you or your developer edited it, approve it. If not, treat it as a break-in: put the original file back and change your passwords.', 'skimwatch-for-woocommerce' );
		} elseif ( 'script_new' === $event->type && isset( $first['kind'] ) && 'field' === $first['kind'] ) {
			$text = __( 'A shopper\'s browser found a field that asks for card details and is not on your list. If you did not add a payment method, open your checkout and look for a second payment form. (Now and then a browser extension of a shopper adds such a field.)', 'skimwatch-for-woocommerce' );
		}
		return '' === $text ? '' : '<p style="margin:6px 0 0">' . esc_html( $text ) . '</p>';
	}

	/**
	 * "Added by" text of a script for emails and screens.
	 *
	 * @param object $script Script row.
	 * @param bool   $prefix Whether to start with "Added by:".
	 * @return string
	 */
	public static function where_from( $script, $prefix = true ) {
		$label = '' !== (string) $script->source_label ? $script->source_label : __( 'Unknown', 'skimwatch-for-woocommerce' );
		/* translators: %s: plugin, theme or setting */
		$text   = $prefix ? sprintf( __( 'Added by: %s', 'skimwatch-for-woocommerce' ), $label ) : $label;
		$detail = json_decode( (string) $script->source_detail, true );
		if ( is_array( $detail ) && ! empty( $detail['printed_by']['label'] ) ) {
			/* translators: %s: plugin name */
			$text .= ' — ' . sprintf( __( 'printed by %s', 'skimwatch-for-woocommerce' ), $detail['printed_by']['label'] );
		}
		return $text;
	}

	/**
	 * Logs changes of the plugin's own settings; a weaker policy is emailed.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 */
	public static function settings_changed( $old, $new ) {
		$old  = is_array( $old ) ? $old : array();
		$new  = is_array( $new ) ? $new : array();
		$diff = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $key ) {
			$a = isset( $old[ $key ] ) ? $old[ $key ] : null;
			$b = isset( $new[ $key ] ) ? $new[ $key ] : null;
			if ( $a !== $b ) {
				$diff[ $key ] = array(
					'before' => $a,
					'after'  => $b,
				);
			}
		}
		if ( ! $diff ) {
			return;
		}
		$rank     = array(
			'off'    => 0,
			'report' => 1,
		);
		$weaker   = false;
		foreach ( array( 'mode', 'mode_monitored' ) as $key ) {
			if ( isset( $diff[ $key ] ) ) {
				$a = isset( $rank[ (string) $diff[ $key ]['before'] ] ) ? $rank[ (string) $diff[ $key ]['before'] ] : 2;
				$b = isset( $rank[ (string) $diff[ $key ]['after'] ] ) ? $rank[ (string) $diff[ $key ]['after'] ] : 2;
				$weaker = $weaker || $b < $a;
			}
		}
		$user = wp_get_current_user();
		$who  = $user && $user->exists() ? $user->user_login : __( 'code outside the settings screen', 'skimwatch-for-woocommerce' );
		WPHub_SkimWatch_Store::add_event(
			'settings_changed',
			$weaker ? 'warning' : 'info',
			$weaker
				/* translators: %s: user name */
				? sprintf( __( 'The checkout policy was weakened by %s', 'skimwatch-for-woocommerce' ), $who )
				/* translators: 1: user name, 2: setting names */
				: sprintf( __( 'SkimWatch settings changed by %1$s: %2$s', 'skimwatch-for-woocommerce' ), $who, implode( ', ', array_keys( $diff ) ) ),
			array( 'changes' => $diff )
		);
	}
}
