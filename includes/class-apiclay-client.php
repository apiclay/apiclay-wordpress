<?php
/**
 * ApiClay server-side gateway client.
 *
 * Wraps WordPress HTTP API calls to https://api.apiclay.com/v1/api/<vendor>/<path>,
 * /v1/api/apiclay/extract, and /v1/mcp with strict input validation, allowed-route
 * enforcement, WordPress transient caching, and structured WP_Error handling.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side HTTP client for the ApiClay unified gateway.
 */
class ApiClay_Client {

	/**
	 * Maximum cache TTL in seconds (7 days).
	 *
	 * @var int
	 */
	const MAX_CACHE_TTL = 604800;

	/** Seconds for which a failed call of a page view is remembered. */
	const FAILURE_TTL = 60;

	/**
	 * Longest wait in seconds for one call of the ApiClay page. ApiClay may take 120 seconds for a page.
	 */
	const MAX_TOOL_TIMEOUT = 125;

	/**
	 * Maximum request timeout in seconds.
	 *
	 * @var int
	 */
	const MAX_TIMEOUT = 60;

	/**
	 * Allowed HTTP methods for gateway requests.
	 *
	 * @var array
	 */
	const ALLOWED_METHODS = array( 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE' );

	/**
	 * Friendly extract format aliases normalized before sending X-ApiClay-Html.
	 * Any other non-empty safe header value is forwarded verbatim to the gateway.
	 *
	 * @var array
	 */
	const EXTRACT_FORMAT_ALIASES = array(
		'semantic' => 'semantic_tree',
	);

	/**
	 * Known UI dropdown proxy pool modes (any apiclay_<pool> slug or custom is forwarded).
	 *
	 * @var array
	 */
	const KNOWN_PROXY_MODES = array(
		'apiclay_datacenter'  => 'datacenter',
		'apiclay_residential' => 'residential',
		'apiclay_isp'         => 'isp',
		'apiclay_mobile'      => 'mobile',
		'custom'              => 'custom',
	);

	/**
	 * Request headers that callers may never override.
	 *
	 * @var array
	 */
	const FORBIDDEN_HEADERS = array(
		'authorization',
		'proxy-authorization',
		'token',
		'host',
		'cookie',
		'content-length',
		'connection',
		'transfer-encoding',
		'x-apiclay-app-id',
	);

	/**
	 * Default per-call proxy data cap in bytes (2 MB).
	 *
	 * @var int
	 */
	const DEFAULT_PROXY_CAP_BYTES = 2097152;

	/**
	 * Maximum HTTP response body size read into PHP memory (5 MB).
	 *
	 * @var int
	 */
	const MAX_RESPONSE_BYTES = 5242880;

	/**
	 * Content-Type media types treated as UTF-8 text or JSON (all others are binary files).
	 *
	 * @var string
	 */
	const TEXT_CONTENT_TYPE_REGEX = '/^(text\/.*|application\/(.*\+)?(json|xml|jsonl|ndjson|x-ndjson|yaml|x-yaml|javascript|x-www-form-urlencoded)|image\/svg\+xml)$/i';

	/**
	 * Return default plugin settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'api_key'                 => '',
			'client_app_id'           => '',
			'default_cache_ttl'       => 300,
			'allowed_routes'          => '',
			'extract_proxy_mode'      => 'apiclay_residential',
			'extract_proxy_country'   => '',
			'extract_proxy_cap_bytes' => self::DEFAULT_PROXY_CAP_BYTES,
			'extract_proxy_hostname'  => '',
			'extract_proxy_username'  => '',
			'extract_proxy_password'  => '',
			'extract_custom_proxy'    => '',
			'timeout'                 => 20,
		);
	}

	/**
	 * Fetch merged plugin settings.
	 *
	 * @return array
	 */
	public function get_settings() {
		$saved = get_option( APICLAY_OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::default_settings() );
	}

	/**
	 * Return configured server-side API key (never expose to frontend HTML/JS).
	 *
	 * @return string
	 */
	public function get_api_key() {
		$settings = $this->get_settings();
		return is_string( $settings['api_key'] ) ? trim( $settings['api_key'] ) : '';
	}

	/**
	 * Return configured browser-safe public Client App ID.
	 *
	 * @return string
	 */
	public function get_client_app_id() {
		$settings = $this->get_settings();
		$app_id   = is_string( $settings['client_app_id'] ) ? trim( $settings['client_app_id'] ) : '';
		$valid    = self::sanitize_app_id( $app_id );
		return is_wp_error( $valid ) ? '' : $valid;
	}

	/**
	 * Return default cache TTL in seconds.
	 *
	 * @return int
	 */
	public function get_default_cache_ttl() {
		$settings = $this->get_settings();
		$ttl      = isset( $settings['default_cache_ttl'] ) ? absint( $settings['default_cache_ttl'] ) : 300;
		return min( self::MAX_CACHE_TTL, $ttl );
	}

	/**
	 * Return configured HTTP timeout in seconds.
	 *
	 * @return int
	 */
	public function get_timeout() {
		$settings = $this->get_settings();
		$timeout  = isset( $settings['timeout'] ) ? absint( $settings['timeout'] ) : 20;
		return max( 5, min( self::MAX_TIMEOUT, $timeout ) );
	}

	/**
	 * Return normalized gateway base URL (strictly HTTPS by default).
	 *
	 * @return string
	 */
	public function get_gateway_url() {
		$base = defined( 'APICLAY_GATEWAY_URL' ) ? APICLAY_GATEWAY_URL : 'https://api.apiclay.com';
		$base = (string) apply_filters( 'apiclay_gateway_url', $base );
		$base = rtrim( trim( $base ), '/' );

		if ( 0 !== stripos( $base, 'https://' ) ) {
			return 'https://api.apiclay.com';
		}
		return $base;
	}

	/**
	 * Validate a vendor segment strictly for URL path safety (no traversal, slashes,
	 * query/fragment characters, whitespace, control characters, or encoded slashes/dots).
	 *
	 * Server-owned vendor slug format and length rules are enforced authoritatively by ApiClay.
	 *
	 * @param mixed $vendor Raw vendor input.
	 * @return string|WP_Error
	 */
	public static function sanitize_vendor( $vendor ) {
		if ( ! is_string( $vendor ) ) {
			return new WP_Error( 'apiclay_invalid_vendor', __( 'ApiClay vendor must be a non-empty string.', 'apiclay' ) );
		}
		$clean = trim( $vendor );
		if ( '' === $clean ) {
			return new WP_Error( 'apiclay_invalid_vendor', __( 'ApiClay vendor must be a non-empty string.', 'apiclay' ) );
		}
		if ( preg_match( '/[\x00-\x20\x7f]/', $clean ) ) {
			return new WP_Error( 'apiclay_invalid_vendor', __( 'ApiClay vendor must not contain whitespace or control characters.', 'apiclay' ) );
		}
		if ( false !== strpos( $clean, '/' ) || false !== strpos( $clean, '\\' ) || false !== strpos( $clean, '?' ) || false !== strpos( $clean, '#' ) ) {
			return new WP_Error( 'apiclay_invalid_vendor', __( 'Invalid ApiClay vendor identifier.', 'apiclay' ) );
		}
		if ( '.' === $clean || '..' === $clean || false !== strpos( $clean, '..' ) || preg_match( '/%(?:2e|2f|5c|25|00|3f|23|3b)/i', $clean ) || preg_match( '/%(?![0-9A-Fa-f]{2})/', $clean ) ) {
			return new WP_Error( 'apiclay_invalid_vendor', __( 'Invalid ApiClay vendor identifier.', 'apiclay' ) );
		}
		return $clean;
	}

	/**
	 * Validate a bridge resource ID (monitor_id, webset_id, run_id, automation_id) for URL path safety.
	 *
	 * @param mixed  $raw_id Raw identifier.
	 * @param string $label  Field label for error messages.
	 * @return string|WP_Error
	 */
	public static function sanitize_bridge_id( $raw_id, $label = 'id' ) {
		if ( ! is_string( $raw_id ) && ! is_int( $raw_id ) ) {
			return new WP_Error( 'apiclay_invalid_id', __( 'Identifier must be a non-empty string.', 'apiclay' ) );
		}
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
			preg_match( '/%(?:2e|2f|5c|25|00|3f|23|3b)/i', $clean ) ||
			preg_match( '/%(?![0-9A-Fa-f]{2})/', $clean )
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
	 * Validate and sanitize a route path for URL path safety.
	 *
	 * Blocks traversal segments (., ..), query/fragment injection (?, #),
	 * backslashes, double slashes, control characters, and encoded traversal.
	 * Server-owned path length caps are enforced authoritatively by ApiClay.
	 *
	 * @param mixed $path Raw route path.
	 * @return string|WP_Error
	 */
	public static function sanitize_path( $path ) {
		if ( ! is_string( $path ) ) {
			return new WP_Error( 'apiclay_invalid_path', __( 'ApiClay path must be a non-empty string.', 'apiclay' ) );
		}
		$clean = trim( $path );
		$clean = trim( $clean, '/' );

		if ( '' === $clean ) {
			return new WP_Error( 'apiclay_invalid_path', __( 'ApiClay route path is required.', 'apiclay' ) );
		}
		if ( preg_match( '/[\x00-\x20\x7f]/', $clean ) ) {
			return new WP_Error( 'apiclay_invalid_path', __( 'ApiClay route path must not contain whitespace or control characters.', 'apiclay' ) );
		}
		if ( false !== strpos( $clean, '?' ) || false !== strpos( $clean, '#' ) || false !== strpos( $clean, '\\' ) ) {
			return new WP_Error( 'apiclay_invalid_path', __( 'ApiClay route path must not contain query strings, fragments, or backslashes.', 'apiclay' ) );
		}
		if ( false !== strpos( $clean, '//' ) || preg_match( '/%(?:2e|2f|5c|25|00|3f|23|3b)/i', $clean ) || preg_match( '/%(?![0-9A-Fa-f]{2})/', $clean ) ) {
			return new WP_Error( 'apiclay_invalid_path', __( 'ApiClay route path contains disallowed traversal sequences.', 'apiclay' ) );
		}

		$segments = explode( '/', $clean );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return new WP_Error( 'apiclay_invalid_path', __( 'ApiClay route path contains invalid segments.', 'apiclay' ) );
			}
			if ( ! preg_match( '/^[A-Za-z0-9._~:@!$&\'()*+,;=%-]+$/', $segment ) ) {
				return new WP_Error( 'apiclay_invalid_path', __( 'ApiClay route path contains unsupported characters.', 'apiclay' ) );
			}
		}

		return $clean;
	}

	/**
	 * Validate a combined "vendor/path" Client App route string.
	 *
	 * @param mixed $route Raw route string.
	 * @return string|WP_Error
	 */
	public static function sanitize_full_route( $route ) {
		if ( ! is_string( $route ) ) {
			return new WP_Error( 'apiclay_invalid_route', __( 'ApiClay route must be a non-empty string.', 'apiclay' ) );
		}
		$trimmed = trim( trim( $route ), '/' );
		$parts   = explode( '/', $trimmed, 2 );
		if ( count( $parts ) < 2 ) {
			return new WP_Error( 'apiclay_invalid_route', __( 'Route must follow the vendor/path format.', 'apiclay' ) );
		}
		$vendor = self::sanitize_vendor( $parts[0] );
		if ( is_wp_error( $vendor ) ) {
			return $vendor;
		}
		$path = self::sanitize_path( $parts[1] );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		return $vendor . '/' . $path;
	}

	/**
	 * Validate an HTTP method against the gateway allowlist.
	 *
	 * @param mixed $method Raw HTTP method.
	 * @return string|WP_Error
	 */
	public static function sanitize_method( $method ) {
		$upper = strtoupper( trim( (string) $method ) );
		if ( '' === $upper ) {
			return 'GET';
		}
		if ( ! in_array( $upper, self::ALLOWED_METHODS, true ) ) {
			return new WP_Error(
				'apiclay_invalid_method',
				sprintf(
					/* translators: %s: comma-separated list of allowed HTTP methods. */
					__( 'Unsupported HTTP method. Allowed: %s.', 'apiclay' ),
					implode( ', ', self::ALLOWED_METHODS )
				)
			);
		}
		return $upper;
	}

	/**
	 * Validate a browser-safe public Client App ID (app_...).
	 * Explicitly rejects secret server API keys (apiclay_...).
	 *
	 * @param mixed $app_id Raw App ID.
	 * @return string|WP_Error
	 */
	public static function sanitize_app_id( $app_id ) {
		if ( ! is_string( $app_id ) ) {
			return new WP_Error( 'apiclay_invalid_app_id', __( 'Client App ID must be a string.', 'apiclay' ) );
		}
		$clean = trim( $app_id );
		if ( '' === $clean ) {
			return new WP_Error( 'apiclay_invalid_app_id', __( 'Client App ID is required.', 'apiclay' ) );
		}
		if ( 0 === stripos( $clean, 'apiclay_' ) ) {
			return new WP_Error(
				'apiclay_secret_key_forbidden',
				__( 'Secret ApiClay API keys (apiclay_*) must never be used as a browser Client App ID. Use a public app_* ID instead.', 'apiclay' )
			);
		}
		if ( ! preg_match( '/^app_[A-Za-z0-9_-]{1,60}$/', $clean ) ) {
			return new WP_Error(
				'apiclay_invalid_app_id',
				__( 'Client App ID must match the public app_* format.', 'apiclay' )
			);
		}
		return $clean;
	}

	/**
	 * Normalize a URL extraction format for X-ApiClay-Html.
	 *
	 * Maps the user-friendly alias "semantic" to "semantic_tree" and forwards any
	 * other control-character-free format string verbatim so new gateway modes work without plugin edits.
	 *
	 * @param string $format Requested format.
	 * @return string|WP_Error
	 */
	public static function normalize_extract_format( $format ) {
		$key = strtolower( trim( (string) $format ) );
		if ( '' === $key ) {
			return 'markdown';
		}
		if ( preg_match( '/[\x00-\x1f\x7f]/', $key ) ) {
			return new WP_Error(
				'apiclay_invalid_format',
				__( 'Extraction format must not contain control characters.', 'apiclay' )
			);
		}
		if ( isset( self::EXTRACT_FORMAT_ALIASES[ $key ] ) ) {
			return self::EXTRACT_FORMAT_ALIASES[ $key ];
		}
		return $key;
	}

	/**
	 * Validate X-ApiClay-Render mode for header safety only.
	 *
	 * Forwards any non-empty control-character-free mode string so new gateway render modes work without plugin edits.
	 *
	 * @param string $render Raw render mode.
	 * @return string|WP_Error
	 */
	public static function sanitize_render_mode( $render ) {
		$mode = strtolower( trim( (string) $render ) );
		if ( '' === $mode ) {
			return 'auto';
		}
		if ( preg_match( '/[\x00-\x1f\x7f]/', $mode ) ) {
			return new WP_Error(
				'apiclay_invalid_render_mode',
				__( 'Render mode must not contain control characters.', 'apiclay' )
			);
		}
		return $mode;
	}

	/**
	 * Validate a custom proxy host:port string (no scheme, credentials, path, or control chars).
	 *
	 * @param mixed $hostname Raw proxy host:port input.
	 * @return string|WP_Error
	 */
	public static function validate_proxy_host_port( $hostname ) {
		if ( ! is_string( $hostname ) ) {
			return new WP_Error(
				'apiclay_invalid_proxy',
				__( 'Proxy host and port must look like proxy.example.com:8080, without http://.', 'apiclay' )
			);
		}
		$clean = trim( $hostname );
		if ( '' === $clean || preg_match( '/[\x00-\x1f\x7f]/', $clean ) || false !== strpos( $clean, '://' ) ) {
			return new WP_Error(
				'apiclay_invalid_proxy',
				__( 'Proxy host and port must look like proxy.example.com:8080, without http://.', 'apiclay' )
			);
		}
		if ( ! preg_match( '/^([^\s@\/?#\\\\]+):(\d{1,5})$/', $clean, $m ) ) {
			return new WP_Error(
				'apiclay_invalid_proxy',
				__( 'Proxy host and port must look like proxy.example.com:8080, without http://.', 'apiclay' )
			);
		}
		$port = (int) $m[2];
		if ( $port < 1 || $port > 65535 ) {
			return new WP_Error(
				'apiclay_invalid_proxy',
				__( 'Proxy port must be between 1 and 65535.', 'apiclay' )
			);
		}
		return strtolower( $m[1] ) . ':' . $port;
	}

	/**
	 * Determine whether a Content-Type header represents text or JSON rather than a binary file.
	 *
	 * @param string $content_type HTTP Content-Type header value.
	 * @return bool
	 */
	public static function is_text_content_type( $content_type ) {
		$raw        = trim( (string) $content_type );
		$media_type = trim( (string) explode( ';', $raw )[0] );
		if ( '' === $media_type ) {
			return true;
		}
		return (bool) preg_match( self::TEXT_CONTENT_TYPE_REGEX, $media_type );
	}

	/**
	 * Check whether a caller-supplied request body contains non-empty content.
	 *
	 * @param mixed $body Candidate body value.
	 * @return bool
	 */
	public static function is_non_empty_body( $body ) {
		if ( null === $body ) {
			return false;
		}
		if ( is_string( $body ) ) {
			return '' !== trim( $body );
		}
		if ( is_array( $body ) ) {
			return ! empty( $body );
		}
		if ( is_object( $body ) ) {
			return ! empty( get_object_vars( $body ) );
		}
		return true;
	}

	/**
	 * Read saved own-proxy credentials from structured settings with fallback to legacy JSON.
	 *
	 * @return array|null Associative array with hostname, username, password, or null when unset.
	 */
	public function get_saved_custom_proxy() {
		$settings = $this->get_settings();
		$hostname = isset( $settings['extract_proxy_hostname'] ) ? trim( (string) $settings['extract_proxy_hostname'] ) : '';
		$username = isset( $settings['extract_proxy_username'] ) ? trim( (string) $settings['extract_proxy_username'] ) : '';
		$password = isset( $settings['extract_proxy_password'] ) ? (string) $settings['extract_proxy_password'] : '';

		if ( '' !== $hostname ) {
			return array(
				'hostname' => $hostname,
				'username' => $username,
				'password' => $password,
			);
		}

		// Backwards-compatible fallback for sites upgraded from legacy JSON storage.
		$raw_legacy = isset( $settings['extract_custom_proxy'] ) ? trim( (string) $settings['extract_custom_proxy'] ) : '';
		if ( '' !== $raw_legacy ) {
			$decoded = json_decode( $raw_legacy, true );
			if ( is_array( $decoded ) && ! empty( $decoded['hostname'] ) && is_string( $decoded['hostname'] ) ) {
				return array(
					'hostname' => trim( $decoded['hostname'] ),
					'username' => isset( $decoded['username'] ) && is_string( $decoded['username'] ) ? trim( $decoded['username'] ) : '',
					'password' => isset( $decoded['password'] ) && is_string( $decoded['password'] ) ? $decoded['password'] : '',
				);
			}
		}

		return null;
	}

	/**
	 * Validate target URL for /v1/api/apiclay/extract.
	 *
	 * @param mixed $url Raw URL.
	 * @return string|WP_Error
	 */
	public static function sanitize_extract_url( $url ) {
		if ( ! is_string( $url ) ) {
			return new WP_Error( 'apiclay_invalid_url', __( 'Target URL must be a string.', 'apiclay' ) );
		}
		$clean = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		if ( '' === $clean ) {
			return new WP_Error( 'apiclay_invalid_url', __( 'Please provide a valid http:// or https:// URL.', 'apiclay' ) );
		}
		$parts = wp_parse_url( $clean );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return new WP_Error( 'apiclay_invalid_url', __( 'Target URL must include a valid scheme and hostname.', 'apiclay' ) );
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return new WP_Error( 'apiclay_invalid_url', __( 'Only http:// and https:// URLs are supported.', 'apiclay' ) );
		}
		$host = strtolower( trim( $parts['host'], '[]' ) );
		if ( 'localhost' === $host || '127.0.0.1' === $host || '::1' === $host || '0.0.0.0' === $host || preg_match( '/\.local$/', $host ) ) {
			return new WP_Error( 'apiclay_unsafe_url', __( 'Local and private hostnames cannot be extracted.', 'apiclay' ) );
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return new WP_Error( 'apiclay_unsafe_url', __( 'Private or reserved IP addresses cannot be extracted.', 'apiclay' ) );
		}
		return $clean;
	}

	/**
	 * Check whether vendor/path is permitted by the Allowed Routes setting.
	 *
	 * When Allowed Routes is empty, all sanitized routes are permitted.
	 * Patterns support exact matches ("weather/forecast") or trailing prefix
	 * wildcards ("weather/*").
	 *
	 * @param string $vendor Sanitized vendor slug.
	 * @param string $path   Sanitized route path.
	 * @return bool
	 */
	public function is_route_allowed( $vendor, $path ) {
		$settings = $this->get_settings();
		$raw      = isset( $settings['allowed_routes'] ) ? trim( (string) $settings['allowed_routes'] ) : '';
		if ( '' === $raw ) {
			return true;
		}

		$target = strtolower( $vendor . '/' . $path );
		$lines  = preg_split( '/\r\n|\r|\n/', $raw );

		foreach ( $lines as $line ) {
			$pattern = strtolower( trim( trim( $line ), '/' ) );
			if ( '' === $pattern || 0 === strpos( $pattern, '#' ) ) {
				continue;
			}
			if ( '*' === $pattern || $pattern === $target ) {
				return true;
			}
			if ( '/*' === substr( $pattern, -2 ) ) {
				$prefix = substr( $pattern, 0, -1 );
				if ( 0 === strpos( $target, $prefix ) ) {
					return true;
				}
			} elseif ( '*' === substr( $pattern, -1 ) ) {
				$prefix = substr( $pattern, 0, -1 );
				if ( '' !== $prefix && 0 === strpos( $target, $prefix ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Parse a query string or associative array into sanitized query parameters.
	 *
	 * @param mixed $query Query array or query string (e.g. "q=news&limit=5").
	 * @return array
	 */
	public static function parse_query_params( $query ) {
		if ( is_array( $query ) ) {
			$out = array();
			foreach ( $query as $k => $v ) {
				$key = sanitize_text_field( (string) $k );
				if ( '' === $key || null === $v ) {
					continue;
				}
				if ( is_bool( $v ) ) {
					$out[ $key ] = $v ? 'true' : 'false';
				} elseif ( is_scalar( $v ) ) {
					$out[ $key ] = (string) $v;
				} else {
					$out[ $key ] = wp_json_encode( $v );
				}
			}
			return $out;
		}

		if ( is_string( $query ) && '' !== trim( $query ) ) {
			$trimmed = ltrim( trim( $query ), '?' );
			$parsed  = array();
			parse_str( $trimmed, $parsed );
			return self::parse_query_params( $parsed );
		}

		return array();
	}

	/**
	 * Safely extract a nested value from decoded JSON data using dot notation.
	 *
	 * Example: "data.items.0.title"
	 *
	 * @param mixed  $data       Decoded array/object response.
	 * @param string $field_path Dot-separated key path.
	 * @return mixed|null
	 */
	public static function extract_field( $data, $field_path ) {
		$path = trim( (string) $field_path );
		if ( '' === $path ) {
			return $data;
		}
		$segments = explode( '.', $path );
		$current  = $data;

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '__proto__' === $segment || 'constructor' === $segment ) {
				return null;
			}
			if ( is_array( $current ) ) {
				if ( array_key_exists( $segment, $current ) ) {
					$current = $current[ $segment ];
				} elseif ( ctype_digit( $segment ) && array_key_exists( (int) $segment, $current ) ) {
					$current = $current[ (int) $segment ];
				} else {
					return null;
				}
			} elseif ( is_object( $current ) && isset( $current->$segment ) ) {
				$current = $current->$segment;
			} else {
				return null;
			}
		}

		return $current;
	}

	/**
	 * Build the X-Proxy-Config header JSON from plugin settings or an explicit override.
	 *
	 * @param mixed $override Optional per-call proxy array or JSON string.
	 * @return string|WP_Error Empty string when disabled.
	 */
	public function build_extract_proxy_header( $override = null ) {
		if ( null !== $override && '' !== $override ) {
			$spec = null;
			if ( is_array( $override ) ) {
				$spec = $override;
			} elseif ( is_string( $override ) ) {
				$decoded = json_decode( trim( $override ), true );
				if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
					return new WP_Error( 'apiclay_invalid_proxy', __( 'Invalid X-Proxy-Config JSON.', 'apiclay' ) );
				}
				$spec = $decoded;
			}
			if ( is_array( $spec ) ) {
				if ( isset( $spec['hostname'] ) && '' !== trim( (string) $spec['hostname'] ) ) {
					$valid_host = self::validate_proxy_host_port( (string) $spec['hostname'] );
					if ( is_wp_error( $valid_host ) ) {
						return $valid_host;
					}
					$spec['hostname'] = $valid_host;
					unset( $spec['cap_bytes'] );
				}
				if ( isset( $spec['username'] ) && is_string( $spec['username'] ) && preg_match( '/[\x00-\x1f\x7f]/', $spec['username'] ) ) {
					return new WP_Error( 'apiclay_invalid_proxy', __( 'Proxy username must not contain control characters.', 'apiclay' ) );
				}
				if ( isset( $spec['password'] ) && is_string( $spec['password'] ) && preg_match( '/[\x00-\x1f\x7f]/', $spec['password'] ) ) {
					return new WP_Error( 'apiclay_invalid_proxy', __( 'Proxy password must not contain control characters.', 'apiclay' ) );
				}
				return (string) wp_json_encode( $spec );
			}
		}

		$settings = $this->get_settings();
		$mode     = isset( $settings['extract_proxy_mode'] ) ? trim( (string) $settings['extract_proxy_mode'] ) : 'apiclay_residential';

		// Migrate any legacy saved "none" or empty value safely to the default ApiClay residential pool.
		if ( '' === $mode || 'none' === strtolower( $mode ) ) {
			$mode = 'apiclay_residential';
		}

		if ( 'custom' === $mode ) {
			$saved_proxy = $this->get_saved_custom_proxy();
			if ( null === $saved_proxy ) {
				return new WP_Error(
					'apiclay_missing_custom_proxy',
					__( 'Own proxy mode is selected, but no proxy host and port is configured in ApiClay > Settings.', 'apiclay' )
				);
			}
			$valid_host = self::validate_proxy_host_port( $saved_proxy['hostname'] );
			if ( is_wp_error( $valid_host ) ) {
				return $valid_host;
			}
			$spec = array(
				'hostname' => $valid_host,
				'username' => isset( $saved_proxy['username'] ) ? (string) $saved_proxy['username'] : '',
				'password' => isset( $saved_proxy['password'] ) ? (string) $saved_proxy['password'] : '',
			);
			return (string) wp_json_encode( $spec );
		}

		// Accept any apiclay_<pool> mode (or bare pool slug) so new /v1/pricing/catalog pools work without plugin edits.
		$pool_type = 0 === strpos( $mode, 'apiclay_' ) ? substr( $mode, strlen( 'apiclay_' ) ) : $mode;
		$pool_type = trim( $pool_type );
		if ( '' === $pool_type || preg_match( '/[\x00-\x20\x7f]/', $pool_type ) ) {
			$pool_type = 'residential';
		}
		$cap_bytes = isset( $settings['extract_proxy_cap_bytes'] ) ? absint( $settings['extract_proxy_cap_bytes'] ) : self::DEFAULT_PROXY_CAP_BYTES;
		if ( $cap_bytes <= 0 ) {
			$cap_bytes = self::DEFAULT_PROXY_CAP_BYTES;
		}
		$spec = array(
			'apiclay'   => $pool_type,
			'cap_bytes' => $cap_bytes,
		);

		$country = isset( $settings['extract_proxy_country'] ) ? strtoupper( trim( (string) $settings['extract_proxy_country'] ) ) : '';
		if ( '' !== $country && ! preg_match( '/[\x00-\x20\x7f]/', $country ) ) {
			$spec['country'] = $country;
		}

		return (string) wp_json_encode( $spec );
	}

	/**
	 * Return current cache namespace version integer.
	 *
	 * @return int
	 */
	public static function get_cache_version() {
		$ver = absint( get_option( APICLAY_CACHE_VERSION_KEY, 1 ) );
		return $ver > 0 ? $ver : 1;
	}

	/**
	 * Increment cache version to instantaneously invalidate all cached responses.
	 *
	 * @return int New cache version.
	 */
	public static function bump_cache_version() {
		$next = self::get_cache_version() + 1;
		update_option( APICLAY_CACHE_VERSION_KEY, $next, false );
		return $next;
	}

	/**
	 * Build a bounded WordPress transient key (< 64 characters).
	 *
	 * Includes a SHA-256 fingerprint of the effective API key so programmatic
	 * per-call key overrides never share cached responses across accounts.
	 *
	 * @param string $method  HTTP method.
	 * @param string $url     Full request URL.
	 * @param array  $headers Non-secret request headers affecting representation.
	 * @param string $api_key Effective API key used for the request.
	 * @param string $body    Request body of a cached POST, empty for all other calls.
	 * @return string
	 */
	public static function build_cache_key( $method, $url, $headers = array(), $api_key = '', $body = '' ) {
		$vary = array();
		foreach ( $headers as $k => $v ) {
			$lk = strtolower( (string) $k );
			if ( in_array( $lk, array( 'authorization', 'token', 'x-request-id', 'user-agent' ), true ) ) {
				continue;
			}
			$vary[ $lk ] = (string) $v;
		}
		ksort( $vary );

		$key_hash = '' !== trim( (string) $api_key ) ? hash( 'sha256', trim( (string) $api_key ) ) : '';

		$fingerprint = hash(
			'sha256',
			$method . "\0" . $url . "\0" . wp_json_encode( $vary ) . "\0" . $key_hash . ( '' !== $body ? "\0" . $body : '' )
		);

		return 'apiclay_c' . self::get_cache_version() . '_' . substr( $fingerprint, 0, 32 );
	}

	/**
	 * Keep a failed call for a short time, so a broken API does not slow down every page view.
	 *
	 * @param string   $cache_key Cache key of the call.
	 * @param WP_Error $error     The failure.
	 * @return WP_Error The same failure.
	 */
	private static function remember_failure( $cache_key, $error ) {
		set_transient(
			$cache_key,
			array(
				'failed_code'    => $error->get_error_code(),
				'failed_message' => $error->get_error_message(),
				'failed_data'    => $error->get_error_data(),
			),
			self::FAILURE_TTL
		);
		return $error;
	}

	/**
	 * Sanitize caller-supplied custom HTTP headers.
	 *
	 * @param array $raw_headers Associative header array.
	 * @return array|WP_Error
	 */
	public static function sanitize_headers( $raw_headers ) {
		$clean = array();
		if ( ! is_array( $raw_headers ) ) {
			return $clean;
		}

		$seen_lower = array();
		foreach ( $raw_headers as $name => $value ) {
			if ( null === $value || '' === $value ) {
				continue;
			}
			$header_name = trim( (string) $name );
			if ( ! preg_match( '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]{1,128}$/', $header_name ) ) {
				return new WP_Error( 'apiclay_invalid_header', __( 'Invalid HTTP header name.', 'apiclay' ) );
			}
			$lower = strtolower( $header_name );
			if ( in_array( $lower, self::FORBIDDEN_HEADERS, true ) ) {
				continue;
			}
			$header_val = trim( (string) $value );
			if ( preg_match( '/[\x00-\x1f\x7f]/', $header_val ) ) {
				return new WP_Error( 'apiclay_invalid_header', __( 'HTTP header value contains control characters.', 'apiclay' ) );
			}
			if ( isset( $seen_lower[ $lower ] ) ) {
				unset( $clean[ $seen_lower[ $lower ] ] );
			}
			$seen_lower[ $lower ]  = $header_name;
			$clean[ $header_name ] = $header_val;
		}

		return $clean;
	}

	/**
	 * Merge two header maps case-insensitively so later keys replace earlier casing variants.
	 *
	 * @param array $base     Base headers.
	 * @param array $override Override headers.
	 * @return array
	 */
	private static function merge_headers_ci( $base, $override ) {
		$out        = array();
		$seen_lower = array();

		foreach ( array( $base, $override ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			foreach ( $group as $k => $v ) {
				$lower = strtolower( (string) $k );
				if ( isset( $seen_lower[ $lower ] ) ) {
					unset( $out[ $seen_lower[ $lower ] ] );
				}
				$seen_lower[ $lower ] = (string) $k;
				$out[ (string) $k ]   = $v;
			}
		}

		return $out;
	}

	/**
	 * Validate and normalize a declarative extract specification object.
	 *
	 * @param mixed $raw Associative array, stdClass object, or JSON object string.
	 * @return array|WP_Error Associative array representing the JSON object.
	 */
	public static function normalize_extract_spec( $raw ) {
		$decoded = null;
		if ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				return new WP_Error( 'apiclay_invalid_extract_spec', __( 'The extract setting must be a non-empty JSON object.', 'apiclay' ) );
			}
			$decoded = json_decode( $trimmed, true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
				return new WP_Error( 'apiclay_invalid_extract_spec', __( 'The extract setting must be a valid JSON object.', 'apiclay' ) );
			}
		} elseif ( is_object( $raw ) ) {
			$decoded = json_decode( (string) wp_json_encode( $raw ), true );
		} elseif ( is_array( $raw ) ) {
			$decoded = $raw;
		}

		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			return new WP_Error( 'apiclay_invalid_extract_spec', __( 'The extract setting must be a non-empty JSON object.', 'apiclay' ) );
		}

		if ( array_keys( $decoded ) === range( 0, count( $decoded ) - 1 ) ) {
			return new WP_Error( 'apiclay_invalid_extract_spec', __( 'The extract setting must be a JSON object, not a list.', 'apiclay' ) );
		}

		return $decoded;
	}

	/**
	 * Execute a request against https://api.apiclay.com/v1/api/<vendor>/<path>.
	 *
	 * @param string $vendor Vendor slug.
	 * @param string $path   Route path.
	 * @param array  $args   Optional arguments: method, query, body, headers, cache_ttl, bypass_allowed_routes, api_key, page_view.
	 *                       page_view is for calls made while a page is shown: the answer of a POST is cached too,
	 *                       and a failed call is not repeated for FAILURE_TTL seconds.
	 * @return array|WP_Error
	 */
	public function request( $vendor, $path, $args = array() ) {
		$clean_vendor = self::sanitize_vendor( $vendor );
		if ( is_wp_error( $clean_vendor ) ) {
			return $clean_vendor;
		}

		$clean_path = self::sanitize_path( $path );
		if ( is_wp_error( $clean_path ) ) {
			return $clean_path;
		}

		$defaults = array(
			'method'                => 'GET',
			'query'                 => array(),
			'body'                  => null,
			'headers'               => array(),
			'extract'               => null,
			'async'                 => false,
			'cache_ttl'             => null,
			'bypass_allowed_routes' => false,
			'api_key'               => null,
			'page_view'             => false,
			// Seconds, for the slow calls of the ApiClay page only. Null for the saved setting.
			'timeout'               => null,
		);
		$args     = wp_parse_args( $args, $defaults );

		$method = self::sanitize_method( $args['method'] );
		if ( is_wp_error( $method ) ) {
			return $method;
		}

		if ( ( 'GET' === $method || 'HEAD' === $method ) && self::is_non_empty_body( $args['body'] ) ) {
			return new WP_Error(
				'apiclay_body_not_allowed',
				sprintf(
					/* translators: %s: HTTP method name. */
					__( 'A request body cannot be sent with %s. Choose another HTTP method or clear the request body.', 'apiclay' ),
					$method
				)
			);
		}

		if ( empty( $args['bypass_allowed_routes'] ) && ! $this->is_route_allowed( $clean_vendor, $clean_path ) ) {
			return new WP_Error(
				'apiclay_route_not_allowed',
				__( 'This ApiClay route is not permitted by the site Allowed Routes configuration.', 'apiclay' )
			);
		}

		$api_key = null !== $args['api_key'] ? trim( (string) $args['api_key'] ) : $this->get_api_key();
		if ( '' === $api_key ) {
			return new WP_Error(
				'apiclay_missing_api_key',
				__( 'ApiClay API key is not configured. Add your server-side API key in ApiClay > Settings.', 'apiclay' )
			);
		}

		$raw_headers = is_array( $args['headers'] ) ? $args['headers'] : array();
		if ( null !== $args['extract'] && '' !== $args['extract'] ) {
			$extract_spec = self::normalize_extract_spec( $args['extract'] );
			if ( is_wp_error( $extract_spec ) ) {
				return $extract_spec;
			}
			$raw_headers = self::merge_headers_ci(
				$raw_headers,
				array( 'X-ApiClay-Extract' => (string) wp_json_encode( $extract_spec ) )
			);
		}
		if ( ! empty( $args['async'] ) ) {
			$raw_headers = self::merge_headers_ci(
				$raw_headers,
				array( 'X-ApiClay-Async' => 'true' )
			);
		}

		$custom_headers = self::sanitize_headers( $raw_headers );
		if ( is_wp_error( $custom_headers ) ) {
			return $custom_headers;
		}

		$url          = $this->get_gateway_url() . '/v1/api/' . $clean_vendor . '/' . $clean_path;
		$query_params = self::parse_query_params( $args['query'] );
		if ( ! empty( $query_params ) ) {
			$encoded_params = array();
			foreach ( $query_params as $param_key => $param_val ) {
				$encoded_params[ rawurlencode( (string) $param_key ) ] = rawurlencode( (string) $param_val );
			}
			$url = add_query_arg( $encoded_params, $url );
		}

		$is_async = ! empty( $args['async'] );
		if ( ! $is_async ) {
			foreach ( $custom_headers as $hdr_key => $hdr_val ) {
				if ( 'x-apiclay-async' === strtolower( (string) $hdr_key ) ) {
					$async_val = strtolower( trim( (string) $hdr_val ) );
					if ( '' !== $async_val && 'false' !== $async_val && '0' !== $async_val ) {
						$is_async = true;
					}
					break;
				}
			}
		}
		$cache_ttl = null === $args['cache_ttl'] ? $this->get_default_cache_ttl() : absint( $args['cache_ttl'] );
		$cache_ttl = min( self::MAX_CACHE_TTL, $cache_ttl );
		$page_view = ! empty( $args['page_view'] );
		$cacheable = ! $is_async && ( 'GET' === $method || 'HEAD' === $method || ( $page_view && 'POST' === $method ) ) && $cache_ttl > 0;
		$cache_key = '';
		if ( $cacheable ) {
			$body_text = '';
			if ( 'POST' === $method && null !== $args['body'] ) {
				$body_text = is_string( $args['body'] ) ? $args['body'] : (string) wp_json_encode( $args['body'] );
			}
			$cache_key = self::build_cache_key( $method, $url, $custom_headers, $api_key, $body_text );
		}
		$remember_failure = $cacheable && $page_view;

		if ( $cacheable ) {
			$cached = get_transient( $cache_key );
			if ( $remember_failure && is_array( $cached ) && isset( $cached['failed_code'], $cached['failed_message'] ) ) {
				return new WP_Error( $cached['failed_code'], $cached['failed_message'], isset( $cached['failed_data'] ) ? $cached['failed_data'] : '' );
			}
			if ( is_array( $cached ) && isset( $cached['status'] ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$headers = self::merge_headers_ci(
			array(
				'Accept'     => 'application/json, text/plain, text/markdown;q=0.9, */*;q=0.8',
				'User-Agent' => 'ApiClay-WordPress/' . APICLAY_VERSION . '; ' . home_url( '/' ),
			),
			$custom_headers
		);
		$headers = self::merge_headers_ci(
			$headers,
			array(
				'Authorization' => 'Bearer ' . $api_key,
			)
		);

		$http_args = array(
			'method'              => $method,
			'timeout'             => null === $args['timeout'] ? $this->get_timeout() : max( 5, min( self::MAX_TOOL_TIMEOUT, absint( $args['timeout'] ) ) ),
			'redirection'         => 0,
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
			'sslverify'           => true,
			'headers'             => $headers,
		);

		if ( null !== $args['body'] && 'GET' !== $method && 'HEAD' !== $method ) {
			if ( is_array( $args['body'] ) || is_object( $args['body'] ) ) {
				$http_args['body']    = wp_json_encode( $args['body'] );
				$http_args['headers'] = self::merge_headers_ci(
					$http_args['headers'],
					array( 'Content-Type' => 'application/json' )
				);
			} else {
				$http_args['body'] = (string) $args['body'];
				$has_content_type  = false;
				foreach ( array_keys( $http_args['headers'] ) as $hk ) {
					if ( 'content-type' === strtolower( (string) $hk ) ) {
						$has_content_type = true;
						break;
					}
				}
				if ( ! $has_content_type ) {
					$http_args['headers']['Content-Type'] = 'application/json';
				}
			}
		}

		$response = wp_remote_request( $url, $http_args );
		if ( is_wp_error( $response ) ) {
			$error = new WP_Error(
				'apiclay_http_error',
				sprintf(
					/* translators: %s: transport error message. */
					__( 'Could not connect to ApiClay gateway: %s', 'apiclay' ),
					$response->get_error_message()
				)
			);
			return $remember_failure ? self::remember_failure( $cache_key, $error ) : $error;
		}

		$status       = (int) wp_remote_retrieve_response_code( $response );
		$raw_body     = (string) wp_remote_retrieve_body( $response );
		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );

		if ( $status < 200 || $status >= 300 ) {
			$error = $this->build_gateway_error( $status, $raw_body, true );
			return $remember_failure ? self::remember_failure( $cache_key, $error ) : $error;
		}

		$is_binary = ( 'HEAD' !== $method && 204 !== $status && 205 !== $status && ! self::is_text_content_type( $content_type ) );

		if ( $is_binary ) {
			return array(
				'status'       => $status,
				'data'         => null,
				'raw'          => $raw_body,
				'binary'       => true,
				'size_bytes'   => strlen( $raw_body ),
				'content_type' => $content_type,
				'cached'       => false,
			);
		}

		$decoded      = $raw_body;
		$trimmed_body = ltrim( $raw_body );
		if ( false !== stripos( $content_type, 'ndjson' ) || false !== stripos( $content_type, 'jsonl' ) ) {
			$lines   = preg_split( '/\r?\n/', $raw_body );
			$records = array();
			if ( is_array( $lines ) ) {
				foreach ( $lines as $line ) {
					$trimmed_line = trim( $line );
					if ( '' === $trimmed_line ) {
						continue;
					}
					$parsed_line = json_decode( $trimmed_line, true );
					$records[]   = ( JSON_ERROR_NONE === json_last_error() ) ? $parsed_line : $trimmed_line;
				}
			}
			$decoded = $records;
		} elseif ( false !== stripos( $content_type, 'json' ) || ( '' !== $trimmed_body && ( '{' === $trimmed_body[0] || '[' === $trimmed_body[0] ) ) ) {
			$json = json_decode( $raw_body, true );
			if ( JSON_ERROR_NONE === json_last_error() ) {
				$decoded = $json;
			}
		}

		$result = array(
			'status'       => $status,
			'data'         => $decoded,
			'raw'          => $raw_body,
			'binary'       => false,
			'content_type' => $content_type,
			'cached'       => false,
		);

		if ( $cacheable ) {
			set_transient( $cache_key, $result, $cache_ttl );
		}

		return $result;
	}

	/**
	 * Extract structured content from a public webpage via /v1/api/apiclay/extract.
	 *
	 * Uses GET https://api.apiclay.com/v1/api/apiclay/extract?url=<encoded_url>
	 * with X-ApiClay-Html, X-ApiClay-Render, optional X-ApiClay-Html-Selector,
	 * and X-Proxy-Config headers.
	 *
	 * @param string $url  Target webpage URL.
	 * @param array  $args Optional: format, render, selector, proxy, cache_ttl, bypass_allowed_routes.
	 * @return array|WP_Error
	 */
	public function extract( $url, $args = array() ) {
		$clean_url = self::sanitize_extract_url( $url );
		if ( is_wp_error( $clean_url ) ) {
			return $clean_url;
		}

		$defaults = array(
			'format'                => 'markdown',
			'render'                => 'auto',
			'selector'              => '',
			'extract'               => null,
			'proxy'                 => null,
			'cache_ttl'             => 3600,
			'bypass_allowed_routes' => false,
			'page_view'             => false,
			'timeout'               => null,
		);
		$args     = wp_parse_args( $args, $defaults );

		if ( ! empty( $args['async'] ) ) {
			return new WP_Error(
				'apiclay_async_not_supported',
				__( 'Background async mode (X-ApiClay-Async) is not supported on /v1/api/apiclay/extract. Use Websets (kind: "extract") for background webpage extraction.', 'apiclay' )
			);
		}

		$format = self::normalize_extract_format( $args['format'] );
		if ( is_wp_error( $format ) ) {
			return $format;
		}

		$render = self::sanitize_render_mode( $args['render'] );
		if ( is_wp_error( $render ) ) {
			return $render;
		}

		$headers = array(
			'X-ApiClay-Html'   => $format,
			'X-ApiClay-Render' => $render,
		);

		$selector = trim( (string) $args['selector'] );
		if ( '' !== $selector ) {
			if ( preg_match( '/[\x00-\x1f\x7f]/', $selector ) ) {
				return new WP_Error( 'apiclay_invalid_selector', __( 'CSS selector must not contain control characters.', 'apiclay' ) );
			}
			$headers['X-ApiClay-Html-Selector'] = $selector;
		}

		$proxy_header = $this->build_extract_proxy_header( $args['proxy'] );
		if ( is_wp_error( $proxy_header ) ) {
			return $proxy_header;
		}
		if ( '' !== $proxy_header ) {
			$headers['X-Proxy-Config'] = $proxy_header;
		}

		$answer = $this->request(
			'apiclay',
			'extract',
			array(
				'method'                => 'GET',
				'query'                 => array( 'url' => $clean_url ),
				'headers'               => $headers,
				'extract'               => $args['extract'],
				'cache_ttl'             => null === $args['cache_ttl'] ? 3600 : absint( $args['cache_ttl'] ),
				'bypass_allowed_routes' => ! empty( $args['bypass_allowed_routes'] ),
				'page_view'             => ! empty( $args['page_view'] ),
				'timeout'               => $args['timeout'],
			)
		);
		if ( is_wp_error( $answer ) && false !== strpos( $answer->get_error_message(), 'data cap' ) ) {
			$proxy = json_decode( $proxy_header, true );
			$cap   = is_array( $proxy ) && isset( $proxy['cap_bytes'] ) ? absint( $proxy['cap_bytes'] ) : 0;
			return new WP_Error(
				$answer->get_error_code(),
				sprintf(
					/* translators: %s: data limit, like 2 MB. */
					__( 'This page needs more data than your limit of %s. Raise "Per-call proxy data cap" in the Settings tab, then try again.', 'apiclay' ),
					size_format( $cap )
				),
				$answer->get_error_data()
			);
		}
		return $answer;
	}

	/**
	 * Extract a batch of public webpages via POST /v1/api/apiclay/extract (NDJSON response).
	 *
	 * @param array $urls List of public http/https URLs.
	 * @param array $args Optional: format/output_mode, render/render_mode, selector/html_selector, wait_until, extract (JSON object), proxy, bypass_allowed_routes, api_key.
	 * @return array|WP_Error
	 */
	public function extract_urls_batch( $urls, $args = array() ) {
		if ( ! is_array( $urls ) || empty( $urls ) ) {
			return new WP_Error( 'apiclay_invalid_url', __( 'Provide a non-empty array of public http:// or https:// URLs.', 'apiclay' ) );
		}

		$clean_urls = array();
		foreach ( array_values( $urls ) as $raw_url ) {
			$cu = self::sanitize_extract_url( $raw_url );
			if ( is_wp_error( $cu ) ) {
				return $cu;
			}
			$clean_urls[] = $cu;
		}

		$args = is_array( $args ) ? $args : array();

		if ( ! empty( $args['async'] ) ) {
			return new WP_Error(
				'apiclay_async_not_supported',
				__( 'Background async mode (X-ApiClay-Async) is not supported on /v1/api/apiclay/extract. Use Websets (kind: "extract") for background batch extraction.', 'apiclay' )
			);
		}

		$format = self::normalize_extract_format( isset( $args['output_mode'] ) ? $args['output_mode'] : ( isset( $args['format'] ) ? $args['format'] : 'markdown' ) );
		if ( is_wp_error( $format ) ) {
			return $format;
		}

		$render = self::sanitize_render_mode( isset( $args['render_mode'] ) ? $args['render_mode'] : ( isset( $args['render'] ) ? $args['render'] : 'auto' ) );
		if ( is_wp_error( $render ) ) {
			return $render;
		}

		$body = array(
			'urls'        => $clean_urls,
			'output_mode' => $format,
			'render_mode' => $render,
		);

		$selector = trim( (string) ( isset( $args['html_selector'] ) ? $args['html_selector'] : ( isset( $args['selector'] ) ? $args['selector'] : '' ) ) );
		if ( '' !== $selector ) {
			if ( preg_match( '/[\x00-\x1f\x7f]/', $selector ) ) {
				return new WP_Error( 'apiclay_invalid_selector', __( 'CSS selector must not contain control characters.', 'apiclay' ) );
			}
			$body['html_selector'] = $selector;
		}

		if ( isset( $args['wait_until'] ) && '' !== trim( (string) $args['wait_until'] ) ) {
			$wait = trim( (string) $args['wait_until'] );
			if ( preg_match( '/[\x00-\x1f\x7f]/', $wait ) ) {
				return new WP_Error( 'apiclay_invalid_header', __( 'wait_until must not contain control characters.', 'apiclay' ) );
			}
			$body['wait_until'] = $wait;
		}

		if ( isset( $args['extract'] ) && null !== $args['extract'] && '' !== $args['extract'] ) {
			$extract_spec = self::normalize_extract_spec( $args['extract'] );
			if ( is_wp_error( $extract_spec ) ) {
				return $extract_spec;
			}
			$body['extract'] = $extract_spec;
		}

		$headers      = array();
		$proxy_header = $this->build_extract_proxy_header( isset( $args['proxy'] ) ? $args['proxy'] : null );
		if ( is_wp_error( $proxy_header ) ) {
			return $proxy_header;
		}
		if ( '' !== $proxy_header ) {
			$headers['X-Proxy-Config'] = $proxy_header;
		}

		return $this->request(
			'apiclay',
			'extract',
			array(
				'method'                => 'POST',
				'body'                  => $body,
				'headers'               => $headers,
				'cache_ttl'             => 0,
				'bypass_allowed_routes' => ! empty( $args['bypass_allowed_routes'] ),
				'api_key'               => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Poll an async run via GET /v1/api/apiclay/runs/<run_id>.
	 *
	 * @param string $run_id Async run ID.
	 * @param array  $args   Optional: api_key.
	 * @return array|WP_Error
	 */
	public function get_async_run( $run_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $run_id, 'run_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->request(
			'apiclay',
			'runs/' . $clean_id,
			array(
				'method'                => 'GET',
				'cache_ttl'             => 0,
				'bypass_allowed_routes' => true,
				'api_key'               => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Cancel an async run via DELETE /v1/api/apiclay/runs/<run_id>.
	 *
	 * @param string     $run_id Async run ID.
	 * @param array|bool $args   Optional: array with only_approving (bool) and/or api_key, or boolean shorthand for only_approving.
	 * @return array|WP_Error
	 */
	public function cancel_async_run( $run_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $run_id, 'run_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		if ( is_bool( $args ) ) {
			$args = array( 'only_approving' => $args );
		} else {
			$args = is_array( $args ) ? $args : array();
		}
		$query = array();
		if ( ! empty( $args['only_approving'] ) ) {
			$query['only_approving'] = 'true';
		}
		return $this->request(
			'apiclay',
			'runs/' . $clean_id,
			array(
				'method'                => 'DELETE',
				'query'                 => $query,
				'cache_ttl'             => 0,
				'bypass_allowed_routes' => true,
				'api_key'               => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Approve a Stage 2 async run via POST /v1/api/apiclay/runs/<run_id>/approve.
	 *
	 * @param string            $run_id Async run ID.
	 * @param array|object|null $body   Optional approval body object; empty arrays/null omit the body so "[]" is never sent.
	 * @param array             $args   Optional: api_key.
	 * @return array|WP_Error
	 */
	public function approve_async_run( $run_id, $body = null, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $run_id, 'run_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$send_body = null;
		if ( is_array( $body ) && ! empty( $body ) ) {
			$send_body = $body;
		} elseif ( is_object( $body ) ) {
			$send_body = $body;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->request(
			'apiclay',
			'runs/' . $clean_id . '/approve',
			array(
				'method'                => 'POST',
				'body'                  => $send_body,
				'cache_ttl'             => 0,
				'bypass_allowed_routes' => true,
				'api_key'               => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Verify an ApiClay API key without consuming credits using /v1/mcp JSON-RPC ping.
	 *
	 * @param string|null $api_key Optional API key override; defaults to saved key.
	 * @return array|WP_Error
	 */
	public function test_connection( $api_key = null ) {
		$key = null !== $api_key ? trim( (string) $api_key ) : $this->get_api_key();
		if ( '' === $key ) {
			return new WP_Error( 'apiclay_missing_api_key', __( 'Please enter an ApiClay API key first.', 'apiclay' ) );
		}

		$url      = $this->get_gateway_url() . '/v1/mcp';
		$response = wp_remote_request(
			$url,
			array(
				'method'              => 'POST',
				'timeout'             => min( 15, $this->get_timeout() ),
				'redirection'         => 0,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'sslverify'           => true,
				'headers'     => array(
					'Authorization'        => 'Bearer ' . $key,
					'Content-Type'         => 'application/json',
					'Accept'               => 'application/json',
					'MCP-Protocol-Version' => '2025-06-18',
					'User-Agent'           => 'ApiClay-WordPress/' . APICLAY_VERSION . '; ' . home_url( '/' ),
				),
				'body'        => wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => 'ping',
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'apiclay_http_error',
				sprintf(
					/* translators: %s: transport error message. */
					__( 'Connection failed: %s', 'apiclay' ),
					$response->get_error_message()
				)
			);
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );

		if ( 200 !== $status ) {
			return $this->build_gateway_error( $status, $raw_body, false );
		}

		$decoded = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) || isset( $decoded['error'] ) ) {
			return new WP_Error( 'apiclay_invalid_response', __( 'Unexpected response from ApiClay gateway.', 'apiclay' ) );
		}

		return array(
			'ok'      => true,
			'status'  => $status,
			'message' => __( 'Connected to ApiClay gateway successfully (0 credits used).', 'apiclay' ),
		);
	}

	/**
	 * Execute a request against an authenticated ApiClay /v1/ REST API endpoint (/v1/*).
	 *
	 * Uses server-side Authorization: Bearer <api_key> with zero redirects so credentials
	 * are never forwarded across redirect hops.
	 *
	 * @param string $method      HTTP method (GET, POST, PUT, DELETE).
	 * @param string $bridge_path Leading-slash /v1/... path (e.g. /v1/account/status).
	 * @param array  $args        Optional: query, body, cache_ttl, api_key, timeout.
	 * @return array|WP_Error
	 */
	private function bridge_request( $method, $bridge_path, $args = array() ) {
		$method = self::sanitize_method( $method );
		if ( is_wp_error( $method ) ) {
			return $method;
		}

		$args = wp_parse_args(
			is_array( $args ) ? $args : array(),
			array(
				'query'     => array(),
				'body'      => null,
				'cache_ttl' => 0,
				'api_key'   => null,
				'timeout'   => null,
			)
		);

		if ( ( 'GET' === $method || 'HEAD' === $method ) && self::is_non_empty_body( $args['body'] ) ) {
			return new WP_Error(
				'apiclay_body_not_allowed',
				sprintf(
					/* translators: %s: HTTP method name. */
					__( 'A request body cannot be sent with %s. Choose another HTTP method or clear the request body.', 'apiclay' ),
					$method
				)
			);
		}

		$api_key = null !== $args['api_key'] ? trim( (string) $args['api_key'] ) : $this->get_api_key();
		if ( '' === $api_key ) {
			return new WP_Error(
				'apiclay_missing_api_key',
				__( 'ApiClay API key is not configured. Add your server-side API key in ApiClay > Settings.', 'apiclay' )
			);
		}

		$url          = $this->get_gateway_url() . '/' . ltrim( (string) $bridge_path, '/' );
		$query_params = self::parse_query_params( $args['query'] );
		if ( ! empty( $query_params ) ) {
			$encoded_params = array();
			foreach ( $query_params as $param_key => $param_val ) {
				$encoded_params[ rawurlencode( (string) $param_key ) ] = rawurlencode( (string) $param_val );
			}
			$url = add_query_arg( $encoded_params, $url );
		}

		$cache_ttl = min( self::MAX_CACHE_TTL, absint( $args['cache_ttl'] ) );
		$cacheable = ( 'GET' === $method ) && $cache_ttl > 0;
		$cache_key = $cacheable ? self::build_cache_key( $method, $url, array( 'bridge' => '1' ), $api_key ) : '';

		if ( $cacheable ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['status'] ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$timeout   = null !== $args['timeout'] ? max( 5, min( self::MAX_TIMEOUT, absint( $args['timeout'] ) ) ) : $this->get_timeout();
		$http_args = array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
			'sslverify'           => true,
			'headers'             => array(
				'Authorization' => 'Bearer ' . $api_key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'ApiClay-WordPress/' . APICLAY_VERSION . '; ' . home_url( '/' ),
			),
		);

		if ( null !== $args['body'] && 'GET' !== $method && 'HEAD' !== $method ) {
			$http_args['headers']['Content-Type'] = 'application/json';
			$http_args['body']                    = is_string( $args['body'] ) ? $args['body'] : (string) wp_json_encode( $args['body'] );
		}

		$response = wp_remote_request( $url, $http_args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'apiclay_http_error',
				sprintf(
					/* translators: %s: transport error message. */
					__( 'Could not connect to ApiClay gateway: %s', 'apiclay' ),
					$response->get_error_message()
				)
			);
		}

		$status       = (int) wp_remote_retrieve_response_code( $response );
		$raw_body     = (string) wp_remote_retrieve_body( $response );
		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$retry_after  = (string) wp_remote_retrieve_header( $response, 'retry-after' );

		if ( $status < 200 || $status >= 300 ) {
			return $this->build_gateway_error( $status, $raw_body, false );
		}

		$decoded      = $raw_body;
		$trimmed_body = ltrim( $raw_body );
		if ( false !== stripos( $content_type, 'json' ) || ( '' !== $trimmed_body && ( '{' === $trimmed_body[0] || '[' === $trimmed_body[0] ) ) ) {
			$json = json_decode( $raw_body, true );
			if ( JSON_ERROR_NONE === json_last_error() ) {
				$decoded = $json;
			}
		}

		$result = array(
			'status'       => $status,
			'data'         => $decoded,
			'raw'          => $raw_body,
			'content_type' => $content_type,
			'cached'       => false,
		);
		if ( '' !== trim( $retry_after ) ) {
			$result['retry_after'] = trim( $retry_after );
		}

		if ( $cacheable ) {
			set_transient( $cache_key, $result, $cache_ttl );
		}

		return $result;
	}

	/**
	 * Fetch live ApiClay account balance and spend summary via GET /v1/account/status (0 credits).
	 *
	 * @param array $args Optional: tz (IANA timezone), days (int), start_date (YYYY-MM-DD), include_analytics (bool), api_key.
	 * @return array|WP_Error
	 */
	public function get_account_status( $args = array() ) {
		$args  = is_array( $args ) ? $args : array();
		$query = array();

		if ( ! empty( $args['tz'] ) && is_string( $args['tz'] ) ) {
			$query['tz'] = substr( sanitize_text_field( $args['tz'] ), 0, 64 );
		}
		if ( array_key_exists( 'days', $args ) && null !== $args['days'] && '' !== trim( (string) $args['days'] ) ) {
			$raw_days = $args['days'];
			if ( is_bool( $raw_days ) || ( ! is_int( $raw_days ) && ! preg_match( '/^\d+$/', trim( (string) $raw_days ) ) ) ) {
				return new WP_Error( 'apiclay_invalid_days', __( 'Number of days must be a positive integer.', 'apiclay' ) );
			}
			$days = (int) $raw_days;
			if ( $days < 1 ) {
				return new WP_Error( 'apiclay_invalid_days', __( 'Number of days must be 1 or greater.', 'apiclay' ) );
			}
			$query['days'] = (string) $days;
		}
		if ( isset( $args['start_date'] ) && is_string( $args['start_date'] ) && '' !== trim( $args['start_date'] ) ) {
			$raw_start = trim( $args['start_date'] );
			if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:$|[T\s])/', $raw_start, $m ) ) {
				return new WP_Error( 'apiclay_invalid_date', __( 'Start date must use YYYY-MM-DD format, such as 2026-12-01.', 'apiclay' ) );
			}
			$query['start_date'] = $m[1];
		}
		if ( ! empty( $args['include_analytics'] ) ) {
			$query['include_analytics'] = '1';
		}

		return $this->bridge_request(
			'GET',
			'/v1/account/status',
			array(
				'query'     => $query,
				'cache_ttl' => 0,
				'api_key'   => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Fetch live ApiClay proxy pools, per-GB pricing, and browser/CAPTCHA fees via GET /v1/pricing/catalog (0 credits).
	 *
	 * Never caches `available: false` outage responses; country filtering preserves both exact-country
	 * matches and global (`country === ""` / null) proxy pool entries.
	 *
	 * @param array $args Optional: cache_ttl (default 300; pass 0 for fresh fetch), country (optional filter), api_key.
	 * @return array|WP_Error
	 */
	public function get_pricing_catalog( $args = array() ) {
		$args          = is_array( $args ) ? $args : array();
		$cache_ttl     = min( self::MAX_CACHE_TTL, array_key_exists( 'cache_ttl', $args ) ? absint( $args['cache_ttl'] ) : 300 );
		$effective_key = isset( $args['api_key'] ) && null !== $args['api_key'] ? trim( (string) $args['api_key'] ) : $this->get_api_key();
		$catalog_url   = $this->get_gateway_url() . '/v1/pricing/catalog';
		$cache_key     = $cache_ttl > 0 ? self::build_cache_key( 'GET', $catalog_url, array( 'bridge' => '1' ), $effective_key ) : '';
		$result        = null;

		if ( '' !== $cache_key ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['status'] ) ) {
				$cached['cached'] = true;
				$result           = $cached;
			}
		}

		if ( null === $result ) {
			$result = $this->bridge_request(
				'GET',
				'/v1/pricing/catalog',
				array(
					'cache_ttl' => 0,
					'api_key'   => isset( $args['api_key'] ) ? $args['api_key'] : null,
				)
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$is_unavailable = is_array( $result['data'] ) && array_key_exists( 'available', $result['data'] ) && false === $result['data']['available'];
			if ( '' !== $cache_key && ! $is_unavailable ) {
				set_transient( $cache_key, $result, $cache_ttl );
			}
		}

		$filter_country = isset( $args['country'] ) && is_string( $args['country'] )
			? strtoupper( trim( sanitize_text_field( $args['country'] ) ) )
			: '';

		if ( '' !== $filter_country && is_array( $result['data'] ) && isset( $result['data']['options'] ) && is_array( $result['data']['options'] ) ) {
			$filtered = array();
			foreach ( $result['data']['options'] as $option ) {
				if ( ! is_array( $option ) ) {
					continue;
				}
				$opt_country = isset( $option['country'] ) && null !== $option['country'] ? strtoupper( trim( (string) $option['country'] ) ) : '';
				if ( '' === $opt_country || $opt_country === $filter_country ) {
					$filtered[] = $option;
				}
			}
			$result['data']['options'] = $filtered;
		}

		return $result;
	}

	/**
	 * Parse a pasted OpenAPI/Swagger, cURL, Postman, HAR, or Chrome Recorder artifact into route drafts
	 * via POST /v1/import (0 credits, no external network calls).
	 *
	 * Forwards kind and content directly to ApiClay so the gateway enforces allowed kinds and body limits.
	 *
	 * @param string $content Raw specification text.
	 * @param string $kind    Optional format hint (e.g. 'openapi', 'auto', 'curl', 'postman', 'har', 'recorder').
	 * @param array  $args    Optional: api_key.
	 * @return array|WP_Error
	 */
	public function import_spec( $content, $kind = 'openapi', $args = array() ) {
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return new WP_Error( 'apiclay_invalid_import', __( 'Specification content is required for /v1/import.', 'apiclay' ) );
		}

		$clean_kind = strtolower( trim( (string) $kind ) );
		if ( '' !== $clean_kind && preg_match( '/[\x00-\x1f\x7f]/', $clean_kind ) ) {
			return new WP_Error(
				'apiclay_invalid_import_kind',
				__( 'Import kind must not contain control characters.', 'apiclay' )
			);
		}

		$body = array( 'content' => $content );
		if ( '' !== $clean_kind ) {
			$body['kind'] = $clean_kind;
		}

		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'POST',
			'/v1/import',
			array(
				'body'    => $body,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Create a new ApiClay API listing via POST /v1/apis.
	 *
	 * Validates basic type/shape safety (array payload, non-finite/boolean price guard) and forwards
	 * listing fields directly to ApiClay so the server enforces statuses, required fields, and caps.
	 *
	 * @param array $payload Full listing payload matching POST /v1/apis.
	 * @param array $args    Optional: api_key.
	 * @return array|WP_Error
	 */
	public function create_api_listing( $payload, $args = array() ) {
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'apiclay_invalid_listing', __( 'Listing payload must be an array.', 'apiclay' ) );
		}

		if ( isset( $payload['status'] ) && is_string( $payload['status'] ) ) {
			$payload['status'] = strtolower( trim( $payload['status'] ) );
		}

		if ( array_key_exists( 'pay_as_you_go_price', $payload ) && null !== $payload['pay_as_you_go_price'] && '' !== $payload['pay_as_you_go_price'] ) {
			$raw_price = $payload['pay_as_you_go_price'];
			if ( is_bool( $raw_price ) || ! is_numeric( $raw_price ) || ! is_finite( (float) $raw_price ) || (float) $raw_price < 0 ) {
				return new WP_Error( 'apiclay_invalid_price', __( 'pay_as_you_go_price must be a finite number 0 or greater.', 'apiclay' ) );
			}
			$payload['pay_as_you_go_price'] = (float) $raw_price;
		}

		$args = is_array( $args ) ? $args : array();
		$resp = $this->bridge_request(
			'POST',
			'/v1/apis',
			array(
				'body'    => $payload,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		if ( is_array( $resp['data'] ) ) {
			if ( isset( $payload['status'] ) && ! array_key_exists( 'status', $resp['data'] ) ) {
				$resp['data']['status'] = $payload['status'];
			}
			if ( array_key_exists( 'is_active', $payload ) && ! array_key_exists( 'is_active', $resp['data'] ) ) {
				$resp['data']['is_active'] = (bool) $payload['is_active'];
			}
		}
		return $resp;
	}

	/**
	 * Search marketplace and owned private APIs via GET /v1/catalog/search (0 credits).
	 *
	 * @param array $args Optional: q, category, datasource_type, limit, cache_ttl, api_key.
	 * @return array|WP_Error
	 */
	public function search_catalog( $args = array() ) {
		$args  = is_array( $args ) ? $args : array();
		$query = array();

		if ( isset( $args['q'] ) && '' !== trim( (string) $args['q'] ) ) {
			$query['q'] = sanitize_text_field( (string) $args['q'] );
		}
		if ( isset( $args['category'] ) && '' !== trim( (string) $args['category'] ) ) {
			$query['category'] = sanitize_text_field( (string) $args['category'] );
		}
		if ( isset( $args['datasource_type'] ) && '' !== trim( (string) $args['datasource_type'] ) ) {
			$query['datasource_type'] = sanitize_text_field( (string) $args['datasource_type'] );
		}
		if ( isset( $args['limit'] ) && '' !== trim( (string) $args['limit'] ) && ! is_bool( $args['limit'] ) ) {
			$limit = absint( $args['limit'] );
			if ( $limit > 0 ) {
				$query['limit'] = (string) $limit;
			}
		}

		return $this->bridge_request(
			'GET',
			'/v1/catalog/search',
			array(
				'query'     => $query,
				'cache_ttl' => isset( $args['cache_ttl'] ) ? absint( $args['cache_ttl'] ) : 0,
				'api_key'   => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Inspect a single vendor's routes and pricing via GET /v1/catalog/<vendor> (0 credits).
	 *
	 * @param string $vendor Vendor slug.
	 * @param array  $args   Optional: cache_ttl, api_key.
	 * @return array|WP_Error
	 */
	public function get_catalog_vendor( $vendor, $args = array() ) {
		$clean_vendor = self::sanitize_vendor( $vendor );
		if ( is_wp_error( $clean_vendor ) ) {
			return $clean_vendor;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'GET',
			'/v1/catalog/' . rawurlencode( $clean_vendor ),
			array(
				'cache_ttl' => isset( $args['cache_ttl'] ) ? absint( $args['cache_ttl'] ) : 0,
				'api_key'   => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * List scheduled monitors via GET /v1/monitors (0 credits).
	 *
	 * @param array $args Optional: api_key.
	 * @return array|WP_Error
	 */
	public function list_monitors( $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'GET',
			'/v1/monitors',
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Get a single scheduled monitor via GET /v1/monitors/<id> (0 credits).
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param array  $args       Optional: api_key.
	 * @return array|WP_Error
	 */
	public function get_monitor( $monitor_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'GET',
			'/v1/monitors/' . $clean_id,
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Create a scheduled monitor via POST /v1/monitors.
	 *
	 * @param array $payload Monitor definition object.
	 * @param array $args    Optional: api_key.
	 * @return array|WP_Error
	 */
	public function create_monitor( $payload, $args = array() ) {
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'apiclay_invalid_monitor', __( 'Monitor payload must be an array.', 'apiclay' ) );
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'POST',
			'/v1/monitors',
			array(
				'body'    => $payload,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Update a scheduled monitor (full replacement) via PUT /v1/monitors/<id>.
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param array  $payload    Full monitor definition object.
	 * @param array  $args       Optional: api_key.
	 * @return array|WP_Error
	 */
	public function update_monitor( $monitor_id, $payload, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'apiclay_invalid_monitor', __( 'Monitor update payload must be an array.', 'apiclay' ) );
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'PUT',
			'/v1/monitors/' . $clean_id,
			array(
				'body'    => $payload,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Pause or resume a scheduled monitor safely via GET -> strip read-only keys -> merge active -> PUT.
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param bool   $active     True to activate/resume, false to pause.
	 * @param array  $args       Optional: api_key.
	 * @return array|WP_Error
	 */
	public function set_monitor_active( $monitor_id, $active, $args = array() ) {
		$current_resp = $this->get_monitor( $monitor_id, $args );
		if ( is_wp_error( $current_resp ) ) {
			return $current_resp;
		}
		$raw = ( is_array( $current_resp['data'] ) && isset( $current_resp['data']['monitor'] ) && is_array( $current_resp['data']['monitor'] ) )
			? $current_resp['data']['monitor']
			: ( is_array( $current_resp['data'] ) ? $current_resp['data'] : array() );

		$payload = $raw;
		foreach ( array( 'monitor_id', 'id', 'state', 'created_at', 'updated_at' ) as $ro_key ) {
			unset( $payload[ $ro_key ] );
		}
		if ( isset( $payload['webhook'] ) && is_array( $payload['webhook'] ) ) {
			$wh_url = isset( $payload['webhook']['url'] ) ? trim( (string) $payload['webhook']['url'] ) : '';
			if ( '' !== $wh_url ) {
				$payload['webhook'] = array( 'url' => $wh_url );
			} else {
				unset( $payload['webhook'] );
			}
		}
		$payload['active'] = (bool) $active;

		return $this->update_monitor( $monitor_id, $payload, $args );
	}

	/**
	 * Delete a scheduled monitor via DELETE /v1/monitors/<id>.
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param array  $args       Optional: api_key.
	 * @return array|WP_Error
	 */
	public function delete_monitor( $monitor_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'DELETE',
			'/v1/monitors/' . $clean_id,
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Trigger an immediate monitor run via POST /v1/monitors/<id>/run.
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param array  $args       Optional: api_key, timeout.
	 * @return array|WP_Error
	 */
	public function run_monitor( $monitor_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'POST',
			'/v1/monitors/' . $clean_id . '/run',
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
				'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : self::MAX_TIMEOUT,
			)
		);
	}

	/**
	 * List webhook delivery attempts for a monitor via GET /v1/monitors/<id>/deliveries (0 credits).
	 *
	 * Note: The gateway returns up to 100 deliveries without accepting query parameters; any
	 * optional `limit` argument slices the returned deliveries array client-side.
	 *
	 * @param string $monitor_id Monitor ID.
	 * @param array  $args       Optional: limit (positive int, applied client-side), api_key.
	 * @return array|WP_Error
	 */
	public function list_monitor_deliveries( $monitor_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $monitor_id, 'monitor_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args  = is_array( $args ) ? $args : array();
		$limit = 0;
		if ( array_key_exists( 'limit', $args ) && null !== $args['limit'] && '' !== trim( (string) $args['limit'] ) ) {
			if ( is_bool( $args['limit'] ) || ! is_numeric( $args['limit'] ) ) {
				return new WP_Error( 'apiclay_invalid_limit', __( 'limit must be a positive integer.', 'apiclay' ) );
			}
			$limit = (int) $args['limit'];
		}
		$res = $this->bridge_request(
			'GET',
			'/v1/monitors/' . $clean_id . '/deliveries',
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
		if ( is_wp_error( $res ) || $limit <= 0 || ! isset( $res['data'] ) || ! is_array( $res['data'] ) ) {
			return $res;
		}
		if ( isset( $res['data']['deliveries'] ) && is_array( $res['data']['deliveries'] ) ) {
			$res['data']['deliveries'] = array_slice( $res['data']['deliveries'], 0, $limit );
		} elseif ( ! empty( $res['data'] ) && array_keys( $res['data'] ) === range( 0, count( $res['data'] ) - 1 ) ) {
			$res['data'] = array_slice( $res['data'], 0, $limit );
		}
		return $res;
	}

	/**
	 * List recent batch Websets via GET /v1/websets (0 credits).
	 *
	 * @param array $args Optional: api_key.
	 * @return array|WP_Error
	 */
	public function list_websets( $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'GET',
			'/v1/websets',
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Get a single batch Webset via GET /v1/websets/<id> (0 credits).
	 *
	 * @param string $webset_id Webset ID.
	 * @param array  $args      Optional: api_key.
	 * @return array|WP_Error
	 */
	public function get_webset( $webset_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'GET',
			'/v1/websets/' . $clean_id,
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Create a batch Webset via POST /v1/websets (supports larger payloads than MCP).
	 *
	 * @param array $payload Webset payload object.
	 * @param array $args    Optional: api_key, timeout.
	 * @return array|WP_Error
	 */
	public function create_webset( $payload, $args = array() ) {
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'apiclay_invalid_webset', __( 'Webset payload must be an array.', 'apiclay' ) );
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'POST',
			'/v1/websets',
			array(
				'body'    => $payload,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
				'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : self::MAX_TIMEOUT,
			)
		);
	}

	/**
	 * Read paginated Webset rows via GET /v1/websets/<id>/rows (0 credits; omits status param).
	 *
	 * @param string $webset_id Webset ID.
	 * @param array  $args      Optional: offset, limit, api_key.
	 * @return array|WP_Error
	 */
	public function get_webset_rows( $webset_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args  = is_array( $args ) ? $args : array();
		$query = array();
		if ( array_key_exists( 'offset', $args ) && null !== $args['offset'] && '' !== trim( (string) $args['offset'] ) ) {
			if ( is_bool( $args['offset'] ) || ! is_numeric( $args['offset'] ) ) {
				return new WP_Error( 'apiclay_invalid_offset', __( 'offset must be a non-negative integer.', 'apiclay' ) );
			}
			$query['offset'] = (string) max( 0, (int) $args['offset'] );
		}
		if ( array_key_exists( 'limit', $args ) && null !== $args['limit'] && '' !== trim( (string) $args['limit'] ) ) {
			if ( is_bool( $args['limit'] ) || ! is_numeric( $args['limit'] ) ) {
				return new WP_Error( 'apiclay_invalid_limit', __( 'limit must be a positive integer.', 'apiclay' ) );
			}
			$limit = (int) $args['limit'];
			if ( $limit > 0 ) {
				$query['limit'] = (string) $limit;
			}
		}
		return $this->bridge_request(
			'GET',
			'/v1/websets/' . $clean_id . '/rows',
			array(
				'query'   => $query,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Request a presigned export URL for a Webset via GET /v1/websets/<id>/export.<format> (0 credits).
	 *
	 * @param string $webset_id Webset ID.
	 * @param string $format    Export format (e.g. 'jsonl' or 'csv').
	 * @param array  $args      Optional: api_key.
	 * @return array|WP_Error
	 */
	public function export_webset( $webset_id, $format = 'jsonl', $args = array() ) {
		$clean_id  = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$clean_fmt = self::sanitize_bridge_id( strtolower( trim( (string) $format ) ), 'format' );
		if ( is_wp_error( $clean_fmt ) ) {
			return $clean_fmt;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'GET',
			'/v1/websets/' . $clean_id . '/export.' . $clean_fmt,
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Pause a running or queued Webset via POST /v1/websets/<id>/pause.
	 *
	 * @param string $webset_id Webset ID.
	 * @param array  $args      Optional: api_key.
	 * @return array|WP_Error
	 */
	public function pause_webset( $webset_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'POST',
			'/v1/websets/' . $clean_id . '/pause',
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Resume a paused or failed Webset via POST /v1/websets/<id>/resume with optional max_cost_credits.
	 *
	 * @param string $webset_id Webset ID.
	 * @param array  $args      Optional: max_cost_credits (positive finite number), api_key.
	 * @return array|WP_Error
	 */
	public function resume_webset( $webset_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		$body = null;
		if ( array_key_exists( 'max_cost_credits', $args ) && null !== $args['max_cost_credits'] && '' !== trim( (string) $args['max_cost_credits'] ) ) {
			$cap = $args['max_cost_credits'];
			if ( is_bool( $cap ) || ! is_numeric( $cap ) || ! is_finite( (float) $cap ) || (float) $cap <= 0 ) {
				return new WP_Error( 'apiclay_invalid_webset_field', __( 'max_cost_credits must be a positive finite number.', 'apiclay' ) );
			}
			$body = array( 'max_cost_credits' => (float) $cap );
		}
		return $this->bridge_request(
			'POST',
			'/v1/websets/' . $clean_id . '/resume',
			array(
				'body'    => $body,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Cancel a Webset via POST /v1/websets/<id>/cancel.
	 *
	 * @param string $webset_id Webset ID.
	 * @param array  $args      Optional: api_key.
	 * @return array|WP_Error
	 */
	public function cancel_webset( $webset_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'POST',
			'/v1/websets/' . $clean_id . '/cancel',
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Permanently delete a Webset via DELETE /v1/websets/<id>.
	 *
	 * @param string $webset_id Webset ID.
	 * @param array  $args      Optional: api_key.
	 * @return array|WP_Error
	 */
	public function delete_webset( $webset_id, $args = array() ) {
		$clean_id = self::sanitize_bridge_id( $webset_id, 'webset_id' );
		if ( is_wp_error( $clean_id ) ) {
			return $clean_id;
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'DELETE',
			'/v1/websets/' . $clean_id,
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * List saved Automations via GET /v1/automations (0 credits).
	 *
	 * @param array $args Optional: api_key.
	 * @return array|WP_Error
	 */
	public function list_automations( $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'GET',
			'/v1/automations',
			array(
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Create a saved Automation via POST /v1/automations.
	 *
	 * @param array $payload Automation payload object.
	 * @param array $args    Optional: api_key.
	 * @return array|WP_Error
	 */
	public function create_automation( $payload, $args = array() ) {
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'apiclay_invalid_automation', __( 'Automation payload must be an array.', 'apiclay' ) );
		}
		$args = is_array( $args ) ? $args : array();
		return $this->bridge_request(
			'POST',
			'/v1/automations',
			array(
				'body'    => $payload,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * List Automation runs via GET /v1/automations/runs (0 credits).
	 *
	 * @param array $args Optional: automation_id, limit, api_key.
	 * @return array|WP_Error
	 */
	public function list_automation_runs( $args = array() ) {
		$args  = is_array( $args ) ? $args : array();
		$query = array();
		if ( isset( $args['automation_id'] ) && '' !== trim( (string) $args['automation_id'] ) ) {
			$clean_id = self::sanitize_bridge_id( $args['automation_id'], 'automation_id' );
			if ( is_wp_error( $clean_id ) ) {
				return $clean_id;
			}
			$query['automation_id'] = $clean_id;
		}
		if ( array_key_exists( 'limit', $args ) && null !== $args['limit'] && '' !== trim( (string) $args['limit'] ) ) {
			if ( is_bool( $args['limit'] ) || ! is_numeric( $args['limit'] ) ) {
				return new WP_Error( 'apiclay_invalid_limit', __( 'limit must be a positive integer.', 'apiclay' ) );
			}
			$limit = (int) $args['limit'];
			if ( $limit > 0 ) {
				$query['limit'] = (string) $limit;
			}
		}
		return $this->bridge_request(
			'GET',
			'/v1/automations/runs',
			array(
				'query'   => $query,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
	}

	/**
	 * Convert a non-2xx ApiClay gateway or upstream API response into a clear WP_Error.
	 *
	 * ApiClay writes its own refusals with identical `code` and `error` strings (for example
	 * `AUTH_FAILED`, `INSUFFICIENT_BALANCE`, `RATE_LIMIT_REACHED`). On `/v1/api/<vendor>/<path>`,
	 * a 401/402/403/429 without a matching ApiClay refusal code comes from the upstream API
	 * being called and must not be misattributed to the user's ApiClay account or credits.
	 *
	 * @param int    $status        HTTP status code.
	 * @param string $raw_body      Raw response body.
	 * @param bool   $is_called_api True when calling an upstream API on /v1/api/<vendor>/<path>.
	 * @return WP_Error
	 */
	private function build_gateway_error( $status, $raw_body, $is_called_api = false ) {
		$decoded             = json_decode( $raw_body, true );
		$raw_code            = ( is_array( $decoded ) && isset( $decoded['code'] ) && is_string( $decoded['code'] ) ) ? trim( $decoded['code'] ) : '';
		$raw_error           = ( is_array( $decoded ) && isset( $decoded['error'] ) && is_string( $decoded['error'] ) ) ? trim( $decoded['error'] ) : '';
		$own_code            = ( '' !== $raw_code && $raw_code === $raw_error ) ? strtoupper( $raw_code ) : '';
		$is_own_apiclay_code = ( '' !== $own_code && 'SOURCE_UNAVAILABLE' !== $own_code );
		$code                = '' !== $raw_code ? sanitize_key( $raw_code ) : '';

		$message = '';
		if ( is_array( $decoded ) && ! empty( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
			$message = sanitize_text_field( $decoded['message'] );
		} elseif ( '' !== $raw_error ) {
			$message = sanitize_text_field( $raw_error );
		} elseif ( '' !== trim( (string) $raw_body ) && ! is_array( $decoded ) && ! preg_match( '/^\s*[<{\[]/', (string) $raw_body ) ) {
			$message = sanitize_text_field( substr( trim( (string) $raw_body ), 0, 500 ) );
		} elseif ( $status >= 500 ) {
			$message = sprintf(
				/* translators: %d: HTTP status code. */
				__( 'No good answer came back this time (HTTP %d). Try again in a few minutes.', 'apiclay' ),
				$status
			);
		}

		if ( 'AUTH_FAILED' === $own_code || ( ! $is_called_api && 401 === $status ) ) {
			$err_msg = '' !== $message ? $message : __( 'ApiClay authentication failed. Verify your server-side API key.', 'apiclay' );
			return new WP_Error(
				'apiclay_auth_failed',
				$err_msg,
				array(
					'status'       => $status,
					'gateway_code' => '' !== $own_code ? $own_code : $code,
					'source'       => 'apiclay',
				)
			);
		}

		if ( 'INSUFFICIENT_BALANCE' === $own_code || ( ! $is_called_api && 402 === $status ) ) {
			return new WP_Error(
				'apiclay_insufficient_balance',
				__( 'Insufficient ApiClay credit balance. Top up credits in your ApiClay dashboard.', 'apiclay' ),
				array(
					'status'       => 402,
					'gateway_code' => 'INSUFFICIENT_BALANCE',
					'source'       => 'apiclay',
				)
			);
		}

		if ( 'RATE_LIMIT_REACHED' === $own_code || ( 429 === $status && ( 'POLICY_LIMIT_EXCEEDED' === $own_code || ! $is_called_api ) ) ) {
			$err_msg = '' !== $message ? $message : __( 'ApiClay rate limit reached. Please retry shortly.', 'apiclay' );
			return new WP_Error(
				'apiclay_rate_limited',
				$err_msg,
				array(
					'status'       => $status,
					'gateway_code' => '' !== $own_code ? $own_code : 'RATE_LIMIT_REACHED',
					'source'       => 'apiclay',
				)
			);
		}

		if ( $is_called_api && in_array( $status, array( 401, 402, 403, 429 ), true ) && ! $is_own_apiclay_code ) {
			$detail  = '' !== $message ? ': ' . $message : '';
			$err_msg = sprintf(
				/* translators: 1: HTTP status code, 2: optional detail returned by the called API. */
				__( 'The API you called returned HTTP %1$d%2$s (this response came from the called API, not your ApiClay account).', 'apiclay' ),
				$status,
				$detail
			);
			return new WP_Error(
				'apiclay_called_api_error',
				$err_msg,
				array(
					'status'       => $status,
					'gateway_code' => $code,
					'source'       => 'upstream',
				)
			);
		}

		if ( '' === $message ) {
			$message = sprintf(
				/* translators: %d: HTTP status code. */
				__( 'ApiClay gateway returned HTTP %d.', 'apiclay' ),
				$status
			);
		}

		return new WP_Error(
			'' !== $code ? 'apiclay_' . $code : 'apiclay_gateway_error',
			$message,
			array(
				'status'       => $status,
				'gateway_code' => $code,
				'source'       => ( $is_own_apiclay_code || ! $is_called_api ) ? 'apiclay' : 'upstream',
			)
		);
	}
}
