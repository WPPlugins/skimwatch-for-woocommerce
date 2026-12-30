<?php
/**
 * Who put a script on the page: plugin, theme, WordPress, or a saved setting.
 *
 * Quick attribution runs while recording (file location, WordPress handle, the hook functions that were
 * running). The database search for the setting that holds a script runs later in the background.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Attribution.
 */
final class WPHub_SkimWatch_Attribution {

	/**
	 * Plugin folder => array( name, version ). Request cache.
	 *
	 * @var array|null
	 */
	private static $plugins = null;

	/**
	 * Whether an inline module is WordPress's emoji script, exactly as its file on this site has it.
	 *
	 * @param array $item Inventory item.
	 * @return bool
	 */
	private static function is_emoji_script( array $item ) {
		foreach ( array( '/js/wp-emoji-loader.min.js', '/js/wp-emoji-loader.js' ) as $path ) {
			$file = ABSPATH . WPINC . $path;
			$code = is_readable( $file ) ? file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local WordPress file.
			if ( $code && hash_equals( WPHub_SkimWatch_Fingerprint::shape( rtrim( $code ) . "\n//# sourceURL=" . esc_url_raw( includes_url( $path ) ) )['hash'], (string) $item['shape_hash'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Quick attribution of an item.
	 *
	 * @param array $item Inventory item.
	 * @return array { type, slug, label, version, confidence, detail, needs_deep }
	 */
	public static function quick( array $item ) {
		$detail = array();
		if ( ! empty( $item['snippet'] ) ) {
			$detail['snippet'] = $item['snippet'];
		}
		if ( ! empty( $item['segment'] ) && 'raw' === $item['via'] ) {
			$detail['printed_at'] = $item['segment'];
		}
		if ( ! empty( $item['flags'] ) ) {
			$detail['flags'] = array_values( $item['flags'] );
		}
		if ( ! empty( $item['type'] ) ) {
			$detail['type'] = $item['type'];
		}
		if ( ! empty( $item['outside'] ) && empty( $item['segment'] ) ) {
			$detail['outside'] = $item['outside'];
		}

		// 0. A card field a shopper's browser found: nobody can say who added it.
		if ( 'field' === $item['kind'] ) {
			return self::result(
				array(
					'type'    => 'unknown',
					'slug'    => 'field',
					'label'   => __( 'Unknown: a card field in the shopper\'s browser', 'skimwatch-for-woocommerce' ),
					'version' => '',
				),
				'unknown',
				$detail,
				false
			);
		}

		// 1. A file on this site: its folder says who owns it.
		if ( '' !== $item['url'] && ! empty( $item['same_site'] ) ) {
			$source = self::source_for_url( $item['url'] );
			if ( $source ) {
				return self::result( $source, 'high', $detail, false );
			}
		}

		// 2. Printed through WordPress for a registered script handle.
		if ( '' !== $item['handle'] ) {
			$source = self::source_for_handle( $item['handle'] );
			if ( $source ) {
				$detail['handle'] = $item['handle'];
				$confidence       = ( '' !== $item['url'] && ! empty( $item['same_site'] ) ) ? 'high' : 'medium';
				return self::result( $source, $confidence, $detail, 'raw' === $item['via'] );
			}
			// 2b. The function that put the handle in WordPress's queue (traced on recorded renders).
			if ( ! empty( $item['enqueued_by']['callback']['source_type'] ) && 'core' !== $item['enqueued_by']['callback']['source_type'] ) {
				$cb                    = $item['enqueued_by']['callback'];
				$detail['handle']      = $item['handle'];
				$detail['enqueued_by'] = $item['enqueued_by'];
				return self::result(
					array(
						'type'    => $cb['source_type'],
						'slug'    => $cb['source_slug'],
						'label'   => $cb['source_label'],
						'version' => isset( $cb['source_version'] ) ? $cb['source_version'] : '',
					),
					'medium',
					$detail,
					false
				);
			}
		}

		// 3. The function that was running when it was printed (traced with markers on recorded renders).
		// WordPress's own printers print every enqueued script, so a core function says nothing about the owner.
		if ( ! empty( $item['segment']['callback']['source_type'] ) ) {
			$cb = $item['segment']['callback'];
			if ( 'core' !== $cb['source_type'] ) {
				$detail['printed_at'] = $item['segment'];
				return self::result(
					array(
						'type'    => $cb['source_type'],
						'slug'    => $cb['source_slug'],
						'label'   => $cb['source_label'],
						'version' => isset( $cb['source_version'] ) ? $cb['source_version'] : '',
					),
					'raw' === $item['via'] ? 'medium' : 'high',
					$detail,
					'raw' === $item['via']
				);
			}
			// Two scripts of WordPress itself have no handle: the page preload rules (not code) and, for people who see the admin
			// bar, the check of the Customizer. Each has a function that prints nothing else.
			$name = isset( $cb['name'] ) ? $cb['name'] : '';
			if ( 'raw' !== $item['via'] && ( ( 'speculationrules' === $item['type'] && 'wp_print_speculation_rules' === $name ) || 'wp_customize_support_script' === $name ) ) {
				$detail['printed_at'] = $item['segment'];
				return self::result( self::core_source(), 'high', $detail, false );
			}
		}

		// 3a. The emoji script: WordPress prints the content of its own file, without a handle or a function of its own.
		if ( 'module' === $item['kind'] && 'raw' !== $item['via'] && '' === $item['url'] && self::is_emoji_script( $item ) ) {
			$detail['printed_at'] = array( 'file' => WPINC . '/js/wp-emoji-loader.js' );
			return self::result( self::core_source(), 'high', $detail, false );
		}

		// 3b. Printed after the head or footer hook, outside every hook, while another plugin's output filter edited the
		// page: probably that filter (filters add their code just before </head> or </body>). A script in the page body
		// is the theme's layout (a template, a widget or a block) and is left to the database search.
		$filter_place = isset( $item['outside'] ) && in_array( $item['outside'], array( 'head_after', 'footer_after' ), true );
		if ( 'raw' === $item['via'] && empty( $item['segment'] ) && $filter_place && ! empty( $item['buffers'] ) && ( '' === $item['url'] || ! empty( $item['same_site'] ) ) ) {
			$owners = array();
			foreach ( (array) $item['buffers'] as $buffer ) {
				$owners[ $buffer['source_type'] . ':' . $buffer['source_slug'] ] = $buffer;
			}
			$detail['buffers'] = array_values( $item['buffers'] );
			$cb                = reset( $owners );
			if ( 1 === count( $owners ) && 'unknown' !== $cb['source_type'] ) {
				return self::result(
					array(
						'type'    => $cb['source_type'],
						'slug'    => $cb['source_slug'],
						'label'   => $cb['source_label'],
						'version' => isset( $cb['source_version'] ) ? $cb['source_version'] : '',
					),
					'low',
					$detail,
					true
				);
			}
		}

		// 4. A script from another site.
		if ( '' !== $item['url'] && empty( $item['same_site'] ) && '' !== $item['host'] ) {
			return self::result(
				array(
					'type'    => 'external',
					'slug'    => $item['host'],
					'label'   => $item['host'],
					'version' => '',
				),
				'low',
				$detail,
				true
			);
		}

		return self::result(
			array(
				'type'    => 'unknown',
				'slug'    => '',
				'label'   => 'raw' !== $item['via'] ? __( 'Unknown: printed through WordPress without a script handle', 'skimwatch-for-woocommerce' ) : ( isset( $item['outside'] ) && 'body' === $item['outside'] && empty( $item['segment'] ) ? __( 'Unknown: printed in the page layout (a theme template, widget or block)', 'skimwatch-for-woocommerce' ) : __( 'Unknown: printed outside WordPress\'s script functions', 'skimwatch-for-woocommerce' ) ),
				'version' => '',
			),
			'unknown',
			$detail,
			! empty( $item['snippet'] )
		);
	}

	/**
	 * Result array.
	 *
	 * @param array  $source     type, slug, label, version.
	 * @param string $confidence high | medium | low | unknown.
	 * @param array  $detail     Details.
	 * @param bool   $needs_deep Whether a database search should run.
	 * @return array
	 */
	private static function result( array $source, $confidence, array $detail, $needs_deep ) {
		return array(
			'type'       => (string) $source['type'],
			'slug'       => (string) $source['slug'],
			'label'      => (string) $source['label'],
			'version'    => (string) $source['version'],
			'confidence' => $confidence,
			'detail'     => $detail,
			'needs_deep' => $needs_deep && ! empty( $detail['snippet'] ),
		);
	}

	/**
	 * Owner of a file on this site, from its address.
	 *
	 * @param string $url Address.
	 * @return array|null
	 */
	public static function source_for_url( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return null;
		}
		$bases = array(
			'plugin'    => wp_parse_url( plugins_url(), PHP_URL_PATH ),
			'mu-plugin' => wp_parse_url( WPMU_PLUGIN_URL, PHP_URL_PATH ),
			'theme'     => wp_parse_url( get_theme_root_uri(), PHP_URL_PATH ),
			'core'      => wp_parse_url( includes_url(), PHP_URL_PATH ),
			'core-adm'  => wp_parse_url( admin_url(), PHP_URL_PATH ),
			'uploads'   => wp_parse_url( content_url( 'uploads' ), PHP_URL_PATH ),
			'content'   => wp_parse_url( content_url(), PHP_URL_PATH ),
		);
		foreach ( $bases as $type => $base ) {
			if ( ! is_string( $base ) || '' === $base ) {
				continue;
			}
			$base = trailingslashit( $base );
			if ( 0 !== strpos( $path, $base ) ) {
				continue;
			}
			$rest   = substr( $path, strlen( $base ) );
			$folder = strtok( $rest, '/' );
			switch ( $type ) {
				case 'plugin':
					return self::plugin_source( (string) $folder );
				case 'mu-plugin':
					return array(
						'type'    => 'mu-plugin',
						'slug'    => (string) $folder,
						/* translators: %s: file or folder name */
						'label'   => sprintf( __( 'Must-use plugin %s', 'skimwatch-for-woocommerce' ), $folder ),
						'version' => '',
					);
				case 'theme':
					return self::theme_source( (string) $folder );
				case 'core':
				case 'core-adm':
					return self::core_source();
				case 'uploads':
					return array(
						'type'    => 'uploads',
						'slug'    => 'uploads',
						'label'   => __( 'Uploads folder (a file uploaded to the site)', 'skimwatch-for-woocommerce' ),
						'version' => '',
					);
				default:
					return array(
						'type'    => 'content',
						'slug'    => (string) $folder,
						/* translators: %s: folder name */
						'label'   => sprintf( __( 'wp-content/%s', 'skimwatch-for-woocommerce' ), $folder ),
						'version' => '',
					);
			}
		}
		return null;
	}

	/**
	 * Owner of a file path on disk.
	 *
	 * @param string $file Absolute path.
	 * @return array|null
	 */
	public static function source_for_file( $file ) {
		$file = wp_normalize_path( (string) $file );
		if ( '' === $file ) {
			return null;
		}
		$plugin_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		$mu_dir     = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
		$theme_dir  = trailingslashit( wp_normalize_path( get_theme_root() ) );
		$core_dirs  = array( trailingslashit( wp_normalize_path( ABSPATH . WPINC ) ), trailingslashit( wp_normalize_path( ABSPATH . 'wp-admin' ) ) );
		if ( 0 === strpos( $file, $plugin_dir ) ) {
			$rest   = substr( $file, strlen( $plugin_dir ) );
			$folder = false !== strpos( $rest, '/' ) ? strtok( $rest, '/' ) : preg_replace( '/\.php$/', '', $rest );
			return self::plugin_source( (string) $folder );
		}
		if ( 0 === strpos( $file, $mu_dir ) ) {
			$rest = substr( $file, strlen( $mu_dir ) );
			return array(
				'type'    => 'mu-plugin',
				'slug'    => (string) strtok( $rest, '/' ),
				/* translators: %s: file or folder name */
				'label'   => sprintf( __( 'Must-use plugin %s', 'skimwatch-for-woocommerce' ), strtok( $rest, '/' ) ),
				'version' => '',
			);
		}
		if ( 0 === strpos( $file, $theme_dir ) ) {
			return self::theme_source( (string) strtok( substr( $file, strlen( $theme_dir ) ), '/' ) );
		}
		foreach ( $core_dirs as $dir ) {
			if ( 0 === strpos( $file, $dir ) ) {
				return self::core_source();
			}
		}
		if ( 0 === strpos( $file, trailingslashit( wp_normalize_path( ABSPATH ) ) ) && preg_match( '#/wp-[a-z\-]+\.php$#', $file ) ) {
			return self::core_source();
		}
		return null;
	}

	/**
	 * Source of a plugin folder.
	 *
	 * @param string $folder Plugin folder (or single-file plugin name without .php).
	 * @return array
	 */
	public static function plugin_source( $folder ) {
		if ( null === self::$plugins ) {
			self::$plugins = array();
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $file => $data ) {
				$key = false !== strpos( $file, '/' ) ? strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
				self::$plugins[ $key ] = array( $data['Name'], $data['Version'] );
			}
		}
		$info = isset( self::$plugins[ $folder ] ) ? self::$plugins[ $folder ] : array( $folder, '' );
		return array(
			'type'    => 'plugin',
			'slug'    => $folder,
			'label'   => wp_strip_all_tags( $info[0] ),
			'version' => (string) $info[1],
		);
	}

	/**
	 * Reads the plugin versions again. The cached list can be older than the files (an update in this request; files
	 * copied to the server while an object cache keeps the list), and an update would then look like an edited file.
	 */
	public static function forget_versions() {
		self::$plugins = null;
		wp_cache_delete( 'plugins', 'plugins' );
	}

	/**
	 * Source of a theme folder.
	 *
	 * @param string $folder Theme folder.
	 * @return array
	 */
	private static function theme_source( $folder ) {
		$theme = wp_get_theme( $folder );
		return array(
			'type'    => 'theme',
			'slug'    => $folder,
			/* translators: %s: theme name */
			'label'   => sprintf( __( 'Theme: %s', 'skimwatch-for-woocommerce' ), $theme->exists() ? $theme->get( 'Name' ) : $folder ),
			'version' => $theme->exists() ? (string) $theme->get( 'Version' ) : '',
		);
	}

	/**
	 * WordPress itself.
	 *
	 * @return array
	 */
	private static function core_source() {
		return array(
			'type'    => 'core',
			'slug'    => 'wordpress',
			'label'   => 'WordPress',
			'version' => (string) get_bloginfo( 'version' ),
		);
	}

	/**
	 * Owner of a registered script handle: the file it loads, or (for an outside address) the plugin whose
	 * scripts depend on it.
	 *
	 * @param string $handle Handle.
	 * @return array|null
	 */
	public static function source_for_handle( $handle ) {
		$scripts = wp_scripts();
		if ( ! isset( $scripts->registered[ $handle ] ) ) {
			return null;
		}
		$src = (string) $scripts->registered[ $handle ]->src;
		if ( '' !== $src ) {
			$parts = WPHub_SkimWatch_Fingerprint::parse_src( $src );
			if ( $parts['same_site'] ) {
				return self::source_for_url( $parts['url'] );
			}
		}
		// An outside script (or an alias without a file): find a script of this site that needs it.
		foreach ( $scripts->registered as $other ) {
			if ( empty( $other->deps ) || ! in_array( $handle, (array) $other->deps, true ) || '' === (string) $other->src ) {
				continue;
			}
			$parts = WPHub_SkimWatch_Fingerprint::parse_src( (string) $other->src );
			if ( $parts['same_site'] ) {
				$source = self::source_for_url( $parts['url'] );
				if ( $source ) {
					return $source;
				}
			}
		}
		return null;
	}

	/**
	 * Name and owner of a hook callback.
	 *
	 * @param mixed $callback Callback.
	 * @return array { name, file, source_type, source_slug, source_label, source_version }
	 */
	public static function describe_callback( $callback ) {
		$name = '';
		$file = '';
		try {
			if ( $callback instanceof \Closure ) {
				$ref  = new \ReflectionFunction( $callback );
				$file = (string) $ref->getFileName();
				$name = 'closure:' . basename( $file ) . ':' . $ref->getStartLine();
			} elseif ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				list( $class, $method ) = explode( '::', $callback, 2 );
				$ref                    = new \ReflectionMethod( $class, $method );
				$file                   = (string) $ref->getFileName();
				$name                   = $callback;
			} elseif ( is_string( $callback ) ) {
				$ref  = new \ReflectionFunction( $callback );
				$file = (string) $ref->getFileName();
				$name = $callback;
			} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
				$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
				$ref   = new \ReflectionMethod( $class, (string) $callback[1] );
				$file  = (string) $ref->getFileName();
				$name  = $class . '::' . $callback[1];
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref  = new \ReflectionMethod( $callback, '__invoke' );
				$file = (string) $ref->getFileName();
				$name = get_class( $callback ) . '::__invoke';
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$out = array(
			'name' => substr( $name, 0, 160 ),
			'file' => '' !== $file ? substr( str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $file ) ), 0, 200 ) : '',
		);
		$source = '' !== $file ? self::source_for_file( $file ) : null;
		if ( $source ) {
			$out['source_type']    = $source['type'];
			$out['source_slug']    = $source['slug'];
			$out['source_label']   = $source['label'];
			$out['source_version'] = $source['version'];
		}
		return $out;
	}

	/**
	 * Queues the background search (once).
	 */
	public static function schedule() {
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_get_scheduled_actions' ) ) {
			if ( ! WPHub_SkimWatch_Checks::is_waiting( WPHub_SkimWatch_Inventory::HOOK_ATTRIBUTE ) ) {
				as_enqueue_async_action( WPHub_SkimWatch_Inventory::HOOK_ATTRIBUTE, array(), 'wphub-skimwatch' );
			}
			return;
		}
		if ( ! wp_next_scheduled( WPHub_SkimWatch_Inventory::HOOK_ATTRIBUTE ) ) {
			wp_schedule_single_event( time() + 30, WPHub_SkimWatch_Inventory::HOOK_ATTRIBUTE );
		}
	}

	/**
	 * Background job: searches the database for the settings that hold new scripts.
	 *
	 * @return int Scripts processed.
	 */
	public static function run_queue() {
		global $wpdb;
		$table = WPHub_SkimWatch_Install::table( 'scripts' );
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} WHERE attributed = 0 ORDER BY id ASC LIMIT 20" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$done  = 0;
		$stop  = microtime( true ) + 25;
		foreach ( (array) $rows as $row ) {
			self::deep( $row );
			++$done;
			if ( microtime( true ) > $stop ) {
				break;
			}
		}
		if ( count( (array) $rows ) >= 20 || $done < count( (array) $rows ) ) {
			self::schedule();
		}
		return $done;
	}

	/**
	 * Searches the database for the setting that holds one script and stores the answer.
	 *
	 * @param object $row Script row.
	 */
	public static function deep( $row ) {
		$detail  = json_decode( (string) $row->source_detail, true );
		$detail  = is_array( $detail ) ? $detail : array();
		$snippet = isset( $detail['snippet'] ) ? (string) $detail['snippet'] : '';
		$update  = array( 'attributed' => 1 );
		if ( '' !== $snippet ) {
			$extra = '';
			if ( 'external' === $row->kind || 'module' === $row->kind ) {
				$base  = basename( (string) wp_parse_url( (string) $row->url, PHP_URL_PATH ) );
				$extra = ( '' !== $base && strlen( $base ) > 3 ) ? $base : '';
			}
			$hits = self::search( $snippet, $extra );
			if ( $hits ) {
				$best                 = $hits[0];
				$detail['stored_in']  = array_slice( $hits, 0, 5 );
				if ( in_array( $row->source_type, array( 'plugin', 'theme', 'mu-plugin' ), true ) ) {
					$detail['printed_by'] = array(
						'type'  => $row->source_type,
						'slug'  => $row->source_slug,
						'label' => $row->source_label,
					);
				}
				$update['source_type']  = 'setting';
				$update['source_slug']  = substr( $best['ref'], 0, 191 );
				$update['source_label'] = substr( $best['label'], 0, 255 );
				$update['confidence']   = 'high';
			}
		}
		$update['source_detail'] = wp_json_encode( $detail );
		WPHub_SkimWatch_Store::update_script( (int) $row->id, $update );
		if ( isset( $update['source_type'] ) ) {
			WPHub_SkimWatch_Store::add_history(
				(int) $row->id,
				'attributed',
				array(
					'reason'  => $update['source_label'],
					'user_id' => 0,
				)
			);
		}
	}

	/**
	 * Where a piece of text is stored: options, posts, post meta and known code tables.
	 *
	 * @param string $needle Text to find.
	 * @param string $also   A second piece of text the stored value must contain too ('' = none).
	 * @return array Hits, best first: { ref, label, where, rank }.
	 */
	public static function search( $needle, $also = '' ) {
		global $wpdb;
		$known = self::known();
		$like  = '%' . $wpdb->esc_like( $needle ) . '%';
		$hits  = array();

		$options = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_value LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 25", $like, $wpdb->esc_like( '_transient' ) . '%', $wpdb->esc_like( '_site_transient' ) . '%', $wpdb->esc_like( 'wphub_skimwatch' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $options as $opt ) {
			if ( '' !== $also && ! self::contains( $opt->option_value, $also ) ) {
				continue;
			}
			$owner = self::option_owner( $opt->option_name, $known );
			$hits[] = array(
				'ref'   => 'option:' . $opt->option_name,
				/* translators: 1: option name, 2: who owns it */
				'label' => $owner[0] ? sprintf( __( 'Setting “%1$s” (%2$s)', 'skimwatch-for-woocommerce' ), $opt->option_name, $owner[0] ) : sprintf( __( 'Setting “%s”', 'skimwatch-for-woocommerce' ), $opt->option_name ),
				'where' => 'option',
				'rank'  => $owner[1],
			);
		}

		$skip_types = array( 'revision', 'nav_menu_item', 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription', 'customize_changeset', 'oembed_cache', 'user_request' );
		$skip_in    = implode( ',', array_fill( 0, count( $skip_types ), '%s' ) );
		$posts      = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type, post_title, post_content FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status NOT IN ('trash','auto-draft') AND post_type NOT IN ({$skip_in}) LIMIT 25", array_merge( array( $like ), $skip_types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $posts as $post ) {
			if ( '' !== $also && ! self::contains( $post->post_content, $also ) ) {
				continue;
			}
			$type_label = isset( $known['post_types'][ $post->post_type ] ) ? $known['post_types'][ $post->post_type ] : $post->post_type;
			$hits[]     = array(
				'ref'   => 'post:' . (int) $post->ID,
				/* translators: 1: content type, 2: title, 3: id */
				'label' => sprintf( __( '%1$s “%2$s” (#%3$d)', 'skimwatch-for-woocommerce' ), $type_label, wp_strip_all_tags( $post->post_title ), (int) $post->ID ),
				'where' => 'post',
				'rank'  => isset( $known['post_types'][ $post->post_type ] ) ? 2 : 4,
			);
		}

		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id, pm.meta_key, pm.meta_value, p.post_type, p.post_title FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_value LIKE %s AND p.post_type NOT IN ({$skip_in}) LIMIT 25", array_merge( array( $like ), $skip_types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $meta as $m ) {
			if ( '' !== $also && ! self::contains( $m->meta_value, $also ) ) {
				continue;
			}
			$hits[] = array(
				'ref'   => 'meta:' . (int) $m->post_id . ':' . $m->meta_key,
				/* translators: 1: meta key, 2: post title, 3: post id */
				'label' => sprintf( __( 'Field “%1$s” of “%2$s” (#%3$d)', 'skimwatch-for-woocommerce' ), $m->meta_key, wp_strip_all_tags( $m->post_title ), (int) $m->post_id ),
				'where' => 'postmeta',
				'rank'  => 3,
			);
		}

		foreach ( $known['tables'] as $table => $spec ) {
			$full = $wpdb->prefix . $table;
			if ( $full !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $full ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				continue;
			}
			$col  = preg_replace( '/[^a-z0-9_]/', '', $spec[0] );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$full} WHERE {$col} LIKE %s LIMIT 5", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
			foreach ( (array) $rows as $r ) {
				$r      = (array) $r;
				$id     = isset( $r['id'] ) ? (int) $r['id'] : ( isset( $r['script_id'] ) ? (int) $r['script_id'] : 0 );
				$hits[] = array(
					'ref'   => 'table:' . $table . ':' . $id,
					/* translators: 1: plugin name, 2: row id */
					'label' => sprintf( __( '%1$s snippet #%2$d', 'skimwatch-for-woocommerce' ), $spec[1], $id ),
					'where' => 'table',
					'rank'  => 1,
				);
			}
		}

		usort(
			$hits,
			static function ( $a, $b ) {
				return $a['rank'] <=> $b['rank'];
			}
		);
		return $hits;
	}

	/**
	 * Whether a stored value contains a text, allowing for JSON-escaped slashes.
	 *
	 * @param string $value  Stored value.
	 * @param string $needle Text.
	 * @return bool
	 */
	private static function contains( $value, $needle ) {
		$value = (string) $value;
		return false !== stripos( $value, $needle ) || false !== stripos( str_replace( '\\/', '/', $value ), $needle );
	}

	/**
	 * Who owns an option: from the known list, else a plugin whose folder name matches the option prefix.
	 *
	 * @param string $name  Option name.
	 * @param array  $known Known places.
	 * @return array array( label, rank )
	 */
	private static function option_owner( $name, array $known ) {
		foreach ( $known['options'] as $pattern => $label ) {
			$regex = '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/i';
			if ( preg_match( $regex, $name ) ) {
				return array( $label, 0 );
			}
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$norm = strtolower( str_replace( '-', '_', $name ) );
		foreach ( get_plugins() as $file => $data ) {
			$folder = strtolower( str_replace( '-', '_', (string) strtok( $file, '/' ) ) );
			$folder = preg_replace( '/\.php$/', '', $folder );
			if ( strlen( $folder ) >= 4 && 0 === strpos( $norm, $folder ) ) {
				/* translators: %s: plugin name */
				return array( sprintf( __( 'probably %s', 'skimwatch-for-woocommerce' ), wp_strip_all_tags( $data['Name'] ) ), 1 );
			}
		}
		return array( '', 3 );
	}

	/**
	 * Known storage places (data file + filter).
	 *
	 * @return array
	 */
	public static function known() {
		static $known = null;
		if ( null === $known ) {
			$known = include WPHUB_SKIMWATCH_DIR . '/data/stored-settings.php';
			/**
			 * Filters the known places where code is stored (options, post types, tables).
			 *
			 * @param array $known Known places.
			 */
			$known = (array) apply_filters( 'wphub_skimwatch_stored_settings', $known );
			$known = array_merge(
				array(
					'options'    => array(),
					'post_types' => array(),
					'tables'     => array(),
				),
				$known
			);
		}
		return $known;
	}

	/**
	 * Forgets cached plugin data (tests).
	 */
	public static function reset() {
		self::$plugins = null;
	}
}
