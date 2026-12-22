<?php
defined( 'ABSPATH' ) || exit; // Exit if accessed directly
if ( ! class_exists( 'WFACP_Template_Importer' ) ) {
	#[AllowDynamicProperties]
	class WFACP_Template_Importer {

		private static $instance = null;
		private static $importer = array();

		private function __construct() {
		}

		public static function get_error_message( $code ) {
			$messages = array(
				'license-or-domain-invalid' => __( 'This site does not have access to template library.  To get access activate the license. For any further help contact support.', 'funnel-builder' ),
				'license-expired'           => __( 'This site does not have access to template library as license has expired. To get access renew the license. For any further help contact support.', 'funnel-builder' ),
				'invalid-step'              => sprintf( /* translators: %s: URL of the licenses page. */ __( 'Please check if you have valid license key. Try activating the license again. For any further help contact support. <a href=%s target="_blank">Go to Licenses</a>', 'funnel-builder' ), esc_url( admin_url( 'admin.php?page=bwf&path=/settings' ) ) ),
				'template-not-exists'       => __( 'Template not available in cloud library. Please contact support.', 'funnel-builder' ),
			);
			if ( isset( $messages[ $code ] ) ) {
				return $messages[ $code ];
			}

			return $code;
		}

		public static function get_instance() {
			if ( is_null( self::$instance ) ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		public static function register( $builder, $importer ) {
			if ( ! isset( self::$importer[ $builder ] ) ) {
				self::$importer[ $builder ] = $importer;
			}
		}

		/**
		 * @param $aero_id
		 * @param $builder
		 * @param $slug
		 *
		 * @return bool
		 */
		public function import( $aero_id, $builder, $slug, $is_multi = 'no' ) {
			// divi5 falls back to divi importer if no dedicated divi5 importer is registered
			$importer_key = $builder;
			if ( 'divi5' === $builder && ! isset( self::$importer['divi5'] ) && isset( self::$importer['divi'] ) ) {
				$importer_key = 'divi';
			}

			if ( isset( self::$importer[ $importer_key ] ) ) {
				$importer = self::$importer[ $importer_key ];
				if ( method_exists( $importer, 'import_child' ) ) {

					$status = $importer->import_child( $aero_id, $slug, $is_multi );
				} else {

					$status = $importer->import( $aero_id, $slug, $is_multi );
				}

				return $status;
			}

			if ( $builder === 'elementor' ) {
				if ( ( ! version_compare( get_bloginfo( 'version' ), '5.0', '>=' ) && ( version_compare( ELEMENTOR_VERSION, '2.8.0', '>=' ) ) ) ) {
					$message = sprintf( /* translators: %s: required WordPress version number. */ esc_html__( 'Elementor requires WordPress version %s+. please update the WordPress version to import the template.', 'funnel-builder' ), '5.0' );

					return array( 'error' => $message );
				}
			}
			if ( $builder === 'divi' || $builder === 'divi5' ) {
				$response = WFACP_Common::check_builder_status( 'divi' );
				if ( ! empty( $response['error'] ) ) {
					$message = $response['error'];
				}

				return array( 'error' => $message );

			}

			return false;
		}

		/**
		 * @param $aero_id
		 * @param $builder
		 * @param $slug
		 *
		 * @return array||null
		 */
		public function export( $aero_id, $builder, $slug ) {
			if ( isset( self::$importer[ $builder ] ) && self::$importer[ $builder ] instanceof WFACP_Import_Export ) {
				$importer    = self::$importer[ $builder ];
				$export_data = $importer->export( $aero_id, $builder, $slug );

				return $export_data;
			}

			return null;
		}

		public function get_importer( $builder ) {
			if ( isset( self::$importer[ $builder ] ) && self::$importer[ $builder ] instanceof WFACP_Import_Export ) {
				return self::$importer[ $builder ];
			}

			return null;
		}

		/**
		 * Import template remotely.
		 *
		 * @return mixed
		 */
		public function get_remote_template( $template_id, $builder ) {
			if ( empty( $template_id ) || empty( $builder ) ) {
				return '';
			}
			if ( ! is_string( $builder ) || ! preg_match( '/^[a-z0-9_-]{1,32}$/', $builder ) || ! is_string( $template_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,128}$/', $template_id ) ) {
				return array( 'error' => __( 'Invalid template request. Please contact support.', 'funnel-builder' ) );
			}
			$funnel_step = 'wc_checkout';

			$safe_builder     = sanitize_file_name( $builder );
			$safe_template_id = sanitize_file_name( $template_id );

			$template_file_path = $safe_builder . '/' . $funnel_step . '/' . $safe_template_id;
			$defined_wffn       = defined( 'WFFN_TEMPLATE_UPLOAD_DIR' );
			$full_path          = WFFN_TEMPLATE_UPLOAD_DIR . $template_file_path . '.json';
			$file_exist         = ( $defined_wffn ) ? file_exists( $full_path ) : false;

			if ( $defined_wffn && $file_exist ) {
				$real_upload_dir = realpath( WFFN_TEMPLATE_UPLOAD_DIR );
				$real_file_path  = realpath( $full_path );
				if ( false === $real_upload_dir || false === $real_file_path || 0 !== strpos( $real_file_path, $real_upload_dir ) ) {
					return '';
				}
				$content = file_get_contents( $full_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_get_contents
				wp_delete_file( $full_path );

				return array(
					'success' => true,
					'data'    => $content,
				);
			}

			$license = false;

			$requestBody = array(
				'step'            => $funnel_step,
				'domain'          => $this->get_domain(),
				'license'         => $license,
				'template'        => $template_id,
				'builder'         => $builder,
				'builder_version' => WFFN_Common::get_builder_version( $builder ),
				'version'         => 4,
				'locale'          => get_locale(),
			);

			if ( 'elementor' === $builder && class_exists( 'WFFN_Common' ) ) {
				$requestBody['elementor_container'] = WFFN_Common::is_elementor_container_active() ? 'active' : 'inactive';
				$requestBody['elementor_atomic']    = WFFN_Common::is_elementor_atomic_active() ? 'active' : 'inactive';
			}

			/** Same payload without the license key, for logging. */
			$loggable_body = $requestBody;
			if ( ! empty( $loggable_body['license'] ) ) {
				$loggable_body['license'] = '***redacted***';
			}
			$loggable_body = wp_json_encode( $loggable_body );

			$requestBody  = wp_json_encode( $requestBody );
			$endpoint_url = $this->get_template_api_url();

			require_once WFFN_PLUGIN_DIR . '/includes/class-wffn-content-validator.php'; //phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingCustomConstant
			WFFN_Content_Validator::register_http_guard();
			WFFN_Content_Validator::begin_import();
			$response = wp_remote_post(
				$endpoint_url,
				array(
					'body'                => $requestBody,
					'timeout'             => 30, // phpcs:ignore WordPressVIPMinimum.Performance.RemoteRequestTimeout.timeout_timeout -- Template import requires longer timeout for large files
					'sslverify'           => true,
					'reject_unsafe_urls'  => true,
					'redirection'         => 0,
					'limit_response_size' => 5 * 1024 * 1024,
					'headers'             => array(
						'content-type' => 'application/json',
					),
				)
			);
			WFFN_Content_Validator::end_import();

			BWF_Logger::get_instance()->log( 'Import $requestBody: ' . $loggable_body, 'wffn_template_import' );
			if ( $response instanceof WP_Error ) {
				return false;
			}

			$body = wp_remote_retrieve_body( $response );
			if ( strlen( $body ) > 5 * 1024 * 1024 ) {
				return array( 'error' => __( 'Template response is too large to process.', 'funnel-builder' ) );
			}

			$response = json_decode( $body, true );
			if ( ! is_array( $response ) ) {
				return array( 'error' => __( 'It seems we are unable to import this template from the cloud library. Please contact support.', 'funnel-builder' ) );
			}

			$alien_count = WFFN_Content_Validator::sanitize_response_urls( $response );
			if ( $alien_count >= WFFN_Content_Validator::get_alien_url_threshold() ) {
				return array( 'error' => __( 'We are unable to import this template. Please contact support.', 'funnel-builder' ) );
			}

			if ( isset( $response['error'] ) ) {
				return array( 'error' => self::get_error_message( $response['error'] ) );
			}
			$checkout_data = isset( $response[ $funnel_step ] ) ? $response[ $funnel_step ] : '';

			if ( empty( $checkout_data ) ) {
				return array( 'error' => __( 'No Template found', 'funnel-builder' ) );
			}

			return array(
				'success' => true,
				'data'    => $checkout_data,
			);
		}

		public function get_domain() {
			global $sitepress;
			$domain = site_url();

			if ( isset( $sitepress ) && ! is_null( $sitepress ) ) {
				$default_language = $sitepress->get_default_language();
				$domain           = $sitepress->convert_url( $sitepress->get_wp_api()->get_home_url(), $default_language );
			}

			// Check if Polylang is active
			if ( function_exists( 'pll_default_language' ) && function_exists( 'pll_home_url' ) ) {
				// Get the default language
				$default_language = pll_default_language();
				// Get the home URL in the default language
				$domain = pll_home_url( $default_language );
			}

			/**
			 * Get woofunnels plugins data from the options
			 * consider multisite setups
			 */
			if ( is_multisite() ) {
				/**
				 * Check if sitewide installed, if yes then get the plugin info from primary site
				 */
				$active_plugins = get_site_option( 'active_sitewide_plugins', array() );

				if ( is_array( $active_plugins ) && in_array( WFFN_PLUGIN_BASENAME, apply_filters( 'active_plugins', $active_plugins ), true ) || array_key_exists( WFFN_PLUGIN_BASENAME, apply_filters( 'active_plugins', $active_plugins ) ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- invokes the third-party/WP-core hook by its own documented name for compatibility; the name is not ours to prefix.
					$domain = get_site_url( get_network()->site_id );
				}
			}

			$domain = str_replace( array( 'https://', 'http://' ), '', $domain );
			$domain = trim( $domain, '/' );

			return $domain;
		}


		public function get_template_api_url() {
			return 'https://gettemplates.funnelkit.com/';
		}

		public static function update_import_page_settings( $aero_id, $import_page_settings ) {
			if ( ! empty( $import_page_settings ) ) {
				$page_settings = WFACP_Common::get_page_settings( $aero_id );

				foreach ( $import_page_settings as $key => $setting ) {
					$page_settings[ $key ] = $import_page_settings[ $key ];
				}
				update_post_meta( $aero_id, '_wfacp_page_settings', $page_settings );
			}
		}
	}

	WFACP_Core::register( 'importer', WFACP_Template_Importer::get_instance() );
}
