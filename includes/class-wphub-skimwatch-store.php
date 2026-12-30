<?php
/**
 * Database access: scripts, their history, events and checks.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * All SQL lives here.
 */
final class WPHub_SkimWatch_Store {

	/**
	 * Current time in UTC, MySQL format.
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Identity hash (40 hex) of a script identity string.
	 *
	 * @param string $identity Identity.
	 * @return string
	 */
	public static function identity_hash( $identity ) {
		return sha1( (string) $identity );
	}

	/**
	 * Scripts by identity hash.
	 *
	 * @param string[] $hashes Identity hashes.
	 * @return array hash => row (object)
	 */
	public static function scripts_by_hash( array $hashes ) {
		global $wpdb;
		$hashes = array_values( array_unique( array_filter( $hashes ) ) );
		if ( ! $hashes ) {
			return array();
		}
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		$out   = array();
		foreach ( array_chunk( $hashes, 200 ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE identity_hash IN ({$in})", $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders
			foreach ( (array) $rows as $row ) {
				$out[ $row->identity_hash ] = $row;
			}
		}
		return $out;
	}

	/**
	 * One script.
	 *
	 * @param int $id Script id.
	 * @return object|null
	 */
	public static function script( $id ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * INSERT IGNORE: returns the new id, or 0 when a unique key already holds the row (no database error is printed).
	 *
	 * @param string $table Table.
	 * @param array  $data  Columns (null = NULL).
	 * @return int
	 */
	public static function insert_ignore( $table, array $data ) {
		global $wpdb;
		$cols   = array();
		$marks  = array();
		$values = array();
		foreach ( $data as $col => $value ) {
			$cols[] = '`' . preg_replace( '/[^a-z0-9_]/', '', $col ) . '`';
			if ( null === $value ) {
				$marks[] = 'NULL';
			} elseif ( is_int( $value ) ) {
				$marks[]  = '%d';
				$values[] = $value;
			} else {
				$marks[]  = '%s';
				$values[] = (string) $value;
			}
		}
		$sql = "INSERT IGNORE INTO {$table} (" . implode( ',', $cols ) . ') VALUES (' . implode( ',', $marks ) . ')';
		$wpdb->query( $values ? $wpdb->prepare( $sql, $values ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $wpdb->rows_affected > 0 ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Inserts a script row. Returns the id, or the id of the row another request inserted first.
	 *
	 * @param array $data Columns.
	 * @return int
	 */
	public static function insert_script( array $data ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		$ok    = $wpdb->insert( $table, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $ok ) {
			return (int) $wpdb->insert_id;
		}
		// Two requests saw the same new script at once: the unique key keeps one row.
		$row = self::scripts_by_hash( array( $data['identity_hash'] ) );
		return $row ? (int) reset( $row )->id : 0;
	}

	/**
	 * Updates a script row.
	 *
	 * @param int   $id   Script id.
	 * @param array $data Columns.
	 */
	public static function update_script( $id, array $data ) {
		global $wpdb;
		if ( $data ) {
			$wpdb->update( WPHub_SkimWatch_Install::table( 'scripts' ), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Adds a history line for a script.
	 *
	 * @param int    $script_id Script id.
	 * @param string $event     new | changed | approved | rejected | review | removed | returned | attributed.
	 * @param array  $data      Extra columns.
	 */
	public static function add_history( $script_id, $event, array $data = array() ) {
		global $wpdb;
		$row = array_merge(
			array(
				'script_id'  => (int) $script_id,
				'event'      => substr( (string) $event, 0, 30 ),
				'user_id'    => get_current_user_id(),
				'created_at' => self::now(),
			),
			$data
		);
		$wpdb->insert( WPHub_SkimWatch_Install::table( 'history' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether the last decision on this version of a script's code was an approval.
	 *
	 * @param int    $script_id Script id.
	 * @param string $shape     Fingerprint of the code.
	 * @return bool
	 */
	public static function shape_was_approved( $script_id, $shape ) {
		if ( '' === $shape ) {
			return false;
		}
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'history' );
		return 'approved' === $wpdb->get_var( $wpdb->prepare( "SELECT event FROM {$table} WHERE script_id = %d AND shape_hash = %s AND event IN ('approved','rejected','review') ORDER BY id DESC LIMIT 1", $script_id, $shape ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * History of a script, newest first.
	 *
	 * @param int $script_id Script id.
	 * @return array
	 */
	public static function history( $script_id ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'history' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE script_id = %d ORDER BY id DESC LIMIT 200", $script_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Records an event. With $agg_key, repeats of the same event add to its hit count instead of new rows.
	 *
	 * @param string      $type       Event type.
	 * @param string      $severity   info | notice | warning | critical.
	 * @param string      $summary    One line, plain text.
	 * @param array       $details    Structured details (stored as JSON).
	 * @param string      $page       Page key.
	 * @param string      $object_ref Related object, e.g. "script:12".
	 * @param string|null $agg_key    Aggregation key.
	 * @return int Event id.
	 */
	public static function add_event( $type, $severity, $summary, array $details = array(), $page = '', $object_ref = '', $agg_key = null ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'events' );
		$now   = self::now();
		$json  = wp_json_encode( $details );
		if ( null !== $agg_key ) {
			$agg      = sha1( $agg_key );
			$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->prepare(
					"INSERT INTO {$table} (type, severity, page, summary, details, object_ref, agg_key, hits, user_id, created_at, last_at) VALUES (%s, %s, %s, %s, %s, %s, %s, 1, %d, %s, %s) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), hits = hits + 1, last_at = VALUES(last_at)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$type,
					$severity,
					substr( (string) $page, 0, 50 ),
					$summary,
					$json,
					substr( (string) $object_ref, 0, 191 ),
					$agg,
					0,
					$now,
					$now
				)
			);
			$id = (int) $wpdb->insert_id; // Read before queueing the email: scheduling it inserts a row too.
			// 1 = a new row, 2 = an existing row counted again (only a new row is emailed).
			if ( 1 === (int) $affected && in_array( $severity, array( 'warning', 'critical' ), true ) ) {
				WPHub_SkimWatch_Alerts::queue();
			}
			if ( 1 === (int) $affected && $id ) {
				/** This action is documented below. */
				do_action( 'wphub_skimwatch_event_added', $id, (string) $type, (string) $severity, (string) $page );
			}
			return $id;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array(
				'type'       => substr( (string) $type, 0, 40 ),
				'severity'   => $severity,
				'page'       => substr( (string) $page, 0, 50 ),
				'summary'    => $summary,
				'details'    => $json,
				'object_ref' => substr( (string) $object_ref, 0, 191 ),
				'user_id'    => get_current_user_id(),
				'created_at' => $now,
				'last_at'    => $now,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( $id && in_array( $severity, array( 'warning', 'critical' ), true ) ) {
			WPHub_SkimWatch_Alerts::queue();
		}
		if ( $id ) {
			/**
			 * Fires when a new event row was written (not when an aggregated event is counted again).
			 *
			 * @param int    $id       Event id.
			 * @param string $type     Event type.
			 * @param string $severity info | notice | warning | critical.
			 * @param string $page     Page key ('' when not about a page).
			 */
			do_action( 'wphub_skimwatch_event_added', $id, (string) $type, (string) $severity, (string) $page );
		}
		return $id;
	}

	/**
	 * Events, newest first.
	 *
	 * @param array $args { types: string[], exclude_types: string[], severities: string[], page: int, per_page: int, unresolved: bool, since: string }.
	 * @return array { rows: array, total: int }
	 */
	public static function events( array $args = array() ) {
		global $wpdb;
		$table    = WPHub_SkimWatch_Install::table( 'events' );
		$where    = array( '1=1' );
		$params   = array();
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 50;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		if ( ! empty( $args['types'] ) ) {
			$where[] = 'type IN (' . implode( ',', array_fill( 0, count( $args['types'] ), '%s' ) ) . ')';
			$params  = array_merge( $params, array_values( $args['types'] ) );
		}
		if ( ! empty( $args['exclude_types'] ) ) {
			$where[] = 'type NOT IN (' . implode( ',', array_fill( 0, count( $args['exclude_types'] ), '%s' ) ) . ')';
			$params  = array_merge( $params, array_values( $args['exclude_types'] ) );
		}
		if ( ! empty( $args['severities'] ) ) {
			$where[] = 'severity IN (' . implode( ',', array_fill( 0, count( $args['severities'] ), '%s' ) ) . ')';
			$params  = array_merge( $params, array_values( $args['severities'] ) );
		}
		if ( ! empty( $args['unresolved'] ) ) {
			$where[] = 'resolved_at IS NULL';
		}
		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'last_at >= %s';
			$params[] = $args['since'];
		}
		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY last_at DESC, id DESC LIMIT %d OFFSET %d";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * One event.
	 *
	 * @param int $id Event id.
	 * @return object|null
	 */
	public static function event( $id ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'events' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Marks events as reviewed.
	 *
	 * @param int[]  $ids        Event ids.
	 * @param string $resolution Resolution word.
	 * @return int Rows changed.
	 */
	public static function resolve_events( array $ids, $resolution = 'reviewed' ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$table = WPHub_SkimWatch_Install::table( 'events' );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET resolved_at = %s, resolved_by = %d, resolution = %s WHERE resolved_at IS NULL AND id IN ({$in})", array_merge( array( self::now(), get_current_user_id(), substr( $resolution, 0, 40 ) ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders
	}

	/**
	 * Marks the open events about some objects as answered: a decision on a script, an address or a watched place answers
	 * the change items about it, so they no longer wait under "Changes that need a look".
	 *
	 * @param string[] $refs       Object references (script:12, host:example.com, watch:3).
	 * @param string[] $types      Event types.
	 * @param string   $resolution Resolution word.
	 * @return int Rows changed.
	 */
	public static function resolve_by_ref( array $refs, array $types, $resolution = 'decided' ) {
		global $wpdb;
		$refs  = array_values( array_unique( array_filter( array_map( 'strval', $refs ) ) ) );
		$types = array_values( array_unique( array_filter( array_map( 'strval', $types ) ) ) );
		if ( ! $refs || ! $types ) {
			return 0;
		}
		$table = WPHub_SkimWatch_Install::table( 'events' );
		$rin   = implode( ',', array_fill( 0, count( $refs ), '%s' ) );
		$tin   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET resolved_at = %s, resolved_by = %d, resolution = %s WHERE resolved_at IS NULL AND object_ref IN ({$rin}) AND type IN ({$tin})", array_merge( array( self::now(), get_current_user_id(), substr( (string) $resolution, 0, 40 ) ), $refs, $types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders
	}

	/**
	 * Scripts for the list screen.
	 *
	 * @param array $args { status, page_key, kind, source, search, orderby, order, page, per_page, include_removed }.
	 * @return array { rows: array, total: int }
	 */
	public static function scripts( array $args = array() ) {
		global $wpdb;
		$table  = WPHub_SkimWatch_Install::table( 'scripts' );
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['page_key'] ) ) {
			$where[]  = 'FIND_IN_SET(%s, pages)';
			$params[] = $args['page_key'];
		}
		if ( ! empty( $args['kind'] ) ) {
			$where[]  = 'kind = %s';
			$params[] = $args['kind'];
		}
		if ( ! empty( $args['source'] ) ) {
			$where[]  = 'source_type = %s AND source_slug = %s';
			$parts    = explode( ':', $args['source'], 2 );
			$params[] = $parts[0];
			$params[] = isset( $parts[1] ) ? $parts[1] : '';
		}
		if ( isset( $args['search'] ) && '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(identity LIKE %s OR url LIKE %s OR source_label LIKE %s OR handle LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like ) );
		}
		if ( empty( $args['include_removed'] ) ) {
			$where[] = 'removed_at IS NULL';
		}
		$orderby_map = array(
			'last_seen'  => 'last_seen',
			'first_seen' => 'first_seen',
			'source'     => 'source_label',
			'status'     => 'status',
			'kind'       => 'kind',
		);
		$orderby  = isset( $args['orderby'], $orderby_map[ $args['orderby'] ] ) ? $orderby_map[ $args['orderby'] ] : 'first_seen';
		$order    = ( isset( $args['order'] ) && 'asc' === strtolower( $args['order'] ) ) ? 'ASC' : 'DESC';
		if ( isset( $args['orderby'] ) && 'attention' === $args['orderby'] ) {
			// What needs the reader first: to review, rejected, approved; removed last; then by source.
			$orderby = "(removed_at IS NOT NULL), FIELD(status, 'review', 'rejected', 'approved'), source_label";
		}
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 50;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$sql_where = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Counts by status (scripts not removed).
	 *
	 * @return array status => count
	 */
	public static function status_counts() {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		$rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} WHERE removed_at IS NULL GROUP BY status" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out   = array(
			'review'   => 0,
			'approved' => 0,
			'rejected' => 0,
		);
		foreach ( (array) $rows as $row ) {
			$out[ $row->status ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Sources that have scripts (for the filter).
	 *
	 * @return array "type:slug" => label
	 */
	public static function sources() {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		$rows  = $wpdb->get_results( "SELECT source_type, source_slug, MAX(source_label) AS label, COUNT(*) AS n FROM {$table} WHERE removed_at IS NULL GROUP BY source_type, source_slug ORDER BY label" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row->source_type . ':' . $row->source_slug ] = ( '' !== $row->label ? $row->label : __( 'Unknown', 'skimwatch-for-woocommerce' ) ) . ' (' . (int) $row->n . ')';
		}
		return $out;
	}

	/**
	 * Approved raw (printed outside WordPress) scripts: identity hash => approved shape hash.
	 * Used on every protected page view, so it is cached in one autoloaded option.
	 *
	 * @return array
	 */
	public static function approved_raw_map() {
		$map = get_option( 'wphub_skimwatch_raw_ok', null );
		if ( is_array( $map ) ) {
			return $map;
		}
		return self::rebuild_approved_raw_map();
	}

	/**
	 * Rebuilds the approved raw script cache.
	 *
	 * @return array
	 */
	public static function rebuild_approved_raw_map() {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		$rows  = $wpdb->get_results( "SELECT identity_hash, shape_hash FROM {$table} WHERE status = 'approved' AND via = 'raw' AND kind IN ('inline','module','external','importmap') AND removed_at IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$map   = array();
		foreach ( (array) $rows as $row ) {
			$map[ $row->identity_hash ] = $row->shape_hash;
		}
		update_option( 'wphub_skimwatch_raw_ok', $map, true );
		return $map;
	}

	/**
	 * Starts a check record.
	 *
	 * @param string $trigger schedule | manual | cli.
	 * @return int
	 */
	public static function start_check( $trigger ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WPHub_SkimWatch_Install::table( 'checks' ),
			array(
				'trigger_type' => substr( $trigger, 0, 20 ),
				'status'       => 'running',
				'started_at'   => self::now(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Finishes a check record.
	 *
	 * @param int    $id      Check id.
	 * @param string $status  passed | changes | failed.
	 * @param string $summary One line.
	 * @param array  $details Details.
	 */
	public static function finish_check( $id, $status, $summary, array $details ) {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			WPHub_SkimWatch_Install::table( 'checks' ),
			array(
				'status'      => $status,
				'summary'     => $summary,
				'details'     => wp_json_encode( $details ),
				'finished_at' => self::now(),
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Recent checks.
	 *
	 * @param int $limit How many.
	 * @return array
	 */
	public static function checks( $limit = 20 ) {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'checks' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Deletes old events, history and checks (batches, time-limited).
	 *
	 * @return int Rows deleted.
	 */
	public static function cleanup() {
		global $wpdb;
		$months  = (int) WPHub_SkimWatch_Settings::get( 'retention_months' );
		$days    = (int) WPHub_SkimWatch_Settings::get( 'violation_days' );
		$cut     = gmdate( 'Y-m-d H:i:s', time() - $months * 30 * DAY_IN_SECONDS );
		$cut_v   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$events  = WPHub_SkimWatch_Install::table( 'events' );
		$history = WPHub_SkimWatch_Install::table( 'history' );
		$checks  = WPHub_SkimWatch_Install::table( 'checks' );
		$deleted = 0;
		$stop    = microtime( true ) + 20;
		do {
			$n  = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$events} WHERE type = 'violation' AND last_at < %s LIMIT 500", $cut_v ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$events} WHERE type <> 'violation' AND last_at < %s LIMIT 500", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$history} WHERE created_at < %s LIMIT 500", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$checks} WHERE started_at < %s LIMIT 500", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$deleted += $n;
		} while ( $n > 0 && microtime( true ) < $stop );
		return $deleted;
	}
}
