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
		'token',
		'host',
		'cookie',
		'content-length',
		'connection',
		'transfer-encoding',
		'x-apiclay-app-id',
	);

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
			'extract_proxy_mode'      => 'apiclay_datacenter',
			'extract_proxy_country'   => '',
			'extract_proxy_cap_bytes' => 2097152,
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
		if ( '.' === $clean || '..' === $clean || false !== strpos( $clean, '..' ) || preg_match( '/%(?:2e|2f|5c|25|00|3f|23|3b)/i', $clean ) ) {
			return new WP_Error( 'apiclay_invalid_vendor', __( 'Invalid ApiClay vendor identifier.', 'apiclay' ) );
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
		if ( false !== strpos( $clean, '//' ) || preg_match( '/%(?:2e|2f|5c|25|00|3f|23|3b)/i', $clean ) ) {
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
			return 'static';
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
			if ( is_array( $override ) ) {
				return (string) wp_json_encode( $override );
			}
			if ( is_string( $override ) ) {
				$decoded = json_decode( trim( $override ), true );
				if ( ! is_array( $decoded ) ) {
					return new WP_Error( 'apiclay_invalid_proxy', __( 'Invalid X-Proxy-Config JSON.', 'apiclay' ) );
				}
				return (string) wp_json_encode( $decoded );
			}
		}

		$settings = $this->get_settings();
		$mode     = isset( $settings['extract_proxy_mode'] ) ? trim( (string) $settings['extract_proxy_mode'] ) : 'apiclay_datacenter';

		// Migrate any legacy saved "none" or empty value safely to the default ApiClay datacenter pool.
		if ( '' === $mode || 'none' === strtolower( $mode ) ) {
			$mode = 'apiclay_datacenter';
		}

		if ( 'custom' === $mode ) {
			$raw_custom = isset( $settings['extract_custom_proxy'] ) ? trim( (string) $settings['extract_custom_proxy'] ) : '';
			if ( '' === $raw_custom ) {
				return new WP_Error(
					'apiclay_missing_custom_proxy',
					__( 'Custom proxy mode is selected, but no Custom Proxy JSON is configured in ApiClay > Settings.', 'apiclay' )
				);
			}
			$decoded = json_decode( $raw_custom, true );
			if ( ! is_array( $decoded ) || empty( $decoded['hostname'] ) ) {
				return new WP_Error(
					'apiclay_invalid_proxy',
					__( 'Saved Custom Proxy JSON is invalid. Update it in ApiClay > Settings or choose an ApiClay proxy pool.', 'apiclay' )
				);
			}
			return (string) wp_json_encode( $decoded );
		}

		// Accept any apiclay_<pool> mode (or bare pool slug) so new /v1/pricing/catalog pools work without plugin edits.
		$pool_type = 0 === strpos( $mode, 'apiclay_' ) ? substr( $mode, strlen( 'apiclay_' ) ) : $mode;
		$pool_type = trim( $pool_type );
		if ( '' === $pool_type || preg_match( '/[\x00-\x20\x7f]/', $pool_type ) ) {
			$pool_type = 'datacenter';
		}
		$cap_bytes = isset( $settings['extract_proxy_cap_bytes'] ) ? absint( $settings['extract_proxy_cap_bytes'] ) : 2097152;
		if ( $cap_bytes <= 0 ) {
			$cap_bytes = 2097152;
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
	 * @param string $method  HTTP method.
	 * @param string $url     Full request URL.
	 * @param array  $headers Non-secret request headers affecting representation.
	 * @return string
	 */
	public static function build_cache_key( $method, $url, $headers = array() ) {
		$vary = array();
		foreach ( $headers as $k => $v ) {
			$lk = strtolower( (string) $k );
			if ( in_array( $lk, array( 'authorization', 'token', 'x-request-id', 'user-agent' ), true ) ) {
				continue;
			}
			$vary[ $lk ] = (string) $v;
		}
		ksort( $vary );

		$fingerprint = hash(
			'sha256',
			$method . "\0" . $url . "\0" . wp_json_encode( $vary )
		);

		return 'apiclay_c' . self::get_cache_version() . '_' . substr( $fingerprint, 0, 32 );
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

		foreach ( $raw_headers as $name => $value ) {
			if ( null === $value || '' === $value ) {
				continue;
			}
			$header_name = trim( (string) $name );
			if ( ! preg_match( '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]{1,128}$/', $header_name ) ) {
				return new WP_Error( 'apiclay_invalid_header', __( 'Invalid HTTP header name.', 'apiclay' ) );
			}
			if ( in_array( strtolower( $header_name ), self::FORBIDDEN_HEADERS, true ) ) {
				continue;
			}
			$header_val = trim( (string) $value );
			if ( preg_match( '/[\x00-\x1f\x7f]/', $header_val ) ) {
				return new WP_Error( 'apiclay_invalid_header', __( 'HTTP header value contains control characters.', 'apiclay' ) );
			}
			$clean[ $header_name ] = $header_val;
		}

		return $clean;
	}

	/**
	 * Execute a request against https://api.apiclay.com/v1/api/<vendor>/<path>.
	 *
	 * @param string $vendor Vendor slug.
	 * @param string $path   Route path.
	 * @param array  $args   Optional arguments: method, query, body, headers, cache_ttl, bypass_allowed_routes, api_key.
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
			'cache_ttl'             => null,
			'bypass_allowed_routes' => false,
			'api_key'               => null,
		);
		$args     = wp_parse_args( $args, $defaults );

		$method = self::sanitize_method( $args['method'] );
		if ( is_wp_error( $method ) ) {
			return $method;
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
				__( 'ApiClay API key is not configured. Add your server-side API key in Settings -> ApiClay.', 'apiclay' )
			);
		}

		$custom_headers = self::sanitize_headers( $args['headers'] );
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

		$cache_ttl = null === $args['cache_ttl'] ? $this->get_default_cache_ttl() : absint( $args['cache_ttl'] );
		$cache_ttl = min( self::MAX_CACHE_TTL, $cache_ttl );
		$cacheable = ( 'GET' === $method || 'HEAD' === $method ) && $cache_ttl > 0;
		$cache_key = $cacheable ? self::build_cache_key( $method, $url, $custom_headers ) : '';

		if ( $cacheable ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['status'] ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$headers = array_merge(
			array(
				'Accept'     => 'application/json, text/plain, text/markdown;q=0.9, */*;q=0.8',
				'User-Agent' => 'ApiClay-WordPress/' . APICLAY_VERSION . '; ' . home_url( '/' ),
			),
			$custom_headers,
			array(
				'Authorization' => 'Bearer ' . $api_key,
			)
		);

		$http_args = array(
			'method'      => $method,
			'timeout'     => $this->get_timeout(),
			'redirection' => 3,
			'sslverify'   => true,
			'headers'     => $headers,
		);

		if ( null !== $args['body'] && 'GET' !== $method && 'HEAD' !== $method ) {
			if ( is_array( $args['body'] ) || is_object( $args['body'] ) ) {
				$http_args['body']                    = wp_json_encode( $args['body'] );
				$http_args['headers']['Content-Type'] = 'application/json';
			} else {
				$http_args['body'] = (string) $args['body'];
				if ( ! isset( $http_args['headers']['Content-Type'] ) ) {
					$http_args['headers']['Content-Type'] = 'application/json';
				}
			}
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

		if ( $status < 200 || $status >= 300 ) {
			return $this->build_gateway_error( $status, $raw_body );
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
			'render'                => 'static',
			'selector'              => '',
			'proxy'                 => null,
			'cache_ttl'             => 3600,
			'bypass_allowed_routes' => false,
		);
		$args     = wp_parse_args( $args, $defaults );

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

		return $this->request(
			'apiclay',
			'extract',
			array(
				'method'                => 'GET',
				'query'                 => array( 'url' => $clean_url ),
				'headers'               => $headers,
				'cache_ttl'             => null === $args['cache_ttl'] ? 3600 : absint( $args['cache_ttl'] ),
				'bypass_allowed_routes' => ! empty( $args['bypass_allowed_routes'] ),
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
				'method'      => 'POST',
				'timeout'     => min( 15, $this->get_timeout() ),
				'redirection' => 0,
				'sslverify'   => true,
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
			return $this->build_gateway_error( $status, $raw_body );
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
		$cache_key = $cacheable ? self::build_cache_key( $method, $url, array( 'bridge' => '1' ) ) : '';

		if ( $cacheable ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['status'] ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$timeout   = null !== $args['timeout'] ? max( 5, min( self::MAX_TIMEOUT, absint( $args['timeout'] ) ) ) : $this->get_timeout();
		$http_args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'headers'     => array(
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

		if ( $status < 200 || $status >= 300 ) {
			return $this->build_gateway_error( $status, $raw_body );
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

		if ( $cacheable ) {
			set_transient( $cache_key, $result, $cache_ttl );
		}

		return $result;
	}

	/**
	 * Fetch live ApiClay account balance and 30-day spend summary via GET /v1/account/status (0 credits).
	 *
	 * @param array $args Optional: tz (IANA timezone), include_analytics (bool), api_key.
	 * @return array|WP_Error
	 */
	public function get_account_status( $args = array() ) {
		$args  = is_array( $args ) ? $args : array();
		$query = array();

		if ( ! empty( $args['tz'] ) && is_string( $args['tz'] ) ) {
			$query['tz'] = substr( sanitize_text_field( $args['tz'] ), 0, 64 );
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
	 * @param array $args Optional: cache_ttl (default 300; pass 0 for fresh fetch), api_key.
	 * @return array|WP_Error
	 */
	public function get_pricing_catalog( $args = array() ) {
		$args      = is_array( $args ) ? $args : array();
		$cache_ttl = array_key_exists( 'cache_ttl', $args ) ? absint( $args['cache_ttl'] ) : 300;

		return $this->bridge_request(
			'GET',
			'/v1/pricing/catalog',
			array(
				'cache_ttl' => $cache_ttl,
				'api_key'   => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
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
		return $this->bridge_request(
			'POST',
			'/v1/apis',
			array(
				'body'    => $payload,
				'api_key' => isset( $args['api_key'] ) ? $args['api_key'] : null,
			)
		);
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
	 * Convert a non-2xx ApiClay gateway response into a clear WP_Error.
	 *
	 * @param int    $status   HTTP status code.
	 * @param string $raw_body Raw response body.
	 * @return WP_Error
	 */
	private function build_gateway_error( $status, $raw_body ) {
		$decoded = json_decode( $raw_body, true );
		$code    = is_array( $decoded ) && ! empty( $decoded['code'] ) ? sanitize_key( (string) $decoded['code'] ) : '';
		$message = '';
		if ( is_array( $decoded ) && ! empty( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
			$message = sanitize_text_field( $decoded['message'] );
		} elseif ( is_array( $decoded ) && ! empty( $decoded['error'] ) && is_string( $decoded['error'] ) ) {
			$message = sanitize_text_field( $decoded['error'] );
		}

		if ( 401 === $status || 403 === $status ) {
			$err_msg = '' !== $message ? $message : __( 'ApiClay authentication failed. Verify your server-side API key.', 'apiclay' );
			return new WP_Error( 'apiclay_auth_failed', $err_msg, array( 'status' => $status, 'gateway_code' => $code ) );
		}

		if ( 402 === $status || 'insufficient_balance' === $code ) {
			return new WP_Error(
				'apiclay_insufficient_balance',
				__( 'Insufficient ApiClay credit balance. Top up credits in your ApiClay dashboard.', 'apiclay' ),
				array( 'status' => 402, 'gateway_code' => 'INSUFFICIENT_BALANCE' )
			);
		}

		if ( 429 === $status || 'rate_limit_reached' === $code ) {
			$err_msg = '' !== $message ? $message : __( 'ApiClay rate limit reached. Please retry shortly.', 'apiclay' );
			return new WP_Error( 'apiclay_rate_limited', $err_msg, array( 'status' => 429, 'gateway_code' => 'RATE_LIMIT_REACHED' ) );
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
			array( 'status' => $status, 'gateway_code' => $code )
		);
	}
}
