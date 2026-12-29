<?php
/**
 * ApiClay WordPress Plugin - PHP CLI Lint & Unit Test Suite.
 *
 * Run with:
 *   php tests/run-tests.php
 *
 * @package ApiClay
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 'CLI only.' );
}

require_once __DIR__ . '/wp-stubs.php';
require_once dirname( __DIR__ ) . '/apiclay.php';

$passed = 0;
$failed = 0;

function apiclay_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( 'Assertion failed: ' . $message );
	}
}

function apiclay_assert_same( $expected, $actual, $message = '' ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException(
			sprintf(
				'Assertion failed (%s): expected %s, got %s',
				$message,
				var_export( $expected, true ),
				var_export( $actual, true )
			)
		);
	}
}

function apiclay_test( $name, callable $fn ) {
	global $passed, $failed;
	ApiClay_WP_Test_State::reset();
	try {
		$fn();
		$passed++;
		echo "[PASS] {$name}\n";
	} catch ( Throwable $e ) {
		$failed++;
		echo "[FAIL] {$name}: {$e->getMessage()}\n";
	}
}

// 0. PHP lint check across all plugin PHP files.
apiclay_test(
	'All plugin PHP files pass php -l syntax check',
	function () {
		$root     = dirname( __DIR__ );
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root ) );
		$checked  = 0;
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
				continue;
			}
			$cmd    = escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $file->getPathname() ) . ' 2>&1';
			$output = array();
			$code   = 0;
			exec( $cmd, $output, $code );
			apiclay_assert_same( 0, $code, 'php -l failed for ' . $file->getPathname() . ': ' . implode( ' ', $output ) );
			$checked++;
		}
		apiclay_assert( $checked >= 9, 'Expected at least 9 PHP files linted' );
	}
);

// 1. Vendor, path, method, app_id, URL, and format sanitization.
apiclay_test(
	'Client sanitizes vendor, path, method, app_id, extract URL, and semantic format alias',
	function () {
		apiclay_assert_same( 'weather-api', ApiClay_Client::sanitize_vendor( 'weather-api' ), 'valid vendor' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_vendor( '../etc' ) ), 'traversal vendor rejected' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_vendor( 'bad vendor' ) ), 'space vendor rejected' );

		apiclay_assert_same( 'v2/forecast', ApiClay_Client::sanitize_path( '/v2/forecast/' ), 'trimmed path' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_path( '../secret' ) ), 'dotdot path rejected' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_path( 'a/%2e%2e/b' ) ), 'encoded traversal rejected' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_path( 'forecast?inject=1' ) ), 'query injection rejected' );

		apiclay_assert_same( 'POST', ApiClay_Client::sanitize_method( 'post' ), 'method uppercased' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_method( 'TRACE' ) ), 'TRACE rejected' );

		apiclay_assert_same( 'app_public123', ApiClay_Client::sanitize_app_id( 'app_public123' ), 'valid app_id' );
		$secret_err = ApiClay_Client::sanitize_app_id( 'apiclay_live_secret_key' );
		apiclay_assert( is_wp_error( $secret_err ), 'apiclay_* secret rejected as app_id' );
		apiclay_assert_same( 'apiclay_secret_key_forbidden', $secret_err->get_error_code(), 'explicit secret error code' );

		apiclay_assert_same( 'semantic_tree', ApiClay_Client::normalize_extract_format( 'semantic' ), 'semantic maps to semantic_tree' );
		apiclay_assert_same( 'markdown', ApiClay_Client::normalize_extract_format( 'markdown' ), 'markdown stays markdown' );
		apiclay_assert_same( 'ndjson_v2', ApiClay_Client::normalize_extract_format( 'ndjson_v2' ), 'future extract format forwarded' );
		apiclay_assert( is_wp_error( ApiClay_Client::normalize_extract_format( "bad\r\nheader" ) ), 'CRLF in format rejected' );
		apiclay_assert_same( 'hybrid', ApiClay_Client::sanitize_render_mode( 'hybrid' ), 'future render mode forwarded' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_render_mode( "js\nInject: 1" ) ), 'CRLF in render mode rejected' );

		apiclay_assert_same( 'https://example.com/news', ApiClay_Client::sanitize_extract_url( 'https://example.com/news' ), 'valid URL' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_extract_url( 'http://127.0.0.1/admin' ) ), 'loopback rejected' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_extract_url( 'http://localhost:8080' ) ), 'localhost rejected' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_extract_url( 'javascript:alert(1)' ) ), 'javascript scheme rejected' );
	}
);

// 2. Gateway request, Allowed Routes enforcement, and WP transient caching.
apiclay_test(
	'Client enforces allowed_routes, caches GET via transients, and invalidates on cache bump',
	function () {
		update_option(
			APICLAY_OPTION_KEY,
			array(
				'api_key'           => 'apiclay_test_secret_123',
				'default_cache_ttl' => 300,
				'allowed_routes'    => "weather/*\nfinance/quote",
			)
		);

		$calls = 0;
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$calls ) {
			$calls++;
			apiclay_assert_same( 'Bearer apiclay_test_secret_123', $args['headers']['Authorization'], 'Bearer auth sent' );
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'temp' => 22, 'call_num' => $calls ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};

		$client = new ApiClay_Client();

		// Disallowed route is blocked before HTTP call.
		$blocked = $client->request( 'news', 'latest' );
		apiclay_assert( is_wp_error( $blocked ), 'unlisted route blocked' );
		apiclay_assert_same( 'apiclay_route_not_allowed', $blocked->get_error_code(), 'route allowlist error' );
		apiclay_assert_same( 0, $calls, 'no HTTP call made for disallowed route' );

		// First allowed GET call hits gateway.
		$first = $client->request( 'weather', 'forecast', array( 'query' => 'city=London' ) );
		apiclay_assert( ! is_wp_error( $first ), 'first call succeeds' );
		apiclay_assert_same( false, $first['cached'], 'first call uncached' );
		apiclay_assert_same( 1, $first['data']['call_num'], 'call count 1' );

		// Second identical GET call serves from transient cache (saves credits!).
		$second = $client->request( 'weather', 'forecast', array( 'query' => 'city=London' ) );
		apiclay_assert_same( true, $second['cached'], 'second call served from transient cache' );
		apiclay_assert_same( 1, $calls, 'HTTP still called only once' );

		// Bumping cache version forces fresh call.
		ApiClay_Client::bump_cache_version();
		$third = $client->request( 'weather', 'forecast', array( 'query' => 'city=London' ) );
		apiclay_assert_same( false, $third['cached'], 'cache invalidated after bump' );
		apiclay_assert_same( 2, $calls, 'fresh HTTP call executed' );

		// POST requests are never cached.
		$client->request( 'finance', 'quote', array( 'method' => 'POST', 'body' => array( 'symbol' => 'AAPL' ) ) );
		$client->request( 'finance', 'quote', array( 'method' => 'POST', 'body' => array( 'symbol' => 'AAPL' ) ) );
		apiclay_assert_same( 4, $calls, 'POST requests bypass GET cache' );
	}
);

// 3. Extract endpoint headers & Test Connection (/v1/mcp ping).
apiclay_test(
	'Client extract() sends exact gateway headers and test_connection() pings /v1/mcp',
	function () {
		update_option(
			APICLAY_OPTION_KEY,
			array(
				'api_key'                 => 'apiclay_test_key',
				'extract_proxy_mode'      => 'apiclay_residential',
				'extract_proxy_country'   => 'US',
				'extract_proxy_cap_bytes' => 2000000,
			)
		);

		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) {
			if ( false !== strpos( $url, '/v1/mcp' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array() ) ),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => "# Hello\n\nBody text",
				'headers'  => array( 'content-type' => 'text/markdown' ),
			);
		};

		$client = new ApiClay_Client();
		$res    = $client->extract( 'https://example.com/search?q=1&page=2', array( 'format' => 'semantic', 'render' => 'auto', 'selector' => 'article' ) );
		apiclay_assert( ! is_wp_error( $res ), 'extract succeeded' );

		$last = ApiClay_WP_Test_State::$http_log[0];
		apiclay_assert_same(
			'https://api.apiclay.com/v1/api/apiclay/extract?url=https%3A%2F%2Fexample.com%2Fsearch%3Fq%3D1%26page%3D2',
			$last['url'],
			'extract URL query param is RFC 3986 percent-encoded (no leaked &page=2 param)'
		);
		$parsed_qs = array();
		parse_str( (string) parse_url( $last['url'], PHP_URL_QUERY ), $parsed_qs );
		apiclay_assert_same( array( 'url' ), array_keys( $parsed_qs ), 'only url query param present on GET /extract' );
		apiclay_assert_same( 'https://example.com/search?q=1&page=2', $parsed_qs['url'], 'decoded url param intact' );
		apiclay_assert_same( 'semantic_tree', $last['args']['headers']['X-ApiClay-Html'], 'X-ApiClay-Html normalized' );
		apiclay_assert_same( 'auto', $last['args']['headers']['X-ApiClay-Render'], 'X-ApiClay-Render sent' );
		apiclay_assert_same( 'article', $last['args']['headers']['X-ApiClay-Html-Selector'], 'selector header sent' );
		$proxy_cfg = json_decode( $last['args']['headers']['X-Proxy-Config'], true );
		apiclay_assert_same( 'residential', $proxy_cfg['apiclay'], 'proxy pool sent' );
		apiclay_assert_same( 'US', $proxy_cfg['country'], 'proxy country sent' );

		// Leading whitespace before JSON is decoded cleanly even without application/json content-type.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => "  \n {\"ok\":true}",
				'headers'  => array( 'content-type' => 'text/plain' ),
			);
		};
		$ws_json = $client->request( 'vendor', 'ws', array( 'cache_ttl' => 0 ) );
		apiclay_assert( ! is_wp_error( $ws_json ) && true === $ws_json['data']['ok'], 'leading-whitespace JSON decoded' );

		// Restore handler for /v1/mcp ping.
		$ping_headers = array();
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$ping_headers ) {
			$ping_headers = $args['headers'];
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array() ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$ping = $client->test_connection();
		apiclay_assert( ! is_wp_error( $ping ) && true === $ping['ok'], 'test_connection succeeded' );
		apiclay_assert_same( '2025-06-18', $ping_headers['MCP-Protocol-Version'], 'test_connection sends MCP-Protocol-Version header' );
	}
);

// 4. Shortcode rendering, dot-path field extraction, XSS escaping, and secret rejection.
apiclay_test(
	'Shortcodes escape XSS output and [apiclay_widget] rejects secret API keys',
	function () {
		update_option(
			APICLAY_OPTION_KEY,
			array(
				'api_key'       => 'apiclay_super_secret',
				'client_app_id' => 'app_widget123',
			)
		);

		ApiClay_WP_Test_State::$http_handler = function ( $url ) {
			if ( false !== strpos( $url, '/apiclay/extract' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => "# Title\n\n<script>alert('xss')</script>Safe text",
					'headers'  => array( 'content-type' => 'text/markdown' ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'nested' => array( 'headline' => '<img src=x onerror=alert(1)>Breaking' ) ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};

		$client     = new ApiClay_Client();
		$shortcodes = new ApiClay_Shortcodes( $client );

		$html = $shortcodes->render_gateway_shortcode(
			array(
				'vendor' => 'news',
				'path'   => 'top',
				'field'  => 'nested.headline',
			)
		);
		apiclay_assert( false === strpos( $html, '<img' ), 'HTML tags escaped in [apiclay]' );
		apiclay_assert( false !== strpos( $html, '&lt;img' ), 'Escaped entity present' );
		apiclay_assert( false === strpos( $html, 'apiclay_super_secret' ), 'API key never leaked' );

		$extract_html = $shortcodes->render_extract_shortcode(
			array(
				'url'    => 'https://example.com/article',
				'format' => 'markdown',
			)
		);
		apiclay_assert( false === strpos( $extract_html, '<script>' ), 'script tag stripped/escaped in [apiclay_extract]' );

		$widget_html = $shortcodes->render_widget_shortcode(
			array(
				'route' => 'recipeapi/search',
				'title' => 'Recipes',
			)
		);
		apiclay_assert( false !== strpos( $widget_html, 'data-apiclay-app-id="app_widget123"' ), 'public app_id rendered' );
		apiclay_assert( false !== strpos( $widget_html, 'data-apiclay-params="{}"' ), 'empty params serialized as JSON object' );
		apiclay_assert( false === strpos( $widget_html, 'apiclay_super_secret' ), 'secret API key never in widget HTML' );

		$bad_widget = $shortcodes->render_widget_shortcode(
			array(
				'app_id' => 'apiclay_super_secret',
				'route'  => 'recipeapi/search',
			)
		);
		apiclay_assert( false === strpos( $bad_widget, 'data-apiclay-app-id' ), 'widget refuses secret apiclay_* key' );

		$platform_route_widget = $shortcodes->render_widget_shortcode(
			array(
				'route' => 'apiclay/extract',
			)
		);
		apiclay_assert( false === strpos( $platform_route_widget, 'data-apiclay-app-id' ), 'widget refuses apiclay/* platform routes' );
	}
);

// 5. Settings security: masked API key preservation, app_id rejection, AJAX nonce & caps.
apiclay_test(
	'Settings preserves masked API key, rejects secret in client_app_id, and gates AJAX',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_existing_key_9999' ) );
		$client   = new ApiClay_Client();
		$settings = new ApiClay_Settings( $client );

		$sanitized = $settings->sanitize_settings(
			array(
				'api_key'           => '',
				'client_app_id'     => 'apiclay_leaked_key',
				'default_cache_ttl' => 99999999,
			)
		);
		apiclay_assert_same( 'apiclay_existing_key_9999', $sanitized['api_key'], 'blank input keeps existing key' );
		apiclay_assert_same( '', $sanitized['client_app_id'], 'secret rejected from client_app_id' );
		apiclay_assert_same( ApiClay_Client::MAX_CACHE_TTL, $sanitized['default_cache_ttl'], 'TTL clamped to max' );
		apiclay_assert( ! empty( ApiClay_WP_Test_State::$settings_errors ), 'settings error recorded' );

		// AJAX capability check rejects non-admin.
		ApiClay_WP_Test_State::$caps['manage_options'] = false;
		$caught                                        = null;
		try {
			$settings->ajax_test_connection();
		} catch ( ApiClay_Test_Exit_Exception $e ) {
			$caught = $e;
		}
		apiclay_assert( null !== $caught && 403 === $caught->http_status, 'AJAX requires manage_options' );

		// AJAX nonce check rejects bad nonce.
		ApiClay_WP_Test_State::$caps['manage_options'] = true;
		ApiClay_WP_Test_State::$nonce_valid            = false;
		$caught                                        = null;
		try {
			$settings->ajax_clear_cache();
		} catch ( ApiClay_Test_Exit_Exception $e ) {
			$caught = $e;
		}
		apiclay_assert( null !== $caught && 403 === $caught->http_status, 'AJAX rejects invalid nonce' );
	}
);

// 6. Importer capability check, Markdown-to-blocks conversion, draft creation.
apiclay_test(
	'Importer enforces edit_posts and creates sanitized Gutenberg draft post',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_key_123' ) );
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => "# Extracted Headline\n\nFirst paragraph.\n\n- Bullet A\n- Bullet B",
				'headers'  => array( 'content-type' => 'text/markdown' ),
			);
		};

		$client   = new ApiClay_Client();
		$importer = new ApiClay_Importer( $client );

		ApiClay_WP_Test_State::$caps['edit_posts'] = false;
		$denied                                    = $importer->import_url_to_draft( array( 'url' => 'https://example.com/a' ) );
		apiclay_assert( is_wp_error( $denied ) && 'apiclay_forbidden' === $denied->get_error_code(), 'edit_posts required' );

		ApiClay_WP_Test_State::$caps['edit_posts'] = true;
		$created                                   = $importer->import_url_to_draft(
			array(
				'url'         => 'https://example.com/a',
				'post_status' => 'publish', // Must be coerced to draft!
			)
		);
		apiclay_assert( ! is_wp_error( $created ), 'draft import succeeded' );
		apiclay_assert_same( 'draft', $created['status'], 'publish coerced to draft' );
		apiclay_assert_same( 'Extracted Headline', $created['title'], 'H1 extracted as title' );

		$post = get_post( $created['post_id'] );
		apiclay_assert( false !== strpos( $post->post_content, '<!-- wp:paragraph -->' ), 'Gutenberg paragraph block created' );
		apiclay_assert_same( 'https://example.com/a', get_post_meta( $created['post_id'], '_apiclay_source_url', true ), 'source provenance saved' );
	}
);

// 7. Publisher Bridge constant-time token auth, draft/password filtering, OpenAPI 3.0.3, WooCommerce fields.
apiclay_test(
	'Publisher Bridge enforces constant-time token auth, hides private posts, and builds OpenAPI spec',
	function () {
		$publisher = new ApiClay_Publisher();

		// Fails closed when disabled.
		$req_unauth = new WP_REST_Request( array( 'post_type' => 'product' ) );
		$perm       = $publisher->check_publisher_permission( $req_unauth );
		apiclay_assert( is_wp_error( $perm ), 'disabled publisher returns WP_Error' );

		// Enable and rotate token.
		$token = $publisher->rotate_token();
		$cfg   = $publisher->get_settings();
		$cfg['enabled']           = true;
		$cfg['post_types']        = array( 'post', 'product' );
		$cfg['include_meta_keys'] = array( 'brand', '_secret_internal' );
		update_option( APICLAY_PUBLISHER_OPTION_KEY, $cfg );

		// Wrong token rejected.
		$bad_req = new WP_REST_Request( array( 'post_type' => 'product' ), array( 'Authorization' => 'Bearer wrong_token' ) );
		apiclay_assert( is_wp_error( $publisher->check_publisher_permission( $bad_req ) ), 'invalid token rejected' );

		// Query-string token ignored/rejected.
		$qs_req = new WP_REST_Request( array( 'post_type' => 'product', 'token' => $token ) );
		apiclay_assert( is_wp_error( $publisher->check_publisher_permission( $qs_req ) ), 'query token rejected' );

		// Valid Bearer token accepted.
		$good_req = new WP_REST_Request( array( 'post_type' => 'product' ), array( 'Authorization' => 'Bearer ' . $token ) );
		apiclay_assert_same( true, $publisher->check_publisher_permission( $good_req ), 'valid Bearer token accepted' );

		// Seed posts: 1 published product, 1 draft product, 1 password-protected product.
		ApiClay_WP_Test_State::$posts[1] = new WP_Post( array( 'ID' => 1, 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Coffee Beans' ) );
		ApiClay_WP_Test_State::$posts[2] = new WP_Post( array( 'ID' => 2, 'post_type' => 'product', 'post_status' => 'draft', 'post_title' => 'Secret Draft' ) );
		ApiClay_WP_Test_State::$posts[3] = new WP_Post( array( 'ID' => 3, 'post_type' => 'product', 'post_status' => 'publish', 'post_password' => 'pw123', 'post_title' => 'Protected' ) );
		ApiClay_WP_Test_State::$wc_products[1] = new ApiClay_Stub_WC_Product( 1, 'COF-01', 'Coffee Beans', '19.50' );
		update_post_meta( 1, 'brand', 'RoastCo' );
		update_post_meta( 1, '_secret_internal', 'DO_NOT_LEAK' );

		$resp = $publisher->rest_export_collection( $good_req );
		$data = $resp->get_data();
		apiclay_assert_same( 'private, no-store', $resp->get_headers()['Cache-Control'], 'authenticated export is private no-store' );
		apiclay_assert_same( 1, count( $data['items'] ), 'only published non-password item returned' );
		apiclay_assert_same( 'COF-01', $data['items'][0]['woocommerce']['sku'], 'WooCommerce SKU exported' );
		apiclay_assert_same( 'RoastCo', $data['items'][0]['meta']['brand'], 'public meta exported' );
		apiclay_assert( ! isset( $data['items'][0]['meta']['_secret_internal'] ), 'private _ meta excluded' );

		$openapi = $publisher->build_openapi_spec();
		apiclay_assert_same( '3.0.3', $openapi['openapi'], 'OpenAPI 3.0.3 version' );
		apiclay_assert( isset( $openapi['paths']['/export/product'] ), 'product path present in OpenAPI' );
	}
);

// 8. WooCommerce enrichment hooks & Gutenberg block render.
apiclay_test(
	'WooCommerce enrichment hooks and Gutenberg data block render cleanly',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_key_wc' ) );
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'score' => 98, 'grade' => 'A+' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};

		$client = new ApiClay_Client();
		$wc     = new ApiClay_WooCommerce( $client );

		ApiClay_WP_Test_State::$wc_products[55] = new ApiClay_Stub_WC_Product( 55, 'SKU-55', 'Widget', '29.00' );
		$enriched_hook_fired                    = false;
		add_action(
			'apiclay_wc_product_enriched',
			function ( $pid ) use ( &$enriched_hook_fired ) {
				if ( 55 === $pid ) {
					$enriched_hook_fired = true;
				}
			}
		);
		add_filter(
			'apiclay_wc_enrich_product_data',
			function ( $data ) {
				$data['filtered'] = true;
				return $data;
			}
		);

		$res = $wc->enrich_product( 55, 'catalog', 'specs' );
		apiclay_assert( ! is_wp_error( $res ) && true === $res['data']['filtered'], 'product enrichment filter applied' );
		apiclay_assert( $enriched_hook_fired, 'apiclay_wc_product_enriched action fired' );

		// Order enrichment stays opt-in (no call without filter).
		ApiClay_WP_Test_State::$wc_orders[77] = new ApiClay_Stub_WC_Order( 77 );
		$http_before                          = count( ApiClay_WP_Test_State::$http_log );
		apiclay_assert_same( null, $wc->handle_order_enrichment( 77 ), 'order enrichment skipped when not opted in' );
		apiclay_assert_same( $http_before, count( ApiClay_WP_Test_State::$http_log ), 'zero calls without opt-in filter' );

		// Opt in via filter and verify order enrichment persists.
		add_filter(
			'apiclay_wc_order_enrichment_route',
			function () {
				return array( 'vendor' => 'risk', 'path' => 'score', 'method' => 'POST' );
			}
		);
		$order_res = $wc->handle_order_enrichment( 77 );
		apiclay_assert_same( 98, $order_res['score'], 'order enriched via opt-in filter' );
		apiclay_assert( true === ApiClay_WP_Test_State::$wc_orders[77]->saved, 'order saved with enrichment meta' );

		// Gutenberg block render.
		$blocks     = new ApiClay_Blocks( $client, new ApiClay_Shortcodes( $client ) );
		$block_html = $blocks->render_data_block(
			array(
				'mode'   => 'gateway',
				'vendor' => 'catalog',
				'path'   => 'specs',
				'field'  => 'grade',
			)
		);
		apiclay_assert( false !== strpos( $block_html, 'A+' ), 'Gutenberg block rendered gateway field' );
	}
);

// 9. Uninstall routine removes plugin options cleanly.
apiclay_test(
	'uninstall.php removes all plugin options when WP_UNINSTALL_PLUGIN is defined',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_temp' ) );
		update_option( APICLAY_PUBLISHER_OPTION_KEY, array( 'enabled' => true ) );
		update_option( APICLAY_CACHE_VERSION_KEY, 4 );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'apiclay/apiclay.php' );
		}
		require dirname( __DIR__ ) . '/uninstall.php';

		apiclay_assert_same( false, get_option( APICLAY_OPTION_KEY ), 'apiclay_settings deleted' );
		apiclay_assert_same( false, get_option( APICLAY_PUBLISHER_OPTION_KEY ), 'apiclay_publisher_settings deleted' );
		apiclay_assert_same( false, get_option( APICLAY_CACHE_VERSION_KEY ), 'apiclay_cache_version deleted' );
	}
);

// 10. Admin MCP helper covers all 18 ApiClay MCP tools and validates schemas + AJAX security.
apiclay_test(
	'ApiClay_MCP supports all 18 MCP tools and Settings AJAX enforces nonces, capabilities, and auto-saves App ID',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_mcp_test_secret' ) );

		$seen_tools = array();
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$seen_tools ) {
			apiclay_assert_same( 'https://api.apiclay.com/v1/mcp', $url, 'MCP endpoint exact' );
			apiclay_assert_same( '2025-06-18', $args['headers']['MCP-Protocol-Version'], 'MCP protocol version header' );
			$body = json_decode( $args['body'], true );
			$tool = $body['params']['name'];
			$seen_tools[ $tool ] = $body['params']['arguments'];

			$structured = array( 'ok' => true, 'tool' => $tool );
			if ( 'apiclay_client_app_create' === $tool ) {
				$structured = array(
					'app_id' => 'app_wp_provisioned_01',
					'calls'  => array( array( 'call' => 'recipeapi/search', 'method' => 'GET' ) ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => $body['id'],
						'result'  => array(
							'structuredContent' => $structured,
							'isError'           => false,
						),
					)
				),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};

		$client = new ApiClay_Client();
		$mcp    = new ApiClay_MCP( $client );

		apiclay_assert_same( 18, count( ApiClay_MCP::supported_tools() ), '18 supported MCP tools declared' );

		// Existing 8 tools.
		apiclay_assert( ! is_wp_error( $mcp->search_apis( array( 'query' => 'recipe', 'limit' => 5 ) ) ), 'apiclay_search_apis ok' );
		apiclay_assert( ! is_wp_error( $mcp->describe_api( 'recipeapi' ) ), 'apiclay_describe_api ok' );
		apiclay_assert( ! is_wp_error( $mcp->call_api( 'recipeapi', 'search', array( 'query' => array( 'q' => 'paneer' ) ) ) ), 'apiclay_call_api ok' );
		apiclay_assert( ! is_wp_error( $mcp->list_client_apps() ), 'apiclay_client_apps_list ok' );

		$created = $mcp->create_client_app(
			array(
				'name'        => 'My WP Site',
				'platform'    => 'web',
				'routes'      => array( array( 'vendor' => 'recipeapi', 'method' => 'GET', 'path' => '/search' ) ),
				'web_origins' => array( 'https://shop.example.com' ),
			)
		);
		apiclay_assert( ! is_wp_error( $created ) && 'app_wp_provisioned_01' === $created['app_id'], 'apiclay_client_app_create ok' );
		apiclay_assert( ! is_wp_error( $mcp->add_client_app( 'app_wp_provisioned_01', array( 'web_origins' => array( 'https://blog.example.com' ) ) ) ), 'apiclay_client_app_add ok' );
		apiclay_assert( ! is_wp_error( $mcp->update_client_app( 'app_wp_provisioned_01', array( 'paused' => true, 'local_calls_per_hour' => 150 ) ) ), 'apiclay_client_app_update ok' );
		apiclay_assert( ! is_wp_error( $mcp->call_as_client_app( 'app_wp_provisioned_01', 'recipeapi', 'search', array( 'query' => array( 'q' => 'dal' ) ) ) ), 'apiclay_client_app_call ok' );

		// Monitors, Websets, URL extraction, spec import, and API creation tools.
		apiclay_assert( ! is_wp_error( $mcp->monitor_list() ), 'apiclay_monitor_list ok' );
		apiclay_assert(
			! is_wp_error(
				$mcp->monitor_create(
					array(
						'name'     => 'Price watch',
						'target'   => array( 'vendor' => 'recipeapi', 'path' => '/search', 'method' => 'GET' ),
						'schedule' => array( 'interval_seconds' => 3600 ),
						'webhook'  => array( 'url' => 'https://example.test/hook', 'secret' => 'whsec_12345678' ),
						'active'   => true,
					)
				)
			),
			'apiclay_monitor_create ok'
		);
		apiclay_assert(
			! is_wp_error(
				$mcp->monitor_update(
					'mon123',
					array(
						'name'     => 'Price watch updated',
						'target'   => array( 'vendor' => 'recipeapi', 'path' => '/search', 'method' => 'GET' ),
						'schedule' => array( 'interval_seconds' => 7200 ),
						'active'   => false,
					)
				)
			),
			'apiclay_monitor_update ok'
		);
		apiclay_assert( ! is_wp_error( $mcp->monitor_delete( 'mon123' ) ), 'apiclay_monitor_delete ok' );
		apiclay_assert(
			! is_wp_error(
				$mcp->webset_create(
					array(
						'name' => 'Lead scrape',
						'kind' => 'extract',
						'rows' => array( array( 'url' => 'https://example.com' ) ),
						'extract' => array(
							'output_mode' => 'markdown',
							'render_mode' => 'static',
							'proxy'       => array( 'visibility' => 'apiclay', 'type' => 'datacenter', 'cap_bytes' => 2097152 ),
						),
					)
				)
			),
			'apiclay_webset_create ok'
		);
		apiclay_assert( ! is_wp_error( $mcp->webset_status( 'ws123' ) ), 'apiclay_webset_status ok' );
		apiclay_assert( ! is_wp_error( $mcp->webset_results( 'ws123', array( 'offset' => 0, 'limit' => 25 ) ) ), 'apiclay_webset_results ok' );
		apiclay_assert( ! is_wp_error( $mcp->extract_url( array( 'url' => 'https://example.com/blog', 'format' => 'semantic', 'render' => 'auto' ) ) ), 'apiclay_extract_url ok' );
		apiclay_assert( ! is_wp_error( $mcp->import_spec( '{"openapi":"3.0.3","paths":{}}', 'openapi' ) ), 'apiclay_import_spec ok' );
		apiclay_assert(
			! is_wp_error(
				$mcp->api_create(
					array(
						'name'                => 'WP Demo API',
						'short_title'         => 'Demo WordPress export API',
						'version'             => '1.0',
						'about'               => 'Read-only API exported from WordPress posts.',
						'category'            => 'Data',
						'tags'                => array( 'wordpress', 'demo' ),
						'pay_as_you_go_price' => 0.01,
						'status'              => 'private',
						'is_active'           => false,
						'datasource_type'     => 'custom_http_api',
					)
				)
			),
			'apiclay_api_create ok'
		);

		apiclay_assert_same( 18, count( $seen_tools ), 'all 18 MCP tools invoked' );
		apiclay_assert( ! isset( $seen_tools['apiclay_client_app_call']['headers'] ), 'apiclay_client_app_call omits headers per schema' );
		apiclay_assert_same( 'semantic_tree', $seen_tools['apiclay_extract_url']['format'], 'apiclay_extract_url normalizes semantic alias' );
		apiclay_assert_same( 'datacenter', $seen_tools['apiclay_extract_url']['proxy_type'], 'apiclay_extract_url fills default proxy_type' );

		// Genuine client-side safety guards (URL path safety, CRLF/control chars, blank/bool/non-finite numeric checks, JSON object checks).
		apiclay_assert( ! is_wp_error( $mcp->extract_url( array( 'url' => 'https://example.com', 'proxy_type' => 'satellite' ) ) ), 'future catalog proxy_type slug accepted' );
		apiclay_assert( is_wp_error( $mcp->extract_url( array( 'url' => 'https://example.com', 'proxy_type' => "bad\r\npool" ) ) ), 'CRLF in proxy_type rejected' );
		apiclay_assert( is_wp_error( ApiClay_MCP::sanitize_client_app_vendor( '../escape' ) ), 'traversal vendor rejected for Client Apps' );
		apiclay_assert( is_wp_error( ApiClay_MCP::sanitize_bridge_id( '../other', 'monitor_id' ) ), 'traversal monitor_id rejected' );
		apiclay_assert( is_wp_error( $mcp->extract_url( array( 'url' => 'https://example.com', 'urls' => array( 'https://example.org' ) ) ) ), 'mutually exclusive url vs urls enforced' );

		// Reject non-object (array) body in call_api and call_as_client_app.
		apiclay_assert( is_wp_error( $mcp->call_api( 'recipeapi', 'search', array( 'method' => 'POST', 'body' => array( 'a', 'b' ) ) ) ), 'array body rejected in call_api' );
		apiclay_assert( is_wp_error( $mcp->call_as_client_app( 'app_wp_provisioned_01', 'recipeapi', 'search', array( 'method' => 'POST', 'body' => array( 1, 2 ) ) ) ), 'array body rejected in call_as_client_app' );

		// Blank/bool/non-finite numeric guards and URL control-char checks remain strictly enforced.
		apiclay_assert( is_wp_error( ApiClay_MCP::sanitize_web_origins( array( "https://bad\norigin.com" ) ) ), 'CRLF origin rejected' );
		apiclay_assert( is_wp_error( $mcp->update_client_app( 'app_wp_provisioned_01', array( 'local_calls_per_hour' => 1.5 ) ) ), 'float local_calls_per_hour rejected' );
		apiclay_assert( is_wp_error( $mcp->update_client_app( 'app_wp_provisioned_01', array( 'local_calls_per_hour' => true ) ) ), 'bool local_calls_per_hour rejected' );
		apiclay_assert( is_wp_error( $mcp->update_client_app( 'app_wp_provisioned_01', array( 'spend_alert_credits_per_day' => true ) ) ), 'bool spend_alert rejected' );
		apiclay_assert( is_wp_error( $mcp->update_client_app( 'app_wp_provisioned_01', array( 'spend_alert_credits_per_day' => INF ) ) ), 'non-finite spend_alert rejected' );
		apiclay_assert( is_wp_error( $mcp->update_client_app( 'app_wp_provisioned_01', array( 'local_calls_per_hour' => '' ) ) ), 'blank local_calls_per_hour omitted (never sent as 0)' );
		apiclay_assert_same( 'https://example.test', ApiClay_MCP::detect_site_origin( 'https://example.test/blog/' ), 'HTTPS site origin detected' );
		apiclay_assert_same( '', ApiClay_MCP::detect_site_origin( 'http://localhost:8080/' ), 'localhost omitted from site origin' );

		// Settings AJAX 1-click provisioning persists returned app_id when save_app_id=1.
		$settings = new ApiClay_Settings( $client, $mcp );
		$_POST    = array(
			'name'        => 'WP Auto App',
			'platform'    => 'web',
			'routes'      => 'GET recipeapi/search',
			'web_origins' => 'https://example.test',
			'save_app_id' => '1',
		);
		$caught   = null;
		try {
			$settings->ajax_mcp_client_app_create();
		} catch ( ApiClay_Test_Exit_Exception $e ) {
			$caught = $e;
		}
		$_POST = array();
		apiclay_assert( null !== $caught && 200 === $caught->http_status && true === $caught->payload['success'], 'AJAX provision succeeded' );
		apiclay_assert_same( 'app_wp_provisioned_01', $client->get_client_app_id(), 'Created App ID auto-saved to Settings' );

		// Settings AJAX direct apiclay_call_api handler succeeds for admins and rejects array body.
		$_POST  = array(
			'vendor' => 'recipeapi',
			'path'   => 'search',
			'method' => 'POST',
			'body'   => '{"q":"paneer"}',
		);
		$caught = null;
		try {
			$settings->ajax_mcp_call();
		} catch ( ApiClay_Test_Exit_Exception $e ) {
			$caught = $e;
		}
		$_POST = array();
		apiclay_assert( null !== $caught && 200 === $caught->http_status && true === $caught->payload['success'], 'AJAX apiclay_mcp_call succeeded' );

		$_POST  = array(
			'vendor' => 'recipeapi',
			'path'   => 'search',
			'method' => 'POST',
			'body'   => '[1,2,3]',
		);
		$caught = null;
		try {
			$settings->ajax_mcp_call();
		} catch ( ApiClay_Test_Exit_Exception $e ) {
			$caught = $e;
		}
		$_POST = array();
		apiclay_assert( null !== $caught && 400 === $caught->http_status && false === $caught->payload['success'], 'AJAX apiclay_mcp_call rejects JSON array body' );

		// Publisher REST validate_callback checks.
		$pub = new ApiClay_Publisher( $client );
		apiclay_assert_same( true, $pub->validate_post_type_param( 'product' ), 'valid post_type' );
		apiclay_assert_same( false, $pub->validate_post_type_param( '../bad' ), 'invalid post_type' );
		apiclay_assert_same( true, $pub->validate_per_page_param( 50 ), 'valid per_page' );
		apiclay_assert_same( false, $pub->validate_per_page_param( 500 ), 'oversized per_page rejected' );
		apiclay_assert_same( true, $pub->validate_modified_after_param( '2026-01-01T00:00:00Z' ), 'valid ISO date' );
		apiclay_assert_same( false, $pub->validate_modified_after_param( 'not-a-date' ), 'invalid date rejected' );
	}
);

// 11. ApiClay /v1/ REST API (/v1/account/status, /v1/pricing/catalog) & legacy extract_proxy_mode="none" migration.
apiclay_test(
	'ApiClay /v1/ REST API endpoints work cleanly and legacy extract_proxy_mode="none" falls back safely to datacenter',
	function () {
		update_option(
			APICLAY_OPTION_KEY,
			array(
				'api_key'            => 'apiclay_v2_bridge_key',
				'extract_proxy_mode' => 'none', // Legacy broken value must never send empty proxy header.
			)
		);

		$client     = new ApiClay_Client();
		$proxy_json = $client->build_extract_proxy_header();
		apiclay_assert( ! is_wp_error( $proxy_json ), 'legacy none mode falls back cleanly' );
		$proxy_dec = json_decode( $proxy_json, true );
		apiclay_assert_same( 'datacenter', $proxy_dec['apiclay'], 'legacy none coerces to apiclay datacenter pool' );

		$settings = new ApiClay_Settings( $client );
		$clean    = $settings->sanitize_settings( array( 'extract_proxy_mode' => 'none' ) );
		apiclay_assert_same( 'apiclay_datacenter', $clean['extract_proxy_mode'], 'sanitize_settings coerces none to apiclay_datacenter' );

		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) {
			apiclay_assert_same( 'Bearer apiclay_v2_bridge_key', $args['headers']['Authorization'], 'Bearer sent to bridge' );
			apiclay_assert_same( 0, $args['redirection'], 'bridge disables redirects to protect Bearer token' );
			if ( false !== strpos( $url, '/v1/account/status' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'balance' => 42.5, 'currency' => 'credits' ) ),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			if ( false !== strpos( $url, '/v1/pricing/catalog' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'available'          => true,
							'browser_render_fee' => 0.005,
							'captcha_fee'        => 0.002,
							'options'            => array( array( 'type' => 'datacenter', 'country' => 'US', 'price_per_gb' => 0.5 ) ),
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			return array( 'response' => array( 'code' => 404 ), 'body' => '{"error":"Not found"}', 'headers' => array() );
		};

		$bal = $client->get_account_status( array( 'tz' => 'UTC' ) );
		apiclay_assert( ! is_wp_error( $bal ) && 42.5 === $bal['data']['balance'], 'GET /v1/account/status returns live balance' );

		$cat1 = $client->get_pricing_catalog();
		$cat2 = $client->get_pricing_catalog();
		apiclay_assert( ! is_wp_error( $cat1 ) && true === $cat1['data']['available'], 'GET /v1/pricing/catalog returns catalog' );
		apiclay_assert_same( true, $cat2['cached'], 'pricing catalog cached by default' );

		// Server 400 error on POST /v1/import (e.g. live_url) propagates authoritatively from gateway without client-side enum throw.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 400 ),
				'body'     => json_encode( array( 'code' => 'INVALID_REQUEST', 'message' => 'kind must be one of auto, curl, postman, openapi, har, recorder' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$server_err = $client->import_spec( 'https://example.com', 'live_url' );
		apiclay_assert( is_wp_error( $server_err ) && 400 === $server_err->get_error_data()['status'], 'server 400 propagates cleanly for POST /v1/import' );
	}
);

// 12. 1-Click Publisher Bridge (POST /v1/import -> POST /v1/apis) with private Bearer header & rollback on failure.
apiclay_test(
	'Publisher Bridge 1-click publish sends OpenAPI to /v1/import, seals private Bearer header on /v1/apis, and rolls back token on failure',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_pub_bridge_key' ) );
		$client    = new ApiClay_Client();
		$publisher = new ApiClay_Publisher( $client );

		$old_token = $publisher->rotate_token();
		$cfg       = $publisher->get_settings();
		$cfg['enabled']    = true;
		$cfg['post_types'] = array( 'product' );
		update_option( APICLAY_PUBLISHER_OPTION_KEY, $cfg );
		$old_hash = $cfg['token_hash'];

		$seen_create_payload = null;
		$fail_create         = false;

		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$seen_create_payload, &$fail_create ) {
			$body = json_decode( $args['body'], true );
			if ( false !== strpos( $url, '/v1/import' ) ) {
				apiclay_assert_same( 'openapi', $body['kind'], 'POST /v1/import sends kind=openapi' );
				$spec = json_decode( $body['content'], true );
				apiclay_assert_same( '3.0.3', $spec['openapi'], 'OpenAPI 3.0.3 JSON sent to /v1/import' );
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'kind_detected' => 'openapi',
							'drafts'        => array(
								array(
									'name'            => 'List published product items',
									'method'          => 'GET',
									'url'             => 'https://example.test/wp-json/apiclay/v1/export/product',
									'playground_path' => '/export/product',
									'query_params'    => array(
										array( 'key' => 'page', 'type' => 'integer', 'required' => false ),
										array( 'key' => 'search', 'type' => 'string', 'required' => false ),
									),
								),
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			if ( false !== strpos( $url, '/v1/apis' ) ) {
				$seen_create_payload = $body;
				if ( $fail_create ) {
					return array(
						'response' => array( 'code' => 400 ),
						'body'     => json_encode( array( 'error' => 'Invalid category' ) ),
						'headers'  => array( 'content-type' => 'application/json' ),
					);
				}
				return array(
					'response' => array( 'code' => 201 ),
					'body'     => json_encode( array( 'username' => 'store_products_api', 'status' => $body['status'] ) ),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			return array( 'response' => array( 'code' => 404 ), 'body' => '{}', 'headers' => array() );
		};

		$base_input = array(
			'name'                => 'Store Products API',
			'short_title'         => 'Read-only WooCommerce product catalog',
			'version'             => '1.0',
			'about'               => 'Exports published WooCommerce products cleanly.',
			'category'            => 'Ecommerce',
			'tags'                => 'woocommerce, products',
			'pay_as_you_go_price' => '0.02',
			'status'              => 'private',
			'is_active'           => false,
			'proxy_visibility'    => 'public',
			'rotate_token'        => true,
		);

		// 1. Failure on POST /v1/apis rolls back rotated token hash so live Publisher token is not broken.
		$fail_create = true;
		$failed_res  = $publisher->publish_to_apiclay( $base_input );
		apiclay_assert( is_wp_error( $failed_res ), 'failed POST /v1/apis returns WP_Error' );
		apiclay_assert_same( $old_hash, $publisher->get_settings()['token_hash'], 'previous token_hash restored on failed publish' );

		// 2. Successful 1-click publish seals fresh Bearer token privately and passes explicit status & is_active.
		$fail_create = false;
		$ok_res      = $publisher->publish_to_apiclay( $base_input );
		apiclay_assert( ! is_wp_error( $ok_res ) && true === $ok_res['ok'], '1-click publish succeeded' );
		apiclay_assert_same( 'custom_http_api', $seen_create_payload['datasource_type'], 'datasource_type is custom_http_api' );
		apiclay_assert_same( 'private', $seen_create_payload['status'], 'explicit private status sent' );
		apiclay_assert_same( false, $seen_create_payload['is_active'], 'explicit is_active=false sent' );
		apiclay_assert_same( 1, count( $seen_create_payload['custom_http_routes'] ), '1 route imported' );

		$route = $seen_create_payload['custom_http_routes'][0];
		apiclay_assert_same( 'fields', $route['body_mode'], 'route body_mode is Flask-valid "fields"' );
		apiclay_assert_same( 'Authorization', $route['headers'][0]['key'], 'Authorization header sealed' );
		apiclay_assert_same( 'private', $route['headers'][0]['visibility'], 'Authorization header is private' );
		apiclay_assert( 0 === strpos( $route['headers'][0]['value'], 'Bearer acpub_' ), 'real rotated acpub_* Bearer sealed into ApiClay' );
		apiclay_assert_same( 'public', $route['proxy']['visibility'], 'route proxy set to public' );
		apiclay_assert_same( 'number', $route['query_params'][0]['type'], 'integer query param mapped to number' );
		apiclay_assert_same( '', $route['query_params'][0]['value'], 'public query param has empty value' );
		apiclay_assert( $old_hash !== $publisher->get_settings()['token_hash'], 'rotated token SHA-256 hash persisted in WP' );

		// Also verify existing token verification works without rotating.
		$fresh_token = substr( $route['headers'][0]['value'], strlen( 'Bearer ' ) );
		$reuse_input = $base_input;
		$reuse_input['publisher_token'] = $fresh_token;
		$reuse_input['rotate_token']    = false;
		$reuse_res                      = $publisher->publish_to_apiclay( $reuse_input );
		apiclay_assert( ! is_wp_error( $reuse_res ) && false === $reuse_res['token_rotated'], 'reusing matching plaintext token succeeds without rotation' );
	}
);

// 13. Forward-compatibility: future server enums & raised caps pass through to HTTP and server 400/403 propagates cleanly.
apiclay_test(
	'Forward-compatibility passes future proxy pools, datasources, modes, and raised caps to ApiClay without client-side rejection',
	function () {
		update_option(
			APICLAY_OPTION_KEY,
			array(
				'api_key'                 => 'apiclay_fwd_compat_key',
				'extract_proxy_mode'      => 'apiclay_satellite',
				'extract_proxy_country'   => 'EU-WEST',
				'extract_proxy_cap_bytes' => 104857600,
			)
		);

		$captured = array();
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$captured ) {
			$captured[] = array( 'url' => $url, 'args' => $args );
			if ( false !== strpos( $url, '/v1/mcp' ) ) {
				$req = json_decode( $args['body'], true );
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'jsonrpc' => '2.0',
							'id'      => $req['id'],
							'result'  => array(
								'structuredContent' => array( 'forwarded' => $req['params'] ),
								'isError'           => false,
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'ok' => true ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};

		$client = new ApiClay_Client();
		$mcp    = new ApiClay_MCP( $client );

		// Future proxy pool 'satellite' + non-2-char region + >50MB cap pass through in X-Proxy-Config.
		$proxy_cfg = json_decode( $client->build_extract_proxy_header(), true );
		apiclay_assert_same( 'satellite', $proxy_cfg['apiclay'], 'future satellite proxy pool forwarded' );
		apiclay_assert_same( 'EU-WEST', $proxy_cfg['country'], 'future proxy region forwarded' );
		apiclay_assert_same( 104857600, $proxy_cfg['cap_bytes'], 'raised cap_bytes forwarded' );

		// Future datasource 'clickhouse', limit=100, long path (>512), long selector (>256), future format/render pass through.
		$search_res = $mcp->search_apis( array( 'datasource_type' => 'clickhouse', 'limit' => 100 ) );
		apiclay_assert( ! is_wp_error( $search_res ), 'future datasource and limit=100 pass through' );
		apiclay_assert_same( 'clickhouse', $search_res['forwarded']['arguments']['datasource_type'], 'clickhouse forwarded' );
		apiclay_assert_same( 100, $search_res['forwarded']['arguments']['limit'], 'limit=100 not clamped to 50' );

		$long_path = 'v1/' . str_repeat( 'segment/', 80 ) . 'tail';
		apiclay_assert( ! is_wp_error( $client->request( 'vendor.v2', $long_path, array( 'cache_ttl' => 0 ) ) ), 'path >512 chars and dotted vendor pass through' );

		$long_selector = str_repeat( 'div.item > ', 30 ) . 'span';
		$ext_res       = $client->extract(
			'https://example.com/future',
			array(
				'format'    => 'ndjson_v2',
				'render'    => 'hybrid',
				'selector'  => $long_selector,
				'cache_ttl' => 0,
			)
		);
		apiclay_assert( ! is_wp_error( $ext_res ), 'future extract format, render, and >256 selector pass through' );

		// >20 batch URLs (25 URLs), proxy_type='satellite', raised local_calls_per_hour=25000, future platform='visionos', >200 routes, >50 origins, webset kind/export/concurrency.
		$batch_urls = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$batch_urls[] = 'https://example.com/p/' . $i;
		}
		$batch_res = $mcp->extract_url( array( 'urls' => $batch_urls, 'proxy_type' => 'satellite' ) );
		apiclay_assert( ! is_wp_error( $batch_res ) && 25 === count( $batch_res['forwarded']['arguments']['urls'] ), '25 batch URLs + satellite proxy pass through' );

		$many_routes = array();
		for ( $i = 1; $i <= 205; $i++ ) {
			$many_routes[] = array( 'vendor' => 'vendor.v2', 'method' => 'GET', 'path' => '/r/' . $i );
		}
		$many_origins = array();
		for ( $i = 1; $i <= 55; $i++ ) {
			$many_origins[] = 'https://sub' . $i . '.example.com';
		}
		$app_res = $mcp->create_client_app(
			array(
				'name'        => str_repeat( 'A', 100 ),
				'platform'    => 'visionos',
				'request_id'  => 'req_short',
				'routes'      => $many_routes,
				'web_origins' => $many_origins,
			)
		);
		apiclay_assert( ! is_wp_error( $app_res ) && 205 === count( $app_res['forwarded']['arguments']['routes'] ), 'future platform, >200 routes, >50 origins pass through' );

		$upd_res = $mcp->update_client_app( 'app_future_01', array( 'local_calls_per_hour' => 25000 ) );
		apiclay_assert( ! is_wp_error( $upd_res ) && 25000 === $upd_res['forwarded']['arguments']['local_calls_per_hour'], 'local_calls_per_hour > 10000 passes through' );

		$ws_res = $mcp->webset_create(
			array(
				'name'        => 'Future Webset',
				'kind'        => 'pipeline',
				'rows'        => array( array( 'url' => 'https://example.com' ) ),
				'concurrency' => 100,
			)
		);
		apiclay_assert( ! is_wp_error( $ws_res ) && 'pipeline' === $ws_res['forwarded']['arguments']['kind'], 'future webset kind & concurrency=100 pass through' );

		$ws_exp = $mcp->webset_results( 'ws-custom_id-123', array( 'export' => 'parquet' ) );
		apiclay_assert( ! is_wp_error( $ws_exp ) && 'parquet' === $ws_exp['forwarded']['arguments']['export'], 'future webset export & hyphenated ID pass through' );

		$imp_res = $mcp->import_spec( 'type Query { hello: String }', 'graphql' );
		apiclay_assert( ! is_wp_error( $imp_res ) && 'graphql' === $imp_res['forwarded']['arguments']['kind'], 'future import kind passes through' );

		$create_res = $mcp->api_create(
			array(
				'name'                => 'Future API',
				'short_title'         => 'Future API listing',
				'version'             => '2.0',
				'about'               => 'Testing forward-compatible status and fields.',
				'category'            => 'Data',
				'tags'                => array( 'future' ),
				'pay_as_you_go_price' => 0.01,
				'status'              => 'unlisted',
				'is_active'           => false,
			)
		);
		apiclay_assert( ! is_wp_error( $create_res ) && 'unlisted' === $create_res['forwarded']['arguments']['status'], 'future listing status passes through' );

		// Server 403 error propagates cleanly through ApiClay_Client.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 403 ),
				'body'     => json_encode( array( 'code' => 'ROUTE_NOT_ALLOWED_IN_APPS', 'message' => 'Route not allowed' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$err_403 = $client->request( 'apiclay', 'extract', array( 'cache_ttl' => 0 ) );
		apiclay_assert( is_wp_error( $err_403 ) && 403 === $err_403->get_error_data()['status'], 'server 403 propagates cleanly' );
	}
);

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
