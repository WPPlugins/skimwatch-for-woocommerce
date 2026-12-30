<?php
/**
 * Writes what a render found into the inventory and raises change events.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Compares found items with the stored inventory.
 */
final class WPHub_SkimWatch_Recorder {

	const SIGS_OPTION = 'wphub_skimwatch_sigs';

	/**
	 * Whether the plugin versions were read again for this recording (once is enough).
	 *
	 * @var bool
	 */
	private static $versions_read = false;

	/**
	 * Records the items of one render.
	 *
	 * @param string $page  Page key.
	 * @param array  $items Items from the inventory parser.
	 * @param string $via      server | browser.
	 * @param string $path_key Key of the page address ('' for page kinds not tracked by address).
	 * @return array { new: int, changed: int, skipped: bool }
	 */
	public static function record( $page, array $items, $via = 'server', $path_key = '' ) {
		global $wpdb;
		$result = array(
			'new'     => 0,
			'changed' => 0,
			'skipped' => false,
		);
		if ( '' === $page || ! $items ) {
			return $result;
		}
		$now   = WPHub_SkimWatch_Store::now();
		$table = WPHub_SkimWatch_Install::table( 'scripts' );

		self::$versions_read = false;
		// The same set of scripts as a recent render: only refresh "last seen" now and then.
		$sig_parts = array( $page, $via, $path_key );
		foreach ( $items as $i => $item ) {
			$content = '';
			if ( self::is_file( $item ) ) {
				// The content of the file, not only its address: a skimmer is often written into a file that is already there.
				$content                   = WPHub_SkimWatch_Files::hash_url( $item['url'] );
				$items[ $i ]['exact_hash'] = $content;
			}
			$sig_parts[] = $item['identity_hash'] . ':' . $item['shape_hash'] . ':' . $item['version'] . ':' . $item['via'] . ':' . $content;
		}
		sort( $sig_parts );
		$sig  = sha1( implode( '|', $sig_parts ) );
		$sigs = get_option( self::SIGS_OPTION, array() );
		$sigs = is_array( $sigs ) ? $sigs : array();
		if ( isset( $sigs[ $sig ] ) && ( time() - (int) $sigs[ $sig ] ) < HOUR_IN_SECONDS ) {
			$result['skipped'] = true;
			return $result;
		}

		$rows      = WPHub_SkimWatch_Store::scripts_by_hash( wp_list_pluck( $items, 'identity_hash' ) );
		$baseline  = (bool) get_option( 'wphub_skimwatch_baseline_done' );
		$unchanged = array();
		$groups    = array(); // Grouped events: type|source => list.
		$deep      = false;

		foreach ( $items as $item ) {
			$hash = $item['identity_hash'];
			if ( ! isset( $rows[ $hash ] ) ) {
				if ( self::is_file( $item ) ) {
					self::read_versions(); // The next change of the file is compared with this version.
				}
				$id = self::insert_new( $item, $page, $path_key, $via, $now, $baseline, $groups );
				if ( $id ) {
					++$result['new'];
					$deep = $deep || ! empty( $item['needs_deep'] );
				}
				continue;
			}
			$row     = $rows[ $hash ];
			$changes = self::changes( $row, $item );
			if ( array( 'shape' ) === $changes && 'rejected' !== $row->status && WPHub_SkimWatch_Store::shape_was_approved( (int) $row->id, (string) $item['shape_hash'] ) ) {
				// Page data can differ from page to page (each payment page lists its own payment methods). A version that was
				// approved is not a change, and it does not take the place of another version that waits for a decision.
				if ( null === $row->removed_at ) {
					$unchanged[] = (int) $row->id;
					continue;
				}
			}
			if ( ! $changes && null === $row->removed_at ) {
				self::refresh_file( $row, $item );
				$unchanged[] = (int) $row->id;
				continue;
			}
			self::apply_change( $row, $item, $changes, $page, $path_key, $via, $now, $baseline, $groups );
			++$result['changed'];
		}

		if ( $unchanged ) {
			$seen_col = 'browser' === $via ? 'seen_browser' : 'seen_server';
			foreach ( array_chunk( $unchanged, 200 ) as $chunk ) {
				$in = implode( ',', array_map( 'intval', $chunk ) );
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->prepare(
						"UPDATE {$table} SET last_seen = %s, seen_count = seen_count + 1, {$seen_col} = 1, missed_checks = 0, pages = IF(FIND_IN_SET(%s, pages), pages, TRIM(BOTH ',' FROM CONCAT(pages, ',', %s))), paths = IF(%s = '' OR FIND_IN_SET(%s, paths) OR LENGTH(paths) > 170, paths, TRIM(BOTH ',' FROM CONCAT(paths, ',', %s))) WHERE id IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$now,
						$page,
						$page,
						$path_key,
						$path_key,
						$path_key
					)
				);
			}
		}

		self::flush_groups( $groups, $page );

		if ( $result['new'] || $result['changed'] ) {
			WPHub_SkimWatch_Store::rebuild_approved_raw_map();
			WPHub_SkimWatch_Inventory::reset_warmup();
			if ( ! $baseline ) {
				self::maybe_baseline_notice();
			}
		}
		if ( $deep ) {
			WPHub_SkimWatch_Attribution::schedule();
		}
		if ( ( $result['new'] || $result['changed'] ) && array_filter( $items, array( __CLASS__, 'is_file' ) ) ) {
			WPHub_SkimWatch_Files::schedule();
		}

		$sigs[ $sig ] = time();
		if ( count( $sigs ) > 50 ) {
			asort( $sigs );
			$sigs = array_slice( $sigs, -50, null, true );
		}
		update_option( self::SIGS_OPTION, $sigs, false );
		return $result;
	}

	/**
	 * Records script files whose content was read from disk (not from a page view).
	 *
	 * @param array $found List of array( script row, fingerprint ).
	 * @return int Files changed.
	 */
	public static function record_files( array $found ) {
		$now      = WPHub_SkimWatch_Store::now();
		$baseline = (bool) get_option( 'wphub_skimwatch_baseline_done' );
		$changed  = 0;

		self::$versions_read = false;
		foreach ( $found as list( $row, $hash ) ) {
			$item = array_merge(
				(array) $row,
				array(
					'exact_hash' => $hash,
					'hosts'      => (array) json_decode( (string) $row->hosts, true ),
					'type'       => '',
					'flags'      => array(),
					'snippet'    => '',
					'same_site'  => true,
					'segment'    => null,
				)
			);
			$changes = self::changes( $row, $item );
			if ( ! $changes ) {
				self::refresh_file( $row, $item );
				continue;
			}
			$groups = array();
			$pages  = array_values( array_filter( explode( ',', (string) $row->pages ) ) );
			$page   = $pages ? $pages[0] : 'checkout';
			self::apply_change( $row, $item, $changes, $page, '', 'disk', $now, $baseline, $groups );
			self::flush_groups( $groups, $page );
			++$changed;
		}
		if ( $changed ) {
			delete_option( self::SIGS_OPTION );
			WPHub_SkimWatch_Files::schedule();
		}
		return $changed;
	}

	/**
	 * Whether an item is a script file served from this site.
	 *
	 * @param array $item Item.
	 * @return bool
	 */
	private static function is_file( $item ) {
		return in_array( $item['kind'], array( 'external', 'module' ), true ) && '' !== (string) $item['url'] && ! empty( $item['same_site'] );
	}

	/**
	 * Keeps the stored fingerprint, address version and owner version of an unchanged file up to date: an update that
	 * leaves the file as it was is not a change, and the next change must be compared with today's owner version.
	 *
	 * @param object $row  Stored row.
	 * @param array  $item Item.
	 */
	private static function refresh_file( $row, array $item ) {
		if ( '' === (string) $item['exact_hash'] || ! self::is_file( $item ) ) {
			return;
		}
		$new = array(
			'exact_hash' => $item['exact_hash'],
			'version'    => substr( (string) $item['version'], 0, 50 ),
			'integrity'  => self::integrity( $item ),
		);
		$owner = WPHub_SkimWatch_Attribution::source_for_url( $item['url'] );
		if ( $owner && substr( $owner['version'], 0, 50 ) !== (string) $row->source_version ) {
			// An old version from a cached list, noted here, would make the next edit look like an update.
			self::read_versions();
			$owner = WPHub_SkimWatch_Attribution::source_for_url( $item['url'] );
		}
		if ( $owner && $owner['type'] === $row->source_type && $owner['slug'] === $row->source_slug ) {
			$new['source_version'] = substr( $owner['version'], 0, 50 );
		}
		foreach ( $new as $column => $value ) {
			if ( (string) $row->$column === (string) $value ) {
				unset( $new[ $column ] );
			}
		}
		WPHub_SkimWatch_Store::update_script( (int) $row->id, $new );
	}

	/**
	 * Has the plugin versions read from the files again, once per recording.
	 */
	private static function read_versions() {
		if ( ! self::$versions_read ) {
			WPHub_SkimWatch_Attribution::forget_versions();
			self::$versions_read = true;
		}
	}

	/**
	 * Whether the plugin, theme or WordPress the file belongs to has another version now: then a new content is an
	 * update. The "?ver=" of the address says nothing (many themes print the file's own change time there).
	 *
	 * @param object $row   Stored row.
	 * @param array  $fresh Attribution of the item now.
	 * @return bool
	 */
	private static function owner_updated( $row, array $fresh ) {
		return $fresh['type'] === $row->source_type && $fresh['slug'] === $row->source_slug
			&& '' !== (string) $fresh['version'] && '' !== (string) $row->source_version
			&& substr( $fresh['version'], 0, 50 ) !== (string) $row->source_version;
	}

	/**
	 * Inserts a script seen for the first time.
	 *
	 * @param array  $item     Item (by reference: gets needs_deep).
	 * @param string $page     Page key.
	 * @param string $path_key Address key.
	 * @param string $via      server | browser.
	 * @param string $now      Time.
	 * @param bool   $baseline Whether the first review was done.
	 * @param array  $groups   Grouped events (by reference).
	 * @return int Script id, 0 when another request inserted it first.
	 */
	private static function insert_new( array &$item, $page, $path_key, $via, $now, $baseline, array &$groups ) {
		$source             = WPHub_SkimWatch_Attribution::quick( $item );
		$item['needs_deep'] = $source['needs_deep'];
		$rule               = WPHub_SkimWatch_Approvals::auto_rule( $item, $source );
		$data               = array(
			'identity_hash'  => $item['identity_hash'],
			'identity'       => $item['identity'],
			'kind'           => $item['kind'],
			'via'            => $item['via'],
			'pages'          => $page,
			'paths'          => $path_key,
			'url'            => $item['url'],
			'host'           => substr( $item['host'], 0, 191 ),
			'version'        => substr( $item['version'], 0, 50 ),
			'handle'         => substr( $item['handle'], 0, 191 ),
			'element_id'     => substr( $item['element_id'], 0, 191 ),
			'region'         => $item['region'],
			'shape_hash'     => $item['shape_hash'],
			'exact_hash'     => $item['exact_hash'],
			'sample'         => $item['sample'],
			'hosts'          => wp_json_encode( array_values( $item['hosts'] ) ),
			'source_type'    => $source['type'],
			'source_slug'    => substr( $source['slug'], 0, 191 ),
			'source_label'   => substr( $source['label'], 0, 255 ),
			'source_version' => substr( $source['version'], 0, 50 ),
			'source_detail'  => wp_json_encode( $source['detail'] ),
			'confidence'     => $source['confidence'],
			'integrity'      => self::integrity( $item ),
			'status'         => '' !== $rule ? 'approved' : 'review',
			'decision_rule'  => $rule,
			'decided_at'     => '' !== $rule ? $now : null,
			'reason'         => '' !== $rule ? WPHub_SkimWatch_Approvals::rule_reason( $rule ) : null,
			'first_seen'     => $now,
			'last_seen'      => $now,
			'seen_count'     => 1,
			'seen_server'    => 'server' === $via ? 1 : 0,
			'seen_browser'   => 'browser' === $via ? 1 : 0,
			'attributed'     => $source['needs_deep'] ? 0 : 1,
		);
		$id = WPHub_SkimWatch_Store::insert_ignore( WPHub_SkimWatch_Install::table( 'scripts' ), $data );
		if ( ! $id ) {
			return 0; // Unique key: another request recorded it a moment ago.
		}
		WPHub_SkimWatch_Store::add_history(
			$id,
			'new',
			array(
				'shape_hash'     => $item['shape_hash'],
				'exact_hash'     => $item['exact_hash'],
				'sample'         => $item['sample'],
				'source_version' => $data['source_version'],
				'user_id'        => 0,
			)
		);
		if ( '' !== $rule ) {
			WPHub_SkimWatch_Store::add_history(
				$id,
				'approved',
				array(
					'shape_hash' => $item['shape_hash'],
					'reason'     => $data['reason'],
					'user_id'    => 0,
				)
			);
		}
		$severity = '' !== $rule ? 'info' : self::severity_new( $item, $source );
		if ( ! $baseline ) {
			$severity = 'info';
		}
		self::group( $groups, 'script_new', $severity, $source, $id, $item );
		return $id;
	}

	/**
	 * What changed between the stored row and the item.
	 *
	 * @param object $row  Stored row.
	 * @param array  $item Item.
	 * @return string[] shape | version | content | via
	 */
	private static function changes( $row, array $item ) {
		$out = array();
		if ( 'external' === $item['kind'] || ( 'module' === $item['kind'] && '' !== $item['url'] ) ) {
			// Both fingerprints known (a file of this site): the content decides, a new "?ver=" of the same file is no change.
			$known   = self::is_file( $item ) && '' !== (string) $row->exact_hash && '' !== (string) $item['exact_hash'];
			$content = $known && ! hash_equals( (string) $row->exact_hash, (string) $item['exact_hash'] );
			if ( (string) $row->version !== (string) $item['version'] && ( ! $known || $content ) ) {
				$out[] = 'version';
			}
			if ( $content ) {
				$out[] = 'content';
			}
		} elseif ( '' !== $item['shape_hash'] && ! hash_equals( (string) $row->shape_hash, (string) $item['shape_hash'] ) ) {
			$out[] = 'shape';
		}
		if ( 'wp' === $row->via && 'raw' === $item['via'] ) {
			$out[] = 'via';
		}
		return $out;
	}

	/**
	 * Applies a change (or a return after removal) to a stored script.
	 *
	 * @param object $row      Stored row.
	 * @param array  $item     Item.
	 * @param array  $changes  Change kinds.
	 * @param string $page     Page key.
	 * @param string $path_key Address key.
	 * @param string $via      server | browser.
	 * @param string $now      Time.
	 * @param bool   $baseline Whether the first review was done.
	 * @param array  $groups   Grouped events (by reference).
	 */
	private static function apply_change( $row, array $item, array $changes, $page, $path_key, $via, $now, $baseline, array &$groups ) {
		$pages = array_filter( explode( ',', (string) $row->pages ) );
		if ( ! in_array( $page, $pages, true ) ) {
			$pages[] = $page;
		}
		$paths = array_filter( explode( ',', (string) $row->paths ) );
		if ( '' !== $path_key && ! in_array( $path_key, $paths, true ) && count( $paths ) < 19 ) {
			$paths[] = $path_key;
		}
		$update = array(
			'last_seen'     => $now,
			'seen_count'    => (int) $row->seen_count + 1,
			'pages'         => implode( ',', $pages ),
			'paths'         => implode( ',', $paths ),
			'missed_checks' => 0,
			'removed_at'    => null,
		);
		if ( 'disk' === $via ) {
			$update = array(); // Read from disk, not seen on a page: when it was last on the page stays as it is.
		} else {
			$update[ 'browser' === $via ? 'seen_browser' : 'seen_server' ] = 1;
		}
		$source = array(
			'type'    => $row->source_type,
			'slug'    => $row->source_slug,
			'label'   => $row->source_label,
			'version' => $row->source_version,
		);

		if ( null !== $row->removed_at && ! $changes ) {
			WPHub_SkimWatch_Store::update_script( $row->id, $update );
			WPHub_SkimWatch_Store::add_history( $row->id, 'returned', array( 'user_id' => 0 ) );
			self::group( $groups, 'script_returned', $baseline ? 'warning' : 'info', $source, (int) $row->id, $item );
			return;
		}

		// A plugin update changes the script's source version too.
		if ( in_array( 'content', $changes, true ) ) {
			self::read_versions();
		}
		$fresh = WPHub_SkimWatch_Attribution::quick( $item );
		if ( $fresh['type'] === $row->source_type && $fresh['slug'] === $row->source_slug ) {
			$update['source_version'] = substr( $fresh['version'], 0, 50 );
			$source['version']        = $fresh['version'];
		}
		$update['shape_hash'] = $item['shape_hash'];
		if ( '' !== (string) $item['exact_hash'] || ! self::is_file( $item ) ) {
			$update['exact_hash'] = $item['exact_hash']; // A file that could not be read this time keeps its last fingerprint.
		}
		$update['sample']     = $item['sample'];
		$update['version']    = substr( $item['version'], 0, 50 );
		$update['via']        = $item['via'];
		$update['hosts']      = wp_json_encode( array_values( $item['hosts'] ) );
		$update['integrity']  = self::integrity( $item );

		$rule = WPHub_SkimWatch_Approvals::auto_rule( $item, $fresh );
		$was  = $row->status;
		// A file whose content changed while its plugin, theme or WordPress stayed at the same version was edited: no
		// rule approves that. (Files in a cache folder are written again by their plugin: a warning, not critical.)
		$edited   = in_array( 'content', $changes, true ) && ! self::owner_updated( $row, $fresh );
		$critical = in_array( 'via', $changes, true ) || ( in_array( 'shape', $changes, true ) && 'raw' === $item['via'] )
			|| ( $edited && false === strpos( (string) $item['url'], '/cache/' ) );
		if ( $edited ) {
			$item['edited'] = true;
		}
		if ( '' !== $rule && ! $edited && ! in_array( 'via', $changes, true ) ) {
			$update['status']        = 'approved';
			$update['decision_rule'] = $rule;
			$update['decided_at']    = $now;
			$update['decided_by']    = 0;
			$update['reason']        = WPHub_SkimWatch_Approvals::rule_reason( $rule );
			$severity                = 'info';
		} else {
			// A changed script needs a new decision; the old one stays in the history.
			$update['status']        = 'review';
			$update['decision_rule'] = '';
			$severity                = $critical ? 'critical' : 'warning';
			if ( 'approved' === $was && in_array( 'content', $changes, true ) && ! in_array( 'via', $changes, true ) ) {
				WPHub_SkimWatch_Files::was_approved( (int) $row->id );
			}
		}
		if ( ! $baseline ) {
			$severity = 'info';
		}
		WPHub_SkimWatch_Store::update_script( $row->id, $update );
		WPHub_SkimWatch_Store::add_history(
			$row->id,
			'changed',
			array(
				'shape_hash'     => $item['shape_hash'],
				'exact_hash'     => $item['exact_hash'],
				'sample'         => $item['sample'],
				'source_version' => isset( $update['source_version'] ) ? $update['source_version'] : $row->source_version,
				'reason'         => implode( ',', $changes ) . ( 'review' === $update['status'] && 'review' !== $was ? '; was ' . $was : '' ),
				'user_id'        => 0,
			)
		);
		$item['changes']  = $changes;
		$item['previous'] = array(
			'version' => $row->version,
			'via'     => $row->via,
			'status'  => $was,
		);
		self::group( $groups, 'script_changed', $severity, $source, (int) $row->id, $item );
	}

	/**
	 * How the integrity of a script is assured.
	 *
	 * @param array $item Item.
	 * @return string nonce | fingerprint | vendor | file | filehash | browser
	 */
	private static function integrity( array $item ) {
		if ( 'external' === $item['kind'] || ( 'module' === $item['kind'] && '' !== $item['url'] ) ) {
			return $item['same_site'] ? ( '' !== (string) $item['exact_hash'] ? 'filehash' : 'file' ) : 'vendor';
		}
		if ( 'field' === $item['kind'] ) {
			return 'browser';
		}
		return 'wp' === $item['via'] ? 'nonce' : 'fingerprint';
	}

	/**
	 * Severity of a new script after the first review.
	 *
	 * @param array $item   Item.
	 * @param array $source Source.
	 * @return string
	 */
	private static function severity_new( array $item, array $source ) {
		if ( 'raw' === $item['via'] || in_array( $item['kind'], array( 'handler', 'jsurl', 'frame', 'form', 'field' ), true ) ) {
			return 'critical';
		}
		if ( ( 'external' === $item['kind'] || 'module' === $item['kind'] ) && ! $item['same_site'] ) {
			return 'critical';
		}
		if ( 'unknown' === $source['type'] || 'setting' === $source['type'] ) {
			return 'critical';
		}
		return 'warning';
	}

	/**
	 * Adds an item to a grouped event.
	 *
	 * @param array  $groups   Groups (by reference).
	 * @param string $type     Event type.
	 * @param string $severity Severity.
	 * @param array  $source   Source.
	 * @param int    $id       Script id.
	 * @param array  $item     Item.
	 */
	private static function group( array &$groups, $type, $severity, array $source, $id, array $item ) {
		// Edited files, frames and card fields get their own sentence, so they are not mixed with other scripts.
		$about = ! empty( $item['edited'] ) ? 'edited' : ( 'script_new' === $type && in_array( $item['kind'], array( 'field', 'frame' ), true ) ? $item['kind'] : '' );
		$key   = $type . '|' . $source['type'] . ':' . $source['slug'] . '|' . $about;
		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array(
				'type'     => $type,
				'about'    => $about,
				'severity' => $severity,
				'source'   => $source,
				'scripts'  => array(),
			);
		}
		$order = array(
			'info'     => 0,
			'notice'   => 1,
			'warning'  => 2,
			'critical' => 3,
		);
		if ( $order[ $severity ] > $order[ $groups[ $key ]['severity'] ] ) {
			$groups[ $key ]['severity'] = $severity;
		}
		if ( count( $groups[ $key ]['scripts'] ) < 100 ) {
			$groups[ $key ]['scripts'][] = array(
				'id'       => $id,
				'kind'     => $item['kind'],
				'via'      => $item['via'],
				'label'    => WPHub_SkimWatch_Approvals::item_label( $item ),
				'version'  => $item['version'],
				'changes'  => isset( $item['changes'] ) ? $item['changes'] : array(),
				'edited'   => ! empty( $item['edited'] ),
				'previous' => isset( $item['previous'] ) ? $item['previous'] : array(),
			);
		}
	}

	/**
	 * Writes the grouped events.
	 *
	 * @param array  $groups Groups.
	 * @param string $page   Page key.
	 */
	private static function flush_groups( array $groups, $page ) {
		foreach ( $groups as $group ) {
			$n      = count( $group['scripts'] );
			// Short source name in a headline ("Unknown: printed outside …" is for the list, not a sentence).
			$label  = ( '' !== $group['source']['label'] && 'unknown' !== $group['source']['type'] ) ? $group['source']['label'] : __( 'an unknown source', 'skimwatch-for-woocommerce' );
			$where  = WPHub_SkimWatch_Pages::label( $page );
			$first  = $group['scripts'][0]['label'];
			switch ( $group['type'] . ( '' !== $group['about'] ? ':' . $group['about'] : '' ) ) {
				case 'script_changed:edited':
					/* translators: 1: number of files, 2: page name, 3: plugin or theme, 4: first file */
					$summary = 1 === $n ? sprintf( __( 'A script file on %2$s was edited without an update (%3$s): %4$s', 'skimwatch-for-woocommerce' ), $n, $where, $label, $first ) : sprintf( __( '%1$d script files on %2$s were edited without an update (%3$s)', 'skimwatch-for-woocommerce' ), $n, $where, $label );
					break;
				case 'script_new:field':
					/* translators: 1: number of fields, 2: page name, 3: not used, 4: first field */
					$summary = 1 === $n ? sprintf( __( 'New card field on %2$s: %4$s', 'skimwatch-for-woocommerce' ), $n, $where, $label, $first ) : sprintf( __( '%1$d new card fields on %2$s', 'skimwatch-for-woocommerce' ), $n, $where );
					break;
				case 'script_new:frame':
					/* translators: 1: number of frames, 2: page name, 3: site, 4: first frame */
					$summary = 1 === $n ? sprintf( __( 'New frame from another site on %2$s: %4$s', 'skimwatch-for-woocommerce' ), $n, $where, $label, $first ) : sprintf( __( '%1$d new frames on %2$s from %3$s', 'skimwatch-for-woocommerce' ), $n, $where, $label );
					break;
				case 'script_new':
					/* translators: 1: number of scripts, 2: page name, 3: source, 4: first script */
					$summary = 1 === $n ? sprintf( __( 'New script on %2$s from %3$s: %4$s', 'skimwatch-for-woocommerce' ), $n, $where, $label, $first ) : sprintf( __( '%1$d new scripts on %2$s from %3$s', 'skimwatch-for-woocommerce' ), $n, $where, $label );
					break;
				case 'script_returned':
					/* translators: 1: number of scripts, 2: page name, 3: source, 4: first script */
					$summary = 1 === $n ? sprintf( __( 'A removed script is back on %2$s (%3$s): %4$s', 'skimwatch-for-woocommerce' ), $n, $where, $label, $first ) : sprintf( __( '%1$d removed scripts are back on %2$s (%3$s)', 'skimwatch-for-woocommerce' ), $n, $where, $label );
					break;
				default:
					/* translators: 1: number of scripts, 2: page name, 3: source, 4: first script */
					$summary = 1 === $n ? sprintf( __( 'Script changed on %2$s (%3$s): %4$s', 'skimwatch-for-woocommerce' ), $n, $where, $label, $first ) : sprintf( __( '%1$d scripts changed on %2$s (%3$s)', 'skimwatch-for-woocommerce' ), $n, $where, $label );
			}
			WPHub_SkimWatch_Store::add_event(
				$group['type'],
				$group['severity'],
				$summary,
				array(
					'source'  => $group['source'],
					'scripts' => $group['scripts'],
				),
				$page,
				1 === $n ? 'script:' . $group['scripts'][0]['id'] : 'source:' . $group['source']['type'] . ':' . $group['source']['slug']
			);
		}
	}

	/**
	 * One notice asking for the first review (before it, new scripts are recorded without emails).
	 */
	private static function maybe_baseline_notice() {
		if ( get_option( 'wphub_skimwatch_baseline_asked' ) ) {
			return;
		}
		update_option( 'wphub_skimwatch_baseline_asked', time(), false );
		WPHub_SkimWatch_Store::add_event(
			'baseline_needed',
			'warning',
			__( 'SkimWatch has listed the scripts on your checkout. Review them once so it can tell you about every new or changed script from now on.', 'skimwatch-for-woocommerce' )
		);
	}
}
