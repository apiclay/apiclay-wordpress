<?php
/**
 * ApiClay WordPress Admin Settings page and AJAX endpoints.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages the ApiClay admin menu, Settings API fields, and secure AJAX actions.
 */
class ApiClay_Settings {

	/**
	 * Gateway client instance.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Admin-only MCP JSON-RPC helper.
	 *
	 * @var ApiClay_MCP
	 */
	private $mcp;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client   $client Gateway client.
	 * @param ApiClay_MCP|null $mcp    Optional MCP client instance.
	 */
	public function __construct( ApiClay_Client $client, $mcp = null ) {
		$this->client = $client;
		$this->mcp    = ( $mcp instanceof ApiClay_MCP ) ? $mcp : new ApiClay_MCP( $client );
	}

	/**
	 * Register WordPress admin hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_apiclay_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_apiclay_clear_cache', array( $this, 'ajax_clear_cache' ) );
		add_action( 'wp_ajax_apiclay_account_status', array( $this, 'ajax_account_status' ) );
		add_action( 'wp_ajax_apiclay_pricing_catalog', array( $this, 'ajax_pricing_catalog' ) );
		add_action( 'wp_ajax_apiclay_mcp_search', array( $this, 'ajax_mcp_search' ) );
		add_action( 'wp_ajax_apiclay_mcp_describe', array( $this, 'ajax_mcp_describe' ) );
		add_action( 'wp_ajax_apiclay_mcp_call', array( $this, 'ajax_mcp_call' ) );
		add_action( 'wp_ajax_apiclay_mcp_client_apps_list', array( $this, 'ajax_mcp_client_apps_list' ) );
		add_action( 'wp_ajax_apiclay_mcp_client_app_create', array( $this, 'ajax_mcp_client_app_create' ) );
		add_action( 'wp_ajax_apiclay_mcp_client_app_add', array( $this, 'ajax_mcp_client_app_add' ) );
		add_action( 'wp_ajax_apiclay_mcp_client_app_update', array( $this, 'ajax_mcp_client_app_update' ) );
		add_action( 'wp_ajax_apiclay_mcp_client_app_call', array( $this, 'ajax_mcp_client_app_call' ) );
		add_action( 'wp_ajax_apiclay_mcp_monitor_list', array( $this, 'ajax_mcp_monitor_list' ) );
		add_action( 'wp_ajax_apiclay_mcp_monitor_create', array( $this, 'ajax_mcp_monitor_create' ) );
		add_action( 'wp_ajax_apiclay_mcp_monitor_update', array( $this, 'ajax_mcp_monitor_update' ) );
		add_action( 'wp_ajax_apiclay_mcp_monitor_delete', array( $this, 'ajax_mcp_monitor_delete' ) );
		add_action( 'wp_ajax_apiclay_mcp_webset_create', array( $this, 'ajax_mcp_webset_create' ) );
		add_action( 'wp_ajax_apiclay_mcp_webset_status', array( $this, 'ajax_mcp_webset_status' ) );
		add_action( 'wp_ajax_apiclay_mcp_webset_results', array( $this, 'ajax_mcp_webset_results' ) );
		add_action( 'wp_ajax_apiclay_mcp_extract_url', array( $this, 'ajax_mcp_extract_url' ) );
		add_action( 'wp_ajax_apiclay_mcp_import_spec', array( $this, 'ajax_mcp_import_spec' ) );
		add_action( 'wp_ajax_apiclay_mcp_api_create', array( $this, 'ajax_mcp_api_create' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( APICLAY_PLUGIN_FILE ), array( $this, 'add_plugin_action_links' ) );
	}

	/**
	 * Add a direct Settings link on the Plugins list screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=apiclay' ) ),
			esc_html__( 'Settings', 'apiclay' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Register the top-level ApiClay menu and Settings submenu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			__( 'ApiClay', 'apiclay' ),
			__( 'ApiClay', 'apiclay' ),
			'manage_options',
			'apiclay',
			array( $this, 'render_settings_page' ),
			'dashicons-rest-api',
			81
		);

		add_submenu_page(
			'apiclay',
			__( 'ApiClay Settings', 'apiclay' ),
			__( 'Settings', 'apiclay' ),
			'manage_options',
			'apiclay',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Register plugin settings with strict sanitization.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'apiclay_settings_group',
			APICLAY_OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => ApiClay_Client::default_settings(),
			)
		);
	}

	/**
	 * Sanitize and validate submitted settings.
	 *
	 * Preserves the stored server-side API key if the masked password field is left blank
	 * unless the explicit clear checkbox is ticked.
	 *
	 * @param mixed $input Raw submitted array.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$existing = $this->client->get_settings();
		$output   = $existing;

		if ( ! is_array( $input ) ) {
			return $output;
		}

		// Server-side API key (masked input: leave blank to keep current key).
		if ( ! empty( $input['clear_api_key'] ) ) {
			$output['api_key'] = '';
		} elseif ( isset( $input['api_key'] ) ) {
			$submitted_key = trim( sanitize_text_field( (string) $input['api_key'] ) );
			if ( '' !== $submitted_key ) {
				if ( preg_match( '/[\s\x00-\x1f\x7f]/', $submitted_key ) ) {
					add_settings_error(
						APICLAY_OPTION_KEY,
						'apiclay_invalid_api_key',
						__( 'API key must not contain whitespace or control characters.', 'apiclay' ),
						'error'
					);
				} else {
					$output['api_key'] = $submitted_key;
				}
			}
		}

		// Public browser-safe Client App ID (app_... only).
		if ( isset( $input['client_app_id'] ) ) {
			$submitted_app_id = trim( sanitize_text_field( (string) $input['client_app_id'] ) );
			if ( '' === $submitted_app_id ) {
				$output['client_app_id'] = '';
			} else {
				$valid_app_id = ApiClay_Client::sanitize_app_id( $submitted_app_id );
				if ( is_wp_error( $valid_app_id ) ) {
					add_settings_error(
						APICLAY_OPTION_KEY,
						$valid_app_id->get_error_code(),
						$valid_app_id->get_error_message(),
						'error'
					);
				} else {
					$output['client_app_id'] = $valid_app_id;
				}
			}
		}

		// Default cache TTL.
		if ( isset( $input['default_cache_ttl'] ) ) {
			$output['default_cache_ttl'] = min( ApiClay_Client::MAX_CACHE_TTL, absint( $input['default_cache_ttl'] ) );
		}

		// HTTP request timeout.
		if ( isset( $input['timeout'] ) ) {
			$output['timeout'] = max( 5, min( ApiClay_Client::MAX_TIMEOUT, absint( $input['timeout'] ) ) );
		}

		// Allowed routes list (newline-separated vendor/path or vendor/* patterns).
		if ( isset( $input['allowed_routes'] ) ) {
			$raw_lines   = preg_split( '/\r\n|\r|\n/', (string) $input['allowed_routes'] );
			$clean_lines = array();
			foreach ( $raw_lines as $line ) {
				$trimmed = trim( sanitize_text_field( $line ) );
				if ( '' === $trimmed ) {
					continue;
				}
				if ( false !== strpos( $trimmed, '..' ) || false !== strpos( $trimmed, '?' ) || false !== strpos( $trimmed, '#' ) || false !== strpos( $trimmed, '\\' ) ) {
					continue;
				}
				$trimmed = trim( $trimmed, '/' );
				if ( preg_match( '/^[A-Za-z0-9._\-\/*]+$/', $trimmed ) ) {
					$clean_lines[] = $trimmed;
				}
			}
			$output['allowed_routes'] = implode( "\n", array_unique( $clean_lines ) );
		}

		// Extract proxy configuration (accepts custom or any apiclay_<pool> slug; coerces legacy "none" safely).
		if ( isset( $input['extract_proxy_mode'] ) ) {
			$mode = sanitize_key( (string) $input['extract_proxy_mode'] );
			if ( 'none' === $mode || '' === $mode ) {
				$output['extract_proxy_mode'] = 'apiclay_residential';
			} elseif ( 'custom' === $mode || 0 === strpos( $mode, 'apiclay_' ) ) {
				$output['extract_proxy_mode'] = $mode;
			} else {
				$output['extract_proxy_mode'] = 'apiclay_' . $mode;
			}
		} elseif ( '' === (string) $output['extract_proxy_mode'] || 'none' === (string) $output['extract_proxy_mode'] ) {
			$output['extract_proxy_mode'] = 'apiclay_residential';
		}

		if ( isset( $input['extract_proxy_country'] ) ) {
			$country                         = strtoupper( trim( sanitize_text_field( (string) $input['extract_proxy_country'] ) ) );
			$output['extract_proxy_country'] = preg_match( '/[\s\x00-\x1f\x7f]/', $country ) ? '' : $country;
		}

		if ( isset( $input['extract_proxy_cap_bytes'] ) ) {
			$cap                               = absint( $input['extract_proxy_cap_bytes'] );
			$output['extract_proxy_cap_bytes'] = $cap > 0 ? $cap : ApiClay_Client::DEFAULT_PROXY_CAP_BYTES;
		}

		// Structured own-proxy fields (host:port, username, password) with host-match guard
		// and backwards-compatible migration from legacy extract_custom_proxy JSON.
		$prev_proxy = $this->client->get_saved_custom_proxy();
		$prev_host  = is_array( $prev_proxy ) && isset( $prev_proxy['hostname'] ) ? (string) $prev_proxy['hostname'] : '';
		$prev_user  = is_array( $prev_proxy ) && isset( $prev_proxy['username'] ) ? (string) $prev_proxy['username'] : '';
		$prev_pass  = is_array( $prev_proxy ) && isset( $prev_proxy['password'] ) ? (string) $prev_proxy['password'] : '';

		if ( ! empty( $input['clear_custom_proxy'] ) ) {
			$output['extract_proxy_hostname'] = '';
			$output['extract_proxy_username'] = '';
			$output['extract_proxy_password'] = '';
			$output['extract_custom_proxy']   = '';
		} elseif ( isset( $input['extract_proxy_hostname'] ) || isset( $input['extract_proxy_username'] ) || isset( $input['extract_proxy_password'] ) ) {
			$new_host               = $prev_host;
			$host_changed           = false;
			$host_validation_failed = false;

			if ( isset( $input['extract_proxy_hostname'] ) ) {
				$raw_host = trim( sanitize_text_field( (string) $input['extract_proxy_hostname'] ) );
				if ( '' === $raw_host ) {
					$new_host     = '';
					$host_changed = ( '' !== $prev_host );
				} else {
					$valid_host = ApiClay_Client::validate_proxy_host_port( $raw_host );
					if ( is_wp_error( $valid_host ) ) {
						$host_validation_failed = true;
						add_settings_error(
							APICLAY_OPTION_KEY,
							'apiclay_invalid_custom_proxy',
							$valid_host->get_error_message(),
							'error'
						);
					} else {
						$new_host     = $valid_host;
						$host_changed = ( '' !== $prev_host && strtolower( $valid_host ) !== strtolower( $prev_host ) );
					}
				}
			}

			if ( $host_validation_failed ) {
				// Reject invalid host without applying submitted credentials onto the previous host
				// or storing an orphaned password when no host is configured.
				$output['extract_proxy_hostname'] = $prev_host;
				$output['extract_proxy_username'] = '' === $prev_host ? '' : $prev_user;
				$output['extract_proxy_password'] = '' === $prev_host ? '' : $prev_pass;
				$output['extract_custom_proxy']   = '';
			} elseif ( '' === $new_host ) {
				// No proxy host configured: clear credentials so no orphaned password is stored.
				$output['extract_proxy_hostname'] = '';
				$output['extract_proxy_username'] = '';
				$output['extract_proxy_password'] = '';
				$output['extract_custom_proxy']   = '';
			} else {
				$new_user = isset( $input['extract_proxy_username'] )
					? trim( sanitize_text_field( (string) $input['extract_proxy_username'] ) )
					: $prev_user;

				$submitted_pass = isset( $input['extract_proxy_password'] ) ? (string) $input['extract_proxy_password'] : '';
				if ( '' !== $submitted_pass && preg_match( '/[\x00-\x1f\x7f]/', $submitted_pass ) ) {
					add_settings_error(
						APICLAY_OPTION_KEY,
						'apiclay_invalid_custom_proxy',
						__( 'Proxy password must not contain control characters.', 'apiclay' ),
						'error'
					);
					$new_pass = $host_changed ? '' : $prev_pass;
				} elseif ( '' !== $submitted_pass ) {
					$new_pass = $submitted_pass;
				} elseif ( $host_changed ) {
					// Never carry a saved proxy password over to a different proxy host.
					$new_pass = '';
				} else {
					$new_pass = $prev_pass;
				}

				$output['extract_proxy_hostname'] = $new_host;
				$output['extract_proxy_username'] = $new_user;
				$output['extract_proxy_password'] = $new_pass;
				$output['extract_custom_proxy']   = '';
			}
		} elseif ( isset( $input['extract_custom_proxy'] ) ) {
			// Legacy JSON input migration path for programmatic callers.
			$raw_proxy = trim( (string) $input['extract_custom_proxy'] );
			if ( '' !== $raw_proxy ) {
				$decoded = json_decode( $raw_proxy, true );
				if ( ! is_array( $decoded ) || empty( $decoded['hostname'] ) || ! is_string( $decoded['hostname'] ) ) {
					add_settings_error(
						APICLAY_OPTION_KEY,
						'apiclay_invalid_custom_proxy',
						__( 'Custom proxy must be a valid JSON object containing a "hostname" field (e.g. {"hostname":"proxy.example.com:8080"}).', 'apiclay' ),
						'error'
					);
				} else {
					$valid_host = ApiClay_Client::validate_proxy_host_port( $decoded['hostname'] );
					if ( is_wp_error( $valid_host ) ) {
						add_settings_error(
							APICLAY_OPTION_KEY,
							'apiclay_invalid_custom_proxy',
							$valid_host->get_error_message(),
							'error'
						);
					} elseif ( isset( $decoded['password'] ) && is_string( $decoded['password'] ) && preg_match( '/[\x00-\x1f\x7f]/', $decoded['password'] ) ) {
						add_settings_error(
							APICLAY_OPTION_KEY,
							'apiclay_invalid_custom_proxy',
							__( 'Proxy password must not contain control characters.', 'apiclay' ),
							'error'
						);
					} else {
						$output['extract_proxy_hostname'] = $valid_host;
						$output['extract_proxy_username'] = isset( $decoded['username'] ) && is_string( $decoded['username'] ) ? trim( sanitize_text_field( $decoded['username'] ) ) : '';
						$output['extract_proxy_password'] = isset( $decoded['password'] ) && is_string( $decoded['password'] ) ? $decoded['password'] : '';
						$output['extract_custom_proxy']   = '';
					}
				}
			}
		}

		return $output;
	}

	/**
	 * Mask a secret key for display without exposing the full value.
	 *
	 * @param string $secret Raw secret string.
	 * @return string
	 */
	public static function mask_secret( $secret ) {
		$secret = trim( (string) $secret );
		if ( '' === $secret ) {
			return '';
		}
		$len = strlen( $secret );
		if ( $len <= 8 ) {
			return str_repeat( '*', $len );
		}
		$prefix = substr( $secret, 0, min( 8, $len - 4 ) );
		$suffix = substr( $secret, -4 );
		return $prefix . '••••••••' . $suffix;
	}

	/**
	 * Enqueue admin CSS and JS only on ApiClay admin pages.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$allowed_pages = array(
			'toplevel_page_apiclay',
			'apiclay_page_apiclay-importer',
			'apiclay_page_apiclay-publisher',
		);

		if ( ! in_array( $hook_suffix, $allowed_pages, true ) ) {
			return;
		}

		wp_enqueue_style(
			'apiclay-admin',
			APICLAY_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			APICLAY_VERSION
		);

		wp_enqueue_script(
			'apiclay-admin',
			APICLAY_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			APICLAY_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// Note: NEVER pass the secret API key to admin JS localization.
		wp_localize_script(
			'apiclay-admin',
			'apiclayAdmin',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'apiclay_admin_nonce' ),
				'siteOrigin' => ApiClay_MCP::detect_site_origin(),
				'i18n'       => array(
					'testing'      => __( 'Testing connection...', 'apiclay' ),
					'clearing'     => __( 'Clearing cache...', 'apiclay' ),
					'working'      => __( 'Loading...', 'apiclay' ),
					'copied'       => __( 'Copied to clipboard!', 'apiclay' ),
					'requestError' => __( 'Request failed. Please try again.', 'apiclay' ),
				),
			)
		);
	}

	/**
	 * AJAX handler: test server-side API key against ApiClay /v1/mcp ping.
	 *
	 * @return void
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to test ApiClay settings.', 'apiclay' ) ),
				403
			);
		}

		$candidate_key = '';
		if ( isset( $_POST['api_key'] ) ) {
			$candidate_key = trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) );
		}

		$result = $this->client->test_connection( '' !== $candidate_key ? $candidate_key : null );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				400
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: invalidate all cached ApiClay responses.
	 *
	 * @return void
	 */
	public function ajax_clear_cache() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to clear the ApiClay cache.', 'apiclay' ) ),
				403
			);
		}

		$version = ApiClay_Client::bump_cache_version();
		wp_send_json_success(
			array(
				'version' => $version,
				'message' => __( 'ApiClay response cache cleared.', 'apiclay' ),
			)
		);
	}

	/**
	 * Verify AJAX nonce and manage_options capability for admin MCP actions.
	 *
	 * @return void
	 */
	private function verify_admin_mcp_request() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to use ApiClay MCP tools.', 'apiclay' ) ),
				403
			);
		}
	}

	/**
	 * Send a standardized WP AJAX JSON response from an MCP helper call.
	 *
	 * @param array|WP_Error $result MCP call result.
	 * @return void
	 */
	private function send_mcp_json_result( $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				),
				400
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: Search ApiClay APIs via MCP apiclay_search_apis (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_search() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$args = array(
			'query'           => isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '',
			'category'        => isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : '',
			'datasource_type' => isset( $_POST['datasource_type'] ) ? sanitize_text_field( wp_unslash( $_POST['datasource_type'] ) ) : '',
		);
		if ( isset( $_POST['limit'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['limit'] ) ) ) {
			$args['limit'] = sanitize_text_field( wp_unslash( $_POST['limit'] ) );
		} else {
			$args['limit'] = 10;
		}

		$this->send_mcp_json_result( $this->mcp->search_apis( $args ) );
	}

	/**
	 * AJAX handler: Describe an ApiClay API via MCP apiclay_describe_api (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_describe() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$vendor = isset( $_POST['vendor'] ) ? sanitize_text_field( wp_unslash( $_POST['vendor'] ) ) : '';
		$this->send_mcp_json_result( $this->mcp->describe_api( $vendor ) );
	}

	/**
	 * AJAX handler: List Client Apps or inspect one app via MCP apiclay_client_apps_list (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_client_apps_list() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$args = array();
		if ( isset( $_POST['app_id'] ) ) {
			$args['app_id'] = sanitize_text_field( wp_unslash( $_POST['app_id'] ) );
		}
		if ( isset( $_POST['cursor'] ) ) {
			$args['cursor'] = sanitize_text_field( wp_unslash( $_POST['cursor'] ) );
		}

		$this->send_mcp_json_result( $this->mcp->list_client_apps( $args ) );
	}

	/**
	 * AJAX handler: 1-click provision a domain-locked Web Client App via MCP apiclay_client_app_create (0 credits).
	 *
	 * Optionally persists the returned public app_* ID into apiclay_settings['client_app_id'].
	 *
	 * @return void
	 */
	public function ajax_mcp_client_app_create() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$name        = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$platform    = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : 'web';
		$routes_text = isset( $_POST['routes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['routes'] ) ) : '';
		$origins_raw = isset( $_POST['web_origins'] ) ? sanitize_textarea_field( wp_unslash( $_POST['web_origins'] ) ) : '';
		$request_id  = isset( $_POST['request_id'] ) ? sanitize_text_field( wp_unslash( $_POST['request_id'] ) ) : '';
		$save_app_id = ! empty( $_POST['save_app_id'] );

		$routes = ApiClay_MCP::parse_routes_text( $routes_text );
		if ( is_wp_error( $routes ) ) {
			$this->send_mcp_json_result( $routes );
			return;
		}

		$args = array(
			'name'       => '' !== $name ? $name : get_bloginfo( 'name' ),
			'platform'   => $platform,
			'routes'     => $routes,
			'request_id' => $request_id,
		);

		if ( 'web' === $platform ) {
			if ( '' !== trim( $origins_raw ) ) {
				$args['web_origins'] = $origins_raw;
			} else {
				$detected = ApiClay_MCP::detect_site_origin();
				if ( '' !== $detected ) {
					$args['web_origins'] = array( $detected );
				}
			}
		}

		$result = $this->mcp->create_client_app( $args );
		if ( is_wp_error( $result ) ) {
			$this->send_mcp_json_result( $result );
			return;
		}

		$saved_to_settings = false;
		if ( $save_app_id && ! empty( $result['app_id'] ) ) {
			$valid_id = ApiClay_Client::sanitize_app_id( (string) $result['app_id'] );
			if ( ! is_wp_error( $valid_id ) ) {
				$settings                  = $this->client->get_settings();
				$settings['client_app_id'] = $valid_id;
				update_option( APICLAY_OPTION_KEY, $settings, false );
				$saved_to_settings = true;
			}
		}

		$result['saved_to_settings'] = $saved_to_settings;
		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: Add routes or HTTPS origins to an existing Client App via MCP apiclay_client_app_add (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_client_app_add() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$app_id      = isset( $_POST['app_id'] ) ? sanitize_text_field( wp_unslash( $_POST['app_id'] ) ) : '';
		$routes_text = isset( $_POST['routes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['routes'] ) ) : '';
		$origins_raw = isset( $_POST['web_origins'] ) ? sanitize_textarea_field( wp_unslash( $_POST['web_origins'] ) ) : '';

		$args = array();
		if ( '' !== trim( $routes_text ) ) {
			$routes = ApiClay_MCP::parse_routes_text( $routes_text );
			if ( is_wp_error( $routes ) ) {
				$this->send_mcp_json_result( $routes );
				return;
			}
			$args['routes'] = $routes;
		}
		if ( '' !== trim( $origins_raw ) ) {
			$args['web_origins'] = $origins_raw;
		}

		$this->send_mcp_json_result( $this->mcp->add_client_app( $app_id, $args ) );
	}

	/**
	 * AJAX handler: Pause/resume, remove routes/origins, or change limits via MCP apiclay_client_app_update (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_client_app_update() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$app_id = isset( $_POST['app_id'] ) ? sanitize_text_field( wp_unslash( $_POST['app_id'] ) ) : '';
		$args   = array();

		if ( isset( $_POST['paused'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['paused'] ) ) ) {
			$paused_raw     = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['paused'] ) ) ) );
			$args['paused'] = in_array( $paused_raw, array( '1', 'true', 'yes' ), true );
		}
		if ( isset( $_POST['remove_routes'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['remove_routes'] ) ) ) {
			$routes = ApiClay_MCP::parse_routes_text( sanitize_textarea_field( wp_unslash( $_POST['remove_routes'] ) ) );
			if ( is_wp_error( $routes ) ) {
				$this->send_mcp_json_result( $routes );
				return;
			}
			$args['remove_routes'] = $routes;
		}
		if ( isset( $_POST['remove_web_origins'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['remove_web_origins'] ) ) ) {
			$args['remove_web_origins'] = sanitize_textarea_field( wp_unslash( $_POST['remove_web_origins'] ) );
		}
		if ( isset( $_POST['local_calls_per_hour'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['local_calls_per_hour'] ) ) ) {
			$args['local_calls_per_hour'] = sanitize_text_field( wp_unslash( $_POST['local_calls_per_hour'] ) );
		}
		if ( isset( $_POST['spend_alert_credits_per_day'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['spend_alert_credits_per_day'] ) ) ) {
			$args['spend_alert_credits_per_day'] = sanitize_text_field( wp_unslash( $_POST['spend_alert_credits_per_day'] ) );
		}

		$this->send_mcp_json_result( $this->mcp->update_client_app( $app_id, $args ) );
	}

	/**
	 * AJAX handler: Execute any ApiClay API route or URL extraction via MCP apiclay_call_api (billed).
	 *
	 * @return void
	 */
	public function ajax_mcp_call() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$vendor = isset( $_POST['vendor'] ) ? sanitize_text_field( wp_unslash( $_POST['vendor'] ) ) : '';
		$path   = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$method = isset( $_POST['method'] ) ? sanitize_text_field( wp_unslash( $_POST['method'] ) ) : 'GET';
		// Read raw JSON strings before strict json_decode() so valid HTML/angle brackets or percent escapes are not mangled.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$query_raw = isset( $_POST['query'] ) ? trim( (string) wp_unslash( $_POST['query'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$body_raw = isset( $_POST['body'] ) ? trim( (string) wp_unslash( $_POST['body'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$headers_raw = isset( $_POST['headers'] ) ? trim( (string) wp_unslash( $_POST['headers'] ) ) : '';

		$args = array( 'method' => $method );

		if ( '' !== $query_raw ) {
			$decoded_q     = json_decode( $query_raw, true );
			$args['query'] = ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded_q ) )
				? $decoded_q
				: sanitize_text_field( $query_raw );
		}
		if ( '' !== $body_raw ) {
			$decoded_b = json_decode( $body_raw, true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! ApiClay_MCP::is_json_object_array( $decoded_b ) ) {
				wp_send_json_error(
					array( 'message' => __( 'Body must be a valid JSON object.', 'apiclay' ) ),
					400
				);
				return;
			}
			$args['body'] = $decoded_b;
		}
		if ( '' !== $headers_raw ) {
			$decoded_h = json_decode( $headers_raw, true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! ApiClay_MCP::is_json_object_array( $decoded_h ) ) {
				wp_send_json_error(
					array( 'message' => __( 'Headers must be a valid JSON object.', 'apiclay' ) ),
					400
				);
				return;
			}
			$args['headers'] = $decoded_h;
		}

		$this->send_mcp_json_result( $this->mcp->call_api( $vendor, $path, $args ) );
	}

	/**
	 * AJAX handler: Test-call a route as a Client App via MCP apiclay_client_app_call (billed).
	 *
	 * @return void
	 */
	public function ajax_mcp_client_app_call() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$app_id = isset( $_POST['app_id'] ) ? sanitize_text_field( wp_unslash( $_POST['app_id'] ) ) : '';
		$vendor = isset( $_POST['vendor'] ) ? sanitize_text_field( wp_unslash( $_POST['vendor'] ) ) : '';
		$path   = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';
		$method = isset( $_POST['method'] ) ? sanitize_text_field( wp_unslash( $_POST['method'] ) ) : 'GET';
		// Read raw JSON strings before strict json_decode() so valid HTML/angle brackets or percent escapes are not mangled.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$query_raw = isset( $_POST['query'] ) ? trim( (string) wp_unslash( $_POST['query'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$body_raw = isset( $_POST['body'] ) ? trim( (string) wp_unslash( $_POST['body'] ) ) : '';

		$args = array( 'method' => $method );

		if ( '' !== $query_raw ) {
			$decoded_q     = json_decode( $query_raw, true );
			$args['query'] = ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded_q ) )
				? $decoded_q
				: sanitize_text_field( $query_raw );
		}
		if ( '' !== $body_raw ) {
			$decoded_b = json_decode( $body_raw, true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! ApiClay_MCP::is_json_object_array( $decoded_b ) ) {
				wp_send_json_error(
					array( 'message' => __( 'Body must be a valid JSON object.', 'apiclay' ) ),
					400
				);
				return;
			}
			$args['body'] = $decoded_b;
		}

		$this->send_mcp_json_result( $this->mcp->call_as_client_app( $app_id, $vendor, $path, $args ) );
	}

	/**
	 * AJAX handler: Fetch live account credit balance and spend summary (0 credits).
	 *
	 * @return void
	 */
	public function ajax_account_status() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$args = array();
		if ( isset( $_POST['tz'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['tz'] ) ) ) {
			$args['tz'] = sanitize_text_field( wp_unslash( $_POST['tz'] ) );
		}
		if ( isset( $_POST['days'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['days'] ) ) ) {
			$args['days'] = sanitize_text_field( wp_unslash( $_POST['days'] ) );
		}
		if ( isset( $_POST['start_date'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) ) {
			$args['start_date'] = sanitize_text_field( wp_unslash( $_POST['start_date'] ) );
		}
		if ( ! empty( $_POST['include_analytics'] ) ) {
			$args['include_analytics'] = true;
		}

		$result = $this->client->get_account_status( $args );
		if ( is_wp_error( $result ) ) {
			$this->send_mcp_json_result( $result );
			return;
		}
		wp_send_json_success( $result['data'] );
	}

	/**
	 * AJAX handler: Fetch live proxy pools and platform fees (0 credits).
	 *
	 * @return void
	 */
	public function ajax_pricing_catalog() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();

		$args = array( 'cache_ttl' => 0 );
		if ( isset( $_POST['country'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['country'] ) ) ) {
			$args['country'] = sanitize_text_field( wp_unslash( $_POST['country'] ) );
		}

		$result = $this->client->get_pricing_catalog( $args );
		if ( is_wp_error( $result ) ) {
			$this->send_mcp_json_result( $result );
			return;
		}
		wp_send_json_success( $result['data'] );
	}

	/**
	 * Decode a required JSON object string from a POST field for MCP tool AJAX handlers.
	 *
	 * @param string $field_name POST field name.
	 * @return array|null Returns decoded array, or sends JSON 400 error and returns null.
	 */
	private function read_post_json_object( $field_name ) {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		// Read raw JSON object string before strict json_decode() so valid payload characters are not mangled.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = isset( $_POST[ $field_name ] ) ? trim( (string) wp_unslash( $_POST[ $field_name ] ) ) : '';
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! ApiClay_MCP::is_json_object_array( $decoded ) ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: POST field name. */
						__( 'Field "%s" must be a valid JSON object.', 'apiclay' ),
						sanitize_key( $field_name )
					),
				),
				400
			);
			return null;
		}
		return $decoded;
	}

	/**
	 * AJAX handler: List monitors or inspect one monitor via apiclay_monitor_list (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_monitor_list() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$monitor_id = isset( $_POST['monitor_id'] ) ? sanitize_text_field( wp_unslash( $_POST['monitor_id'] ) ) : '';
		$this->send_mcp_json_result( $this->mcp->monitor_list( $monitor_id ) );
	}

	/**
	 * AJAX handler: Create a scheduled monitor via apiclay_monitor_create.
	 *
	 * @return void
	 */
	public function ajax_mcp_monitor_create() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$payload = $this->read_post_json_object( 'payload' );
		if ( null === $payload ) {
			return;
		}
		$this->send_mcp_json_result( $this->mcp->monitor_create( $payload ) );
	}

	/**
	 * AJAX handler: Update a monitor via apiclay_monitor_update.
	 *
	 * @return void
	 */
	public function ajax_mcp_monitor_update() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$payload = $this->read_post_json_object( 'payload' );
		if ( null === $payload ) {
			return;
		}
		$monitor_id = isset( $_POST['monitor_id'] ) ? sanitize_text_field( wp_unslash( $_POST['monitor_id'] ) ) : ( isset( $payload['monitor_id'] ) ? (string) $payload['monitor_id'] : '' );
		$this->send_mcp_json_result( $this->mcp->monitor_update( $monitor_id, $payload ) );
	}

	/**
	 * AJAX handler: Delete a monitor via apiclay_monitor_delete.
	 *
	 * @return void
	 */
	public function ajax_mcp_monitor_delete() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$monitor_id = isset( $_POST['monitor_id'] ) ? sanitize_text_field( wp_unslash( $_POST['monitor_id'] ) ) : '';
		$this->send_mcp_json_result( $this->mcp->monitor_delete( $monitor_id ) );
	}

	/**
	 * AJAX handler: Create a batch webset via apiclay_webset_create (billed per row).
	 *
	 * @return void
	 */
	public function ajax_mcp_webset_create() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$payload = $this->read_post_json_object( 'payload' );
		if ( null === $payload ) {
			return;
		}
		$this->send_mcp_json_result( $this->mcp->webset_create( $payload ) );
	}

	/**
	 * AJAX handler: Show one webset or list websets via apiclay_webset_status (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_webset_status() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$webset_id = isset( $_POST['webset_id'] ) ? sanitize_text_field( wp_unslash( $_POST['webset_id'] ) ) : '';
		$this->send_mcp_json_result( $this->mcp->webset_status( $webset_id ) );
	}

	/**
	 * AJAX handler: Read webset rows or request jsonl/csv export link via apiclay_webset_results (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_webset_results() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$webset_id = isset( $_POST['webset_id'] ) ? sanitize_text_field( wp_unslash( $_POST['webset_id'] ) ) : '';
		$args      = array();
		if ( isset( $_POST['offset'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['offset'] ) ) ) {
			$args['offset'] = sanitize_text_field( wp_unslash( $_POST['offset'] ) );
		}
		if ( isset( $_POST['limit'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['limit'] ) ) ) {
			$args['limit'] = sanitize_text_field( wp_unslash( $_POST['limit'] ) );
		}
		if ( isset( $_POST['export'] ) && '' !== sanitize_text_field( wp_unslash( $_POST['export'] ) ) ) {
			$args['export'] = sanitize_text_field( wp_unslash( $_POST['export'] ) );
		}
		$this->send_mcp_json_result( $this->mcp->webset_results( $webset_id, $args ) );
	}

	/**
	 * AJAX handler: Extract one or more URLs via apiclay_extract_url (billed).
	 *
	 * @return void
	 */
	public function ajax_mcp_extract_url() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$payload = $this->read_post_json_object( 'payload' );
		if ( null === $payload ) {
			return;
		}
		$this->send_mcp_json_result( $this->mcp->extract_url( $payload ) );
	}

	/**
	 * AJAX handler: Parse pasted OpenAPI/Postman/cURL/HAR/Recorder spec via apiclay_import_spec (0 credits).
	 *
	 * @return void
	 */
	public function ajax_mcp_import_spec() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		// Raw OpenAPI/Postman/cURL/HAR specification text forwarded verbatim to apiclay_import_spec.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$content = isset( $_POST['content'] ) ? (string) wp_unslash( $_POST['content'] ) : '';
		$kind    = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$this->send_mcp_json_result( $this->mcp->import_spec( $content, $kind ) );
	}

	/**
	 * AJAX handler: Create an ApiClay API listing via apiclay_api_create (requires explicit status & is_active).
	 *
	 * @return void
	 */
	public function ajax_mcp_api_create() {
		check_ajax_referer( 'apiclay_admin_nonce', 'nonce' );
		$this->verify_admin_mcp_request();
		$payload = $this->read_post_json_object( 'payload' );
		if ( null === $payload ) {
			return;
		}
		$this->send_mcp_json_result( $this->mcp->api_create( $payload ) );
	}

	/**
	 * Render the ApiClay Settings page.
	 *
	 * @return void
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'apiclay' ) );
		}

		$settings       = $this->client->get_settings();
		$has_key        = '' !== trim( (string) $settings['api_key'] );
		$masked_key     = $has_key ? self::mask_secret( $settings['api_key'] ) : '';
		$saved_proxy    = $this->client->get_saved_custom_proxy();
		$proxy_host     = is_array( $saved_proxy ) ? (string) $saved_proxy['hostname'] : '';
		$proxy_user     = is_array( $saved_proxy ) ? (string) $saved_proxy['username'] : '';
		$has_proxy_pass = is_array( $saved_proxy ) && '' !== (string) $saved_proxy['password'];
		$has_proxy      = '' !== $proxy_host;

		$current_proxy_mode = trim( (string) $settings['extract_proxy_mode'] );
		if ( '' === $current_proxy_mode || 'none' === strtolower( $current_proxy_mode ) ) {
			$current_proxy_mode = 'apiclay_residential';
		}
		$is_custom_proxy = ( 'custom' === $current_proxy_mode );
		?>
		<div class="wrap apiclay-admin-wrap">
			<?php ApiClay_Tools::render_start(); ?>
			<h1><?php esc_html_e( 'ApiClay Settings', 'apiclay' ); ?></h1>
			<p class="description">
				<?php
				printf(
					/* translators: %s: link to ApiClay dashboard. */
					esc_html__( 'Connect your site to ApiClay (%s). Your API key stays on your server. Widgets use a public App ID.', 'apiclay' ),
					'<code>https://api.apiclay.com</code>'
				);
				?>
			</p>

			<?php settings_errors( APICLAY_OPTION_KEY ); ?>

			<form method="post" action="options.php" class="apiclay-settings-form">
				<?php settings_fields( 'apiclay_settings_group' ); ?>

				<div class="apiclay-card">
					<h2><?php esc_html_e( 'Gateway Credentials', 'apiclay' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="apiclay_api_key"><?php esc_html_e( 'Server-Side API Key', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="password"
									id="apiclay_api_key"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[api_key]"
									value=""
									class="regular-text"
									autocomplete="new-password"
									placeholder="<?php echo esc_attr( $has_key ? $masked_key : 'apiclay_...' ); ?>"
								/>
								<?php if ( $has_key ) : ?>
									<p class="description">
										<span class="apiclay-badge apiclay-badge-ok"><?php esc_html_e( 'Configured', 'apiclay' ); ?></span>
										<code><?php echo esc_html( $masked_key ); ?></code> -
										<?php esc_html_e( 'Leave blank to keep the existing key.', 'apiclay' ); ?>
									</p>
									<label class="apiclay-inline-checkbox">
										<input type="checkbox" name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[clear_api_key]" value="1" />
										<?php esc_html_e( 'Remove stored API key', 'apiclay' ); ?>
									</label>
								<?php else : ?>
									<p class="description">
										<?php
										printf(
											/* translators: %s: ApiClay API keys dashboard URL. */
											esc_html__( 'Create a buyer API key at %s. Never exposed to frontend HTML or JavaScript.', 'apiclay' ),
											'<a href="https://apiclay.com/dashboard/keys" target="_blank" rel="noopener noreferrer">apiclay.com/dashboard/keys</a>'
										);
										?>
									</p>
								<?php endif; ?>

								<div class="apiclay-actions-row">
									<button type="button" class="button button-secondary" id="apiclay-test-connection-btn">
										<?php esc_html_e( 'Test Connection', 'apiclay' ); ?>
									</button>
									<span id="apiclay-test-connection-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
								</div>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_client_app_id"><?php esc_html_e( 'Client App ID (Browser-Safe)', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="apiclay_client_app_id"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[client_app_id]"
									value="<?php echo esc_attr( $settings['client_app_id'] ); ?>"
									class="regular-text"
									placeholder="app_..."
									pattern="^app_[A-Za-z0-9_-]{1,60}$"
								/>
								<p class="description">
									<?php
									printf(
										/* translators: %s: ApiClay Client Apps dashboard URL. */
										esc_html__( 'Optional public Web Client App ID (%1$s) for the frontend [apiclay_widget] shortcode. Add this site\'s exact HTTPS origin in %2$s.', 'apiclay' ),
										'<code>app_...</code>',
										'<a href="https://apiclay.com/dashboard/client-apps" target="_blank" rel="noopener noreferrer">apiclay.com/dashboard/client-apps</a>'
									);
									?>
								</p>
							</td>
						</tr>
					</table>
				</div>

				<div class="apiclay-card">
					<h2><?php esc_html_e( 'Caching, Routing & Credit Protection', 'apiclay' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="apiclay_default_cache_ttl"><?php esc_html_e( 'Default Cache TTL (seconds)', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="number"
									id="apiclay_default_cache_ttl"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[default_cache_ttl]"
									value="<?php echo esc_attr( (string) $settings['default_cache_ttl'] ); ?>"
									min="0"
									max="<?php echo esc_attr( (string) ApiClay_Client::MAX_CACHE_TTL ); ?>"
									class="small-text"
								/>
								<p class="description">
									<?php esc_html_e( 'Caches successful GET/HEAD responses using WordPress transients to protect your ApiClay credits. Set to 0 to disable caching by default.', 'apiclay' ); ?>
								</p>
								<div class="apiclay-actions-row">
									<button type="button" class="button button-secondary" id="apiclay-clear-cache-btn">
										<?php esc_html_e( 'Clear Cached Responses', 'apiclay' ); ?>
									</button>
									<span id="apiclay-clear-cache-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
								</div>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_timeout"><?php esc_html_e( 'Request Timeout (seconds)', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="number"
									id="apiclay_timeout"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[timeout]"
									value="<?php echo esc_attr( (string) $settings['timeout'] ); ?>"
									min="5"
									max="<?php echo esc_attr( (string) ApiClay_Client::MAX_TIMEOUT ); ?>"
									class="small-text"
								/>
								<p class="description">
									<?php esc_html_e( 'HTTP timeout for server-side gateway requests (5 to 60 seconds). Use 20 to 45s when rendering JS webpages.', 'apiclay' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_allowed_routes"><?php esc_html_e( 'Allowed Routes Allowlist', 'apiclay' ); ?></label>
							</th>
							<td>
								<textarea
									id="apiclay_allowed_routes"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[allowed_routes]"
									rows="5"
									class="large-text code"
									placeholder="<?php echo esc_attr( "apiclay/extract\nweather/*\nfinance/quotes" ); ?>"
								><?php echo esc_textarea( $settings['allowed_routes'] ); ?></textarea>
								<p class="description">
									<?php esc_html_e( 'Optional. One vendor/path pattern per line (supports trailing * wildcards). Leave blank to allow any sanitized gateway route.', 'apiclay' ); ?>
								</p>
								<?php if ( '' === trim( (string) $settings['allowed_routes'] ) ) : ?>
									<p class="description">
										<strong><?php esc_html_e( 'This list is empty: everyone who can write posts on this site can put any ApiClay API on a page and use your credits. List the routes you use to prevent that.', 'apiclay' ); ?></strong>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
				</div>

				<div class="apiclay-card">
					<h2><?php esc_html_e( 'Webpage Extraction Proxy', 'apiclay' ); ?></h2>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="apiclay_extract_proxy_mode"><?php esc_html_e( 'Proxy mode', 'apiclay' ); ?></label>
							</th>
							<td>
								<select id="apiclay_extract_proxy_mode" name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[extract_proxy_mode]">
									<option value="apiclay_residential" <?php selected( $current_proxy_mode, 'apiclay_residential' ); ?>><?php esc_html_e( 'ApiClay Residential Proxy Pool (recommended)', 'apiclay' ); ?></option>
									<option value="apiclay_datacenter" <?php selected( $current_proxy_mode, 'apiclay_datacenter' ); ?>><?php esc_html_e( 'ApiClay Datacenter Proxy Pool', 'apiclay' ); ?></option>
									<option value="apiclay_isp" <?php selected( $current_proxy_mode, 'apiclay_isp' ); ?>><?php esc_html_e( 'ApiClay ISP Proxy Pool', 'apiclay' ); ?></option>
									<option value="apiclay_mobile" <?php selected( $current_proxy_mode, 'apiclay_mobile' ); ?>><?php esc_html_e( 'ApiClay Mobile Proxy Pool', 'apiclay' ); ?></option>
									<option value="custom" <?php selected( $current_proxy_mode, 'custom' ); ?>><?php esc_html_e( 'Use my own proxy', 'apiclay' ); ?></option>
									<?php if ( ! isset( ApiClay_Client::KNOWN_PROXY_MODES[ $current_proxy_mode ] ) ) : ?>
										<option value="<?php echo esc_attr( $current_proxy_mode ); ?>" selected><?php echo esc_html( $current_proxy_mode ); ?></option>
									<?php endif; ?>
								</select>
								<p class="description">
									<?php esc_html_e( 'Webpage extraction requires a proxy on every request. Choose an ApiClay metered proxy pool (Residential works best on public sites) or enter your own proxy credentials.', 'apiclay' ); ?>
								</p>
							</td>
						</tr>

						<tr class="apiclay-extract-proxy-pool-row<?php echo $is_custom_proxy ? ' apiclay-hidden' : ''; ?>">
							<th scope="row">
								<label for="apiclay_extract_proxy_country"><?php esc_html_e( 'Proxy country code (optional)', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="apiclay_extract_proxy_country"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[extract_proxy_country]"
									value="<?php echo esc_attr( $settings['extract_proxy_country'] ); ?>"
									class="small-text"
									placeholder="US"
								/>
								<p class="description">
									<?php esc_html_e( 'Optional 2-letter ISO country code (for example US, GB, IN) for ApiClay proxy pools.', 'apiclay' ); ?>
								</p>
							</td>
						</tr>

						<tr class="apiclay-extract-proxy-pool-row<?php echo $is_custom_proxy ? ' apiclay-hidden' : ''; ?>">
							<th scope="row">
								<label for="apiclay_extract_proxy_cap_bytes"><?php esc_html_e( 'Per-call proxy data cap (bytes)', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="number"
									id="apiclay_extract_proxy_cap_bytes"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[extract_proxy_cap_bytes]"
									value="<?php echo esc_attr( (string) $settings['extract_proxy_cap_bytes'] ); ?>"
									min="1"
									class="regular-text"
								/>
								<p class="description">
									<?php esc_html_e( 'The most data, in bytes, that reading one web page may use (2097152 is 2 MB).', 'apiclay' ); ?>
								</p>
							</td>
						</tr>

						<tr class="apiclay-extract-proxy-custom-row<?php echo $is_custom_proxy ? '' : ' apiclay-hidden'; ?>">
							<th scope="row">
								<label for="apiclay_extract_proxy_hostname"><?php esc_html_e( 'Proxy host and port', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="apiclay_extract_proxy_hostname"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[extract_proxy_hostname]"
									value="<?php echo esc_attr( $proxy_host ); ?>"
									class="regular-text code"
									placeholder="proxy.example.com:8080"
								/>
								<p class="description">
									<?php esc_html_e( 'Enter host:port without http://. Changing the host clears any previously saved proxy password.', 'apiclay' ); ?>
								</p>
							</td>
						</tr>

						<tr class="apiclay-extract-proxy-custom-row<?php echo $is_custom_proxy ? '' : ' apiclay-hidden'; ?>">
							<th scope="row">
								<label for="apiclay_extract_proxy_username"><?php esc_html_e( 'Proxy username', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="apiclay_extract_proxy_username"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[extract_proxy_username]"
									value="<?php echo esc_attr( $proxy_user ); ?>"
									class="regular-text"
									autocomplete="off"
								/>
							</td>
						</tr>

						<tr class="apiclay-extract-proxy-custom-row<?php echo $is_custom_proxy ? '' : ' apiclay-hidden'; ?>">
							<th scope="row">
								<label for="apiclay_extract_proxy_password"><?php esc_html_e( 'Proxy password', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="password"
									id="apiclay_extract_proxy_password"
									name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[extract_proxy_password]"
									value=""
									class="regular-text"
									autocomplete="new-password"
									placeholder="<?php echo esc_attr( $has_proxy_pass ? '••••••••' : '' ); ?>"
								/>
								<?php if ( $has_proxy ) : ?>
									<p class="description">
										<?php if ( $has_proxy_pass ) : ?>
											<span class="apiclay-badge apiclay-badge-ok"><?php esc_html_e( 'Password saved', 'apiclay' ); ?></span>
											<?php esc_html_e( 'Leave blank to keep the saved proxy password.', 'apiclay' ); ?>
										<?php else : ?>
											<span class="apiclay-badge"><?php esc_html_e( 'No password saved', 'apiclay' ); ?></span>
										<?php endif; ?>
									</p>
									<label class="apiclay-inline-checkbox">
										<input type="checkbox" name="<?php echo esc_attr( APICLAY_OPTION_KEY ); ?>[clear_custom_proxy]" value="1" />
										<?php esc_html_e( 'Clear saved own proxy settings', 'apiclay' ); ?>
									</label>
								<?php else : ?>
									<p class="description">
										<?php esc_html_e( 'Stored server-side only and never sent to visitor browsers.', 'apiclay' ); ?>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					</table>
				</div>

				<?php submit_button( __( 'Save ApiClay Settings', 'apiclay' ) ); ?>
			</form>

			<?php
			$detected_origin = ApiClay_MCP::detect_site_origin();
			$default_name    = substr( trim( (string) get_bloginfo( 'name' ) ), 0, 60 );
			if ( '' === $default_name ) {
				$default_name = 'WordPress Site';
			}
			?>
			<div class="apiclay-card" id="apiclay-account-pricing">
				<h2><?php esc_html_e( 'Live Account Balance & Pricing Catalog (0 credits)', 'apiclay' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Check your current ApiClay credit balance, totals for the chosen days, daily spend, and live proxy pool rates, browser rendering fees, and CAPTCHA fees without leaving WordPress.', 'apiclay' ); ?>
				</p>
				<div class="apiclay-actions-row">
					<label for="apiclay-account-days" class="apiclay-field-label"><?php esc_html_e( 'Days (1 to 7)', 'apiclay' ); ?></label>
					<input type="number" id="apiclay-account-days" class="small-text" min="1" max="7" value="7" />
					<label for="apiclay-account-start-date" class="apiclay-field-label"><?php esc_html_e( 'Start date (optional)', 'apiclay' ); ?></label>
					<input type="date" id="apiclay-account-start-date" class="regular-text" />
					<button type="button" class="button button-secondary" id="apiclay-account-status-btn">
						<?php esc_html_e( 'Refresh Account Balance', 'apiclay' ); ?>
					</button>
				</div>
				<div class="apiclay-actions-row">
					<label for="apiclay-pricing-country" class="apiclay-field-label"><?php esc_html_e( 'Proxy country filter (optional)', 'apiclay' ); ?></label>
					<input type="text" id="apiclay-pricing-country" class="small-text" placeholder="US" />
					<button type="button" class="button button-secondary" id="apiclay-pricing-catalog-btn">
						<?php esc_html_e( 'Load Live Pricing Catalog', 'apiclay' ); ?>
					</button>
					<span id="apiclay-account-pricing-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
				</div>
				<div id="apiclay-account-status-output" class="apiclay-mcp-results"></div>
				<div id="apiclay-pricing-catalog-output" class="apiclay-mcp-results"></div>
			</div>

			<div class="apiclay-card" id="apiclay-mcp-studio">
				<h2><?php esc_html_e( 'Find and test APIs, and make Client Apps', 'apiclay' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Search for APIs, see their routes and prices, make a Client App for this website, test a call, and see your monitors and bulk jobs.', 'apiclay' ); ?>
				</p>

				<div class="apiclay-mcp-section">
					<h3><?php esc_html_e( '1. Search Marketplace APIs (0 credits)', 'apiclay' ); ?></h3>
					<div class="apiclay-actions-row">
						<label for="apiclay-mcp-search-query" class="screen-reader-text"><?php esc_html_e( 'Search marketplace APIs', 'apiclay' ); ?></label>
						<input type="text" id="apiclay-mcp-search-query" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. weather, recipes, finance, news', 'apiclay' ); ?>" />
						<button type="button" class="button button-secondary" id="apiclay-mcp-search-btn">
							<?php esc_html_e( 'Search APIs', 'apiclay' ); ?>
						</button>
						<span id="apiclay-mcp-search-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
					</div>
					<div id="apiclay-mcp-search-results" class="apiclay-mcp-results"></div>
					<div id="apiclay-mcp-describe-output" class="apiclay-mcp-results"></div>
				</div>

				<div class="apiclay-mcp-section">
					<h3><?php esc_html_e( '2. Make a Client App for this website (free)', 'apiclay' ); ?></h3>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="apiclay-mcp-app-name"><?php esc_html_e( 'App Name', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay-mcp-app-name" class="regular-text" maxlength="80" value="<?php echo esc_attr( $default_name ); ?>" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay-mcp-app-routes"><?php esc_html_e( 'Allowed Vendor Routes', 'apiclay' ); ?></label></th>
							<td>
								<textarea id="apiclay-mcp-app-routes" rows="3" class="large-text code" placeholder="GET recipeapi/search"></textarea>
								<p class="description"><?php esc_html_e( 'One route per line ("METHOD vendor/path"). Click "Add to App" on any route found above. Platform routes like apiclay/extract are server-side only.', 'apiclay' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay-mcp-app-origins"><?php esc_html_e( 'Allowed HTTPS Origins', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay-mcp-app-origins" class="large-text code" value="<?php echo esc_attr( $detected_origin ); ?>" placeholder="https://example.com" />
								<p class="description">
									<?php
									if ( '' !== $detected_origin ) {
										printf(
											/* translators: %s: detected public HTTPS origin. */
											esc_html__( 'Auto-detected site origin: %s. Localhost works automatically without listing it.', 'apiclay' ),
											'<code>' . esc_html( $detected_origin ) . '</code>'
										);
									} else {
										esc_html_e( 'Leave blank on localhost (allowed automatically), or enter comma-separated exact https:// origins.', 'apiclay' );
									}
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Auto-Save App ID', 'apiclay' ); ?></th>
							<td>
								<label>
									<input type="checkbox" id="apiclay-mcp-save-app-id" value="1" checked />
									<?php esc_html_e( 'Save the created public app_* ID to ApiClay Settings immediately', 'apiclay' ); ?>
								</label>
							</td>
						</tr>
					</table>
					<div class="apiclay-actions-row">
						<button type="button" class="button button-primary" id="apiclay-mcp-create-btn">
							<?php esc_html_e( 'Provision Client App', 'apiclay' ); ?>
						</button>
						<button type="button" class="button button-secondary" id="apiclay-mcp-list-apps-btn">
							<?php esc_html_e( 'Load Existing Client Apps', 'apiclay' ); ?>
						</button>
						<span id="apiclay-mcp-apps-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
					</div>
					<div id="apiclay-mcp-apps-output" class="apiclay-mcp-results"></div>
				</div>

				<div class="apiclay-mcp-section">
					<h3><?php esc_html_e( '3. Test-Call an API Route or Client App (Uses Credits)', 'apiclay' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Test a route with your Client App permissions and limits enforced, or call a route directly with your server-side API key. Successful calls use credits; failed calls are refunded.', 'apiclay' ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="apiclay-mcp-call-app-id"><?php esc_html_e( 'Client App ID (for Client App test)', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay-mcp-call-app-id" class="regular-text" value="<?php echo esc_attr( $settings['client_app_id'] ); ?>" placeholder="app_..." />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay-mcp-call-vendor"><?php esc_html_e( 'Vendor username', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay-mcp-call-vendor" class="regular-text" placeholder="recipeapi" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay-mcp-call-path"><?php esc_html_e( 'Route path', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay-mcp-call-path" class="regular-text" placeholder="/search" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay-mcp-call-method"><?php esc_html_e( 'HTTP method', 'apiclay' ); ?></label></th>
							<td>
								<select id="apiclay-mcp-call-method">
									<option value="GET">GET</option>
									<option value="POST">POST</option>
									<option value="PUT">PUT</option>
									<option value="PATCH">PATCH</option>
									<option value="DELETE">DELETE</option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay-mcp-call-query"><?php esc_html_e( 'Query parameters (JSON or key=value)', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay-mcp-call-query" class="large-text code" placeholder='{"q":"paneer"}' />
							</td>
						</tr>
						<tr id="apiclay-mcp-call-body-row" class="apiclay-hidden">
							<th scope="row"><label for="apiclay-mcp-call-body"><?php esc_html_e( 'Request body (JSON)', 'apiclay' ); ?></label></th>
							<td>
								<textarea id="apiclay-mcp-call-body" rows="3" class="large-text code" placeholder='{"key":"value"}'></textarea>
								<p class="description"><?php esc_html_e( 'Optional JSON object for POST, PUT, PATCH, or DELETE calls. Leave empty for GET requests.', 'apiclay' ); ?></p>
							</td>
						</tr>
					</table>
					<div class="apiclay-actions-row">
						<button type="button" class="button button-secondary" id="apiclay-mcp-call-btn">
							<?php esc_html_e( 'Test as Client App (Uses Credits)', 'apiclay' ); ?>
						</button>
						<button type="button" class="button button-secondary" id="apiclay-mcp-direct-call-btn">
							<?php esc_html_e( 'Direct API Call (Uses Credits)', 'apiclay' ); ?>
						</button>
						<span id="apiclay-mcp-call-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
					</div>
					<div id="apiclay-mcp-call-output" class="apiclay-mcp-results"></div>
				</div>

				<div class="apiclay-mcp-section">
					<h3><?php esc_html_e( '4. Monitors & Websets (0 credits)', 'apiclay' ); ?></h3>
					<p class="description">
						<?php esc_html_e( 'View your scheduled route monitors and batch websets for 0 credits directly inside WordPress.', 'apiclay' ); ?>
					</p>
					<div class="apiclay-actions-row">
						<button type="button" class="button button-secondary" id="apiclay-mcp-monitors-btn">
							<?php esc_html_e( 'Load Monitors (0 credits)', 'apiclay' ); ?>
						</button>
						<button type="button" class="button button-secondary" id="apiclay-mcp-websets-btn">
							<?php esc_html_e( 'Load Websets (0 credits)', 'apiclay' ); ?>
						</button>
						<span id="apiclay-mcp-automation-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
					</div>
					<div id="apiclay-mcp-automation-output" class="apiclay-mcp-results"></div>
				</div>
			</div>
			<?php ApiClay_Tools::render_end(); ?>
		</div>
		<?php
	}
}
