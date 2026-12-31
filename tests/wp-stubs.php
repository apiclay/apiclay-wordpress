<?php
/**
 * Lightweight WordPress function and class stubs for PHP CLI unit testing.
 *
 * Allows running ApiClay plugin unit tests via `php tests/run-tests.php`
 * with zero external dependencies or WordPress database setup.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

/**
 * Global mutable test state inspected and reset between test cases.
 */
final class ApiClay_WP_Test_State {

	/** @var array */
	public static $options = array();

	/** @var array */
	public static $transients = array();

	/** @var array */
	public static $hooks = array();

	/** @var array */
	public static $filters = array();

	/** @var array */
	public static $shortcodes = array();

	/** @var array */
	public static $rest_routes = array();

	/** @var array */
	public static $enqueued_scripts = array();

	/** @var array */
	public static $enqueued_styles = array();

	/** @var array */
	public static $settings_errors = array();

	/** @var array */
	public static $posts = array();

	/** @var array */
	public static $post_meta = array();

	/** @var int */
	public static $next_post_id = 100;

	/** @var array */
	public static $caps = array(
		'manage_options' => true,
		'edit_posts'     => true,
		'edit_others_posts' => true,
	);

	/** @var bool */
	public static $nonce_valid = true;

	/** @var callable|null */
	public static $http_handler = null;

	/** @var array */
	public static $http_log = array();

	/** @var array|null */
	public static $last_json_response = null;

	/** @var array */
	public static $wc_products = array();

	/** @var array */
	public static $wc_orders = array();

	/**
	 * Reset mutable test state cleanly.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$options            = array();
		self::$transients         = array();
		self::$filters            = array();
		self::$hooks              = array();
		self::$rest_routes        = array();
		self::$enqueued_scripts   = array();
		self::$enqueued_styles    = array();
		self::$settings_errors    = array();
		self::$posts              = array();
		self::$post_meta          = array();
		self::$next_post_id       = 100;
		self::$caps               = array(
			'manage_options' => true,
			'edit_posts'     => true,
			'edit_others_posts' => true,
		);
		self::$nonce_valid        = true;
		self::$http_handler       = null;
		self::$http_log           = array();
		self::$last_json_response = null;
		self::$wc_products        = array();
		self::$wc_orders          = array();
	}
}

/**
 * Exception thrown by stubbed wp_die / wp_send_json_* to allow catching in tests.
 */
class ApiClay_Test_Exit_Exception extends RuntimeException {

	/** @var int */
	public $http_status = 200;

	/** @var mixed */
	public $payload = null;

	public function __construct( $message = '', $status = 200, $payload = null ) {
		parent::__construct( (string) $message );
		$this->http_status = (int) $status;
		$this->payload     = $payload;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $headers = array();
		private $params  = array();

		public function __construct( $params = array(), $headers = array() ) {
			$this->params = $params;
			foreach ( $headers as $k => $v ) {
				$norm                   = str_replace( '-', '_', strtolower( $k ) );
				$this->headers[ $norm ] = $v;
			}
		}

		public function get_header( $key ) {
			$norm = str_replace( '-', '_', strtolower( $key ) );
			return isset( $this->headers[ $norm ] ) ? $this->headers[ $norm ] : '';
		}

		public function get_param( $key ) {
			return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public $headers = array();

		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = (int) $status;
		}

		public function header( $key, $value ) {
			$this->headers[ (string) $key ] = (string) $value;
		}

		public function get_headers() {
			return $this->headers;
		}

		public function get_data() {
			return $this->data;
		}

		public function get_status() {
			return $this->status;
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $ID;
		public $post_type         = 'post';
		public $post_status       = 'publish';
		public $post_name         = '';
		public $post_title        = '';
		public $post_excerpt      = '';
		public $post_content      = '';
		public $post_password     = '';
		public $post_date_gmt     = '2026-01-01 00:00:00';
		public $post_modified_gmt = '2026-01-02 00:00:00';

		public function __construct( $props = array() ) {
			foreach ( $props as $k => $v ) {
				$this->$k = $v;
			}
		}
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	class WP_Query {
		public $posts         = array();
		public $found_posts   = 0;
		public $max_num_pages = 1;

		public function __construct( $args = array() ) {
			$type    = isset( $args['post_type'] ) ? $args['post_type'] : 'post';
			$status  = isset( $args['post_status'] ) ? $args['post_status'] : 'publish';
			$matched = array();

			if ( isset( $args['meta_key'], $args['fields'] ) ) {
				foreach ( ApiClay_WP_Test_State::$post_meta as $id => $meta ) {
					if ( isset( $meta[ $args['meta_key'] ] ) ) {
						$this->posts[] = $id;
					}
				}
				$this->found_posts = count( $this->posts );
				$this->posts       = array_slice( $this->posts, 0, (int) $args['posts_per_page'] );
				return;
			}

			foreach ( ApiClay_WP_Test_State::$posts as $post ) {
				if ( $post->post_type !== $type || $post->post_status !== $status ) {
					continue;
				}
				if ( isset( $args['has_password'] ) && false === $args['has_password'] && '' !== $post->post_password ) {
					continue;
				}
				$matched[] = $post;
			}

			$per_page            = isset( $args['posts_per_page'] ) ? max( 1, (int) $args['posts_per_page'] ) : 20;
			$paged               = isset( $args['paged'] ) ? max( 1, (int) $args['paged'] ) : 1;
			$this->found_posts   = count( $matched );
			$this->max_num_pages = max( 1, (int) ceil( $this->found_posts / $per_page ) );
			$this->posts         = array_slice( $matched, ( $paged - 1 ) * $per_page, $per_page );
		}
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function plugin_dir_path( $file ) {
	return rtrim( dirname( $file ), '/\\' ) . '/';
}

function plugin_dir_url( $file ) {
	return 'https://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}

function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function load_plugin_textdomain( $domain, $deprecated = false, $rel_path = false ) {}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	ApiClay_WP_Test_State::$hooks[ $tag ][] = array(
		'callback' => $callback,
		'priority' => $priority,
	);
}

function do_action( $tag, ...$args ) {
	if ( empty( ApiClay_WP_Test_State::$hooks[ $tag ] ) ) {
		return;
	}
	foreach ( ApiClay_WP_Test_State::$hooks[ $tag ] as $entry ) {
		call_user_func_array( $entry['callback'], $args );
	}
}

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	ApiClay_WP_Test_State::$filters[ $tag ][] = array(
		'callback' => $callback,
		'priority' => $priority,
	);
}

function apply_filters( $tag, $value, ...$args ) {
	if ( empty( ApiClay_WP_Test_State::$filters[ $tag ] ) ) {
		return $value;
	}
	foreach ( ApiClay_WP_Test_State::$filters[ $tag ] as $entry ) {
		$value = call_user_func_array( $entry['callback'], array_merge( array( $value ), $args ) );
	}
	return $value;
}

function add_shortcode( $tag, $callback ) {
	ApiClay_WP_Test_State::$shortcodes[ $tag ] = $callback;
}

function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	$atts = (array) $atts;
	$out  = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}

function get_option( $key, $default = false ) {
	return array_key_exists( $key, ApiClay_WP_Test_State::$options )
		? ApiClay_WP_Test_State::$options[ $key ]
		: $default;
}

function add_option( $key, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( ! array_key_exists( $key, ApiClay_WP_Test_State::$options ) ) {
		ApiClay_WP_Test_State::$options[ $key ] = $value;
		return true;
	}
	return false;
}

function update_option( $key, $value, $autoload = null ) {
	ApiClay_WP_Test_State::$options[ $key ] = $value;
	return true;
}

function delete_option( $key ) {
	unset( ApiClay_WP_Test_State::$options[ $key ] );
	return true;
}

function get_transient( $key ) {
	if ( ! isset( ApiClay_WP_Test_State::$transients[ $key ] ) ) {
		return false;
	}
	$entry = ApiClay_WP_Test_State::$transients[ $key ];
	if ( $entry['expires'] > 0 && time() > $entry['expires'] ) {
		unset( ApiClay_WP_Test_State::$transients[ $key ] );
		return false;
	}
	return $entry['value'];
}

function set_transient( $key, $value, $expiration = 0 ) {
	ApiClay_WP_Test_State::$transients[ $key ] = array(
		'value'   => $value,
		'expires' => $expiration > 0 ? time() + (int) $expiration : 0,
	);
	return true;
}

function delete_transient( $key ) {
	unset( ApiClay_WP_Test_State::$transients[ $key ] );
	return true;
}

function wp_parse_args( $args, $defaults = array() ) {
	if ( is_array( $args ) ) {
		return array_merge( $defaults, $args );
	}
	return $defaults;
}

function absint( $maybeint ) {
	return abs( (int) $maybeint );
}

function sanitize_text_field( $str ) {
	$str = wp_strip_all_tags( (string) $str );
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', $str ) );
}

function sanitize_textarea_field( $str ) {
	$str = wp_strip_all_tags( (string) $str );
	return trim( $str );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function sanitize_html_class( $class, $fallback = '' ) {
	$clean = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $class );
	return '' === $clean ? $fallback : $clean;
}

function wp_strip_all_tags( $text ) {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text );
	return strip_tags( (string) $text );
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_slash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_slash', $value );
	}
	return is_string( $value ) ? addslashes( $value ) : $value;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_textarea( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( $url, $protocols = null ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	if ( ! preg_match( '/^https?:\/\//i', $url ) ) {
		return '';
	}
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}

function esc_url_raw( $url, $protocols = null ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	$allowed = is_array( $protocols ) ? $protocols : array( 'http', 'https' );
	$scheme  = parse_url( $url, PHP_URL_SCHEME );
	if ( ! $scheme || ! in_array( strtolower( $scheme ), $allowed, true ) ) {
		return '';
	}
	return filter_var( $url, FILTER_SANITIZE_URL );
}

function wp_kses_post( $data ) {
	// Strip dangerous tags and event handlers for deterministic stub safety checks.
	$clean = preg_replace( '@<(script|iframe|object|embed|style)[^>]*?>.*?</\\1>@si', '', (string) $data );
	$clean = preg_replace( '/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', (string) $clean );
	$clean = preg_replace( '/href\s*=\s*["\']\s*javascript:[^"\']*["\']/i', 'href=""', (string) $clean );
	return (string) $clean;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}

function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}

function add_query_arg( $args, $url ) {
	// Match WordPress core behavior: add_query_arg does NOT auto-encode array values;
	// callers must pass rawurlencode()/urlencode()-encoded values.
	$pairs = array();
	foreach ( (array) $args as $k => $v ) {
		if ( false === $v ) {
			continue;
		}
		$pairs[] = $k . '=' . $v;
	}
	if ( empty( $pairs ) ) {
		return $url;
	}
	$sep = false === strpos( $url, '?' ) ? '?' : '&';
	return $url . $sep . implode( '&', $pairs );
}

function __( $text, $domain = 'default' ) {
	return (string) $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return esc_html( $text );
}

function esc_html_e( $text, $domain = 'default' ) {
	echo esc_html( $text );
}

function esc_attr_e( $text, $domain = 'default' ) {
	echo esc_attr( $text );
}

function home_url( $path = '' ) {
	return 'https://example.test/' . ltrim( (string) $path, '/' );
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
}

function rest_url( $path = '' ) {
	return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
}

function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' );
}

function get_bloginfo( $show = '' ) {
	return 'name' === $show ? 'Test WordPress Site' : '';
}

function is_ssl() {
	return true;
}

function is_multisite() {
	return false;
}

function current_user_can( $capability ) {
	return ! empty( ApiClay_WP_Test_State::$caps[ $capability ] );
}

function get_current_user_id() {
	return 1;
}

function check_ajax_referer( $action = -1, $query_arg = false, $die = true ) {
	if ( ! ApiClay_WP_Test_State::$nonce_valid ) {
		throw new ApiClay_Test_Exit_Exception( 'Invalid AJAX nonce', 403 );
	}
	return 1;
}

function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
	if ( ! ApiClay_WP_Test_State::$nonce_valid ) {
		throw new ApiClay_Test_Exit_Exception( 'Invalid admin nonce', 403 );
	}
	return 1;
}

function wp_safe_redirect( $location, $status = 302 ) {
	throw new ApiClay_Test_Exit_Exception( (string) $location, $status );
}

function wp_create_nonce( $action = -1 ) {
	return 'stub_nonce_' . $action;
}

function wp_nonce_field( $action = -1, $name = '_wpnonce' ) {
	echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
}

function wp_die( $message = '', $title_or_code = 500 ) {
	$status = is_int( $title_or_code ) ? $title_or_code : 500;
	throw new ApiClay_Test_Exit_Exception( (string) $message, $status );
}

function wp_send_json_success( $data = null, $status_code = 200 ) {
	$payload = array(
		'success' => true,
		'data'    => $data,
	);
	ApiClay_WP_Test_State::$last_json_response = $payload;
	throw new ApiClay_Test_Exit_Exception( 'json_success', $status_code, $payload );
}

function wp_send_json_error( $data = null, $status_code = 400 ) {
	$payload = array(
		'success' => false,
		'data'    => $data,
	);
	ApiClay_WP_Test_State::$last_json_response = $payload;
	throw new ApiClay_Test_Exit_Exception( 'json_error', $status_code, $payload );
}

function add_settings_error( $setting, $code, $message, $type = 'error' ) {
	ApiClay_WP_Test_State::$settings_errors[] = array(
		'setting' => $setting,
		'code'    => $code,
		'message' => $message,
		'type'    => $type,
	);
}

function settings_errors( $setting = '' ) {}
function settings_fields( $group ) {}
function register_setting( $group, $name, $args = array() ) {}
function add_menu_page( ...$args ) {}
function add_submenu_page( ...$args ) {}
function submit_button( ...$args ) {}
function checked( $checked, $current = true, $echo = true ) {}
function selected( $selected, $current = true, $echo = true ) {}

function wp_register_style( $handle, $src, $deps = array(), $ver = false ) {}
function wp_register_script( $handle, $src, $deps = array(), $ver = false, $args = false ) {}
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) {
	ApiClay_WP_Test_State::$enqueued_styles[] = $handle;
}
function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = false ) {
	ApiClay_WP_Test_State::$enqueued_scripts[] = $handle;
}
function wp_localize_script( $handle, $object_name, $l10n ) {}

function register_block_type( $dir, $args = array() ) {}

function register_rest_route( $namespace, $route, $args = array() ) {
	ApiClay_WP_Test_State::$rest_routes[ $namespace . $route ] = $args;
}

function wp_remote_request( $url, $args = array() ) {
	ApiClay_WP_Test_State::$http_log[] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( is_callable( ApiClay_WP_Test_State::$http_handler ) ) {
		return call_user_func( ApiClay_WP_Test_State::$http_handler, $url, $args );
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => '{}',
		'headers'  => array( 'content-type' => 'application/json' ),
	);
}

function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? (string) $response['body'] : '';
}

function wp_remote_retrieve_header( $response, $header ) {
	$key = strtolower( (string) $header );
	if ( empty( $response['headers'] ) || ! is_array( $response['headers'] ) ) {
		return '';
	}
	foreach ( $response['headers'] as $k => $v ) {
		if ( strtolower( (string) $k ) === $key ) {
			return (string) $v;
		}
	}
	return '';
}

function get_post_types( $args = array(), $output = 'names' ) {
	$post = (object) array(
		'labels' => (object) array(
			'name'          => 'Posts',
			'singular_name' => 'Post',
		),
		'cap'    => (object) array( 'create_posts' => 'edit_posts' ),
	);
	$product = (object) array(
		'labels' => (object) array(
			'name'          => 'Products',
			'singular_name' => 'Product',
		),
		'cap'    => (object) array( 'create_posts' => 'edit_posts' ),
	);
	return array(
		'post'    => $post,
		'product' => $product,
	);
}

function get_post_type_object( $post_type ) {
	$types = get_post_types( array(), 'objects' );
	return isset( $types[ $post_type ] ) ? $types[ $post_type ] : null;
}

function wp_insert_post( $postarr, $wp_error = false ) {
	$postarr = wp_unslash( $postarr );
	$id      = ApiClay_WP_Test_State::$next_post_id++;
	$post    = new WP_Post(
		array(
			'ID'           => $id,
			'post_type'    => isset( $postarr['post_type'] ) ? $postarr['post_type'] : 'post',
			'post_status'  => isset( $postarr['post_status'] ) ? $postarr['post_status'] : 'draft',
			'post_title'   => isset( $postarr['post_title'] ) ? $postarr['post_title'] : '',
			'post_content' => isset( $postarr['post_content'] ) ? $postarr['post_content'] : '',
			'post_name'    => sanitize_key( isset( $postarr['post_title'] ) ? $postarr['post_title'] : 'post-' . $id ),
		)
	);
	ApiClay_WP_Test_State::$posts[ $id ] = $post;
	return $id;
}

function get_post( $id ) {
	return isset( ApiClay_WP_Test_State::$posts[ (int) $id ] ) ? ApiClay_WP_Test_State::$posts[ (int) $id ] : null;
}

function get_the_title( $post ) {
	return is_object( $post ) ? $post->post_title : '';
}

function get_permalink( $post ) {
	return is_object( $post ) ? 'https://example.test/?p=' . (int) $post->ID : '';
}

function get_edit_post_link( $id ) {
	return 'https://example.test/wp-admin/post.php?post=' . (int) $id . '&action=edit';
}

function update_post_meta( $post_id, $meta_key, $meta_value ) {
	// WordPress takes slashed values here.
	ApiClay_WP_Test_State::$post_meta[ (int) $post_id ][ $meta_key ] = wp_unslash( $meta_value );
	return true;
}

function get_post_meta( $post_id, $meta_key = '', $single = false ) {
	$pid = (int) $post_id;
	if ( '' === $meta_key ) {
		return isset( ApiClay_WP_Test_State::$post_meta[ $pid ] ) ? ApiClay_WP_Test_State::$post_meta[ $pid ] : array();
	}
	if ( isset( ApiClay_WP_Test_State::$post_meta[ $pid ][ $meta_key ] ) ) {
		return ApiClay_WP_Test_State::$post_meta[ $pid ][ $meta_key ];
	}
	return $single ? '' : array();
}

// Lightweight WooCommerce test doubles.
class WooCommerce {}

class ApiClay_Stub_WC_Product {
	private $id;
	private $sku;
	private $name;
	private $price;

	public function __construct( $id, $sku, $name, $price ) {
		$this->id    = $id;
		$this->sku   = $sku;
		$this->name  = $name;
		$this->price = $price;
	}

	public function get_id() { return $this->id; }
	public function get_sku() { return $this->sku; }
	public function get_name() { return $this->name; }
	public function get_price() { return $this->price; }
	public function get_regular_price() { return $this->price; }
	public function get_sale_price() { return ''; }
	public function get_stock_status() { return 'instock'; }
	public function is_in_stock() { return true; }
	public function is_on_sale() { return false; }
}

class ApiClay_Stub_WC_Order {
	private $id;
	public $meta  = array();
	public $saved = false;

	public function __construct( $id ) {
		$this->id = $id;
	}

	public function get_id() { return $this->id; }
	public function get_currency() { return 'USD'; }
	public function get_total() { return '49.99'; }
	public function get_billing_country() { return 'US'; }
	public function get_item_count() { return 2; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function save() { $this->saved = true; }
}

function wc_get_product( $id ) {
	return isset( ApiClay_WP_Test_State::$wc_products[ (int) $id ] ) ? ApiClay_WP_Test_State::$wc_products[ (int) $id ] : null;
}

function wc_get_order( $id ) {
	return isset( ApiClay_WP_Test_State::$wc_orders[ (int) $id ] ) ? ApiClay_WP_Test_State::$wc_orders[ (int) $id ] : null;
}

function get_woocommerce_currency() {
	return 'USD';
}

function delete_post_meta( $post_id, $meta_key ) {
	unset( ApiClay_WP_Test_State::$post_meta[ (int) $post_id ][ $meta_key ] );
	return true;
}

function delete_post_meta_by_key( $meta_key ) {
	foreach ( array_keys( ApiClay_WP_Test_State::$post_meta ) as $id ) {
		unset( ApiClay_WP_Test_State::$post_meta[ $id ][ $meta_key ] );
	}
	return true;
}

function wpautop( $text ) {
	return '' === trim( $text ) ? '' : ( 0 === strpos( $text, '<' ) ? $text : '<p>' . $text . '</p>' );
}
function _prime_post_caches( $ids, $terms = true, $meta = true ) {}
function wp_get_post_parent_id( $id ) {
	$product = wc_get_product( $id );
	return $product ? $product->get_parent_id() : 0;
}
function taxonomy_exists( $taxonomy ) {
	return false;
}
function sanitize_title( $title ) {
	return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $title ) ), '-' );
}

// Products that can be changed, for "Update existing products".
class WC_Data_Exception extends Exception {}

class WC_Product {
	public $type  = 'simple';
	public $saves = 0;
	public $props = array();
	public $meta  = array();

	public function __construct( $id, $props = array(), $type = 'simple' ) {
		$this->type  = $type;
		$this->props = $props + array(
			'id'                => $id,
			'parent_id'         => 0,
			'status'            => 'publish',
			'name'              => 'Product ' . $id,
			'sku'               => '',
			'global_unique_id'  => '',
			'regular_price'     => '',
			'sale_price'        => '',
			'cogs_value'        => null,
			'description'       => '',
			'short_description' => '',
			'weight'            => '',
			'length'            => '',
			'width'             => '',
			'height'            => '',
			'manage_stock'      => false,
			'stock_quantity'    => null,
			'stock_status'      => 'instock',
			'attributes'        => array(),
		);
	}

	public function __call( $name, $args ) {
		$prop = substr( $name, 4 );
		if ( ! array_key_exists( $prop, $this->props ) ) {
			throw new RuntimeException( 'Unknown product method ' . $name );
		}
		if ( 0 === strpos( $name, 'set_' ) ) {
			$this->props[ $prop ] = $args[0];
			return null;
		}
		return $this->props[ $prop ];
	}

	public function set_global_unique_id( $value ) {
		$this->props['global_unique_id'] = $value;
	}

	public function set_sku( $value ) {
		if ( ! wc_product_has_unique_sku( $this->props['id'], $value ) ) {
			throw new WC_Data_Exception( 'Invalid or duplicated SKU.' );
		}
		$this->props['sku'] = $value;
	}

	public function is_type( $type ) {
		return in_array( $this->type, (array) $type, true );
	}

	public function meta_exists( $key ) {
		return array_key_exists( $key, $this->meta );
	}

	public function get_meta( $key ) {
		return $this->meta_exists( $key ) ? $this->meta[ $key ] : '';
	}

	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}

	public function save() {
		++$this->saves;
		// WooCommerce ends a sale that is not below the regular price.
		if ( '' !== $this->props['sale_price'] && (float) $this->props['sale_price'] >= (float) $this->props['regular_price'] ) {
			$this->props['sale_price'] = '';
		}
		ApiClay_WP_Test_State::$wc_products[ $this->props['id'] ] = clone $this;
	}
}

class WC_Product_Variation extends WC_Product {
	public function get_cogs_value_is_additive() {
		return false;
	}
}

class WC_Product_Variable {
	public static $synced = array();

	public static function sync( $id ) {
		self::$synced[] = $id;
	}
}

class ApiClay_Stub_WC_Features {
	public static $on = true;

	public static function feature_is_enabled( $name ) {
		return self::$on && 'cost_of_goods_sold' === $name;
	}
}
class_alias( 'ApiClay_Stub_WC_Features', 'Automattic\WooCommerce\Utilities\FeaturesUtil' );

// Answers the one query that finds products by SKU.
class ApiClay_Stub_WPDB {
	public $posts   = 'wp_posts';
	public $prefix  = 'wp_';
	public $queries = array();

	public function prepare( $sql, ...$args ) {
		return array( $sql, is_array( $args[0] ) ? $args[0] : $args );
	}

	public function get_results( $query ) {
		$this->queries[] = $query;
		$rows            = array();
		foreach ( ApiClay_WP_Test_State::$wc_products as $id => $product ) {
			if ( in_array( strtolower( $product->get_sku() ), array_map( 'strtolower', $query[1] ), true ) ) {
				$rows[] = (object) array(
					'id'     => (string) $id,
					'parent' => (string) $product->get_parent_id(),
					'type'   => $product->is_type( 'variation' ) ? 'product_variation' : 'product',
					'sku'    => $product->get_sku(),
					'code'   => $product->get_sku(),
				);
			}
		}
		return $rows;
	}
}

function wc_product_has_unique_sku( $id, $sku ) {
	foreach ( ApiClay_WP_Test_State::$wc_products as $other => $product ) {
		if ( (int) $other !== (int) $id && '' !== $sku && $product->get_sku() === $sku ) {
			return false;
		}
	}
	return true;
}

function wc_strtolower( $text ) {
	return mb_strtolower( (string) $text );
}
function wc_get_price_decimals() {
	return 2;
}
function wc_format_localized_price( $price ) {
	return (string) $price;
}
function wc_float_to_string( $number ) {
	return (string) $number;
}
function wc_stock_amount( $amount ) {
	return (int) $amount;
}
function wc_get_weight( $weight, $to, $from = '' ) {
	$grams = array( 'kg' => 1000, 'g' => 1 );
	return $weight * $grams[ $from ] / $grams[ $to ];
}
function wc_delete_product_transients( $id ) {}
function wc_get_formatted_variation( $product, $flat = false, $names = true ) {
	return '';
}
function get_woocommerce_currencies() {
	return array( 'USD' => 'US dollar', 'EUR' => 'Euro', 'GBP' => 'Pound', 'INR' => 'Indian rupee' );
}
