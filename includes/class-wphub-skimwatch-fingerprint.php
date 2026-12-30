<?php
/**
 * Fingerprints of script content and URLs.
 *
 * Two fingerprints are kept for every inline script:
 *  - the exact hash (SHA-384 of the bytes), for evidence;
 *  - the shape hash: the code with everything that changes from visit to visit masked (text in quotes,
 *    numbers, random tokens, JSON data), plus the set of addresses the code mentions. Two page loads with
 *    different carts, customers and security tokens give the same shape; one added line of code does not.
 *
 * @package SkimWatch
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions, no WordPress state (except home_url() for "same site").
 */
final class WPHub_SkimWatch_Fingerprint {

	/** Largest script that is fingerprinted in full (bytes). Larger ones are hashed whole and not normalised. */
	const MAX_SHAPE_BYTES = 1048576;

	/**
	 * Per-request cache: md5 => shape result.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Exact fingerprint in the Subresource Integrity format.
	 *
	 * @param string $content Bytes.
	 * @return string
	 */
	public static function exact( $content ) {
		return 'sha384-' . base64_encode( hash( 'sha384', (string) $content, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SRI format.
	}

	/**
	 * Shape of a piece of JavaScript.
	 *
	 * @param string $code Script content.
	 * @return array { hash: string, hosts: string[], urls: string[], flags: string[], normalized: string }
	 */
	public static function shape( $code ) {
		$code = (string) $code;
		$key  = md5( $code );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		if ( count( self::$cache ) > 500 ) {
			self::$cache = array();
		}

		$state = array(
			'hosts' => array(),
			'urls'  => array(),
			'flags' => array(),
		);
		if ( strlen( $code ) > self::MAX_SHAPE_BYTES ) {
			$normalized = 'BIG:' . hash( 'sha256', $code );
		} else {
			$normalized = self::normalize( $code, $state );
		}
		$hosts = array_keys( $state['hosts'] );
		$urls  = array_keys( $state['urls'] );
		$flags = array_keys( $state['flags'] );
		sort( $hosts );
		sort( $urls );
		sort( $flags );

		$result              = array(
			'hash'       => hash( 'sha256', $normalized . "\n" . implode( ' ', $urls ) . "\n" . implode( ' ', $flags ) ),
			'hosts'      => $hosts,
			'urls'       => $urls,
			'flags'      => $flags,
			'normalized' => $normalized,
		);
		self::$cache[ $key ] = $result;
		return $result;
	}

	/**
	 * Normalised code: a tiny JavaScript tokenizer (strings, comments, regular expressions, numbers, words).
	 *
	 * @param string $code  Code.
	 * @param array  $state Collected hosts / urls / flags (by reference).
	 * @return string
	 */
	private static function normalize( $code, array &$state ) {
		$len      = strlen( $code );
		$out      = '';
		$i        = 0;
		$prev     = '';      // Previous significant character class, to tell a regular expression from a division.
		$attempts = 0;       // JSON parse attempts (bounded).
		$keywords = array( 'return', 'typeof', 'case', 'do', 'else', 'in', 'of', 'new', 'delete', 'void', 'throw', 'instanceof', 'yield', 'await' );

		while ( $i < $len ) {
			$c = $code[ $i ];

			// Whitespace collapses to one space.
			if ( ' ' === $c || "\n" === $c || "\t" === $c || "\r" === $c || "\f" === $c || "\v" === $c ) {
				$i += strspn( $code, " \n\t\r\f\v", $i );
				if ( '' !== $out && ' ' !== substr( $out, -1 ) ) {
					$out .= ' ';
				}
				continue;
			}

			// Comments and regular expressions.
			if ( '/' === $c && $i + 1 < $len ) {
				$n = $code[ $i + 1 ];
				if ( '/' === $n ) {
					$end = strpos( $code, "\n", $i );
					$i   = false === $end ? $len : $end;
					continue;
				}
				if ( '*' === $n ) {
					$end = strpos( $code, '*/', $i + 2 );
					$i   = false === $end ? $len : $end + 2;
					continue;
				}
				if ( self::regex_allowed( $prev ) ) {
					$end  = self::regex_end( $code, $i, $len );
					$out .= substr( $code, $i, $end - $i );
					$i    = $end;
					$prev = 'a';
					continue;
				}
			}

			// HTML comment openers/closers that browsers allow inside classic scripts.
			if ( '<' === $c && '<!--' === substr( $code, $i, 4 ) ) {
				$i += 4;
				continue;
			}

			// Strings and template literals.
			if ( '"' === $c || "'" === $c || '`' === $c ) {
				$end  = self::string_end( $code, $i, $len );
				$raw  = substr( $code, $i + 1, max( 0, $end - $i - 2 ) );
				$out .= self::string_token( $raw, $state );
				$i    = $end;
				$prev = '"';
				continue;
			}

			// JSON data written straight into the code (wp_localize_script and similar).
			if ( ( '{' === $c || '[' === $c ) && $attempts < 300 ) {
				$j = $i + 1 + strspn( $code, " \n\t\r", $i + 1 );
				if ( $j < $len && ( '"' === $code[ $j ] || ( '{' === $c && '}' === $code[ $j ] ) || ( '[' === $c && ( '{' === $code[ $j ] || ']' === $code[ $j ] ) ) ) ) {
					++$attempts;
					$close = self::bracket_end( $code, $i, $len );
					if ( $close > $i ) {
						$candidate = substr( $code, $i, $close - $i );
						$decoded   = json_decode( $candidate, true );
						if ( null !== $decoded && is_array( $decoded ) ) {
							self::collect_json_urls( $decoded, '', $state, 0 );
							$out .= 'J';
							$i    = $close;
							$prev = 'a';
							continue;
						}
					}
				}
			}

			// Numbers.
			if ( ctype_digit( $c ) || ( '.' === $c && $i + 1 < $len && ctype_digit( $code[ $i + 1 ] ) ) ) {
				$i   += strspn( $code, '0123456789abcdefABCDEFxXoOn._', $i );
				$out .= '0';
				$prev = 'a';
				continue;
			}

			// Words (identifiers, keywords).
			if ( ctype_alpha( $c ) || '_' === $c || '$' === $c || ord( $c ) > 127 ) {
				$wl   = strspn( $code, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$', $i );
				$wl   = max( 1, $wl );
				$word = substr( $code, $i, $wl );
				$i   += $wl;
				$out .= self::mask_word( $word );
				$prev = in_array( $word, $keywords, true ) ? '(' : 'a';
				continue;
			}

			$out .= $c;
			$prev = $c;
			++$i;
		}

		// Lists of identical items (one per cart line, for example) count once.
		for ( $k = 0; $k < 4; $k++ ) {
			$before = $out;
			$out    = preg_replace( '/(\{[^{}\[\]]{0,2000}\})(?:\s?,\s?\1)+/', '$1', $out );
			$out    = preg_replace( '/(\[[^{}\[\]]{0,2000}\])(?:\s?,\s?\1)+/', '$1', $out );
			$out    = preg_replace( '/\b([S0JT])(?:\s?,\s?\1\b)+/', '$1', $out );
			if ( $before === $out ) {
				break;
			}
		}
		return trim( $out );
	}

	/**
	 * Whether a "/" starts a regular expression, judged by the previous significant character.
	 *
	 * @param string $prev Previous character class.
	 * @return bool
	 */
	private static function regex_allowed( $prev ) {
		return '' === $prev || false !== strpos( '(,=:[!&|?{};+-*%<>~^', $prev );
	}

	/**
	 * Index just after a regular expression literal (with flags).
	 *
	 * @param string $code  Code.
	 * @param int    $start Index of the opening "/".
	 * @param int    $len   Length.
	 * @return int
	 */
	private static function regex_end( $code, $start, $len ) {
		$i        = $start + 1;
		$in_class = false;
		while ( $i < $len ) {
			$c = $code[ $i ];
			if ( '\\' === $c ) {
				$i += 2;
				continue;
			}
			if ( "\n" === $c ) {
				return $i; // Not a regular expression after all; stop at the line end.
			}
			if ( $in_class ) {
				if ( ']' === $c ) {
					$in_class = false;
				}
			} elseif ( '[' === $c ) {
				$in_class = true;
			} elseif ( '/' === $c ) {
				++$i;
				return $i + strspn( $code, 'dgimsuyv', $i );
			}
			++$i;
		}
		return $len;
	}

	/**
	 * Index just after a string or template literal starting at $start.
	 *
	 * @param string $code  Code.
	 * @param int    $start Index of the opening quote.
	 * @param int    $len   Length.
	 * @return int
	 */
	private static function string_end( $code, $start, $len ) {
		$quote = $code[ $start ];
		$i     = $start + 1;
		$depth = 0; // Depth of ${ ... } inside a template literal.
		while ( $i < $len ) {
			$c = $code[ $i ];
			if ( '\\' === $c ) {
				$i += 2;
				continue;
			}
			if ( '`' === $quote ) {
				if ( 0 === $depth && '`' === $c ) {
					return $i + 1;
				}
				if ( '$' === $c && $i + 1 < $len && '{' === $code[ $i + 1 ] ) {
					++$depth;
					$i += 2;
					continue;
				}
				if ( $depth > 0 ) {
					if ( '}' === $c ) {
						--$depth;
					} elseif ( '"' === $c || "'" === $c ) {
						$i = self::string_end( $code, $i, $len );
						continue;
					}
				}
			} elseif ( $c === $quote ) {
				return $i + 1;
			} elseif ( "\n" === $c ) {
				return $i; // Unterminated string: stop at the line end.
			}
			++$i;
		}
		return $len;
	}

	/**
	 * Index just after the bracket that closes the one at $start (strings respected). -1 when not closed.
	 *
	 * @param string $code  Code.
	 * @param int    $start Index of "{" or "[".
	 * @param int    $len   Length.
	 * @return int
	 */
	private static function bracket_end( $code, $start, $len ) {
		$depth = 0;
		$i     = $start;
		while ( $i < $len ) {
			$skip = strcspn( $code, '{}[]"\'`', $i );
			$i   += $skip;
			if ( $i >= $len ) {
				break;
			}
			$c = $code[ $i ];
			if ( '"' === $c || "'" === $c || '`' === $c ) {
				$i = self::string_end( $code, $i, $len );
				continue;
			}
			if ( '{' === $c || '[' === $c ) {
				++$depth;
			} else {
				--$depth;
				if ( 0 === $depth ) {
					return $i + 1;
				}
			}
			++$i;
		}
		return -1;
	}

	/**
	 * Token that stands for a string literal: "S", "J" for JSON text, plus the addresses inside it.
	 *
	 * @param string $raw   String content (without quotes, escapes kept).
	 * @param array  $state Collected data.
	 * @return string
	 */
	private static function string_token( $raw, array &$state ) {
		$trim = ltrim( $raw );
		if ( strlen( $trim ) > 20 ) {
			$text = $trim;
			if ( 0 === stripos( $text, '%7B' ) || 0 === stripos( $text, '%5B' ) ) {
				$text = rawurldecode( $text );
			}
			if ( '{' === $text[0] || '[' === $text[0] ) {
				$decoded = json_decode( $text, true );
				if ( null === $decoded ) {
					$decoded = json_decode( stripcslashes( $text ), true );
				}
				if ( is_array( $decoded ) ) {
					self::collect_json_urls( $decoded, '', $state, 0 );
					return 'J';
				}
			}
		}

		$token = 'S';
		$plain = str_replace( '\\/', '/', $raw );
		if ( preg_match_all( '#(?:https?:)?//([A-Za-z0-9.\-]+\.[A-Za-z]{2,63}|localhost)(?::\d+)?(/[^\s"\'`<>()\\\\?\#]*)?#i', $plain, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $match ) {
				$host                      = strtolower( $match[1] );
				$state['hosts'][ $host ]   = true;
				$url                       = $host . self::mask_path( isset( $match[2] ) ? $match[2] : '' );
				$state['urls'][ $url ]     = true;
				$token                    .= '<' . $url . '>';
			}
		}
		$lower = strtolower( $plain );
		if ( false !== strpos( $lower, '<script' ) ) {
			$state['flags']['script-tag-in-text'] = true;
		}
		if ( false !== strpos( $lower, 'javascript:' ) ) {
			$state['flags']['javascript-url-in-text'] = true;
		}
		return $token;
	}

	/**
	 * Addresses held in JSON data under URL-like keys. Customer data is left out on purpose: addresses, and anything
	 * that follows the cart, such as product pictures (keys under images / thumbnails / gallery, files in the uploads
	 * folder and picture, video or font files), or every cart would give the script another fingerprint.
	 *
	 * @param mixed  $value Decoded JSON.
	 * @param string $key   Key of $value.
	 * @param array  $state Collected data.
	 * @param int    $depth Recursion depth.
	 */
	private static function collect_json_urls( $value, $key, array &$state, $depth ) {
		if ( $depth > 12 ) {
			return;
		}
		if ( '' !== $key && preg_match( '/image|img|thumb|avatar|gallery|media|picture|photo|permalink|logo|icon/i', $key ) ) {
			return; // The whole branch: pictures of products and people.
		}
		if ( 'customerPaymentMethods' === $key ) {
			return; // WooCommerce's list of the customer's saved cards: every card brings its own "delete" address.
		}
		if ( is_array( $value ) ) {
			$n = 0;
			foreach ( $value as $k => $v ) {
				if ( ++$n > 5000 ) {
					break;
				}
				self::collect_json_urls( $v, is_string( $k ) ? $k : $key, $state, $depth + 1 );
			}
			return;
		}
		if ( ! is_string( $value ) || '' === $key || ! preg_match( '/(url|uri|endpoint|api|href|action|root|src)$/i', $key ) ) {
			return;
		}
		if ( ! preg_match( '#^(?:https?:)?//([A-Za-z0-9.\-]+\.[A-Za-z]{2,63}|localhost)(?::\d+)?(/[^\s?\#]*)?#i', $value, $m ) ) {
			return;
		}
		$path = isset( $m[2] ) ? $m[2] : '';
		if ( preg_match( '#\.(?:jpe?g|png|gif|webp|avif|svg|ico|bmp|mp4|webm|mov|mp3|woff2?|ttf|otf|eot)$#i', $path ) || preg_match( '#/uploads/#i', $path ) ) {
			return;
		}
		$host = strtolower( $m[1] );
		if ( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === $host && self::is_customer_address( $value ) ) {
			return;
		}
		$state['hosts'][ $host ] = true;
		$state['urls'][ $host . self::mask_path( $path ) ] = true;
	}

	/**
	 * Whether an address of this shop is about one order or one saved card (it differs from customer to customer).
	 *
	 * @param string $url Address on this site.
	 * @return bool
	 */
	private static function is_customer_address( $url ) {
		$names = array( 'order-pay', 'order-received', 'view-order', 'delete-payment-method', 'set-default-payment-method' );
		if ( function_exists( 'WC' ) && isset( WC()->query ) ) {
			$slugs = array_intersect_key( WC()->query->get_query_vars(), array_flip( $names ) ); // The shop can rename them.
			$names = array_merge( $names, array_filter( array_map( 'strval', $slugs ) ) );
		}
		$names = array_map(
			static function ( $name ) {
				return preg_quote( $name, '#' );
			},
			array_unique( $names )
		);
		return (bool) preg_match( '#[/?&](?:' . implode( '|', $names ) . ')[/=]\d+(?:[/?&\#]|$)#', $url );
	}

	/**
	 * A path with numbers and random tokens masked.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function mask_path( $path ) {
		$path = substr( (string) $path, 0, 300 );
		$path = preg_replace_callback(
			'/[A-Za-z0-9]{8,128}/',
			static function ( $m ) {
				return self::is_token( $m[0] ) ? 'T' : $m[0];
			},
			$path
		);
		$path = preg_replace( '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', 'U', $path );
		return preg_replace( '/\d+/', '0', $path );
	}

	/**
	 * Whether a word looks like a random value (security token, hash, id): 8 to 128 letters/digits with a digit,
	 * or hexadecimal only.
	 *
	 * @param string $word Word.
	 * @return bool
	 */
	public static function is_token( $word ) {
		$l = strlen( $word );
		if ( $l < 8 || $l > 128 || ! ctype_alnum( $word ) ) {
			return false;
		}
		if ( ctype_xdigit( $word ) ) {
			return true;
		}
		return (bool) preg_match( '/\d/', $word ) && (bool) preg_match( '/[A-Za-z]/', $word );
	}

	/**
	 * An identifier with random parts masked ("cb_1a2b3c4d5e" => "cb_T").
	 *
	 * @param string $word Identifier.
	 * @return string
	 */
	private static function mask_word( $word ) {
		if ( self::is_token( $word ) ) {
			return 'T';
		}
		if ( false === strpos( $word, '_' ) && false === strpos( $word, '$' ) ) {
			return $word;
		}
		$parts = preg_split( '/([_$]+)/', $word, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $k => $part ) {
			if ( self::is_token( $part ) ) {
				$parts[ $k ] = 'T';
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Splits a script address into parts and gives the identity used to recognise it on the next visit.
	 *
	 * Version parameters (ver, v, version) are kept apart so a new version is a change of the same script,
	 * not a new script. Other parameters stay (a tag manager's container id matters), with random values masked.
	 *
	 * @param string $src Address as written in the page.
	 * @return array { url, host, path, version, same_site, identity }
	 */
	public static function parse_src( $src ) {
		$src  = trim( html_entity_decode( (string) $src, ENT_QUOTES ) );
		$home = wp_parse_url( home_url( '/' ) );
		if ( 0 === strpos( $src, '//' ) ) {
			$src = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . ':' . $src;
		} elseif ( '' !== $src && '/' === $src[0] ) {
			$src = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : '' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $src;
		} elseif ( ! preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $src ) ) {
			$src = home_url( '/' . ltrim( $src, './' ) );
		}
		$parts   = wp_parse_url( $src );
		$host    = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path    = isset( $parts['path'] ) ? $parts['path'] : '/';
		$version = '';
		$keep    = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			foreach ( (array) $query as $k => $v ) {
				if ( ! is_string( $v ) ) {
					continue;
				}
				if ( in_array( strtolower( (string) $k ), array( 'ver', 'v', 'version' ), true ) ) {
					$version = substr( $v, 0, 50 );
					continue;
				}
				if ( preg_match( '/^\d{6,}$/', $v ) || self::is_token( $v ) ) {
					$v = 'T';
				}
				$keep[ (string) $k ] = substr( $v, 0, 80 );
			}
			ksort( $keep );
		}
		$same_site = isset( $home['host'] ) && strtolower( $home['host'] ) === $host;
		$identity  = ( $same_site ? '' : $host ) . $path . ( $keep ? '?' . http_build_query( $keep ) : '' );
		return array(
			'url'       => isset( $parts['scheme'] ) ? $parts['scheme'] . '://' . $host . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $path . ( $keep ? '?' . http_build_query( $keep ) : '' ) : $src,
			'host'      => $host,
			'path'      => $path,
			'version'   => $version,
			'same_site' => $same_site,
			'identity'  => substr( $identity, 0, 240 ),
		);
	}

	/**
	 * Removes runs of 12 or more digits (with spaces or dashes between them): card numbers never get stored.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function scrub_digits( $text ) {
		// Twelve or more digits with at most three other non-letters between each (spaces, dashes, slashes, plus signs,
		// colons, %20…): a card number however a skimmer splits it.
		return (string) preg_replace( '/(?:\d[^a-zA-Z0-9]{0,3}){11,}\d/', '[digits removed]', (string) $text );
	}

	/**
	 * A short, safe excerpt of code for screens and emails (whitespace collapsed, long digit runs removed).
	 *
	 * @param string $code Code.
	 * @param int    $max  Maximum characters.
	 * @return string
	 */
	public static function sample( $code, $max = 160 ) {
		$code = trim( preg_replace( '/\s+/', ' ', (string) $code ) );
		$code = self::scrub_digits( $code );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_strlen( $code ) > $max ? mb_substr( $code, 0, $max ) . '…' : $code;
		}
		return strlen( $code ) > $max ? substr( $code, 0, $max ) . '...' : $code;
	}

	/**
	 * The longest stretch of plain characters in a script: used to find the setting that holds it.
	 * Quotes, slashes and angle brackets are left out because they are often stored escaped.
	 *
	 * @param string $code Code.
	 * @return string '' when nothing distinctive was found.
	 */
	public static function search_snippet( $code ) {
		if ( ! preg_match_all( '/[A-Za-z0-9 _.:=(),;!?+*{}\[\]\-]{16,}/', (string) $code, $m ) ) {
			return '';
		}
		$best = '';
		foreach ( $m[0] as $run ) {
			$run = trim( $run );
			if ( strlen( $run ) > strlen( $best ) && preg_match( '/[A-Za-z]{3}/', $run ) ) {
				$best = $run;
			}
		}
		return strlen( $best ) >= 16 ? substr( $best, 0, 80 ) : '';
	}
}
