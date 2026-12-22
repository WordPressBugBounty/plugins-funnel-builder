<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WFFN_Content_Validator' ) ) {
	#[\AllowDynamicProperties]
	class WFFN_Content_Validator {

		private static $guard_registered = false;

		public static function contains_php_code( $content ) {
			if ( ! is_string( $content ) ) {
				return false;
			}

			// Any "<?" opener except the XML prolog.
			return (bool) preg_match( '/<\?(?!xml)/i', $content );
		}

		/**
		 * Tags that have no place in an imported content fragment. Always enforced.
		 *
		 * @return string Regex alternation.
		 */
		private static function get_core_dangerous_tags() {
			return 'script|iframe|object|embed|meta|base|frame|frameset|applet';
		}

		/**
		 * Tags that some templates use (inline icons, custom CSS, forms).
		 * Logged by default; flip `fk_content_validator_enforce_extended_tags` to true to reject them as well.
		 *
		 * @return string Regex alternation.
		 */
		private static function get_extended_dangerous_tags() {
			return 'form|link|style|svg|math';
		}

		public static function contains_dangerous_tags( $content ) {
			if ( ! is_string( $content ) ) {
				return false;
			}

			// Core tags.
			if ( preg_match( '/<\s*(' . self::get_core_dangerous_tags() . ')(?=[\s\/>])/i', $content ) ) {
				return true;
			}

			// Inline event handler attributes.
			if ( preg_match( '/\bon(load|error|click|mouseover|mouseout|focus|blur|submit|change|input|keydown|keyup|keypress)\s*=/i', $content ) ) {
				return true;
			}
			if ( preg_match( '/<[a-z!\/][^>]*?[\s\/"\'`]on[a-z]+\s*=/is', $content ) ) {
				return true;
			}

			if ( self::contains_script_url_attribute( $content ) ) {
				return true;
			}

			if ( preg_match( '/<\s*(' . self::get_extended_dangerous_tags() . ')(?=[\s\/>])/i', $content ) ) {
				/**
				 * Whether form, link, style, svg and math tags are rejected.
				 *
				 * @param bool $enforce Default false (log only, when WP_DEBUG is on).
				 */
				if ( apply_filters( 'fk_content_validator_enforce_extended_tags', false ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared fk_ filter prefix.
					return true;
				}
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG && function_exists( 'WFFN_Core' ) && is_object( WFFN_Core()->logger ) ) {
					WFFN_Core()->logger->log( 'Content validator: extended tag (form/link/style/svg/math) found in imported content, not enforced.', 'wffn_template_import' );
				}
			}

			return false;
		}

		/**
		 * True when a URL attribute uses a scheme that is not allowed.
		 *
		 * @param string $content
		 * @return bool
		 */
		private static function contains_script_url_attribute( $content ) {
			if ( ! preg_match_all( '/\b(href|src|action|formaction|xlink:href|poster|background|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $content, $matches, PREG_SET_ORDER ) ) {
				return false;
			}

			foreach ( $matches as $m ) {
				$attr  = strtolower( $m[1] );
				$value = '' !== $m[2] ? $m[2] : ( isset( $m[3] ) && '' !== $m[3] ? $m[3] : ( isset( $m[4] ) ? $m[4] : '' ) );
				// Normalise the value before checking.
				$value = preg_replace_callback(
					'/&#(x[0-9a-f]+|[0-9]+);?/i',
					static function ( $e ) {
						$code = 'x' === strtolower( $e[1][0] ) ? hexdec( substr( $e[1], 1 ) ) : (int) $e[1];
						return $code > 0 && $code < 128 ? chr( $code ) : '';
					},
					$value
				);
				$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$value = strtolower( preg_replace( '/[\x00-\x20\x7f]+/', '', $value ) );

				if ( 0 === strpos( $value, 'javascript:' ) || 0 === strpos( $value, 'vbscript:' ) || 0 === strpos( $value, 'data:text/html' ) ) {
					return true;
				}
				if ( 0 === strpos( $value, 'data:' ) && ! ( 'src' === $attr && 0 === strpos( $value, 'data:image/' ) ) ) {
					return true;
				}
			}

			return false;
		}

		public static function validate_image_mime( $decoded_bytes ) {
			if ( empty( $decoded_bytes ) ) {
				return false;
			}
			$finfo         = new finfo( FILEINFO_MIME_TYPE );
			$detected_mime = $finfo->buffer( $decoded_bytes );
			$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml' );

			return in_array( $detected_mime, $allowed_mimes, true );
		}

		public static function sanitize_meta_keys( $meta_data, $allowed_keys = array() ) {
			if ( ! is_array( $meta_data ) ) {
				return array();
			}

			if ( empty( $allowed_keys ) ) {
				$allowed_keys = self::get_default_allowed_meta_keys();
			}

			$sanitized = array();
			foreach ( $meta_data as $key => $value ) {
				if ( in_array( $key, $allowed_keys, true ) ) {
					$sanitized[ $key ] = $value;
				}
			}

			return $sanitized;
		}

		public static function get_default_allowed_meta_keys() {
			$keys = array(
				'_wp_page_template',
				'_thumbnail_id',
				'_elementor_data',
				'_elementor_edit_mode',
				'_elementor_version',
				'_et_pb_use_builder',
			);

			return apply_filters( 'wffn_allowed_import_meta_keys', $keys );
		}

		public static function validate_elementor_content( $content ) {
			if ( ! is_array( $content ) ) {
				return $content;
			}
			array_walk_recursive( $content, array( __CLASS__, 'sanitize_element_value' ) );

			return $content;
		}

		public static function sanitize_element_value( &$value ) {
			if ( ! is_string( $value ) ) {
				return;
			}
			if ( self::contains_php_code( $value ) ) {
				$value = '';
			}
			if ( self::contains_dangerous_tags( $value ) ) {
				$value = wp_kses_post( $value );
			}
		}

		public static function validate_bricks_content( $elements ) {
			if ( ! is_array( $elements ) ) {
				return $elements;
			}
			array_walk_recursive(
				$elements,
				function ( &$value ) {
					if ( ! is_string( $value ) ) {
						return;
					}
					if ( WFFN_Content_Validator::contains_php_code( $value ) ) {
						$value = '';
					}
					if ( WFFN_Content_Validator::contains_dangerous_tags( $value ) ) {
						$value = wp_kses_post( $value );
					}
				}
			);

			return $elements;
		}

		/**
		 * Register the scoped pre_http_request guard. Safe to call multiple times — registers once.
		 */
		public static function register_http_guard() {
			if ( self::$guard_registered ) {
				return;
			}
			add_filter( 'pre_http_request', array( __CLASS__, 'pre_http_request_guard' ), PHP_INT_MAX, 3 );
			self::$guard_registered = true;
		}

		public static function begin_import() {
			$GLOBALS['wffn_import_in_progress'] = true;
		}

		public static function end_import() {
			$GLOBALS['wffn_import_in_progress'] = false;
		}

		/**
		 * Allowlist of image CDN hosts used in template JSON responses.
		 */
		public static function get_allowed_image_hosts() {
			return array(
				'd3ldyx3r2ad3ic.cloudfront.net',
				'gettemplates.funnelkit.com',
				'templates.funnelkit.com',
				'www.w3.org',
				'youtu.be',
				'www.youtube.com',
				'vimeo.com',
				'videopress.com',
				'dailymotion.com',
				'www.dailymotion.com',
			);
		}

		/**
		 * Canonical allowlist for all import HTTP requests — template API + image CDNs.
		 * Used by the pre_http_request guard to cover both fetch types.
		 */
		public static function get_allowed_import_hosts() {
			return apply_filters(
				'wffn_allowed_import_hosts',
				array_merge(
					array(
						'gettemplates.funnelkit.com',
						'templates.funnelkit.com',
					),
					self::get_allowed_image_hosts()
				)
			);
		}

		/**
		 * Number of stripped foreign URLs at which an import is aborted.
		 *
		 * @return int
		 */
		public static function get_alien_url_threshold() {
			/**
			 * Abort an import once this many foreign URLs were stripped from the template response.
			 *
			 * @param int $threshold Default 5. Use 1 for zero tolerance.
			 */
			return max( 1, (int) apply_filters( 'fk_template_alien_url_threshold', 5 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- one fk_ filter shared by the Lite, checkout and upsell importers.
		}

		/**
		 * Walk a decoded template response array and scan every string value for URLs,
		 * including URLs embedded inside larger strings (e.g. Divi5 block content). Any URL
		 * that is not allowed is stripped and counted. Callers abort once the count reaches
		 * self::get_alien_url_threshold().
		 *
		 * @param array $data Decoded JSON response array, passed by reference.
		 * @return int Number of alien URLs stripped.
		 */
		public static function sanitize_response_urls( array &$data ) {
			$allowed_hosts = array_map(
				static function ( $h ) {
					return strtolower( rtrim( (string) $h, '.' ) );
				},
				self::get_allowed_image_hosts()
			);

			$alien_count = 0;

			array_walk_recursive(
				$data,
				function ( &$value, $key ) use ( $allowed_hosts, &$alien_count ) {
					if ( ! is_string( $value ) || '' === $value ) {
						return;
					}

					// Normalise slashes before scanning.
					$scan    = str_replace( '\/', '/', $value );
					$checked = $alien_count;

					// URL schemes that are not allowed.
					if ( preg_match_all( '#(?<=[="\'(])\s*(?:java\s*script\s*:|vbscript\s*:|data:text/html)#i', $scan, $m ) ) {
						$scan         = preg_replace( '#(?<=[="\'(])\s*(?:java\s*script\s*:|vbscript\s*:|data:text/html)#i', '', $scan );
						$alien_count += count( $m[0] );
					}

					// Protocol-relative URLs.
					if ( false !== strpos( $scan, '//' ) && preg_match_all( '#(?:(?<=[="\'(])|^)\s*(//[a-z0-9][a-z0-9.\-]*\.[a-z0-9\-]+(?::\d+)?(?:[/?\#][^\s\'"<>\\\\)]*)?)#i', $scan, $matches ) ) {
						foreach ( $matches[1] as $url ) {
							$host = strtolower( rtrim( (string) wp_parse_url( 'https:' . $url, PHP_URL_HOST ), '.' ) );
							if ( empty( $host ) || in_array( $host, $allowed_hosts, true ) ) {
								continue;
							}
							$scan = str_replace( $url, '', $scan );
							$alien_count++;
						}
					}

					// Every http(s) URL embedded anywhere in the string.
					if ( false !== strpos( $scan, 'http' ) && preg_match_all( '#https?://[^\s\'"<>\\\\]+#i', $scan, $matches ) ) {
						foreach ( $matches[0] as $url ) {
							$host = strtolower( rtrim( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) );
							if ( empty( $host ) || in_array( $host, $allowed_hosts, true ) ) {
								continue;
							}

							$scan = str_replace( $url, '', $scan );
							$alien_count++;
						}
					}

					// Leave clean values byte-for-byte as they were.
					if ( $alien_count > $checked ) {
						$value = $scan;
					}
				}
			);

			return $alien_count;
		}

		/**
		 * Validate a URL before dispatching an import request.
		 * Enforces HTTPS, port 443, no userinfo, and exact host allowlist match.
		 *
		 * @param string $url
		 * @return bool
		 */
		public static function validate_import_url( $url ) {
			$scheme   = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			$host     = wp_parse_url( $url, PHP_URL_HOST );
			$port     = wp_parse_url( $url, PHP_URL_PORT );
			$userinfo = wp_parse_url( $url, PHP_URL_USER );

			if ( 'https' !== $scheme || empty( $host ) ) {
				return false;
			}
			if ( ! empty( $userinfo ) ) {
				return false;
			}
			if ( ! empty( $port ) && 443 !== (int) $port ) {
				return false;
			}

			$host          = strtolower( rtrim( (string) $host, '.' ) );
			$allowed_hosts = array_map(
				static function ( $h ) {
					return strtolower( rtrim( (string) $h, '.' ) );
				},
				self::get_allowed_import_hosts()
			);

			return in_array( $host, $allowed_hosts, true );
		}

		/**
		 * pre_http_request callback — hard-blocks any outgoing request while an import is
		 * in progress unless it passes the same HTTPS + allowlist checks.
		 * Registered at PHP_INT_MAX so it runs last, after all plugins, as the final gate before transport dispatch.
		 *
		 * @param false|array|WP_Error $pre
		 * @param array                $args
		 * @param string               $url
		 * @return false|array|WP_Error
		 */
		public static function pre_http_request_guard( $pre, $args, $url ) {
			if ( empty( $GLOBALS['wffn_import_in_progress'] ) ) {
				return $pre;
			}

			$scheme   = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			$host     = wp_parse_url( $url, PHP_URL_HOST );
			$port     = wp_parse_url( $url, PHP_URL_PORT );
			$userinfo = wp_parse_url( $url, PHP_URL_USER );

			if ( 'https' !== $scheme ) {
				return new WP_Error( 'wffn_import_blocked', 'Import blocked: only HTTPS allowed.' );
			}
			if ( ! empty( $userinfo ) ) {
				return new WP_Error( 'wffn_import_blocked', 'Import blocked: userinfo not allowed in URL.' );
			}
			if ( ! empty( $port ) && 443 !== (int) $port ) {
				return new WP_Error( 'wffn_import_blocked', 'Import blocked: non-443 port.' );
			}

			$host          = strtolower( rtrim( (string) $host, '.' ) );
			$allowed_hosts = array_map(
				static function ( $h ) {
					return strtolower( rtrim( (string) $h, '.' ) );
				},
				self::get_allowed_import_hosts()
			);

			if ( ! in_array( $host, $allowed_hosts, true ) ) {
				return new WP_Error( 'wffn_import_blocked', 'Import blocked: host not in allowlist.' );
			}

			return $pre;
		}
	}
}
