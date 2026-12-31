<?php
/**
 * ApiClay Publisher Bridge - turn WordPress Custom Post Types & WooCommerce
 * products into a read-only, token-authenticated REST API ready to publish
 * directly to ApiClay via POST /v1/import and POST /v1/apis.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes selected published post types via a token-authenticated REST API and OpenAPI spec.
 */
class ApiClay_Publisher {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = 'apiclay/v1';

	/**
	 * Gateway client instance for 1-click POST /v1/import -> POST /v1/apis publishing.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Newly generated plaintext token shown once during this request.
	 *
	 * @var string
	 */
	private $newly_generated_token = '';

	/**
	 * Whether Publisher settings were saved during this request.
	 *
	 * @var bool
	 */
	private $settings_saved = false;

	/**
	 * Result of a 1-click publish to ApiClay during this request.
	 *
	 * @var array|null
	 */
	private $publish_result = null;

	/**
	 * Error message from a 1-click publish attempt during this request.
	 *
	 * @var string
	 */
	private $publish_error = '';

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client|null $client Optional gateway client instance.
	 */
	public function __construct( $client = null ) {
		$this->client = ( $client instanceof ApiClay_Client ) ? $client : new ApiClay_Client();
	}

	/**
	 * Return default Publisher Bridge settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'enabled'           => false,
			'token_hash'        => '',
			'token_prefix'      => '',
			'post_types'        => array( 'post' ),
			'max_per_page'      => 50,
			'include_meta_keys' => array(),
		);
	}

	/**
	 * Retrieve merged Publisher settings.
	 *
	 * @return array
	 */
	public function get_settings() {
		$saved = get_option( APICLAY_PUBLISHER_OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::default_settings() );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'register_submenu' ), 30 );
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Register the Publisher Bridge submenu page (capability: manage_options).
	 *
	 * @return void
	 */
	public function register_submenu() {
		add_submenu_page(
			'apiclay',
			__( 'ApiClay Publisher Bridge', 'apiclay' ),
			__( 'Publisher Bridge', 'apiclay' ),
			'manage_options',
			'apiclay-publisher',
			array( $this, 'render_publisher_page' )
		);
	}

	/**
	 * Register read-only, token-authenticated REST endpoints.
	 *
	 * @return void
	 */
	public function register_rest_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/export/(?P<post_type>[a-z0-9_-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_export_collection' ),
				'permission_callback' => array( $this, 'check_publisher_permission' ),
				'args'                => array(
					'post_type'      => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => array( $this, 'validate_post_type_param' ),
						'sanitize_callback' => 'sanitize_key',
					),
					'page'           => array(
						'type'              => 'integer',
						'default'           => 1,
						'validate_callback' => array( $this, 'validate_positive_int_param' ),
						'sanitize_callback' => 'absint',
					),
					'per_page'       => array(
						'type'              => 'integer',
						'default'           => 20,
						'validate_callback' => array( $this, 'validate_per_page_param' ),
						'sanitize_callback' => 'absint',
					),
					'search'         => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => array( $this, 'validate_search_param' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'orderby'        => array(
						'type'              => 'string',
						'default'           => 'date',
						'validate_callback' => array( $this, 'validate_orderby_param' ),
						'sanitize_callback' => 'sanitize_key',
					),
					'order'          => array(
						'type'              => 'string',
						'default'           => 'DESC',
						'validate_callback' => array( $this, 'validate_order_param' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'modified_after' => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => array( $this, 'validate_modified_after_param' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/export/(?P<post_type>[a-z0-9_-]+)/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_export_single' ),
				'permission_callback' => array( $this, 'check_publisher_permission' ),
				'args'                => array(
					'post_type' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => array( $this, 'validate_post_type_param' ),
						'sanitize_callback' => 'sanitize_key',
					),
					'id'        => array(
						'type'              => 'integer',
						'required'          => true,
						'validate_callback' => array( $this, 'validate_positive_int_param' ),
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/openapi',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_openapi_spec' ),
				'permission_callback' => array( $this, 'check_publisher_permission' ),
			)
		);
	}

	/**
	 * Validate post_type route argument format.
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public function validate_post_type_param( $param ) {
		return is_string( $param ) && (bool) preg_match( '/^[a-z0-9_-]{1,20}$/', $param );
	}

	/**
	 * Validate positive integer REST argument.
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public function validate_positive_int_param( $param ) {
		return is_numeric( $param ) && (int) $param >= 1;
	}

	/**
	 * Validate per_page REST argument (1..100).
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public function validate_per_page_param( $param ) {
		return is_numeric( $param ) && (int) $param >= 1 && (int) $param <= 100;
	}

	/**
	 * Validate search REST argument length.
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public function validate_search_param( $param ) {
		return is_string( $param ) && strlen( $param ) <= 200;
	}

	/**
	 * Validate orderby REST argument allowlist.
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public function validate_orderby_param( $param ) {
		return is_string( $param ) && in_array( strtolower( $param ), array( 'date', 'modified', 'title', 'id' ), true );
	}

	/**
	 * Validate order REST argument allowlist.
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public function validate_order_param( $param ) {
		return is_string( $param ) && in_array( strtoupper( $param ), array( 'ASC', 'DESC' ), true );
	}

	/**
	 * Validate optional ISO-8601 date prefix for modified_after.
	 *
	 * @param mixed $param Raw parameter value.
	 * @return bool
	 */
	public function validate_modified_after_param( $param ) {
		if ( ! is_string( $param ) ) {
			return false;
		}
		$trimmed = trim( $param );
		return '' === $trimmed || (bool) preg_match( '/^\d{4}-\d{2}-\d{2}(?:[T\s]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $trimmed );
	}

	/**
	 * Verify constant-time Bearer or X-ApiClay-Publisher-Token header authentication.
	 *
	 * Explicitly fails closed when disabled or unconfigured, and never accepts tokens
	 * via query string parameters.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return true|WP_Error
	 */
	public function check_publisher_permission( $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['enabled'] ) || empty( $settings['token_hash'] ) ) {
			return new WP_Error(
				'apiclay_publisher_disabled',
				__( 'ApiClay Publisher Bridge is disabled or not yet configured.', 'apiclay' ),
				array( 'status' => 403 )
			);
		}

		$provided = $this->extract_request_token( $request );
		if ( '' === $provided ) {
			return new WP_Error(
				'apiclay_publisher_unauthorized',
				__( 'Missing publisher authentication token. Send Authorization: Bearer <token> or X-ApiClay-Publisher-Token.', 'apiclay' ),
				array( 'status' => 401 )
			);
		}

		$computed_hash = hash( 'sha256', $provided );
		if ( ! hash_equals( (string) $settings['token_hash'], $computed_hash ) ) {
			return new WP_Error(
				'apiclay_publisher_unauthorized',
				__( 'Invalid publisher authentication token.', 'apiclay' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Extract token strictly from HTTP headers (Authorization Bearer or X-ApiClay-Publisher-Token).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return string
	 */
	private function extract_request_token( $request ) {
		$auth = trim( (string) $request->get_header( 'authorization' ) );
		if ( '' !== $auth && preg_match( '/^Bearer\s+(\S+)$/i', $auth, $m ) ) {
			return trim( $m[1] );
		}

		$custom = trim( (string) $request->get_header( 'x_apiclay_publisher_token' ) );
		if ( '' !== $custom ) {
			return $custom;
		}

		return '';
	}

	/**
	 * Build a fresh plaintext token alongside its SHA-256 hash and display prefix without writing options.
	 *
	 * @return array{token:string,hash:string,prefix:string}
	 */
	private function generate_token_material() {
		$random_hex = bin2hex( random_bytes( 24 ) );
		$token      = 'acpub_' . $random_hex;
		return array(
			'token'  => $token,
			'hash'   => hash( 'sha256', $token ),
			'prefix' => substr( $token, 0, 12 ) . '••••••••',
		);
	}

	/**
	 * Generate and persist a new publisher token (SHA-256 hash stored; raw token returned once).
	 *
	 * @return string Newly generated plaintext token.
	 */
	public function rotate_token() {
		$material = $this->generate_token_material();
		$settings = $this->get_settings();

		$settings['token_hash']   = $material['hash'];
		$settings['token_prefix'] = $material['prefix'];

		update_option( APICLAY_PUBLISHER_OPTION_KEY, $settings, false );
		return $material['token'];
	}

	/**
	 * Handle admin form actions for saving Publisher settings and rotating tokens.
	 *
	 * @return void
	 */
	public function handle_admin_actions() {
		if ( isset( $_POST['apiclay_publisher_publish_apiclay'] ) ) {
			check_admin_referer( 'apiclay_publisher_publish', 'apiclay_publisher_publish_nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to publish this site to ApiClay.', 'apiclay' ), 403 );
			}

			$is_active_raw = isset( $_POST['apiclay_listing_is_active'] ) ? sanitize_key( wp_unslash( $_POST['apiclay_listing_is_active'] ) ) : '0';
			$result        = $this->publish_to_apiclay(
				array(
					'name'                => isset( $_POST['apiclay_listing_name'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_listing_name'] ) ) : '',
					'short_title'         => isset( $_POST['apiclay_listing_short_title'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_listing_short_title'] ) ) : '',
					'version'             => isset( $_POST['apiclay_listing_version'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_listing_version'] ) ) : '1.0',
					'about'               => isset( $_POST['apiclay_listing_about'] ) ? sanitize_textarea_field( wp_unslash( $_POST['apiclay_listing_about'] ) ) : '',
					'category'            => isset( $_POST['apiclay_listing_category'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_listing_category'] ) ) : '',
					'tags'                => isset( $_POST['apiclay_listing_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_listing_tags'] ) ) : '',
					'pay_as_you_go_price' => isset( $_POST['apiclay_listing_price'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_listing_price'] ) ) : '0.01',
					'status'              => isset( $_POST['apiclay_listing_status'] ) ? sanitize_key( wp_unslash( $_POST['apiclay_listing_status'] ) ) : '',
					'is_active'           => ( '1' === $is_active_raw || 'true' === $is_active_raw ),
					'proxy_visibility'      => isset( $_POST['apiclay_listing_proxy_visibility'] ) ? sanitize_key( wp_unslash( $_POST['apiclay_listing_proxy_visibility'] ) ) : 'public',
					'proxy_type'            => isset( $_POST['apiclay_listing_proxy_type'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['apiclay_listing_proxy_type'] ) ) ) : 'residential',
					'proxy_country'         => isset( $_POST['apiclay_listing_proxy_country'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_listing_proxy_country'] ) ) : '',
					'proxy_cap_bytes'       => isset( $_POST['apiclay_listing_proxy_cap_bytes'] ) ? absint( wp_unslash( $_POST['apiclay_listing_proxy_cap_bytes'] ) ) : ApiClay_Client::DEFAULT_PROXY_CAP_BYTES,
					'custom_proxy_hostname' => isset( $_POST['apiclay_listing_proxy_hostname'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['apiclay_listing_proxy_hostname'] ) ) ) : '',
					'custom_proxy_username' => isset( $_POST['apiclay_listing_proxy_username'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['apiclay_listing_proxy_username'] ) ) ) : '',
					// Preserve raw proxy password (validated for control characters in publish_to_apiclay) and raw legacy proxy JSON (decoded via json_decode).
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					'custom_proxy_password' => isset( $_POST['apiclay_listing_proxy_password'] ) ? (string) wp_unslash( $_POST['apiclay_listing_proxy_password'] ) : '',
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					'custom_proxy'          => isset( $_POST['apiclay_listing_custom_proxy'] ) ? trim( (string) wp_unslash( $_POST['apiclay_listing_custom_proxy'] ) ) : '',
					'publisher_token'       => isset( $_POST['apiclay_listing_publisher_token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['apiclay_listing_publisher_token'] ) ) ) : '',
					'rotate_token'          => ! empty( $_POST['apiclay_listing_rotate_token'] ),
				)
			);

			if ( is_wp_error( $result ) ) {
				$this->publish_error = $result->get_error_message();
			} else {
				$this->publish_result = array(
					'route_count'    => $result['route_count'],
					'listing_status' => $result['listing_status'],
					'is_active'      => $result['is_active'],
					'data'           => is_array( $result['data'] ) ? array_intersect_key( $result['data'], array_flip( array( 'username', 'warnings' ) ) ) : array(),
				);
				$this->redirect_after_success();
			}
			return;
		}

		if ( isset( $_POST['apiclay_publisher_rotate_token'] ) ) {
			check_admin_referer( 'apiclay_publisher_rotate', 'apiclay_publisher_rotate_nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to manage Publisher Bridge settings.', 'apiclay' ), 403 );
			}
			$this->newly_generated_token = $this->rotate_token();
			return;
		}

		if ( isset( $_POST['apiclay_publisher_save'] ) ) {
			check_admin_referer( 'apiclay_publisher_save', 'apiclay_publisher_save_nonce' );
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'You do not have permission to manage Publisher Bridge settings.', 'apiclay' ), 403 );
			}

			$existing   = $this->get_settings();
			$available  = array_keys( $this->get_exportable_post_types() );
			$raw_types  = isset( $_POST['apiclay_post_types'] ) && is_array( $_POST['apiclay_post_types'] )
				? array_map( 'sanitize_key', wp_unslash( $_POST['apiclay_post_types'] ) )
				: array();
			$clean_types = array_values( array_intersect( $raw_types, $available ) );

			$max_per_page = isset( $_POST['apiclay_max_per_page'] ) ? absint( wp_unslash( $_POST['apiclay_max_per_page'] ) ) : 50;
			$max_per_page = max( 1, min( 100, $max_per_page ) );

			$raw_meta   = isset( $_POST['apiclay_include_meta_keys'] ) ? sanitize_textarea_field( wp_unslash( $_POST['apiclay_include_meta_keys'] ) ) : '';
			$meta_lines = preg_split( '/[\r\n,]+/', $raw_meta );
			$clean_meta = array();
			foreach ( $meta_lines as $key ) {
				$k = sanitize_key( trim( $key ) );
				// Never allow private/internal meta keys starting with "_" to prevent secret/PII exposure.
				if ( '' !== $k && 0 !== strpos( $k, '_' ) ) {
					$clean_meta[] = $k;
				}
			}

			$existing['enabled']           = ! empty( $_POST['apiclay_publisher_enabled'] );
			$existing['post_types']        = $clean_types;
			$existing['max_per_page']      = $max_per_page;
			$existing['include_meta_keys'] = array_values( array_unique( $clean_meta ) );

			if ( $existing['enabled'] && empty( $existing['token_hash'] ) ) {
				$this->newly_generated_token = $this->rotate_token();
				$updated                     = $this->get_settings();
				$existing['token_hash']      = $updated['token_hash'];
				$existing['token_prefix']    = $updated['token_prefix'];
			}

			update_option( APICLAY_PUBLISHER_OPTION_KEY, $existing, false );
			$this->settings_saved = true;
			$this->redirect_after_success();
		}
	}

	/**
	 * Redirect after a successful form so that reloading the page does not repeat it.
	 *
	 * A new Publisher token is shown on this page only and must not be saved in the database,
	 * so in that case there is no redirect and admin.js keeps a reload from repeating the form.
	 *
	 * @return void
	 */
	private function redirect_after_success() {
		if ( '' !== $this->newly_generated_token ) {
			return;
		}
		set_transient(
			'apiclay_publisher_notice_' . get_current_user_id(),
			array(
				'settings_saved' => $this->settings_saved,
				'publish_result' => $this->publish_result,
			),
			60
		);
		wp_safe_redirect( admin_url( 'admin.php?page=apiclay-publisher' ) );
		exit;
	}

	/**
	 * REST callback: GET /wp-json/apiclay/v1/export/<post_type>
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_export_collection( $request ) {
		$settings  = $this->get_settings();
		$post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );

		if ( ! $this->is_post_type_enabled( $post_type, $settings ) ) {
			return new WP_Error(
				'apiclay_post_type_not_enabled',
				__( 'Requested post type is not enabled for ApiClay Publisher export.', 'apiclay' ),
				array( 'status' => 404 )
			);
		}

		$max_per_page = max( 1, min( 100, absint( $settings['max_per_page'] ) ) );
		$per_page     = absint( $request->get_param( 'per_page' ) );
		$per_page     = $per_page > 0 ? min( $max_per_page, $per_page ) : min( 20, $max_per_page );
		$page         = max( 1, absint( $request->get_param( 'page' ) ) );

		$orderby = sanitize_key( (string) $request->get_param( 'orderby' ) );
		$orderby_map = array(
			'date'     => 'date',
			'modified' => 'modified',
			'title'    => 'title',
			'id'       => 'ID',
		);
		$orderby = isset( $orderby_map[ $orderby ] ) ? $orderby_map[ $orderby ] : 'date';

		$order = strtoupper( sanitize_text_field( (string) $request->get_param( 'order' ) ) );
		if ( 'ASC' !== $order && 'DESC' !== $order ) {
			$order = 'DESC';
		}

		$query_args = array(
			'post_type'      => $post_type,
			'post_status'    => 'publish',
			'has_password'   => false,
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => $orderby,
			'order'          => $order,
			'no_found_rows'  => false,
		);

		$search = trim( sanitize_text_field( (string) $request->get_param( 'search' ) ) );
		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		$modified_after = trim( sanitize_text_field( (string) $request->get_param( 'modified_after' ) ) );
		if ( '' !== $modified_after && preg_match( '/^\d{4}-\d{2}-\d{2}/', $modified_after ) ) {
			$query_args['date_query'] = array(
				array(
					'column' => 'post_modified_gmt',
					'after'  => $modified_after,
				),
			);
		}

		$query = new WP_Query( $query_args );
		$items = array();

		if ( is_array( $query->posts ) ) {
			foreach ( $query->posts as $post ) {
				if ( ! empty( $post->post_password ) || 'publish' !== $post->post_status ) {
					continue;
				}
				$items[] = $this->serialize_post( $post, $settings );
			}
		}

		$total       = isset( $query->found_posts ) ? (int) $query->found_posts : count( $items );
		$total_pages = isset( $query->max_num_pages ) ? (int) $query->max_num_pages : 1;

		$response = new WP_REST_Response(
			array(
				'post_type'   => $post_type,
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => $total,
				'total_pages' => $total_pages,
				'items'       => $items,
			),
			200
		);
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * REST callback: GET /wp-json/apiclay/v1/export/<post_type>/<id>
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rest_export_single( $request ) {
		$settings  = $this->get_settings();
		$post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );
		$post_id   = absint( $request->get_param( 'id' ) );

		if ( ! $this->is_post_type_enabled( $post_type, $settings ) ) {
			return new WP_Error(
				'apiclay_post_type_not_enabled',
				__( 'Requested post type is not enabled for ApiClay Publisher export.', 'apiclay' ),
				array( 'status' => 404 )
			);
		}

		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== $post_type || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return new WP_Error(
				'apiclay_item_not_found',
				__( 'Published item not found.', 'apiclay' ),
				array( 'status' => 404 )
			);
		}

		$response = new WP_REST_Response( $this->serialize_post( $post, $settings ), 200 );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * REST callback: GET /wp-json/apiclay/v1/openapi
	 *
	 * Generates a valid OpenAPI 3.0.3 document ready to paste into ApiClay's
	 * OpenAPI or Custom HTTP API publisher wizard.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_openapi_spec() {
		$response = new WP_REST_Response( $this->build_openapi_spec(), 200 );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}

	/**
	 * Build the OpenAPI 3.0.3 schema array for enabled post types.
	 *
	 * @return array
	 */
	public function build_openapi_spec() {
		$settings   = $this->get_settings();
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array();
		$max_limit  = max( 1, min( 100, absint( $settings['max_per_page'] ) ) );
		$paths      = array();

		foreach ( $post_types as $cpt ) {
			$slug = sanitize_key( (string) $cpt );
			if ( '' === $slug ) {
				continue;
			}

			$paths[ '/export/' . $slug ] = array(
				'get' => array(
					'operationId' => 'list_' . $slug,
					'summary'     => sprintf( 'List published %s items', $slug ),
					'parameters'  => array(
						array(
							'name'   => 'page',
							'in'     => 'query',
							'schema' => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
						),
						array(
							'name'   => 'per_page',
							'in'     => 'query',
							'schema' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => $max_limit, 'default' => min( 20, $max_limit ) ),
						),
						array(
							'name'   => 'search',
							'in'     => 'query',
							'schema' => array( 'type' => 'string' ),
						),
						array(
							'name'   => 'modified_after',
							'in'     => 'query',
							'schema' => array( 'type' => 'string', 'format' => 'date-time' ),
						),
					),
					'responses'   => array(
						'200' => array(
							'description' => 'Paginated list of published items.',
							'content'     => array(
								'application/json' => array(
									'schema' => array(
										'type'       => 'object',
										'properties' => array(
											'post_type'   => array( 'type' => 'string' ),
											'page'        => array( 'type' => 'integer' ),
											'per_page'    => array( 'type' => 'integer' ),
											'total'       => array( 'type' => 'integer' ),
											'total_pages' => array( 'type' => 'integer' ),
											'items'       => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
										),
									),
								),
							),
						),
						'401' => array( 'description' => 'Unauthorized' ),
					),
				),
			);

			$paths[ '/export/' . $slug . '/{id}' ] = array(
				'get' => array(
					'operationId' => 'get_' . $slug,
					'summary'     => sprintf( 'Get a single published %s item by ID', $slug ),
					'parameters'  => array(
						array(
							'name'     => 'id',
							'in'       => 'path',
							'required' => true,
							'schema'   => array( 'type' => 'integer', 'minimum' => 1 ),
						),
					),
					'responses'   => array(
						'200' => array(
							'description' => 'Published item object.',
							'content'     => array(
								'application/json' => array(
									'schema' => array( 'type' => 'object' ),
								),
							),
						),
						'404' => array( 'description' => 'Item not found' ),
					),
				),
			);
		}

		return array(
			'openapi'    => '3.0.3',
			'info'       => array(
				'title'       => get_bloginfo( 'name' ) . ' - ApiClay Publisher API',
				'version'     => APICLAY_VERSION,
				'description' => 'Read-only WordPress content and product API exported via the ApiClay Publisher Bridge.',
			),
			'servers'    => array(
				array(
					'url' => untrailingslashit( rest_url( self::REST_NAMESPACE ) ),
				),
			),
			'components' => array(
				'securitySchemes' => array(
					'bearerAuth' => array(
						'type'   => 'http',
						'scheme' => 'bearer',
					),
				),
			),
			'security'   => array(
				array( 'bearerAuth' => array() ),
			),
			'paths'      => $paths,
		);
	}

	/**
	 * Serialize a published WordPress post or WooCommerce product into clean public JSON.
	 *
	 * @param WP_Post $post     Published post object.
	 * @param array   $settings Publisher settings.
	 * @return array
	 */
	private function serialize_post( $post, $settings ) {
		$item = array(
			'id'           => (int) $post->ID,
			'type'         => (string) $post->post_type,
			'slug'         => (string) $post->post_name,
			'title'        => wp_strip_all_tags( (string) get_the_title( $post ) ),
			'excerpt'      => wp_strip_all_tags( (string) $post->post_excerpt ),
			'content_text' => trim( wp_strip_all_tags( (string) $post->post_content ) ),
			'permalink'    => (string) get_permalink( $post ),
			'date_gmt'     => (string) $post->post_date_gmt,
			'modified_gmt' => (string) $post->post_modified_gmt,
		);

		$thumb = function_exists( 'get_the_post_thumbnail_url' ) ? get_the_post_thumbnail_url( $post, 'full' ) : '';
		if ( is_string( $thumb ) && '' !== $thumb ) {
			$item['featured_image'] = esc_url_raw( $thumb );
		}

		// Include public WooCommerce product fields when exporting WooCommerce products.
		if ( 'product' === $post->post_type && class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product ) {
				$item['woocommerce'] = array(
					'sku'           => method_exists( $product, 'get_sku' ) ? (string) $product->get_sku() : '',
					'price'         => method_exists( $product, 'get_price' ) ? (string) $product->get_price() : '',
					'regular_price' => method_exists( $product, 'get_regular_price' ) ? (string) $product->get_regular_price() : '',
					'sale_price'    => method_exists( $product, 'get_sale_price' ) ? (string) $product->get_sale_price() : '',
					'currency'      => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
					'stock_status'  => method_exists( $product, 'get_stock_status' ) ? (string) $product->get_stock_status() : '',
					'in_stock'      => method_exists( $product, 'is_in_stock' ) ? (bool) $product->is_in_stock() : false,
					'on_sale'       => method_exists( $product, 'is_on_sale' ) ? (bool) $product->is_on_sale() : false,
				);
			}
		}

		// Explicitly allowlisted non-private custom fields only.
		if ( ! empty( $settings['include_meta_keys'] ) && is_array( $settings['include_meta_keys'] ) ) {
			$meta_out = array();
			foreach ( $settings['include_meta_keys'] as $key ) {
				$clean_key = sanitize_key( (string) $key );
				if ( '' === $clean_key || 0 === strpos( $clean_key, '_' ) ) {
					continue;
				}
				$val = get_post_meta( $post->ID, $clean_key, true );
				if ( '' !== $val && null !== $val ) {
					$meta_out[ $clean_key ] = $val;
				}
			}
			if ( ! empty( $meta_out ) ) {
				$item['meta'] = $meta_out;
			}
		}

		/**
		 * Filter each serialized Publisher Bridge item before returning JSON.
		 *
		 * @param array   $item Serialized item payload.
		 * @param WP_Post $post Source post object.
		 */
		return apply_filters( 'apiclay_publisher_serialize_item', $item, $post );
	}

	/**
	 * Check whether a post type is explicitly enabled in Publisher settings.
	 *
	 * @param string $post_type Post type slug.
	 * @param array  $settings  Publisher settings.
	 * @return bool
	 */
	private function is_post_type_enabled( $post_type, $settings ) {
		if ( empty( $settings['post_types'] ) || ! is_array( $settings['post_types'] ) ) {
			return false;
		}
		return in_array( $post_type, $settings['post_types'], true );
	}

	/**
	 * Return public post types eligible for read-only export (including WooCommerce products).
	 *
	 * @return array Map of post_type => label.
	 */
	private function get_exportable_post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		$out   = array();

		if ( is_array( $types ) ) {
			foreach ( $types as $slug => $obj ) {
				if ( 'attachment' === $slug ) {
					continue;
				}
				$out[ $slug ] = isset( $obj->labels->name ) ? (string) $obj->labels->name : $slug;
			}
		}

		if ( empty( $out ) ) {
			$out['post'] = __( 'Posts', 'apiclay' );
			$out['page'] = __( 'Pages', 'apiclay' );
		}

		return $out;
	}

	/**
	 * Convert route drafts from POST /v1/import (kind: "openapi") into custom_http_routes
	 * ready for POST /v1/apis, sealing the WordPress Publisher Bearer token as a private header.
	 *
	 * @param array  $drafts     Route drafts returned by POST /v1/import.
	 * @param string $token      Plaintext Publisher Bearer token to seal privately in ApiClay.
	 * @param array  $proxy_spec Route proxy object ({visibility: "public"|"apiclay"|"private", ...}).
	 * @return array|WP_Error
	 */
	public function build_custom_http_routes_from_drafts( $drafts, $token, $proxy_spec ) {
		if ( ! is_array( $drafts ) || empty( $drafts ) ) {
			return new WP_Error( 'apiclay_empty_drafts', __( 'ApiClay /v1/import returned no route drafts from your OpenAPI specification.', 'apiclay' ) );
		}
		if ( ! is_string( $token ) || '' === trim( $token ) ) {
			return new WP_Error( 'apiclay_missing_publisher_token', __( 'Enter a valid Publisher token. ApiClay needs it to read your site.', 'apiclay' ) );
		}

		$routes = array();
		foreach ( $drafts as $draft ) {
			if ( ! is_array( $draft ) ) {
				continue;
			}

			$upstream_url = '';
			if ( ! empty( $draft['url'] ) && is_string( $draft['url'] ) ) {
				$upstream_url = trim( $draft['url'] );
			} elseif ( ! empty( $draft['upstream_url'] ) && is_string( $draft['upstream_url'] ) ) {
				$upstream_url = trim( $draft['upstream_url'] );
			}
			if ( '' === $upstream_url ) {
				continue;
			}

			$method = ! empty( $draft['method'] ) ? strtoupper( trim( (string) $draft['method'] ) ) : 'GET';
			$name   = ! empty( $draft['name'] ) ? trim( sanitize_text_field( (string) $draft['name'] ) ) : $method . ' route';
			$path   = ! empty( $draft['playground_path'] ) ? '/' . ltrim( trim( (string) $draft['playground_path'] ), '/' ) : '/export';

			$headers = array(
				array(
					'key'        => 'Authorization',
					'visibility' => 'private',
					'value'      => 'Bearer ' . $token,
					'required'   => true,
				),
				array(
					'key'        => 'Accept',
					'visibility' => 'private',
					'value'      => 'application/json',
					'required'   => true,
				),
			);

			$query_params = array();
			if ( ! empty( $draft['query_params'] ) && is_array( $draft['query_params'] ) ) {
				foreach ( $draft['query_params'] as $qp ) {
					if ( ! is_array( $qp ) || empty( $qp['key'] ) ) {
						continue;
					}
					$raw_type = isset( $qp['type'] ) ? strtolower( (string) $qp['type'] ) : 'string';
					if ( 'integer' === $raw_type ) {
						$raw_type = 'number';
					}
					if ( ! in_array( $raw_type, array( 'string', 'number', 'boolean', 'array', 'object' ), true ) ) {
						$raw_type = 'string';
					}
					$row = array(
						'key'        => sanitize_text_field( (string) $qp['key'] ),
						'visibility' => 'public',
						'value'      => '',
						'required'   => ! empty( $qp['required'] ),
						'type'       => $raw_type,
					);
					if ( ! empty( $qp['description'] ) && is_string( $qp['description'] ) ) {
						$row['description'] = sanitize_text_field( $qp['description'] );
					}
					$query_params[] = $row;
				}
			}

			$path_params = array();
			if ( ! empty( $draft['path_params'] ) && is_array( $draft['path_params'] ) ) {
				foreach ( $draft['path_params'] as $pp ) {
					if ( ! is_array( $pp ) || empty( $pp['key'] ) ) {
						continue;
					}
					$pp_row = array(
						'key'        => sanitize_text_field( (string) $pp['key'] ),
						'visibility' => 'public',
						'required'   => true,
					);
					if ( ! empty( $pp['description'] ) && is_string( $pp['description'] ) ) {
						$pp_row['description'] = sanitize_text_field( $pp['description'] );
					}
					$path_params[] = $pp_row;
				}
			}

			$route = array(
				'name'            => $name,
				'method'          => $method,
				'playground_path' => $path,
				'upstream_url'    => $upstream_url,
				'headers'         => $headers,
				'query_params'    => $query_params,
				'body_mode'       => 'fields',
				'proxy'           => $proxy_spec,
			);
			if ( ! empty( $path_params ) ) {
				$route['path_params'] = $path_params;
			}

			$routes[] = $route;
		}

		if ( empty( $routes ) ) {
			return new WP_Error( 'apiclay_empty_routes', __( 'No valid custom HTTP routes could be constructed from the imported OpenAPI drafts.', 'apiclay' ) );
		}

		return $routes;
	}

	/**
	 * Build and validate a route proxy specification object for POST /v1/apis.
	 *
	 * @param array $input Publish form input array.
	 * @return array|WP_Error
	 */
	private function build_listing_proxy_spec( $input ) {
		$vis = isset( $input['proxy_visibility'] ) ? strtolower( trim( (string) $input['proxy_visibility'] ) ) : 'public';
		if ( '' === $vis ) {
			$vis = 'public';
		}

		if ( 'public' === $vis ) {
			return array( 'visibility' => 'public' );
		}

		if ( 'apiclay' === $vis ) {
			$ptype = isset( $input['proxy_type'] ) ? trim( (string) $input['proxy_type'] ) : 'residential';
			if ( '' === $ptype ) {
				$ptype = 'residential';
			} elseif ( preg_match( '/[\x00-\x1f\x7f]/', $ptype ) ) {
				return new WP_Error( 'apiclay_invalid_proxy', __( 'ApiClay route proxy pool must not contain control characters.', 'apiclay' ) );
			}
			$cap  = isset( $input['proxy_cap_bytes'] ) ? absint( $input['proxy_cap_bytes'] ) : ApiClay_Client::DEFAULT_PROXY_CAP_BYTES;
			$spec = array(
				'visibility' => 'apiclay',
				'type'       => $ptype,
				'cap_bytes'  => $cap > 0 ? $cap : ApiClay_Client::DEFAULT_PROXY_CAP_BYTES,
			);
			$country = isset( $input['proxy_country'] ) ? strtoupper( trim( (string) $input['proxy_country'] ) ) : '';
			if ( '' !== $country && ! preg_match( '/[\x00-\x20\x7f]/', $country ) ) {
				$spec['country'] = $country;
			}
			return $spec;
		}

		if ( 'private' === $vis ) {
			$hostname = isset( $input['custom_proxy_hostname'] ) ? trim( (string) $input['custom_proxy_hostname'] ) : '';
			$username = isset( $input['custom_proxy_username'] ) ? trim( (string) $input['custom_proxy_username'] ) : '';
			$password = isset( $input['custom_proxy_password'] ) ? (string) $input['custom_proxy_password'] : '';

			// Backwards-compatible fallback if a programmatic caller passed legacy JSON in custom_proxy.
			if ( '' === $hostname && isset( $input['custom_proxy'] ) && '' !== trim( (string) $input['custom_proxy'] ) ) {
				$dec = json_decode( trim( (string) $input['custom_proxy'] ), true );
				if ( is_array( $dec ) ) {
					$hostname = isset( $dec['hostname'] ) && is_string( $dec['hostname'] ) ? trim( $dec['hostname'] ) : '';
					$username = isset( $dec['username'] ) && is_string( $dec['username'] ) ? trim( $dec['username'] ) : '';
					$password = isset( $dec['password'] ) && is_string( $dec['password'] ) ? $dec['password'] : '';
				}
			}

			$valid_host = ApiClay_Client::validate_proxy_host_port( $hostname );
			if ( is_wp_error( $valid_host ) ) {
				return $valid_host;
			}
			if ( '' === $username ) {
				return new WP_Error( 'apiclay_invalid_proxy', __( 'Private route proxy requires a proxy username.', 'apiclay' ) );
			}
			if ( '' === trim( $password ) ) {
				return new WP_Error( 'apiclay_invalid_proxy', __( 'Private route proxy requires a proxy password.', 'apiclay' ) );
			}
			if ( preg_match( '/[\x00-\x1f\x7f]/', $username ) || preg_match( '/[\x00-\x1f\x7f]/', $password ) ) {
				return new WP_Error( 'apiclay_invalid_proxy', __( 'Private route proxy credentials must not contain control characters.', 'apiclay' ) );
			}

			return array(
				'visibility' => 'private',
				'value'      => array(
					'hostname' => $valid_host,
					'username' => sanitize_text_field( $username ),
					'password' => $password,
				),
			);
		}

		return array( 'visibility' => $vis );
	}

	/**
	 * One-click publish the WordPress Publisher Bridge OpenAPI spec directly to ApiClay:
	 *   1. POST /v1/import (kind: "openapi") with the generated OpenAPI 3.0.3 JSON
	 *   2. Seal the WordPress Publisher Bearer token into each route's private headers
	 *   3. POST /v1/apis (datasource_type: "custom_http_api") with explicit status & is_active
	 *
	 * Solves the 401 issue where ApiClay's unauthenticated Swagger URL fetcher cannot read
	 * token-protected /wp-json/apiclay/v1/openapi endpoints.
	 *
	 * @param array $input User-submitted listing configuration.
	 * @return array|WP_Error
	 */
	public function publish_to_apiclay( $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'apiclay_forbidden', __( 'You do not have permission to publish to ApiClay.', 'apiclay' ) );
		}

		$settings = $this->get_settings();
		if ( empty( $settings['enabled'] ) ) {
			return new WP_Error( 'apiclay_publisher_disabled', __( 'Enable and save the Publisher Bridge above before publishing to ApiClay.', 'apiclay' ) );
		}
		if ( empty( $settings['post_types'] ) || ! is_array( $settings['post_types'] ) ) {
			return new WP_Error( 'apiclay_no_post_types', __( 'Select at least one exported post type before publishing to ApiClay.', 'apiclay' ) );
		}

		$input  = is_array( $input ) ? $input : array();
		$status = isset( $input['status'] ) ? strtolower( trim( (string) $input['status'] ) ) : '';
		if ( '' === $status ) {
			return new WP_Error( 'apiclay_invalid_listing_status', __( 'Choose a listing visibility status (e.g. private or public).', 'apiclay' ) );
		}
		if ( ! array_key_exists( 'is_active', $input ) || ! is_bool( $input['is_active'] ) ) {
			return new WP_Error( 'apiclay_invalid_listing_active', __( 'Choose whether to save a draft or publish now.', 'apiclay' ) );
		}

		$name        = isset( $input['name'] ) ? trim( sanitize_text_field( (string) $input['name'] ) ) : '';
		$short_title = isset( $input['short_title'] ) ? trim( sanitize_text_field( (string) $input['short_title'] ) ) : '';
		$version     = isset( $input['version'] ) ? trim( sanitize_text_field( (string) $input['version'] ) ) : '1.0';
		$about       = isset( $input['about'] ) ? trim( sanitize_textarea_field( (string) $input['about'] ) ) : '';
		$category    = isset( $input['category'] ) ? trim( sanitize_text_field( (string) $input['category'] ) ) : '';

		if ( '' === $name ) {
			return new WP_Error( 'apiclay_invalid_listing', __( 'API Name is required.', 'apiclay' ) );
		}
		if ( '' === $short_title ) {
			return new WP_Error( 'apiclay_invalid_listing', __( 'Short Title is required.', 'apiclay' ) );
		}
		if ( '' === $version ) {
			$version = '1.0';
		}
		if ( '' === $about ) {
			return new WP_Error( 'apiclay_invalid_listing', __( 'API Description (about) is required.', 'apiclay' ) );
		}
		if ( '' === $category ) {
			return new WP_Error( 'apiclay_invalid_listing', __( 'Category is required (use an existing ApiClay category such as Business, Data, or Ecommerce).', 'apiclay' ) );
		}

		$raw_tags   = isset( $input['tags'] ) ? $input['tags'] : array();
		$tags_list  = is_array( $raw_tags ) ? $raw_tags : preg_split( '/[\r\n,]+/', (string) $raw_tags );
		$clean_tags = array();
		foreach ( $tags_list as $t ) {
			$tag = trim( sanitize_text_field( (string) $t ) );
			if ( '' !== $tag ) {
				$clean_tags[] = $tag;
			}
		}
		$clean_tags = array_values( array_unique( $clean_tags ) );
		if ( empty( $clean_tags ) ) {
			return new WP_Error( 'apiclay_invalid_tags', __( 'Enter at least one tag (comma-separated).', 'apiclay' ) );
		}

		$raw_price = isset( $input['pay_as_you_go_price'] ) ? $input['pay_as_you_go_price'] : '';
		if ( is_bool( $raw_price ) || ! is_numeric( $raw_price ) || ! is_finite( (float) $raw_price ) || (float) $raw_price < 0 ) {
			return new WP_Error( 'apiclay_invalid_price', __( 'Pay-as-you-go price must be a non-negative credit amount.', 'apiclay' ) );
		}
		$price = (float) $raw_price;

		$proxy_spec = $this->build_listing_proxy_spec( $input );
		if ( is_wp_error( $proxy_spec ) ) {
			return $proxy_spec;
		}

		if ( '' === $this->client->get_api_key() ) {
			return new WP_Error(
				'apiclay_missing_api_key',
				__( 'Configure your server-side ApiClay API key in ApiClay > Settings before publishing.', 'apiclay' )
			);
		}

		// Validate token choice before calling ApiClay, without mutating stored token hash yet.
		$provided_token = isset( $input['publisher_token'] ) ? trim( (string) $input['publisher_token'] ) : '';
		$will_rotate    = false;

		if ( '' !== $provided_token ) {
			if ( empty( $settings['token_hash'] ) || ! hash_equals( (string) $settings['token_hash'], hash( 'sha256', $provided_token ) ) ) {
				return new WP_Error(
					'apiclay_token_mismatch',
					__( 'The provided Publisher Token does not match the active token hash stored in WordPress. Check the token or tick "Generate fresh token automatically".', 'apiclay' )
				);
			}
		} elseif ( ! empty( $input['rotate_token'] ) ) {
			$will_rotate = true;
		} else {
			return new WP_Error(
				'apiclay_missing_publisher_token',
				__( 'Paste your current Publisher Token or tick "Generate fresh token automatically" so that ApiClay can read your site. Buyers never see it.', 'apiclay' )
			);
		}

		$openapi_json = (string) wp_json_encode( $this->build_openapi_spec() );
		$import_resp  = $this->client->import_spec( $openapi_json, 'openapi' );
		if ( is_wp_error( $import_resp ) ) {
			return $import_resp;
		}

		$drafts = ( is_array( $import_resp['data'] ) && isset( $import_resp['data']['drafts'] ) && is_array( $import_resp['data']['drafts'] ) )
			? $import_resp['data']['drafts']
			: array();

		// Generate candidate token in memory and persist ONLY after POST /v1/apis succeeds,
		// avoiding any transient 401 race window for active buyers while publishing is in flight.
		$candidate_material = null;
		if ( $will_rotate ) {
			$candidate_material = $this->generate_token_material();
			$active_token       = $candidate_material['token'];
		} else {
			$active_token = $provided_token;
		}

		$routes = $this->build_custom_http_routes_from_drafts( $drafts, $active_token, $proxy_spec );
		if ( is_wp_error( $routes ) ) {
			return $routes;
		}

		$listing_payload = array(
			'name'                => $name,
			'short_title'         => $short_title,
			'version'             => $version,
			'about'               => $about,
			'category'            => $category,
			'tags'                => $clean_tags,
			'pay_as_you_go_price' => $price,
			'status'              => $status,
			'is_active'           => $input['is_active'],
			'datasource_type'     => 'custom_http_api',
			'custom_http_routes'  => $routes,
		);

		$create_resp = $this->client->create_api_listing( $listing_payload );
		if ( is_wp_error( $create_resp ) ) {
			return $create_resp;
		}

		$token_rotated = false;
		if ( is_array( $candidate_material ) ) {
			$updated                 = $this->get_settings();
			$updated['token_hash']   = $candidate_material['hash'];
			$updated['token_prefix'] = $candidate_material['prefix'];
			update_option( APICLAY_PUBLISHER_OPTION_KEY, $updated, false );
			$this->newly_generated_token = $candidate_material['token'];
			$token_rotated               = true;
		}

		return array(
			'ok'             => true,
			'status'         => isset( $create_resp['status'] ) ? (int) $create_resp['status'] : 200,
			'data'           => isset( $create_resp['data'] ) ? $create_resp['data'] : array(),
			'route_count'    => count( $routes ),
			'listing_status' => $status,
			'is_active'      => $input['is_active'],
			'token_rotated'  => $token_rotated,
		);
	}

	/**
	 * Render the Publisher Bridge admin page with one-click ApiClay publishing and manual setup instructions.
	 *
	 * @return void
	 */
	public function render_publisher_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'apiclay' ) );
		}

		$notice_key   = 'apiclay_publisher_notice_' . get_current_user_id();
		$saved_notice = get_transient( $notice_key );
		if ( is_array( $saved_notice ) ) {
			$this->settings_saved = $saved_notice['settings_saved'];
			$this->publish_result = $saved_notice['publish_result'];
			delete_transient( $notice_key );
		}

		$settings      = $this->get_settings();
		$post_types    = $this->get_exportable_post_types();
		$enabled_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array();
		$first_cpt     = ! empty( $enabled_types ) ? $enabled_types[0] : 'post';
		$export_url    = rest_url( self::REST_NAMESPACE . '/export/' . $first_cpt );
		$openapi_url   = rest_url( self::REST_NAMESPACE . '/openapi' );
		$has_token     = ! empty( $settings['token_hash'] );
		$sample_token  = '' !== $this->newly_generated_token ? $this->newly_generated_token : '<YOUR_PUBLISHER_TOKEN>';
		$curl_example  = sprintf(
			'curl -H "Authorization: Bearer %s" "%s"',
			$sample_token,
			$export_url
		);
		$curl_openapi  = sprintf(
			'curl -s -H "Authorization: Bearer %s" "%s"',
			$sample_token,
			$openapi_url
		);
		$site_name     = trim( (string) get_bloginfo( 'name' ) );
		if ( '' === $site_name ) {
			$site_name = 'WordPress Content API';
		}
		?>
		<div class="wrap apiclay-admin-wrap">
			<h1><?php esc_html_e( 'ApiClay Publisher Bridge', 'apiclay' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Turn selected WordPress Custom Post Types and WooCommerce Products into a read-only, token-authenticated REST API and publish them directly to ApiClay.', 'apiclay' ); ?>
			</p>

			<?php if ( ! is_ssl() ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'HTTPS is strongly recommended before connecting this site to ApiClay so your Publisher token stays encrypted in transit.', 'apiclay' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $this->settings_saved ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Publisher Bridge settings saved.', 'apiclay' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( '' !== $this->publish_error ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><strong><?php esc_html_e( 'Publish to ApiClay failed:', 'apiclay' ); ?></strong> <?php echo esc_html( $this->publish_error ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( is_array( $this->publish_result ) ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>
						<strong><?php esc_html_e( 'Published to ApiClay successfully!', 'apiclay' ); ?></strong>
						<?php
						printf(
							/* translators: 1: route count, 2: visibility status, 3: draft or live label. */
							esc_html__( 'Imported %1$d route(s) as a %2$s API listing (%3$s). Your token is stored privately.', 'apiclay' ),
							(int) $this->publish_result['route_count'],
							esc_html( (string) $this->publish_result['listing_status'] ),
							$this->publish_result['is_active'] ? esc_html__( 'Published / Active', 'apiclay' ) : esc_html__( 'Saved as Draft', 'apiclay' )
						);
						?>
						<?php if ( is_array( $this->publish_result['data'] ) && ! empty( $this->publish_result['data']['username'] ) ) : ?>
							<code><?php echo esc_html( (string) $this->publish_result['data']['username'] ); ?></code>
						<?php endif; ?>
					</p>
					<?php if ( is_array( $this->publish_result['data'] ) && ! empty( $this->publish_result['data']['warnings'] ) && is_array( $this->publish_result['data']['warnings'] ) ) : ?>
						<p><strong><?php esc_html_e( 'ApiClay warnings:', 'apiclay' ); ?></strong></p>
						<ul class="apiclay-mcp-list">
							<?php foreach ( $this->publish_result['data']['warnings'] as $warning_item ) : ?>
								<?php
								$warn_text = is_string( $warning_item )
									? $warning_item
									: ( is_array( $warning_item ) && ! empty( $warning_item['message'] ) ? (string) $warning_item['message'] : (string) wp_json_encode( $warning_item ) );
								?>
								<li><?php echo esc_html( $warn_text ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( '' !== $this->newly_generated_token ) : ?>
				<div class="notice notice-success">
					<p><strong><?php esc_html_e( 'New Publisher Token Generated (shown once, copy it now):', 'apiclay' ); ?></strong></p>
					<p>
						<code id="apiclay-new-publisher-token"><?php echo esc_html( $this->newly_generated_token ); ?></code>
						<button type="button" class="button button-small apiclay-copy-btn" data-copy-target="apiclay-new-publisher-token">
							<?php esc_html_e( 'Copy Token', 'apiclay' ); ?>
						</button>
					</p>
					<p class="description"><?php esc_html_e( 'Only a SHA-256 hash is stored in WordPress. If you lose this token, rotate it below.', 'apiclay' ); ?></p>
				</div>
			<?php endif; ?>

			<div class="apiclay-card">
				<h2><?php esc_html_e( '1. Export Configuration', 'apiclay' ); ?></h2>
				<form method="post" action="">
					<?php wp_nonce_field( 'apiclay_publisher_save', 'apiclay_publisher_save_nonce' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Enable Publisher Bridge', 'apiclay' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="apiclay_publisher_enabled" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> />
									<?php esc_html_e( 'Share the post types chosen below as a read-only API, protected by a token', 'apiclay' ); ?>
								</label>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php esc_html_e( 'Exported Post Types', 'apiclay' ); ?></th>
							<td>
								<?php foreach ( $post_types as $slug => $label ) : ?>
									<label class="apiclay-checkbox-line">
										<input
											type="checkbox"
											name="apiclay_post_types[]"
											value="<?php echo esc_attr( $slug ); ?>"
											<?php checked( in_array( $slug, $enabled_types, true ) ); ?>
										/>
										<?php echo esc_html( $label ); ?> <code>(<?php echo esc_html( $slug ); ?>)</code>
									</label>
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Only published, non-password-protected items are ever returned. Drafts and private items are excluded.', 'apiclay' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_max_per_page"><?php esc_html_e( 'Max Items Per Page', 'apiclay' ); ?></label>
							</th>
							<td>
								<input
									type="number"
									id="apiclay_max_per_page"
									name="apiclay_max_per_page"
									value="<?php echo esc_attr( (string) $settings['max_per_page'] ); ?>"
									min="1"
									max="100"
									class="small-text"
								/>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_include_meta_keys"><?php esc_html_e( 'Public Custom Meta Keys (Optional)', 'apiclay' ); ?></label>
							</th>
							<td>
								<textarea
									id="apiclay_include_meta_keys"
									name="apiclay_include_meta_keys"
									rows="3"
									class="large-text code"
									placeholder="brand, material, rating"
								><?php echo esc_textarea( implode( "\n", (array) $settings['include_meta_keys'] ) ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Optional allowlist of non-private custom field keys (one per line or comma-separated). Keys starting with "_" are never exposed.', 'apiclay' ); ?></p>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Save Publisher Settings', 'apiclay' ), 'primary', 'apiclay_publisher_save' ); ?>
				</form>
			</div>

			<div class="apiclay-card">
				<h2><?php esc_html_e( '2. Authentication Token', 'apiclay' ); ?></h2>
				<p>
					<?php if ( $has_token ) : ?>
						<span class="apiclay-badge apiclay-badge-ok"><?php esc_html_e( 'Active', 'apiclay' ); ?></span>
						<code><?php echo esc_html( (string) $settings['token_prefix'] ); ?></code>
					<?php else : ?>
						<span class="apiclay-badge"><?php esc_html_e( 'Not generated yet', 'apiclay' ); ?></span>
					<?php endif; ?>
				</p>
				<form method="post" action="">
					<?php wp_nonce_field( 'apiclay_publisher_rotate', 'apiclay_publisher_rotate_nonce' ); ?>
					<?php submit_button( $has_token ? __( 'Rotate Publisher Token', 'apiclay' ) : __( 'Generate Publisher Token', 'apiclay' ), 'secondary', 'apiclay_publisher_rotate_token', false ); ?>
				</form>
			</div>

			<div class="apiclay-card">
				<h2><?php esc_html_e( '3. Publish on ApiClay', 'apiclay' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Lists the API of this site on ApiClay. Your Publisher token is stored privately, and buyers never see it.', 'apiclay' ); ?>
				</p>
				<form method="post" action="">
					<?php wp_nonce_field( 'apiclay_publisher_publish', 'apiclay_publisher_publish_nonce' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="apiclay_listing_name"><?php esc_html_e( 'API Name', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay_listing_name" name="apiclay_listing_name" class="regular-text" required maxlength="100" value="<?php echo esc_attr( $site_name . ' API' ); ?>" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_short_title"><?php esc_html_e( 'Short Title', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay_listing_short_title" name="apiclay_listing_short_title" class="large-text" required maxlength="100" value="<?php echo esc_attr( 'Read-only REST API for ' . $site_name ); ?>" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_version"><?php esc_html_e( 'Version', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay_listing_version" name="apiclay_listing_version" class="small-text" required maxlength="20" value="1.0" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_category"><?php esc_html_e( 'Category', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay_listing_category" name="apiclay_listing_category" class="regular-text" required value="" placeholder="Business, Data, Ecommerce" />
								<p class="description"><?php esc_html_e( 'Enter an existing ApiClay marketplace category (check categories in ApiClay > Settings search results).', 'apiclay' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_tags"><?php esc_html_e( 'Tags (comma-separated)', 'apiclay' ); ?></label></th>
							<td>
								<input type="text" id="apiclay_listing_tags" name="apiclay_listing_tags" class="regular-text" required value="wordpress, content, rest-api" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_price"><?php esc_html_e( 'Pay-As-You-Go Price (credits/call)', 'apiclay' ); ?></label></th>
							<td>
								<input type="number" id="apiclay_listing_price" name="apiclay_listing_price" class="small-text" step="0.0001" min="0" required value="0.01" />
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_about"><?php esc_html_e( 'Description (Markdown allowed)', 'apiclay' ); ?></label></th>
							<td>
								<textarea id="apiclay_listing_about" name="apiclay_listing_about" rows="3" class="large-text" required><?php echo esc_textarea( 'Read-only WordPress REST API exported from ' . $site_name . ' via the ApiClay Publisher Bridge.' ); ?></textarea>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_status"><?php esc_html_e( 'Listing Visibility', 'apiclay' ); ?></label></th>
							<td>
								<select id="apiclay_listing_status" name="apiclay_listing_status" required>
									<option value="private" selected><?php esc_html_e( 'Private (visible only to your ApiClay account)', 'apiclay' ); ?></option>
									<option value="public"><?php esc_html_e( 'Public (marketplace listing, subject to ApiClay review)', 'apiclay' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_is_active"><?php esc_html_e( 'Initial State', 'apiclay' ); ?></label></th>
							<td>
								<select id="apiclay_listing_is_active" name="apiclay_listing_is_active" required>
									<option value="0" selected><?php esc_html_e( 'Save as draft (review in ApiClay Dashboard before turning on)', 'apiclay' ); ?></option>
									<option value="1"><?php esc_html_e( 'Publish immediately', 'apiclay' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_proxy_visibility"><?php esc_html_e( 'Route Proxy Policy', 'apiclay' ); ?></label></th>
							<td>
								<select id="apiclay_listing_proxy_visibility" name="apiclay_listing_proxy_visibility">
									<option value="public" selected><?php esc_html_e( 'Buyer brings their own proxy', 'apiclay' ); ?></option>
									<option value="apiclay"><?php esc_html_e( 'ApiClay metered proxy pool', 'apiclay' ); ?></option>
									<option value="private"><?php esc_html_e( 'Your own private proxy', 'apiclay' ); ?></option>
								</select>
								<p class="description"><?php esc_html_e( 'Required on every Custom HTTP API route. Additional settings appear below when choosing an ApiClay pool or your own private proxy.', 'apiclay' ); ?></p>

								<div id="apiclay-publisher-proxy-apiclay" class="apiclay-proxy-subfields apiclay-hidden">
									<div class="apiclay-field-group">
										<label for="apiclay_listing_proxy_type"><?php esc_html_e( 'Proxy pool type', 'apiclay' ); ?></label>
										<input type="text" id="apiclay_listing_proxy_type" name="apiclay_listing_proxy_type" class="regular-text" list="apiclay-publisher-proxy-pools" value="residential" placeholder="residential" />
										<datalist id="apiclay-publisher-proxy-pools">
											<option value="residential"></option>
											<option value="datacenter"></option>
											<option value="isp"></option>
											<option value="mobile"></option>
										</datalist>
										<button type="button" class="button button-small" id="apiclay-publisher-load-pools-btn">
											<?php esc_html_e( 'Load live pools', 'apiclay' ); ?>
										</button>
										<span id="apiclay-publisher-pools-status" class="apiclay-status-text" role="status" aria-live="polite"></span>
									</div>
									<div class="apiclay-field-group">
										<label for="apiclay_listing_proxy_country"><?php esc_html_e( 'Proxy country (optional)', 'apiclay' ); ?></label>
										<input type="text" id="apiclay_listing_proxy_country" name="apiclay_listing_proxy_country" class="small-text" placeholder="US" />
									</div>
									<div class="apiclay-field-group">
										<label for="apiclay_listing_proxy_cap_bytes"><?php esc_html_e( 'Per-call data cap (bytes)', 'apiclay' ); ?></label>
										<input type="number" id="apiclay_listing_proxy_cap_bytes" name="apiclay_listing_proxy_cap_bytes" class="regular-text" min="1" value="<?php echo esc_attr( (string) ApiClay_Client::DEFAULT_PROXY_CAP_BYTES ); ?>" />
									</div>
								</div>

								<div id="apiclay-publisher-proxy-private" class="apiclay-proxy-subfields apiclay-hidden">
									<div class="apiclay-field-group">
										<label for="apiclay_listing_proxy_hostname"><?php esc_html_e( 'Proxy host and port', 'apiclay' ); ?></label>
										<input type="text" id="apiclay_listing_proxy_hostname" name="apiclay_listing_proxy_hostname" class="regular-text code" placeholder="proxy.example.com:8080" />
										<p class="description"><?php esc_html_e( 'Enter host:port without http://.', 'apiclay' ); ?></p>
									</div>
									<div class="apiclay-field-group">
										<label for="apiclay_listing_proxy_username"><?php esc_html_e( 'Proxy username', 'apiclay' ); ?></label>
										<input type="text" id="apiclay_listing_proxy_username" name="apiclay_listing_proxy_username" class="regular-text" autocomplete="off" />
									</div>
									<div class="apiclay-field-group">
										<label for="apiclay_listing_proxy_password"><?php esc_html_e( 'Proxy password', 'apiclay' ); ?></label>
										<input type="password" id="apiclay_listing_proxy_password" name="apiclay_listing_proxy_password" class="regular-text" autocomplete="new-password" />
									</div>
								</div>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="apiclay_listing_publisher_token"><?php esc_html_e( 'Publisher Token to Seal', 'apiclay' ); ?></label></th>
							<td>
								<input type="password" id="apiclay_listing_publisher_token" name="apiclay_listing_publisher_token" class="regular-text code" autocomplete="new-password" placeholder="acpub_..." />
								<label class="apiclay-checkbox-line">
									<input type="checkbox" name="apiclay_listing_rotate_token" value="1" checked />
									<?php esc_html_e( 'Generate a fresh Publisher Token automatically if the box above is blank (WordPress stores only its SHA-256 hash)', 'apiclay' ); ?>
								</label>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Import & Publish to ApiClay', 'apiclay' ), 'primary', 'apiclay_publisher_publish_apiclay' ); ?>
				</form>
			</div>

			<div class="apiclay-card">
				<h2><?php esc_html_e( '4. Manual Import & Local Verification', 'apiclay' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'The API description needs your token, so ApiClay cannot fetch it by its address. Use the form above, or download it with cURL and paste it into ApiClay:', 'apiclay' ); ?>
				</p>
				<ol class="apiclay-steps">
					<li>
						<?php esc_html_e( 'Download your authenticated OpenAPI 3.0.3 JSON locally:', 'apiclay' ); ?>
						<div class="apiclay-copy-row">
							<code id="apiclay-openapi-curl"><?php echo esc_html( $curl_openapi ); ?></code>
							<button type="button" class="button button-small apiclay-copy-btn" data-copy-target="apiclay-openapi-curl"><?php esc_html_e( 'Copy OpenAPI cURL', 'apiclay' ); ?></button>
						</div>
					</li>
					<li>
						<?php
						printf(
							/* translators: %s: ApiClay publisher dashboard URL. */
							esc_html__( 'Open %s, choose "Custom HTTP API", paste the downloaded OpenAPI JSON into the Import tool, and add this private header on each route:', 'apiclay' ),
							'<a href="https://apiclay.com/dashboard" target="_blank" rel="noopener noreferrer">apiclay.com/dashboard</a>'
						);
						?>
						<pre class="apiclay-code-block">Authorization: Bearer &lt;YOUR_PUBLISHER_TOKEN&gt;</pre>
					</li>
					<li>
						<?php esc_html_e( 'Reference URLs and local export verification command:', 'apiclay' ); ?>
						<div class="apiclay-copy-row">
							<code id="apiclay-openapi-url"><?php echo esc_html( $openapi_url ); ?></code>
							<button type="button" class="button button-small apiclay-copy-btn" data-copy-target="apiclay-openapi-url"><?php esc_html_e( 'Copy OpenAPI URL', 'apiclay' ); ?></button>
						</div>
						<div class="apiclay-copy-row">
							<code id="apiclay-export-url"><?php echo esc_html( $export_url ); ?></code>
							<button type="button" class="button button-small apiclay-copy-btn" data-copy-target="apiclay-export-url"><?php esc_html_e( 'Copy Export URL', 'apiclay' ); ?></button>
						</div>
						<div class="apiclay-copy-row">
							<code id="apiclay-curl-cmd"><?php echo esc_html( $curl_example ); ?></code>
							<button type="button" class="button button-small apiclay-copy-btn" data-copy-target="apiclay-curl-cmd"><?php esc_html_e( 'Copy Export cURL', 'apiclay' ); ?></button>
						</div>
					</li>
				</ol>
			</div>
		</div>
		<?php
	}
}
