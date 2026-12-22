<?php

/**
 * API handler for woofunnels
 * @package WooFunnels
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( 'WooFunnels_API' ) ) :

	/**
	 * WooFunnels_API Class
	 */
	#[AllowDynamicProperties]
	class WooFunnels_API {

		public static $woofunnels_api_url = 'https://track.funnelkit.com';
		public static $is_ssl = true;

		/**
		 * Post tracking data to the Server
		 *
		 * @param $data
		 *
		 * @return array|void|WP_Error
		 */
		public static function post_tracking_data( $data ) {

			if ( empty( $data ) ) {
				return;
			}

			$api_params = self::get_api_args( array(
				'action' => 'get_tracking_data',
				'data'   => $data,
			) );

			return self::remote_post( $api_params, 30, 'get_tracking_data' );
		}

		/**
		 * Return the API host.
		 *
		 * @return string
		 */
		public static function get_pinned_host() {
			return 'track.funnelkit.com';
		}

		/**
		 * Return the API URL to use, over https on the API host.
		 *
		 * @param string $url
		 * @param bool   $enforce_host
		 *
		 * @return string
		 */
		public static function pin_api_url( $url, $enforce_host = true ) {
			$default = 'https://' . self::get_pinned_host();
			$parts   = is_string( $url ) ? parse_url( $url ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return $default;
			}
			if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
				return $default;
			}
			if ( $enforce_host && strtolower( $parts['host'] ) !== self::get_pinned_host() ) {
				return $default;
			}
			$path = isset( $parts['path'] ) ? $parts['path'] : '';

			return 'https://' . strtolower( $parts['host'] ) . $path . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}

		/**
		 * Request options used for every call.
		 *
		 * @param array $args
		 *
		 * @return array
		 */
		public static function harden_request_args( $args ) {
			$args                        = is_array( $args ) ? $args : array();
			$args['redirection']         = 0;
			$args['reject_unsafe_urls']  = true;
			$args['limit_response_size'] = 65536;
			$args['sslverify']           = true;

			return $args;
		}

		/**
		 * Send a request to the API server.
		 *
		 * The body is deliberately urlencode_deep'd here and encoded again by
		 * WordPress. The server expects exactly that, do not change it.
		 *
		 * @param array  $api_params Already passed through get_api_args().
		 * @param int    $timeout
		 * @param string $action     Used for logging only.
		 *
		 * @return array|WP_Error
		 */
		private static function remote_post( $api_params, $timeout, $action ) {
			$request_args = self::get_request_args( array(
				'timeout'   => $timeout,
				'sslverify' => self::$is_ssl,
				'body'      => urlencode_deep( $api_params ),
			) );
			$request_args = self::harden_request_args( $request_args );

			$api_url = self::pin_api_url( self::get_api_url( self::$woofunnels_api_url ), (bool) apply_filters( 'fk_woofunnels_api_enforce_pin', true ) );

			$size = isset( $request_args['body'] ) ? strlen( is_scalar( $request_args['body'] ) ? (string) $request_args['body'] : wp_json_encode( $request_args['body'] ) ) : 0;

			$request = wp_remote_post( $api_url, $request_args ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- request options and URL set above

			self::log_tracking_call( $action, $size, $request );

			return $request;
		}

		/**
		 * Log the action, the payload size and the HTTP status.
		 *
		 * @param string         $action
		 * @param int            $size
		 * @param array|WP_Error $request
		 */
		private static function log_tracking_call( $action, $size, $request ) {
			if ( ! class_exists( 'WFFN_Core' ) ) {
				return;
			}
			$logger = WFFN_Core()->logger;
			if ( ! $logger || ! method_exists( $logger, 'log' ) ) {
				return;
			}
			$status = is_wp_error( $request ) ? 'error:' . $request->get_error_code() : (int) wp_remote_retrieve_response_code( $request );
			$logger->log( '[Tracking API] action=' . $action . ' bytes=' . (int) $size . ' status=' . $status, 'wffn-tracking' );
		}

		/**
		 * Filter function to modify args
		 *
		 * @param $args
		 *
		 * @return mixed|void
		 */
		public static function get_api_args( $args ) {
			return apply_filters( 'woofunnels_api_call_args', $args );
		}

		/**
		 * Filter function for request args
		 *
		 * @param $args
		 *
		 * @return mixed|void
		 */
		public static function get_request_args( $args ) {
			return apply_filters( 'woofunnels_api_call_request_args', $args );
		}

		/**
		 * All the data about the deactivation popups
		 *
		 * @param $deactivations
		 * @param $licenses
		 *
		 * @return array|WP_Error
		 */
		public static function post_deactivation_data( $deactivations ) {
			$get_deactivation_data = array(
				'site'          => home_url(),
				'deactivations' => $deactivations,
				'logged_errors' => apply_filters( 'send_filter_deactivations_data', [] ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- established public hook name shipped for years; integrations and site snippets hook it, so renaming is a breaking change.
			);

			$api_params = self::get_api_args( array(
				'action'   => 'get_deactivation_data',
				'data'     => $get_deactivation_data,
				'licenses' => [],
			) );

			return self::remote_post( $api_params, 5, 'get_deactivation_data' );
		}

		/**
		 * Get for API url
		 *
		 * @param string $link
		 *
		 * @return string
		 */
		public static function get_api_url( $link ) {
			return $link;
		}

		public static function get_woofunnels_status() {
			//do a woofunnels_status_check
			return true;
		}

		/**
		 * @param $data
		 *
		 * @return array|void|WP_Error
		 */
		public static function post_optin_data( $data ) {
			if ( empty( $data ) ) {
				return;
			}

			$api_params   = self::get_api_args( array(
				'action' => 'woofunnelsapi_optin',
				'data'   => $data,
			) );
			return self::remote_post( $api_params, 30, 'woofunnelsapi_optin' );
		}

	}

endif; // end class_exists check
