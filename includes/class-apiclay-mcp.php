<?php
/**
 * ApiClay Admin-only MCP JSON-RPC 2.0 client covering all 18 hosted ApiClay MCP tools.
 *
 * Connects server-side to https://api.apiclay.com/v1/mcp using the site's
 * server-side API key (never exposed to browsers) so WordPress administrators
 * can search APIs, inspect schemas/pricing, provision/manage Client Apps,
 * manage Monitors and Websets, extract URLs, parse OpenAPI/Postman/cURL specs,
 * and publish API listings directly inside WP Admin.
 *
 * Supported MCP tools (18):
 * - Discovery & calls: apiclay_search_apis, apiclay_describe_api, apiclay_call_api, apiclay_extract_url
 * - Client Apps: apiclay_client_apps_list, apiclay_client_app_create, apiclay_client_app_add,
 *   apiclay_client_app_update, apiclay_client_app_call
 * - Monitors: apiclay_monitor_list, apiclay_monitor_create, apiclay_monitor_update, apiclay_monitor_delete
 * - Websets: apiclay_webset_create, apiclay_webset_status, apiclay_webset_results
 * - Spec import & listing publish: apiclay_import_spec, apiclay_api_create
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side MCP JSON-RPC 2.0 helper for WP Admin tooling.
 */
class ApiClay_MCP {

	/**
	 * MCP protocol version supported by ApiClay's Streamable HTTP server.
	 *
	 * @var string
	 */
	const PROTOCOL_VERSION = '2025-06-18';

	/**
	 * Return all 18 hosted ApiClay MCP tool names supported by this client.
	 *
	 * @return array
	 */
	public static function supported_tools() {
		return array(
			'apiclay_search_apis',
			'apiclay_describe_api',
			'apiclay_call_api',
			'apiclay_client_apps_list',
			'apiclay_client_app_create',
			'apiclay_client_app_add',
			'apiclay_client_app_update',
			'apiclay_client_app_call',
			'apiclay_monitor_list',
			'apiclay_monitor_create',
			'apiclay_monitor_update',
			'apiclay_monitor_delete',
			'apiclay_webset_create',
			'apiclay_webset_status',
			'apiclay_webset_results',
			'apiclay_extract_url',
			'apiclay_import_spec',
			'apiclay_api_create',
		);
	}

	/**
	 * Gateway client providing settings, API key, and sanitizers.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client $client Gateway client instance.
	 */
	public function __construct( ApiClay_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Execute a single MCP tools/call JSON-RPC 2.0 request against /v1/mcp.
	 *
	 * @param string      $tool_name Exact ApiClay MCP tool name.
	 * @param array       $arguments Tool input arguments matching the gateway inputSchema.
	 * @param string|null $api_key   Optional API key override; defaults to saved key.
	 * @return array|WP_Error Structured tool result array or WP_Error.
	 */
	public function call_tool( $tool_name, $arguments = array(), $api_key = null ) {
		$key = null !== $api_key ? trim( (string) $api_key ) : $this->client->get_api_key();
		if ( '' === $key ) {
			return new WP_Error(
				'apiclay_missing_api_key',
				__( 'ApiClay API key is not configured. Add your server-side API key in ApiClay > Settings first.', 'apiclay' )
			);
		}

		$tool = trim( (string) $tool_name );
		if ( '' === $tool ) {
			return new WP_Error( 'apiclay_mcp_invalid_tool', __( 'MCP tool name is required.', 'apiclay' ) );
		}

		$rpc_id = 'wp_' . bin2hex( random_bytes( 6 ) );
		$args   = is_array( $arguments ) && ! empty( $arguments ) ? $arguments : new stdClass();

		$payload = array(
			'jsonrpc' => '2.0',
			'id'      => $rpc_id,
			'method'  => 'tools/call',
			'params'  => array(
				'name'      => $tool,
				'arguments' => $args,
			),
		);

		$url      = $this->client->get_gateway_url() . '/v1/mcp';
		$response = wp_remote_request(
			$url,
			array(
				'method'              => 'POST',
				'timeout'             => $this->client->get_timeout(),
				'redirection'         => 0,
				'limit_response_size' => ApiClay_Client::MAX_RESPONSE_BYTES,
				'sslverify'           => true,
				'headers'     => array(
					'Authorization'        => 'Bearer ' . $key,
					'Content-Type'         => 'application/json',
					'Accept'               => 'application/json',
					'MCP-Protocol-Version' => self::PROTOCOL_VERSION,
					'User-Agent'           => 'ApiClay-WordPress/' . APICLAY_VERSION . '; ' . home_url( '/' ),
				),
				'body'        => (string) wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'apiclay_mcp_http_error',
				sprintf(
					/* translators: %s: transport error message. */
					__( 'Could not connect to ApiClay MCP server: %s', 'apiclay' ),
					$response->get_error_message()
				)
			);
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );
		$decoded  = json_decode( $raw_body, true );

		if ( 200 !== $status ) {
			$raw_code  = ( is_array( $decoded ) && isset( $decoded['code'] ) && is_string( $decoded['code'] ) ) ? trim( $decoded['code'] ) : '';
			$raw_error = ( is_array( $decoded ) && isset( $decoded['error'] ) && is_string( $decoded['error'] ) ) ? trim( $decoded['error'] ) : '';
			$code      = '' !== $raw_code ? sanitize_key( $raw_code ) : 'http_' . $status;
			if ( is_array( $decoded ) && ! empty( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
				$message = sanitize_text_field( $decoded['message'] );
			} elseif ( '' !== $raw_error ) {
				$message = sanitize_text_field( $raw_error );
			} else {
				$message = sprintf(
					/* translators: %d: HTTP status code. */
					__( 'ApiClay MCP server returned HTTP %d.', 'apiclay' ),
					$status
				);
			}
			if ( 401 === $status || 'AUTH_FAILED' === strtoupper( $raw_code ) ) {
				return new WP_Error( 'apiclay_auth_failed', $message, array( 'status' => $status, 'code' => $code ) );
			}
			if ( 402 === $status || 'insufficient_balance' === $code ) {
				return new WP_Error( 'apiclay_insufficient_balance', __( 'Insufficient ApiClay credit balance. Top up credits in your ApiClay dashboard.', 'apiclay' ), array( 'status' => 402, 'code' => $code ) );
			}
			if ( 429 === $status || 'rate_limit_reached' === $code ) {
				return new WP_Error( 'apiclay_rate_limited', $message, array( 'status' => 429, 'code' => $code ) );
			}
			return new WP_Error( 'apiclay_mcp_' . $code, $message, array( 'status' => $status, 'code' => $code ) );
		}

		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'apiclay_mcp_invalid_response', __( 'Unexpected non-JSON response from ApiClay MCP server.', 'apiclay' ) );
		}

		if ( isset( $decoded['error'] ) && is_array( $decoded['error'] ) ) {
			$rpc_msg = ! empty( $decoded['error']['message'] )
				? sanitize_text_field( (string) $decoded['error']['message'] )
				: __( 'ApiClay MCP JSON-RPC error.', 'apiclay' );
			return new WP_Error( 'apiclay_mcp_rpc_error', $rpc_msg, $decoded['error'] );
		}

		$result     = isset( $decoded['result'] ) && is_array( $decoded['result'] ) ? $decoded['result'] : array();
		$data       = null;
		$plain_text = '';

		if ( isset( $result['structuredContent'] ) && is_array( $result['structuredContent'] ) ) {
			$data = $result['structuredContent'];
		} elseif ( ! empty( $result['content'] ) && is_array( $result['content'] ) ) {
			foreach ( $result['content'] as $block ) {
				if ( is_array( $block ) && isset( $block['text'] ) && is_string( $block['text'] ) ) {
					$parsed_text = json_decode( $block['text'], true );
					if ( is_array( $parsed_text ) ) {
						$data = $parsed_text;
						break;
					}
					if ( '' === $plain_text && '' !== trim( $block['text'] ) ) {
						$plain_text = trim( $block['text'] );
					}
				}
			}
		}

		if ( null === $data ) {
			$data = '' !== $plain_text ? array( 'message' => $plain_text ) : $result;
		}

		if ( ! empty( $result['isError'] ) ) {
			$err_code = 'tool_error';
			$err_msg  = '';
			if ( is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ) {
				if ( isset( $data['error']['code'] ) && is_string( $data['error']['code'] ) && '' !== trim( $data['error']['code'] ) ) {
					$err_code = sanitize_key( $data['error']['code'] );
				}
				if ( isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) && '' !== trim( $data['error']['message'] ) ) {
					$err_msg = sanitize_text_field( $data['error']['message'] );
				}
			} elseif ( is_array( $data ) ) {
				if ( isset( $data['code'] ) && is_string( $data['code'] ) && '' !== trim( $data['code'] ) ) {
					$err_code = sanitize_key( $data['code'] );
				}
				if ( isset( $data['message'] ) && is_string( $data['message'] ) && '' !== trim( $data['message'] ) ) {
					$err_msg = sanitize_text_field( $data['message'] );
				} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) && '' !== trim( $data['error'] ) ) {
					$err_msg = sanitize_text_field( $data['error'] );
				}
			}
			if ( '' === $err_msg ) {
				$err_msg = '' !== $plain_text
					? sanitize_text_field( $plain_text )
					: __( 'ApiClay MCP tool returned an error.', 'apiclay' );
			}
			return new WP_Error( 'apiclay_mcp_' . $err_code, $err_msg, $data );
		}

		return $data;
	}

	/**
	 * 1. apiclay_search_apis (free): Search marketplace and owned private APIs.
	 *
	 * @param array $args Optional: query, category, datasource_type, limit.
	 * @return array|WP_Error
	 */
	public function search_apis( $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		$out  = array();

		if ( isset( $args['query'] ) && '' !== trim( (string) $args['query'] ) ) {
			$out['query'] = sanitize_text_field( (string) $args['query'] );
		}
		if ( isset( $args['category'] ) && '' !== trim( (string) $args['category'] ) ) {
			$out['category'] = sanitize_text_field( (string) $args['category'] );
		}
		if ( isset( $args['datasource_type'] ) && '' !== trim( (string) $args['datasource_type'] ) ) {
			$out['datasource_type'] = sanitize_text_field( (string) $args['datasource_type'] );
		}
		if ( array_key_exists( 'limit', $args ) && null !== $args['limit'] && '' !== trim( (string) $args['limit'] ) ) {
			if ( is_bool( $args['limit'] ) || ! is_numeric( $args['limit'] ) || ! is_finite( (float) $args['limit'] ) ) {
				return new WP_Error( 'apiclay_invalid_limit', __( 'limit must be a positive integer.', 'apiclay' ) );
			}
			$limit = (int) $args['limit'];
			if ( $limit > 0 ) {
				$out['limit'] = $limit;
			}
		}

		return $this->call_tool( 'apiclay_search_apis', $out );
	}

	/**
	 * 2. apiclay_describe_api (free): Inspect routes, public fields, and pricing for one vendor.
	 *
	 * @param string $vendor Vendor username.
	 * @return array|WP_Error
	 */
	public function describe_api( $vendor ) {
		$clean_vendor = ApiClay_Client::sanitize_vendor( $vendor );
		if ( is_wp_error( $clean_vendor ) ) {
			return $clean_vendor;
		}

		return $this->call_tool(
			'apiclay_describe_api',
			array(
				'vendor' => $clean_vendor,
			)
		);
	}

	/**
	 * 3. apiclay_call_api (billed): Execute a route or URL extraction through MCP.
	 *
	 * @param string $vendor Vendor username.
	 * @param string $path   Route path.
	 * @param array  $args   Optional: method, query, body, headers.
	 * @return array|WP_Error
	 */
	public function call_api( $vendor, $path, $args = array() ) {
		$clean_vendor = ApiClay_Client::sanitize_vendor( $vendor );
		if ( is_wp_error( $clean_vendor ) ) {
			return $clean_vendor;
		}

		$clean_path = ApiClay_Client::sanitize_path( $path );
		if ( is_wp_error( $clean_path ) ) {
			return $clean_path;
		}

		$args   = is_array( $args ) ? $args : array();
		$method = self::sanitize_mcp_method( isset( $args['method'] ) ? $args['method'] : 'GET' );
		if ( is_wp_error( $method ) ) {
			return $method;
		}

		$params = array(
			'vendor' => $clean_vendor,
			'path'   => $clean_path,
			'method' => $method,
		);

		if ( ! empty( $args['query'] ) ) {
			$query = self::sanitize_string_map( $args['query'] );
			if ( ! empty( $query ) ) {
				$params['query'] = $query;
			}
		}

		if ( array_key_exists( 'body', $args ) && null !== $args['body'] ) {
			if ( ! self::is_json_object_array( $args['body'] ) ) {
				return new WP_Error( 'apiclay_invalid_body', __( 'Request body must be a JSON object.', 'apiclay' ) );
			}
			if ( ! empty( $args['body'] ) ) {
				if ( 'GET' === $method || 'HEAD' === $method ) {
					return new WP_Error(
						'apiclay_body_not_allowed',
						sprintf(
							/* translators: %s: HTTP method name. */
							__( 'A request body cannot be sent with %s. Choose another HTTP method or clear the request body.', 'apiclay' ),
							$method
						)
					);
				}
				$params['body'] = $args['body'];
			}
		}

		if ( ! empty( $args['headers'] ) ) {
			$headers = ApiClay_Client::sanitize_headers( $args['headers'] );
			if ( is_wp_error( $headers ) ) {
				return $headers;
			}
			if ( ! empty( $headers ) ) {
				$params['headers'] = $headers;
			}
		}

		return $this->call_tool( 'apiclay_call_api', $params );
	}

	/**
	 * 4. apiclay_client_apps_list (free): List Client Apps or inspect one app by app_id.
	 *
	 * @param array $args Optional: app_id, cursor.
	 * @return array|WP_Error
	 */
	public function list_client_apps( $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		$out  = array();

		if ( isset( $args['app_id'] ) && '' !== trim( (string) $args['app_id'] ) ) {
			$clean_id = ApiClay_Client::sanitize_app_id( (string) $args['app_id'] );
			if ( is_wp_error( $clean_id ) ) {
				return $clean_id;
			}
			$out['app_id'] = $clean_id;
		}

		if ( isset( $args['cursor'] ) && '' !== trim( (string) $args['cursor'] ) ) {
			$out['cursor'] = sanitize_text_field( (string) $args['cursor'] );
		}

		return $this->call_tool( 'apiclay_client_apps_list', $out );
	}

	/**
	 * 5. apiclay_client_app_create (free): Provision a domain-locked Client App.
	 *
	 * Exact schema: { request_id, name, platform, routes: [{vendor, method, path}], web_origins?: [] }.
	 *
	 * @param array $args Required: name, routes. Optional: request_id, platform, web_origins.
	 * @return array|WP_Error
	 */
	public function create_client_app( $args = array() ) {
		$args = is_array( $args ) ? $args : array();

		$name = isset( $args['name'] ) ? trim( sanitize_text_field( (string) $args['name'] ) ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'apiclay_invalid_app_name', __( 'Client App name is required.', 'apiclay' ) );
		}

		$platform = isset( $args['platform'] ) ? strtolower( trim( (string) $args['platform'] ) ) : 'web';
		if ( '' === $platform ) {
			$platform = 'web';
		} elseif ( preg_match( '/[\x00-\x1f\x7f]/', $platform ) ) {
			return new WP_Error( 'apiclay_invalid_platform', __( 'Client App platform must not contain control characters.', 'apiclay' ) );
		}

		$routes = self::sanitize_client_app_routes( isset( $args['routes'] ) ? $args['routes'] : array() );
		if ( is_wp_error( $routes ) ) {
			return $routes;
		}

		$request_id = isset( $args['request_id'] ) ? trim( (string) $args['request_id'] ) : '';
		if ( '' === $request_id ) {
			$request_id = 'wpca_' . bin2hex( random_bytes( 12 ) );
		} elseif ( preg_match( '/[\x00-\x1f\x7f]/', $request_id ) ) {
			return new WP_Error( 'apiclay_invalid_request_id', __( 'request_id must not contain control characters.', 'apiclay' ) );
		}

		$params = array(
			'request_id' => $request_id,
			'name'       => $name,
			'platform'   => $platform,
			'routes'     => $routes,
		);

		if ( ! empty( $args['web_origins'] ) ) {
			$origins = self::sanitize_web_origins( $args['web_origins'] );
			if ( is_wp_error( $origins ) ) {
				return $origins;
			}
			if ( ! empty( $origins ) ) {
				$params['web_origins'] = $origins;
			}
		}

		return $this->call_tool( 'apiclay_client_app_create', $params );
	}

	/**
	 * 6. apiclay_client_app_add (free): Add routes and/or HTTPS web origins to an existing Client App.
	 *
	 * @param string $app_id Public Client App ID (app_*).
	 * @param array  $args   Optional (at least one): routes, web_origins.
	 * @return array|WP_Error
	 */
	public function add_client_app( $app_id, $args = array() ) {
		$clean_id = ApiClay_Client::sanitize_app_id( $app_id );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}

		$args   = is_array( $args ) ? $args : array();
		$params = array( 'app_id' => $clean_id );

		if ( ! empty( $args['routes'] ) ) {
			$routes = self::sanitize_client_app_routes( $args['routes'] );
			if ( is_wp_error( $routes ) ) {
				return $routes;
			}
			$params['routes'] = $routes;
		}

		if ( ! empty( $args['web_origins'] ) ) {
			$origins = self::sanitize_web_origins( $args['web_origins'] );
			if ( is_wp_error( $origins ) ) {
				return $origins;
			}
			if ( ! empty( $origins ) ) {
				$params['web_origins'] = $origins;
			}
		}

		if ( ! isset( $params['routes'] ) && ! isset( $params['web_origins'] ) ) {
			return new WP_Error(
				'apiclay_empty_add',
				__( 'Specify at least one route or HTTPS web origin to add.', 'apiclay' )
			);
		}

		return $this->call_tool( 'apiclay_client_app_add', $params );
	}

	/**
	 * 7. apiclay_client_app_update (free): Pause/resume, remove routes/origins, or update limits.
	 *
	 * @param string $app_id Public Client App ID (app_*).
	 * @param array  $args   Optional: paused, remove_routes, remove_web_origins, local_calls_per_hour, spend_alert_credits_per_day.
	 * @return array|WP_Error
	 */
	public function update_client_app( $app_id, $args = array() ) {
		$clean_id = ApiClay_Client::sanitize_app_id( $app_id );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}

		$args   = is_array( $args ) ? $args : array();
		$params = array( 'app_id' => $clean_id );

		if ( array_key_exists( 'paused', $args ) && null !== $args['paused'] && '' !== $args['paused'] ) {
			$params['paused'] = (bool) $args['paused'];
		}

		if ( ! empty( $args['remove_routes'] ) ) {
			$routes = self::sanitize_client_app_routes( $args['remove_routes'] );
			if ( is_wp_error( $routes ) ) {
				return $routes;
			}
			$params['remove_routes'] = $routes;
		}

		if ( ! empty( $args['remove_web_origins'] ) ) {
			$origins = self::sanitize_web_origins( $args['remove_web_origins'] );
			if ( is_wp_error( $origins ) ) {
				return $origins;
			}
			if ( ! empty( $origins ) ) {
				$params['remove_web_origins'] = $origins;
			}
		}

		if ( array_key_exists( 'local_calls_per_hour', $args ) && null !== $args['local_calls_per_hour'] && '' !== trim( (string) $args['local_calls_per_hour'] ) ) {
			$raw_limit = $args['local_calls_per_hour'];
			if ( is_bool( $raw_limit ) || ( ! is_int( $raw_limit ) && ! preg_match( '/^\d+$/', trim( (string) $raw_limit ) ) ) ) {
				return new WP_Error( 'apiclay_invalid_limit', __( 'local_calls_per_hour must be a non-negative integer.', 'apiclay' ) );
			}
			$val = (int) $raw_limit;
			if ( $val < 0 ) {
				return new WP_Error( 'apiclay_invalid_limit', __( 'local_calls_per_hour must be 0 or greater.', 'apiclay' ) );
			}
			$params['local_calls_per_hour'] = $val;
		}

		if ( array_key_exists( 'spend_alert_credits_per_day', $args ) && null !== $args['spend_alert_credits_per_day'] && '' !== trim( (string) $args['spend_alert_credits_per_day'] ) ) {
			$raw_alert = $args['spend_alert_credits_per_day'];
			if ( is_bool( $raw_alert ) || ! is_numeric( $raw_alert ) ) {
				return new WP_Error( 'apiclay_invalid_spend_alert', __( 'spend_alert_credits_per_day must be a number 0 or greater.', 'apiclay' ) );
			}
			$alert = (float) $raw_alert;
			if ( ! is_finite( $alert ) || $alert < 0 ) {
				return new WP_Error( 'apiclay_invalid_spend_alert', __( 'spend_alert_credits_per_day must be 0 or greater.', 'apiclay' ) );
			}
			$params['spend_alert_credits_per_day'] = $alert;
		}

		if ( count( $params ) <= 1 ) {
			return new WP_Error(
				'apiclay_empty_update',
				__( 'Specify at least one field to update on the Client App.', 'apiclay' )
			);
		}

		return $this->call_tool( 'apiclay_client_app_update', $params );
	}

	/**
	 * 8. apiclay_client_app_call (billed): Test-call an allowed route as a Client App.
	 *
	 * @param string $app_id Public Client App ID (app_*).
	 * @param string $vendor Vendor username (platform vendor "apiclay" is rejected).
	 * @param string $path   Route path.
	 * @param array  $args   Optional: method, query, body. (No headers per gateway schema.)
	 * @return array|WP_Error
	 */
	public function call_as_client_app( $app_id, $vendor, $path, $args = array() ) {
		$clean_id = ApiClay_Client::sanitize_app_id( $app_id );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}

		$clean_vendor = self::sanitize_client_app_vendor( $vendor );
		if ( is_wp_error( $clean_vendor ) ) {
			return $clean_vendor;
		}

		$clean_path = ApiClay_Client::sanitize_path( $path );
		if ( is_wp_error( $clean_path ) ) {
			return $clean_path;
		}

		$args   = is_array( $args ) ? $args : array();
		$method = self::sanitize_mcp_method( isset( $args['method'] ) ? $args['method'] : 'GET' );
		if ( is_wp_error( $method ) ) {
			return $method;
		}

		$params = array(
			'app_id' => $clean_id,
			'vendor' => $clean_vendor,
			'path'   => $clean_path,
			'method' => $method,
		);

		if ( ! empty( $args['query'] ) ) {
			$query = self::sanitize_string_map( $args['query'] );
			if ( ! empty( $query ) ) {
				$params['query'] = $query;
			}
		}

		if ( array_key_exists( 'body', $args ) && null !== $args['body'] ) {
			if ( ! self::is_json_object_array( $args['body'] ) ) {
				return new WP_Error( 'apiclay_invalid_body', __( 'Request body must be a JSON object.', 'apiclay' ) );
			}
			if ( ! empty( $args['body'] ) ) {
				if ( 'GET' === $method || 'HEAD' === $method ) {
					return new WP_Error(
						'apiclay_body_not_allowed',
						sprintf(
							/* translators: %s: HTTP method name. */
							__( 'A request body cannot be sent with %s. Choose another HTTP method or clear the request body.', 'apiclay' ),
							$method
						)
					);
				}
				$params['body'] = $args['body'];
			}
		}

		return $this->call_tool( 'apiclay_client_app_call', $params );
	}

	/**
	 * 9. apiclay_monitor_list (free): List monitors or inspect one monitor by monitor_id.
	 *
	 * @param string $monitor_id Optional monitor ID (^[A-Za-z0-9]{1,64}$).
	 * @return array|WP_Error
	 */
	public function monitor_list( $monitor_id = '' ) {
		$params = array();
		$raw_id = trim( (string) $monitor_id );
		if ( '' !== $raw_id ) {
			$clean_id = self::sanitize_bridge_id( $raw_id, 'monitor_id' );
			if ( is_wp_error( $clean_id ) ) {
				return $clean_id;
			}
			$params['monitor_id'] = $clean_id;
		}

		return $this->call_tool( 'apiclay_monitor_list', $params );
	}

	/**
	 * 10. apiclay_monitor_create (runs billed per schedule): Create a scheduled route monitor.
	 *
	 * Required: name, target, schedule, webhook. Optional: diff, active.
	 *
	 * @param array $args Monitor definition matching gateway inputSchema (additionalProperties: false).
	 * @return array|WP_Error
	 */
	public function monitor_create( $args = array() ) {
		$args = is_array( $args ) ? $args : array();

		$name = isset( $args['name'] ) ? trim( sanitize_text_field( (string) $args['name'] ) ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'apiclay_invalid_monitor_name', __( 'Monitor name is required.', 'apiclay' ) );
		}

		foreach ( array( 'target', 'schedule', 'webhook' ) as $req_obj ) {
			if ( empty( $args[ $req_obj ] ) || ! self::is_json_object_array( $args[ $req_obj ] ) ) {
				return new WP_Error(
					'apiclay_invalid_monitor_field',
					sprintf(
						/* translators: %s: required monitor object field name. */
						__( 'Monitor "%s" must be a non-empty JSON object.', 'apiclay' ),
						$req_obj
					)
				);
			}
		}

		$params = array(
			'name'     => $name,
			'target'   => $args['target'],
			'schedule' => $args['schedule'],
			'webhook'  => $args['webhook'],
		);

		if ( isset( $args['diff'] ) && null !== $args['diff'] && '' !== $args['diff'] ) {
			if ( ! self::is_json_object_array( $args['diff'] ) ) {
				return new WP_Error( 'apiclay_invalid_monitor_field', __( 'Monitor diff must be a JSON object.', 'apiclay' ) );
			}
			if ( ! empty( $args['diff'] ) ) {
				$params['diff'] = $args['diff'];
			}
		}

		if ( array_key_exists( 'active', $args ) && null !== $args['active'] && '' !== $args['active'] ) {
			$params['active'] = (bool) $args['active'];
		}

		return $this->call_tool( 'apiclay_monitor_create', $params );
	}

	/**
	 * 11. apiclay_monitor_update: Full update of a monitor.
	 *
	 * Required: monitor_id, name, target, schedule.
	 * Optional: diff, webhook, active, trigger_route, alert_on_failure, save_run_history.
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param array  $args       Monitor update payload.
	 * @return array|WP_Error
	 */
	public function monitor_update( $monitor_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}

		$args = is_array( $args ) ? $args : array();
		$name = isset( $args['name'] ) ? trim( sanitize_text_field( (string) $args['name'] ) ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'apiclay_invalid_monitor_name', __( 'Monitor name is required.', 'apiclay' ) );
		}

		foreach ( array( 'target', 'schedule' ) as $req_obj ) {
			if ( empty( $args[ $req_obj ] ) || ! self::is_json_object_array( $args[ $req_obj ] ) ) {
				return new WP_Error(
					'apiclay_invalid_monitor_field',
					sprintf(
						/* translators: %s: required monitor object field name. */
						__( 'Monitor "%s" must be a non-empty JSON object.', 'apiclay' ),
						$req_obj
					)
				);
			}
		}

		$params = array(
			'monitor_id' => $clean_id,
			'name'       => $name,
			'target'     => $args['target'],
			'schedule'   => $args['schedule'],
		);

		foreach ( array( 'diff', 'webhook', 'trigger_route' ) as $opt_obj ) {
			if ( isset( $args[ $opt_obj ] ) && null !== $args[ $opt_obj ] && '' !== $args[ $opt_obj ] ) {
				if ( ! self::is_json_object_array( $args[ $opt_obj ] ) ) {
					return new WP_Error(
						'apiclay_invalid_monitor_field',
						sprintf(
							/* translators: %s: optional monitor object field name. */
							__( 'Monitor "%s" must be a JSON object.', 'apiclay' ),
							$opt_obj
						)
					);
				}
				if ( ! empty( $args[ $opt_obj ] ) ) {
					$params[ $opt_obj ] = $args[ $opt_obj ];
				}
			}
		}

		foreach ( array( 'active', 'alert_on_failure', 'save_run_history' ) as $opt_bool ) {
			if ( array_key_exists( $opt_bool, $args ) && null !== $args[ $opt_bool ] && '' !== $args[ $opt_bool ] ) {
				$params[ $opt_bool ] = (bool) $args[ $opt_bool ];
			}
		}

		return $this->call_tool( 'apiclay_monitor_update', $params );
	}

	/**
	 * Pause or resume a monitor safely via read-modify-write (apiclay_monitor_list -> strip read-only keys -> apiclay_monitor_update).
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param bool   $active     True to activate/resume, false to pause.
	 * @return array|WP_Error
	 */
	public function set_monitor_active( $monitor_id, $active ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$current = $this->monitor_list( $clean_id );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$unwrapped = ( is_array( $current ) && isset( $current['body'] ) && is_array( $current['body'] ) )
			? $current['body']
			: ( is_array( $current ) ? $current : array() );
		$mon       = ( isset( $unwrapped['monitor'] ) && is_array( $unwrapped['monitor'] ) )
			? $unwrapped['monitor']
			: $unwrapped;

		$update_args = array(
			'name'     => isset( $mon['name'] ) ? (string) $mon['name'] : '',
			'target'   => isset( $mon['target'] ) && is_array( $mon['target'] ) ? $mon['target'] : array(),
			'schedule' => isset( $mon['schedule'] ) && is_array( $mon['schedule'] ) ? $mon['schedule'] : array(),
			'active'   => (bool) $active,
		);
		if ( isset( $mon['diff'] ) && is_array( $mon['diff'] ) && ! empty( $mon['diff'] ) ) {
			$update_args['diff'] = $mon['diff'];
		}
		if ( isset( $mon['webhook'] ) && is_array( $mon['webhook'] ) ) {
			$wh_url = isset( $mon['webhook']['url'] ) ? trim( (string) $mon['webhook']['url'] ) : '';
			if ( '' !== $wh_url ) {
				$update_args['webhook'] = array( 'url' => $wh_url );
			}
		}
		if ( isset( $mon['trigger_route'] ) && is_array( $mon['trigger_route'] ) && ! empty( $mon['trigger_route'] ) ) {
			$update_args['trigger_route'] = $mon['trigger_route'];
		}
		if ( array_key_exists( 'alert_on_failure', $mon ) ) {
			$update_args['alert_on_failure'] = (bool) $mon['alert_on_failure'];
		}
		if ( array_key_exists( 'save_run_history', $mon ) ) {
			$update_args['save_run_history'] = (bool) $mon['save_run_history'];
		}

		return $this->monitor_update( $clean_id, $update_args );
	}

	/**
	 * 12. apiclay_monitor_delete: Permanently delete a monitor and its delivery log.
	 *
	 * @param string $monitor_id Monitor ID.
	 * @return array|WP_Error
	 */
	public function monitor_delete( $monitor_id ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}

		return $this->call_tool(
			'apiclay_monitor_delete',
			array(
				'monitor_id' => $clean_id,
			)
		);
	}

	/**
	 * 13. apiclay_webset_create (billed per row): Create a background batch webset job.
	 *
	 * Required: name, rows. Optional: kind, target, mapping, extract, concurrency, max_cost_credits.
	 *
	 * @param array $args Webset creation payload.
	 * @return array|WP_Error
	 */
	public function webset_create( $args = array() ) {
		$args = is_array( $args ) ? $args : array();

		$name = isset( $args['name'] ) ? trim( sanitize_text_field( (string) $args['name'] ) ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'apiclay_invalid_webset_name', __( 'Webset name is required.', 'apiclay' ) );
		}

		if ( empty( $args['rows'] ) || ! is_array( $args['rows'] ) ) {
			return new WP_Error( 'apiclay_invalid_webset_rows', __( 'Webset rows must be a non-empty array of row objects.', 'apiclay' ) );
		}
		$rows = array_values( $args['rows'] );
		foreach ( $rows as $row ) {
			if ( ! self::is_json_object_array( $row ) ) {
				return new WP_Error( 'apiclay_invalid_webset_rows', __( 'Each webset row must be a JSON object of column values.', 'apiclay' ) );
			}
		}

		$params = array(
			'name' => $name,
			'rows' => $rows,
		);

		if ( isset( $args['kind'] ) && '' !== trim( (string) $args['kind'] ) ) {
			$params['kind'] = strtolower( trim( sanitize_text_field( (string) $args['kind'] ) ) );
		}

		if ( isset( $args['target'] ) && null !== $args['target'] && '' !== $args['target'] ) {
			if ( ! self::is_json_object_array( $args['target'] ) ) {
				return new WP_Error( 'apiclay_invalid_webset_field', __( 'Webset target must be a JSON object.', 'apiclay' ) );
			}
			if ( ! empty( $args['target'] ) ) {
				$params['target'] = $args['target'];
			}
		}

		if ( isset( $args['mapping'] ) && null !== $args['mapping'] && '' !== $args['mapping'] ) {
			if ( ! is_array( $args['mapping'] ) ) {
				return new WP_Error( 'apiclay_invalid_webset_field', __( 'Webset mapping must be an array of column mappings.', 'apiclay' ) );
			}
			if ( ! empty( $args['mapping'] ) ) {
				$params['mapping'] = array_values( $args['mapping'] );
			}
		}

		if ( isset( $args['extract'] ) && null !== $args['extract'] && '' !== $args['extract'] ) {
			if ( ! self::is_json_object_array( $args['extract'] ) ) {
				return new WP_Error( 'apiclay_invalid_webset_field', __( 'Webset extract config must be a JSON object.', 'apiclay' ) );
			}
			if ( ! empty( $args['extract'] ) ) {
				$params['extract'] = $args['extract'];
			}
		}

		if ( array_key_exists( 'concurrency', $args ) && null !== $args['concurrency'] && '' !== trim( (string) $args['concurrency'] ) ) {
			$conc = $args['concurrency'];
			if ( is_bool( $conc ) || ( ! is_int( $conc ) && ! preg_match( '/^\d+$/', trim( (string) $conc ) ) ) ) {
				return new WP_Error( 'apiclay_invalid_webset_field', __( 'Webset concurrency must be a positive integer.', 'apiclay' ) );
			}
			$conc_int = (int) $conc;
			if ( $conc_int < 1 ) {
				return new WP_Error( 'apiclay_invalid_webset_field', __( 'Webset concurrency must be 1 or greater.', 'apiclay' ) );
			}
			$params['concurrency'] = $conc_int;
		}

		if ( array_key_exists( 'max_cost_credits', $args ) && null !== $args['max_cost_credits'] && '' !== trim( (string) $args['max_cost_credits'] ) ) {
			$cap = $args['max_cost_credits'];
			if ( is_bool( $cap ) || ! is_numeric( $cap ) || ! is_finite( (float) $cap ) || (float) $cap <= 0 ) {
				return new WP_Error( 'apiclay_invalid_webset_field', __( 'max_cost_credits must be a positive finite number.', 'apiclay' ) );
			}
			$params['max_cost_credits'] = (float) $cap;
		}

		return $this->call_tool( 'apiclay_webset_create', $params );
	}

	/**
	 * 14. apiclay_webset_status (free): Show one webset or list all recent websets.
	 *
	 * @param string $webset_id Optional webset ID.
	 * @return array|WP_Error
	 */
	public function webset_status( $webset_id = '' ) {
		$params = array();
		$raw_id = trim( (string) $webset_id );
		if ( '' !== $raw_id ) {
			$clean_id = self::sanitize_bridge_id( $raw_id, 'webset_id' );
			if ( is_wp_error( $clean_id ) ) {
				return $clean_id;
			}
			$params['webset_id'] = $clean_id;
		}

		return $this->call_tool( 'apiclay_webset_status', $params );
	}

	/**
	 * 15. apiclay_webset_results (free): Page through a webset's rows or request an export link.
	 *
	 * @param string $webset_id Webset ID.
	 * @param array  $args      Optional: offset (>=0), limit (>0), export (e.g. 'jsonl', 'csv').
	 * @return array|WP_Error
	 */
	public function webset_results( $webset_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}

		$args   = is_array( $args ) ? $args : array();
		$params = array( 'webset_id' => $clean_id );

		if ( isset( $args['export'] ) && '' !== trim( (string) $args['export'] ) ) {
			$fmt = strtolower( trim( sanitize_text_field( (string) $args['export'] ) ) );
			$params['export'] = $fmt;
		} else {
			if ( array_key_exists( 'offset', $args ) && null !== $args['offset'] && '' !== trim( (string) $args['offset'] ) ) {
				if ( is_bool( $args['offset'] ) || ! is_numeric( $args['offset'] ) ) {
					return new WP_Error( 'apiclay_invalid_offset', __( 'offset must be a non-negative integer.', 'apiclay' ) );
				}
				$params['offset'] = max( 0, (int) $args['offset'] );
			}
			if ( array_key_exists( 'limit', $args ) && null !== $args['limit'] && '' !== trim( (string) $args['limit'] ) ) {
				if ( is_bool( $args['limit'] ) || ! is_numeric( $args['limit'] ) ) {
					return new WP_Error( 'apiclay_invalid_limit', __( 'limit must be a positive integer.', 'apiclay' ) );
				}
				$limit = (int) $args['limit'];
				if ( $limit > 0 ) {
					$params['limit'] = $limit;
				}
			}
		}

		return $this->call_tool( 'apiclay_webset_results', $params );
	}

	/**
	 * 16. apiclay_extract_url (billed): Extract one URL or a batch of URLs via MCP.
	 *
	 * Server-owned batch size caps, proxy pool names, format/render modes, and selector caps
	 * are enforced authoritatively by ApiClay.
	 *
	 * @param array $args Extraction arguments matching the ApiClay MCP tool input schema.
	 * @return array|WP_Error
	 */
	public function extract_url( $args = array() ) {
		$args     = is_array( $args ) ? $args : array();
		$has_one  = isset( $args['url'] ) && '' !== trim( (string) $args['url'] );
		$has_many = isset( $args['urls'] ) && is_array( $args['urls'] ) && ! empty( $args['urls'] );

		if ( $has_one === $has_many ) {
			return new WP_Error(
				'apiclay_invalid_extract_target',
				__( 'Provide either "url" (one webpage) or "urls" (a list of webpages), not both.', 'apiclay' )
			);
		}

		$params = array();
		if ( $has_one ) {
			$clean_url = ApiClay_Client::sanitize_extract_url( (string) $args['url'] );
			if ( is_wp_error( $clean_url ) ) {
				return $clean_url;
			}
			$params['url'] = $clean_url;
		} else {
			$raw_urls   = array_values( $args['urls'] );
			$clean_urls = array();
			foreach ( $raw_urls as $u ) {
				$cu = ApiClay_Client::sanitize_extract_url( (string) $u );
				if ( is_wp_error( $cu ) ) {
					return $cu;
				}
				$clean_urls[] = $cu;
			}
			$params['urls'] = $clean_urls;
		}

		if ( isset( $args['format'] ) && '' !== trim( (string) $args['format'] ) ) {
			$fmt = ApiClay_Client::normalize_extract_format( (string) $args['format'] );
			if ( is_wp_error( $fmt ) ) {
				return $fmt;
			}
			$params['format'] = $fmt;
		}

		if ( isset( $args['render'] ) && '' !== trim( (string) $args['render'] ) ) {
			$render = ApiClay_Client::sanitize_render_mode( (string) $args['render'] );
			if ( is_wp_error( $render ) ) {
				return $render;
			}
			$params['render'] = $render;
		}

		if ( isset( $args['selector'] ) && '' !== trim( (string) $args['selector'] ) ) {
			$selector = trim( (string) $args['selector'] );
			if ( preg_match( '/[\x00-\x1f\x7f]/', $selector ) ) {
				return new WP_Error( 'apiclay_invalid_selector', __( 'CSS selector must not contain control characters.', 'apiclay' ) );
			}
			$params['selector'] = $selector;
		}

		if ( isset( $args['proxy_type'] ) && '' !== trim( (string) $args['proxy_type'] ) ) {
			$ptype = trim( (string) $args['proxy_type'] );
			if ( preg_match( '/[\x00-\x1f\x7f]/', $ptype ) ) {
				return new WP_Error( 'apiclay_invalid_proxy', __( 'proxy_type must not contain control characters.', 'apiclay' ) );
			}
			$params['proxy_type'] = $ptype;
		}

		if ( isset( $args['country'] ) && '' !== trim( (string) $args['country'] ) ) {
			$country = strtoupper( trim( (string) $args['country'] ) );
			if ( preg_match( '/[\x00-\x1f\x7f]/', $country ) ) {
				return new WP_Error( 'apiclay_invalid_country', __( 'country must not contain control characters.', 'apiclay' ) );
			}
			$params['country'] = $country;
		}

		if ( array_key_exists( 'cap_bytes', $args ) && null !== $args['cap_bytes'] && '' !== trim( (string) $args['cap_bytes'] ) ) {
			if ( is_bool( $args['cap_bytes'] ) || ! is_numeric( $args['cap_bytes'] ) ) {
				return new WP_Error( 'apiclay_invalid_proxy', __( 'cap_bytes must be a positive integer.', 'apiclay' ) );
			}
			$cap = (int) $args['cap_bytes'];
			if ( $cap <= 0 ) {
				return new WP_Error( 'apiclay_invalid_proxy', __( 'cap_bytes must be a positive integer.', 'apiclay' ) );
			}
			$params['cap_bytes'] = $cap;
		}

		if ( isset( $args['hostname'] ) && '' !== trim( (string) $args['hostname'] ) ) {
			$valid_host = ApiClay_Client::validate_proxy_host_port( (string) $args['hostname'] );
			if ( is_wp_error( $valid_host ) ) {
				return $valid_host;
			}
			$params['hostname'] = $valid_host;
			unset( $params['cap_bytes'], $params['proxy_type'], $params['country'] );
			if ( isset( $args['username'] ) && '' !== (string) $args['username'] ) {
				$raw_user = (string) $args['username'];
				if ( preg_match( '/[\x00-\x1f\x7f]/', $raw_user ) ) {
					return new WP_Error( 'apiclay_invalid_proxy', __( 'Proxy username must not contain control characters.', 'apiclay' ) );
				}
				$params['username'] = sanitize_text_field( $raw_user );
			}
			if ( isset( $args['password'] ) && '' !== (string) $args['password'] ) {
				$raw_pass = (string) $args['password'];
				if ( preg_match( '/[\x00-\x1f\x7f]/', $raw_pass ) ) {
					return new WP_Error( 'apiclay_invalid_proxy', __( 'Proxy password must not contain control characters.', 'apiclay' ) );
				}
				$params['password'] = $raw_pass;
			}
		}

		// Default to saved plugin proxy settings if caller omitted both proxy_type and hostname.
		if ( ! isset( $params['proxy_type'] ) && ! isset( $params['hostname'] ) ) {
			$settings = $this->client->get_settings();
			$mode     = isset( $settings['extract_proxy_mode'] ) ? trim( (string) $settings['extract_proxy_mode'] ) : 'apiclay_residential';
			if ( 'custom' === $mode ) {
				$custom = $this->client->get_saved_custom_proxy();
				if ( ! is_array( $custom ) || empty( $custom['hostname'] ) ) {
					return new WP_Error(
						'apiclay_missing_custom_proxy',
						__( 'Own proxy mode is selected, but no proxy host and port is configured in ApiClay > Settings.', 'apiclay' )
					);
				}
				$valid_host = ApiClay_Client::validate_proxy_host_port( (string) $custom['hostname'] );
				if ( is_wp_error( $valid_host ) ) {
					return $valid_host;
				}
				$params['hostname'] = $valid_host;
				unset( $params['cap_bytes'] );
				if ( ! empty( $custom['username'] ) ) {
					$params['username'] = sanitize_text_field( (string) $custom['username'] );
				}
				if ( ! empty( $custom['password'] ) ) {
					$params['password'] = (string) $custom['password'];
				}
			} else {
				if ( '' === $mode || 'none' === strtolower( $mode ) ) {
					$mode = 'apiclay_residential';
				}
				$pool                 = 0 === strpos( $mode, 'apiclay_' ) ? substr( $mode, strlen( 'apiclay_' ) ) : $mode;
				$params['proxy_type'] = '' !== trim( $pool ) ? trim( $pool ) : 'residential';
				$saved_country        = isset( $settings['extract_proxy_country'] ) ? strtoupper( trim( (string) $settings['extract_proxy_country'] ) ) : '';
				if ( '' !== $saved_country && ! preg_match( '/[\x00-\x20\x7f]/', $saved_country ) ) {
					$params['country'] = $saved_country;
				}
				$saved_cap = isset( $settings['extract_proxy_cap_bytes'] ) ? absint( $settings['extract_proxy_cap_bytes'] ) : ApiClay_Client::DEFAULT_PROXY_CAP_BYTES;
				if ( $saved_cap > 0 ) {
					$params['cap_bytes'] = $saved_cap;
				}
			}
		}

		return $this->call_tool( 'apiclay_extract_url', $params );
	}

	/**
	 * 17. apiclay_import_spec (free): Parse a pasted OpenAPI/Swagger, cURL, Postman, HAR, or Recorder spec into route drafts.
	 *
	 * Forwards kind verbatim to ApiClay so the gateway enforces allowed import kinds authoritatively.
	 *
	 * @param string $content Raw specification text.
	 * @param string $kind    Optional format hint.
	 * @return array|WP_Error
	 */
	public function import_spec( $content, $kind = '' ) {
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return new WP_Error( 'apiclay_invalid_import', __( 'Specification content is required.', 'apiclay' ) );
		}

		$params     = array( 'content' => $content );
		$clean_kind = strtolower( trim( (string) $kind ) );
		if ( '' !== $clean_kind ) {
			if ( preg_match( '/[\x00-\x1f\x7f]/', $clean_kind ) ) {
				return new WP_Error(
					'apiclay_invalid_import_kind',
					__( 'Import kind must not contain control characters.', 'apiclay' )
				);
			}
			$params['kind'] = $clean_kind;
		}

		return $this->call_tool( 'apiclay_import_spec', $params );
	}

	/**
	 * 18. apiclay_api_create: Create a new API listing on ApiClay.
	 *
	 * Strips keys outside the tool's schema and validates basic types without hardcoding
	 * server-owned status enums or tag/length caps so ApiClay enforces them authoritatively.
	 *
	 * @param array $args Listing fields matching the ApiClay MCP tool input schema.
	 * @return array|WP_Error
	 */
	public function api_create( $args = array() ) {
		if ( ! is_array( $args ) ) {
			return new WP_Error( 'apiclay_invalid_listing', __( 'API listing arguments must be a JSON object.', 'apiclay' ) );
		}

		$params = array();

		if ( isset( $args['status'] ) && '' !== trim( (string) $args['status'] ) ) {
			$params['status'] = strtolower( trim( (string) $args['status'] ) );
		}

		if ( array_key_exists( 'is_active', $args ) && null !== $args['is_active'] && '' !== $args['is_active'] ) {
			if ( ! is_bool( $args['is_active'] ) ) {
				return new WP_Error(
					'apiclay_invalid_listing_active',
					__( 'is_active must be a boolean (true = Publish, false = Save draft).', 'apiclay' )
				);
			}
			$params['is_active'] = $args['is_active'];
		}

		foreach ( array( 'name', 'short_title', 'version', 'about', 'category' ) as $field ) {
			if ( isset( $args[ $field ] ) && is_string( $args[ $field ] ) && '' !== trim( $args[ $field ] ) ) {
				$params[ $field ] = trim( $args[ $field ] );
			}
		}

		if ( isset( $args['tags'] ) && is_array( $args['tags'] ) ) {
			$clean_tags = array();
			foreach ( $args['tags'] as $tag ) {
				$t = trim( sanitize_text_field( (string) $tag ) );
				if ( '' !== $t ) {
					$clean_tags[] = $t;
				}
			}
			if ( ! empty( $clean_tags ) ) {
				$params['tags'] = array_values( array_unique( $clean_tags ) );
			}
		}

		if ( array_key_exists( 'pay_as_you_go_price', $args ) && null !== $args['pay_as_you_go_price'] && '' !== trim( (string) $args['pay_as_you_go_price'] ) ) {
			$raw_price = $args['pay_as_you_go_price'];
			if ( is_bool( $raw_price ) || ! is_numeric( $raw_price ) || ! is_finite( (float) $raw_price ) || (float) $raw_price < 0 ) {
				return new WP_Error( 'apiclay_invalid_price', __( 'pay_as_you_go_price must be a non-negative finite number.', 'apiclay' ) );
			}
			$params['pay_as_you_go_price'] = (float) $raw_price;
		}

		$optional_keys = array(
			'datasource_type',
			'datasource_value',
			'custom_http_routes',
			'datasource_tables',
			'datasource_airtable_token',
			'trial_enabled',
			'trial_requests',
			'rate_limits',
			'plans',
			'active_plan_index',
		);
		foreach ( $optional_keys as $opt_key ) {
			if ( array_key_exists( $opt_key, $args ) && null !== $args[ $opt_key ] && '' !== $args[ $opt_key ] ) {
				$params[ $opt_key ] = $args[ $opt_key ];
			}
		}

		$res = $this->call_tool( 'apiclay_api_create', $params );
		if ( is_wp_error( $res ) || ! is_array( $res ) ) {
			return $res;
		}
		if ( isset( $res['body'] ) && is_array( $res['body'] ) ) {
			if ( isset( $params['status'] ) && ! array_key_exists( 'status', $res['body'] ) ) {
				$res['body']['status'] = $params['status'];
			}
			if ( array_key_exists( 'is_active', $params ) && ! array_key_exists( 'is_active', $res['body'] ) ) {
				$res['body']['is_active'] = (bool) $params['is_active'];
			}
		} else {
			if ( isset( $params['status'] ) && ! array_key_exists( 'status', $res ) ) {
				$res['status'] = $params['status'];
			}
			if ( array_key_exists( 'is_active', $params ) && ! array_key_exists( 'is_active', $res ) ) {
				$res['is_active'] = (bool) $params['is_active'];
			}
		}
		return $res;
	}

	/**
	 * Validate a bridge resource ID (monitor_id, webset_id) for URL path safety only.
	 *
	 * Blocks empty strings, traversal segments, slashes, query/fragment delimiters, whitespace,
	 * control characters, and encoded traversal while letting ApiClay enforce ID format/length.
	 *
	 * @param mixed  $raw_id Raw identifier.
	 * @param string $label  Field name for error messages.
	 * @return string|WP_Error
	 */
	public static function sanitize_bridge_id( $raw_id, $label = 'id' ) {
		$clean = trim( (string) $raw_id );
		if (
			'' === $clean ||
			'.' === $clean ||
			'..' === $clean ||
			false !== strpos( $clean, '..' ) ||
			false !== strpos( $clean, '/' ) ||
			false !== strpos( $clean, '\\' ) ||
			false !== strpos( $clean, '?' ) ||
			false !== strpos( $clean, '#' ) ||
			preg_match( '/[\x00-\x20\x7f]/', $clean ) ||
			preg_match( '/%(?:2e|2f|5c|25|00|3f|23|3b)/i', $clean )
		) {
			return new WP_Error(
				'apiclay_invalid_id',
				sprintf(
					/* translators: %s: identifier field name. */
					__( 'Invalid %s: contains unsafe URL path characters.', 'apiclay' ),
					sanitize_key( $label )
				)
			);
		}
		return $clean;
	}

	/**
	 * Validate a Client App vendor segment for URL path safety only.
	 *
	 * Server-owned vendor slug rules and platform-vendor restrictions are enforced authoritatively by ApiClay.
	 *
	 * @param mixed $vendor Raw vendor input.
	 * @return string|WP_Error
	 */
	public static function sanitize_client_app_vendor( $vendor ) {
		return ApiClay_Client::sanitize_vendor( $vendor );
	}

	/**
	 * Check whether a PHP value represents a JSON object (empty or associative array, never a sequential list).
	 *
	 * @param mixed $value Candidate body value.
	 * @return bool
	 */
	public static function is_json_object_array( $value ) {
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( empty( $value ) ) {
			return true;
		}
		return array_keys( $value ) !== range( 0, count( $value ) - 1 );
	}

	/**
	 * Detect this WordPress site's exact public HTTPS origin (scheme://host[:port]).
	 *
	 * Returns empty string for plain http:// or localhost sites because ApiClay
	 * Client Apps allow localhost automatically and require exact https:// origins
	 * for public websites.
	 *
	 * @param string|null $site_url Optional URL override for testing; defaults to home_url().
	 * @return string
	 */
	public static function detect_site_origin( $site_url = null ) {
		$url   = null !== $site_url ? (string) $site_url : home_url( '/' );
		$parts = wp_parse_url( trim( $url ) );

		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host = strtolower( trim( (string) $parts['host'] ) );
		if ( 'localhost' === $host || '127.0.0.1' === $host || '::1' === $host || '[::1]' === $host || preg_match( '/\.local$/', $host ) ) {
			return '';
		}

		$origin = 'https://' . $host;
		if ( ! empty( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			$origin .= ':' . (int) $parts['port'];
		}

		return $origin;
	}

	/**
	 * Parse newline-separated route lines ("GET vendor/path" or "vendor/path") into
	 * the exact [{ vendor, method, path }] array expected by Client App MCP tools.
	 *
	 * @param string $raw_text Textarea lines.
	 * @return array|WP_Error
	 */
	public static function parse_routes_text( $raw_text ) {
		$lines  = preg_split( '/\r\n|\r|\n/', (string) $raw_text );
		$routes = array();

		foreach ( $lines as $line ) {
			$trimmed = trim( $line );
			if ( '' === $trimmed || 0 === strpos( $trimmed, '#' ) ) {
				continue;
			}

			$method = 'GET';
			$target = $trimmed;

			if ( preg_match( '/^([A-Z]{2,16})\s+(.+)$/i', $trimmed, $m ) ) {
				$method = strtoupper( $m[1] );
				$target = trim( $m[2] );
			}

			$target = ltrim( $target, '/' );
			$parts  = explode( '/', $target, 2 );
			if ( count( $parts ) < 2 ) {
				return new WP_Error(
					'apiclay_invalid_route',
					sprintf(
						/* translators: %s: offending route line. */
						__( 'Invalid route "%s". Use "METHOD vendor/path" or "vendor/path".', 'apiclay' ),
						sanitize_text_field( $trimmed )
					)
				);
			}

			$routes[] = array(
				'vendor' => $parts[0],
				'method' => $method,
				'path'   => '/' . ltrim( $parts[1], '/' ),
			);
		}

		return self::sanitize_client_app_routes( $routes );
	}

	/**
	 * Validate an array of Client App route specs: [{ vendor, method, path }].
	 *
	 * @param mixed $raw_routes Raw routes list.
	 * @return array|WP_Error
	 */
	public static function sanitize_client_app_routes( $raw_routes ) {
		if ( ! is_array( $raw_routes ) || empty( $raw_routes ) ) {
			return new WP_Error( 'apiclay_invalid_routes', __( 'At least one route ({vendor, method, path}) is required.', 'apiclay' ) );
		}

		$clean = array();
		$seen  = array();

		foreach ( $raw_routes as $item ) {
			if ( ! is_array( $item ) ) {
				return new WP_Error( 'apiclay_invalid_routes', __( 'Each route must specify vendor, method, and path.', 'apiclay' ) );
			}

			$vendor = self::sanitize_client_app_vendor( isset( $item['vendor'] ) ? $item['vendor'] : '' );
			if ( is_wp_error( $vendor ) ) {
				return $vendor;
			}

			$method = self::sanitize_mcp_method( isset( $item['method'] ) ? $item['method'] : 'GET' );
			if ( is_wp_error( $method ) ) {
				return $method;
			}

			$path = ApiClay_Client::sanitize_path( isset( $item['path'] ) ? $item['path'] : '' );
			if ( is_wp_error( $path ) ) {
				return $path;
			}

			$normalized_path = '/' . ltrim( $path, '/' );
			$dedupe_key      = strtolower( $vendor ) . '|' . $method . '|' . $normalized_path;
			if ( isset( $seen[ $dedupe_key ] ) ) {
				continue;
			}
			$seen[ $dedupe_key ] = true;

			$clean[] = array(
				'vendor' => $vendor,
				'method' => $method,
				'path'   => $normalized_path,
			);
		}

		if ( empty( $clean ) ) {
			return new WP_Error( 'apiclay_invalid_routes', __( 'At least one valid vendor route is required.', 'apiclay' ) );
		}

		return $clean;
	}

	/**
	 * Normalize web origins for Client Apps with basic URL/control-character safety.
	 *
	 * Origin count caps and server-specific origin policies are enforced authoritatively by ApiClay.
	 *
	 * @param mixed $raw_origins Array or newline/comma string of web origins.
	 * @return array|WP_Error
	 */
	public static function sanitize_web_origins( $raw_origins ) {
		if ( is_string( $raw_origins ) ) {
			$raw_origins = preg_split( '/[\r\n,]+/', $raw_origins );
		}
		if ( ! is_array( $raw_origins ) ) {
			return new WP_Error( 'apiclay_invalid_origin', __( 'Web origins must be a list of origin URLs.', 'apiclay' ) );
		}

		$clean = array();
		foreach ( $raw_origins as $raw ) {
			$origin = rtrim( trim( (string) $raw ), '/' );
			if ( '' === $origin ) {
				continue;
			}
			if ( preg_match( '/[\x00-\x20\x7f]/', $origin ) ) {
				return new WP_Error(
					'apiclay_invalid_origin',
					__( 'Web origin must not contain whitespace or control characters.', 'apiclay' )
				);
			}
			$parsed = wp_parse_url( $origin );
			if (
				! is_array( $parsed ) ||
				empty( $parsed['scheme'] ) ||
				'https' !== strtolower( (string) $parsed['scheme'] ) ||
				empty( $parsed['host'] ) ||
				! empty( $parsed['user'] ) ||
				! empty( $parsed['pass'] ) ||
				! empty( $parsed['query'] ) ||
				! empty( $parsed['fragment'] ) ||
				( isset( $parsed['path'] ) && '' !== $parsed['path'] && '/' !== $parsed['path'] )
			) {
				return new WP_Error(
					'apiclay_invalid_origin',
					__( 'Web origins must be exact https://host[:port] origins with no path, query, or credentials.', 'apiclay' )
				);
			}
			$canon = 'https://' . strtolower( (string) $parsed['host'] );
			if ( ! empty( $parsed['port'] ) && 443 !== (int) $parsed['port'] ) {
				$canon .= ':' . (int) $parsed['port'];
			}
			if ( ! in_array( $canon, $clean, true ) ) {
				$clean[] = $canon;
			}
		}

		return $clean;
	}

	/**
	 * Validate HTTP method token for MCP calls (uppercase ASCII token; server enforces route method support).
	 *
	 * @param mixed $method Raw HTTP method.
	 * @return string|WP_Error
	 */
	public static function sanitize_mcp_method( $method ) {
		$upper = strtoupper( trim( (string) $method ) );
		if ( '' === $upper ) {
			return 'GET';
		}
		if ( ! preg_match( '/^[A-Z]{2,16}$/', $upper ) || 'TRACE' === $upper ) {
			return new WP_Error(
				'apiclay_invalid_method',
				__( 'Invalid HTTP method token.', 'apiclay' )
			);
		}
		return $upper;
	}

	/**
	 * Coerce an associative map into string->string values.
	 *
	 * @param mixed $raw Input map or query string.
	 * @return array
	 */
	private static function sanitize_string_map( $raw ) {
		return ApiClay_Client::parse_query_params( $raw );
	}
}
