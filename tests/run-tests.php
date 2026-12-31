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

		// POST requests of PHP code are never cached.
		$client->request( 'finance', 'quote', array( 'method' => 'POST', 'body' => array( 'symbol' => 'AAPL' ) ) );
		$client->request( 'finance', 'quote', array( 'method' => 'POST', 'body' => array( 'symbol' => 'AAPL' ) ) );
		apiclay_assert_same( 4, $calls, 'POST requests bypass GET cache' );
	}
);

// 2b. Page views: POST answers are cached per body, and a failure is remembered.
apiclay_test(
	'Page views cache POST answers per body and do not repeat a failed call',
	function () {
		update_option(
			APICLAY_OPTION_KEY,
			array(
				'api_key'           => 'apiclay_test_secret_123',
				'default_cache_ttl' => 300,
			)
		);
		$calls = 0;
		$code  = 200;
		ApiClay_WP_Test_State::$http_handler = function () use ( &$calls, &$code ) {
			$calls++;
			return array(
				'response' => array( 'code' => $code ),
				'body'     => json_encode( array( 'n' => $calls ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$client = new ApiClay_Client();
		$page   = function ( $symbol ) use ( $client ) {
			return $client->request( 'finance', 'quote', array( 'method' => 'POST', 'body' => array( 'symbol' => $symbol ), 'page_view' => true ) );
		};
		$page( 'AAPL' );
		$again = $page( 'AAPL' );
		apiclay_assert_same( 1, $calls, 'same POST body served from cache' );
		apiclay_assert_same( true, $again['cached'], 'POST answer marked as cached' );
		$page( 'MSFT' );
		apiclay_assert_same( 2, $calls, 'another POST body is another call' );

		$code   = 500;
		$first  = $page( 'FAIL' );
		$second = $page( 'FAIL' );
		apiclay_assert( is_wp_error( $first ) && is_wp_error( $second ), 'failure returned both times' );
		apiclay_assert_same( $first->get_error_code(), $second->get_error_code(), 'same error code' );
		apiclay_assert_same( 3, $calls, 'failed call not repeated' );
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
	'Importer enforces edit_others_posts and creates sanitized Gutenberg draft post',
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

		ApiClay_WP_Test_State::$caps['edit_others_posts'] = false;
		$denied = $importer->import_url_to_draft( array( 'url' => 'https://example.com/a' ) );
		apiclay_assert( is_wp_error( $denied ) && 'apiclay_forbidden' === $denied->get_error_code(), 'edit_others_posts required' );

		ApiClay_WP_Test_State::$caps['edit_others_posts'] = true;
		$created = $importer->import_url_to_draft(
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

apiclay_test(
	'Importer turns Markdown into blocks and keeps outside content harmless',
	function () {
		$title  = '';
		$blocks = ApiClay_Importer::markdown_to_blocks(
			implode(
				"\n",
				array(
					'# **Big** [Title](https://example.com/)',
					'',
					'One **bold** and *italic* [link](https://example.com/a_(b)?x=1)',
					'second line',
					'',
					'[![Logo](https://example.com/l.png)](https://example.com/)',
					'',
					'3. three',
					'4. four',
					'   - nested `a < b`',
					'',
					'> quoted',
					'> > deeper',
					'',
					'  ```php',
					'  if ( $a ) {',
					'    [gallery]',
					'  }',
					'  ```',
					'',
					'[apiclay vendor="x"] <script>alert(1)</script> [bad](javascript:alert(1)) <!-- wp:html -->',
				)
			),
			$title
		);

		apiclay_assert_same( 'Big Title', $title, 'title has no Markdown signs' );
		apiclay_assert_same( 6, count( $blocks ), 'one block per part' );
		apiclay_assert_same( "<!-- wp:paragraph -->\n<p>One <strong>bold</strong> and <em>italic</em> <a href=\"https://example.com/a_(b)?x=1\">link</a><br>second line</p>\n<!-- /wp:paragraph -->", $blocks[0], 'paragraph' );
		apiclay_assert_same( "<!-- wp:image {\"linkDestination\":\"custom\"} -->\n<figure class=\"wp-block-image\"><a href=\"https://example.com/\"><img src=\"https://example.com/l.png\" alt=\"Logo\"/></a></figure>\n<!-- /wp:image -->", $blocks[1], 'linked image' );
		apiclay_assert( 0 === strpos( $blocks[2], '<!-- wp:list {"ordered":true,"start":3} -->' ) && 3 === substr_count( $blocks[2], '<li>' ), 'numbered list keeps its first number' );
		apiclay_assert( false !== strpos( $blocks[2], '<code>a &lt; b</code>' ), 'inline code' );
		apiclay_assert( 0 === strpos( $blocks[3], '<!-- wp:quote -->' ) && false !== strpos( $blocks[3], '<p>quoted<br>deeper</p>' ), 'quote' );
		apiclay_assert( false !== strpos( $blocks[4], "<code>if ( \$a ) {\n  &#91;gallery]\n}</code>" ), 'code block without the list indentation' );
		apiclay_assert( false === strpos( $blocks[5], '[' ), 'shortcodes cannot run' );
		apiclay_assert( false === strpos( $blocks[5], '<script' ) && false === strpos( $blocks[5], 'javascript:alert(1)"' ), 'no script' );
		apiclay_assert_same( 2, substr_count( $blocks[5], '<!-- ' ), 'no block comment from the page' );
	}
);

apiclay_test(
	'Import and Publisher forms redirect after success and show the notice once',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_key_123' ) );
		ApiClay_WP_Test_State::$caps['edit_others_posts'] = true;
		ApiClay_WP_Test_State::$caps['manage_options']    = true;
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => 'Hello',
				'headers'  => array( 'content-type' => 'text/markdown' ),
			);
		};

		$_POST    = array(
			'apiclay_import_submit' => '1',
			'apiclay_url'           => 'https://example.com/a',
		);
		$location = '';
		try {
			( new ApiClay_Importer( new ApiClay_Client() ) )->maybe_handle_post_request();
		} catch ( ApiClay_Test_Exit_Exception $e ) {
			$location = $e->getMessage();
		}
		apiclay_assert( false !== strpos( $location, 'page=apiclay-importer' ), 'import redirects' );
		apiclay_assert( is_array( get_transient( 'apiclay_import_notice_1' ) ), 'import notice kept for the next page' );

		// A new token is shown on the page itself: no redirect, and it is never saved.
		$publisher = new ApiClay_Publisher();
		delete_option( APICLAY_PUBLISHER_OPTION_KEY );
		$_POST = array(
			'apiclay_publisher_save'    => '1',
			'apiclay_publisher_enabled' => '1',
		);
		$publisher->handle_admin_actions();
		apiclay_assert_same( false, get_transient( 'apiclay_publisher_notice_1' ), 'new token page does not redirect' );

		$location = '';
		try {
			( new ApiClay_Publisher() )->handle_admin_actions();
		} catch ( ApiClay_Test_Exit_Exception $e ) {
			$location = $e->getMessage();
		}
		apiclay_assert( false !== strpos( $location, 'page=apiclay-publisher' ), 'second save redirects' );
		$_POST = array();
		delete_option( APICLAY_PUBLISHER_OPTION_KEY );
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
		apiclay_assert_same( 'residential', $seen_tools['apiclay_extract_url']['proxy_type'], 'apiclay_extract_url fills default residential proxy_type' );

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
	'ApiClay /v1/ REST API endpoints work cleanly and legacy extract_proxy_mode="none" falls back safely to residential',
	function () {
		update_option(
			APICLAY_OPTION_KEY,
			array(
				'api_key'            => 'apiclay_rest_bridge_key',
				'extract_proxy_mode' => 'none', // Legacy broken value must never send empty proxy header.
			)
		);

		$client     = new ApiClay_Client();
		$proxy_json = $client->build_extract_proxy_header();
		apiclay_assert( ! is_wp_error( $proxy_json ), 'legacy none mode falls back cleanly' );
		$proxy_dec = json_decode( $proxy_json, true );
		apiclay_assert_same( 'residential', $proxy_dec['apiclay'], 'legacy none coerces to apiclay residential pool' );

		$settings = new ApiClay_Settings( $client );
		$clean    = $settings->sanitize_settings( array( 'extract_proxy_mode' => 'none' ) );
		apiclay_assert_same( 'apiclay_residential', $clean['extract_proxy_mode'], 'sanitize_settings coerces none to apiclay_residential' );

		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) {
			apiclay_assert_same( 'Bearer apiclay_rest_bridge_key', $args['headers']['Authorization'], 'Bearer sent to bridge' );
			apiclay_assert_same( 0, $args['redirection'], 'bridge disables redirects to protect Bearer token' );
			if ( false !== strpos( $url, '/v1/account/status' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'balance' => 42.5, 'timezone' => 'UTC', 'currency' => 'credits' ) ),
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
							'options'            => array(
								array( 'type' => 'residential', 'country' => 'US', 'price_per_gb' => 2.0 ),
								array( 'type' => 'datacenter', 'country' => 'GB', 'price_per_gb' => 0.5 ),
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			return array( 'response' => array( 'code' => 404 ), 'body' => '{"error":"Not found"}', 'headers' => array() );
		};

		$bal = $client->get_account_status( array( 'tz' => 'UTC', 'days' => 5, 'start_date' => '2026-12-01T14:30:00Z' ) );
		apiclay_assert( ! is_wp_error( $bal ) && 42.5 === $bal['data']['balance'], 'GET /v1/account/status returns live balance' );
		$status_url = ApiClay_WP_Test_State::$http_log[ count( ApiClay_WP_Test_State::$http_log ) - 1 ]['url'];
		apiclay_assert( false !== strpos( $status_url, 'days=5' ), 'days query param forwarded to /v1/account/status' );
		apiclay_assert( false !== strpos( $status_url, 'start_date=2026-12-01' ), 'ISO timestamp stripped to YYYY-MM-DD for start_date' );

		$cat1 = $client->get_pricing_catalog();
		$cat2 = $client->get_pricing_catalog();
		apiclay_assert( ! is_wp_error( $cat1 ) && true === $cat1['data']['available'], 'GET /v1/pricing/catalog returns catalog' );
		apiclay_assert_same( true, $cat2['cached'], 'pricing catalog cached by default' );
		apiclay_assert_same( 2, count( $cat1['data']['options'] ), 'unfiltered catalog returns all options' );

		$cat_us = $client->get_pricing_catalog( array( 'country' => 'us' ) );
		apiclay_assert( ! is_wp_error( $cat_us ) && 1 === count( $cat_us['data']['options'] ) && 'US' === $cat_us['data']['options'][0]['country'], 'country filter narrows catalog options cleanly' );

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

// 14. Upstream vs ApiClay 401/402/403/429 disambiguation, binary responses, GET body rejection, and structured own-proxy settings.
apiclay_test(
	'Disambiguates ApiClay vs upstream errors, handles binary responses, rejects GET bodies, and validates 3-field own proxies',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_err_test_key' ) );
		$client     = new ApiClay_Client();
		$mcp        = new ApiClay_MCP( $client );
		$shortcodes = new ApiClay_Shortcodes( $client );
		$settings   = new ApiClay_Settings( $client );

		// Upstream 401 (no matching ApiClay code === error) is labeled apiclay_called_api_error, NOT apiclay_auth_failed.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 401 ),
				'body'     => json_encode( array( 'error' => 'Invalid upstream token' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$up_401 = $client->request( 'vendor', 'items', array( 'cache_ttl' => 0 ) );
		apiclay_assert( is_wp_error( $up_401 ), 'upstream 401 is WP_Error' );
		apiclay_assert_same( 'apiclay_called_api_error', $up_401->get_error_code(), 'upstream 401 not misattributed to ApiClay auth' );
		apiclay_assert_same( 'upstream', $up_401->get_error_data()['source'], 'upstream 401 source is upstream' );

		// Upstream 402 is labeled apiclay_called_api_error, NOT apiclay_insufficient_balance.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 402 ),
				'body'     => json_encode( array( 'message' => 'Vendor plan limit exceeded' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$up_402 = $client->request( 'vendor', 'items', array( 'cache_ttl' => 0 ) );
		apiclay_assert_same( 'apiclay_called_api_error', $up_402->get_error_code(), 'upstream 402 not misattributed to ApiClay credits' );

		// Real ApiClay refusal has code === error (AUTH_FAILED / INSUFFICIENT_BALANCE / RATE_LIMIT_REACHED).
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 403 ),
				'body'     => json_encode( array( 'error' => 'AUTH_FAILED', 'code' => 'AUTH_FAILED', 'message' => 'Invalid API key' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$own_auth = $client->request( 'vendor', 'items', array( 'cache_ttl' => 0 ) );
		apiclay_assert_same( 'apiclay_auth_failed', $own_auth->get_error_code(), 'ApiClay AUTH_FAILED identified cleanly' );
		apiclay_assert_same( 'apiclay', $own_auth->get_error_data()['source'], 'ApiClay AUTH_FAILED source is apiclay' );

		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 402 ),
				'body'     => json_encode( array( 'error' => 'INSUFFICIENT_BALANCE', 'code' => 'INSUFFICIENT_BALANCE', 'message' => 'Low credits' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$own_bal = $client->request( 'vendor', 'items', array( 'cache_ttl' => 0 ) );
		apiclay_assert_same( 'apiclay_insufficient_balance', $own_bal->get_error_code(), 'ApiClay INSUFFICIENT_BALANCE identified cleanly' );

		// Non-empty body on GET/HEAD rejected in Client and MCP.
		$get_body_err = $client->request( 'vendor', 'items', array( 'method' => 'GET', 'body' => array( 'a' => 1 ) ) );
		apiclay_assert( is_wp_error( $get_body_err ) && 'apiclay_body_not_allowed' === $get_body_err->get_error_code(), 'Client rejects non-empty GET body' );
		$mcp_body_err = $mcp->call_api( 'vendor', 'items', array( 'method' => 'GET', 'body' => array( 'a' => 1 ) ) );
		apiclay_assert( is_wp_error( $mcp_body_err ) && 'apiclay_body_not_allowed' === $mcp_body_err->get_error_code(), 'MCP call_api rejects non-empty GET body' );
		$ca_body_err = $mcp->call_as_client_app( 'app_test123', 'vendor', 'items', array( 'method' => 'GET', 'body' => array( 'a' => 1 ) ) );
		apiclay_assert( is_wp_error( $ca_body_err ) && 'apiclay_body_not_allowed' === $ca_body_err->get_error_code(), 'MCP call_as_client_app rejects non-empty GET body' );

		// Binary responses (image/png) are flagged binary=true, never cached in transients, and never garbled in shortcodes.
		$png_calls = 0;
		ApiClay_WP_Test_State::$http_handler = function () use ( &$png_calls ) {
			$png_calls++;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => "\x89PNG\r\n\x1a\nRAWBYTES",
				'headers'  => array( 'content-type' => 'image/png' ),
			);
		};
		$bin1 = $client->request( 'apiclay', 'extract', array( 'cache_ttl' => 300 ) );
		$bin2 = $client->request( 'apiclay', 'extract', array( 'cache_ttl' => 300 ) );
		apiclay_assert( ! is_wp_error( $bin1 ) && true === $bin1['binary'] && null === $bin1['data'], 'image/png flagged binary=true' );
		apiclay_assert_same( 2, $png_calls, 'binary responses are not cached in WP transients' );

		$bin_html = $shortcodes->render_gateway_shortcode( array( 'vendor' => 'apiclay', 'path' => 'extract', 'fallback' => 'Binary fallback' ) );
		apiclay_assert( false === strpos( $bin_html, 'RAWBYTES' ), 'binary bytes never dumped into shortcode HTML' );

		// 3-field own-proxy validation & host-match password clear guard.
		$saved_own = $settings->sanitize_settings(
			array(
				'extract_proxy_mode'     => 'custom',
				'extract_proxy_hostname' => 'proxy1.example.com:8080',
				'extract_proxy_username' => 'alice',
				'extract_proxy_password' => 'secret1',
			)
		);
		update_option( APICLAY_OPTION_KEY, $saved_own );
		$hdr_dec = json_decode( $client->build_extract_proxy_header(), true );
		apiclay_assert_same( 'proxy1.example.com:8080', $hdr_dec['hostname'], 'structured own proxy hostname serialized' );
		apiclay_assert_same( 'secret1', $hdr_dec['password'], 'structured own proxy password serialized' );

		// Switching host without entering a new password clears the previous password so it cannot leak.
		$switched = $settings->sanitize_settings(
			array(
				'extract_proxy_hostname' => 'proxy2.example.com:9090',
				'extract_proxy_username' => 'bob',
				'extract_proxy_password' => '',
			)
		);
		apiclay_assert_same( 'proxy2.example.com:9090', $switched['extract_proxy_hostname'], 'new proxy host accepted' );
		apiclay_assert_same( '', $switched['extract_proxy_password'], 'old proxy password cleared on host change' );

		// Scheme in proxy host is rejected.
		apiclay_assert( is_wp_error( ApiClay_Client::validate_proxy_host_port( 'http://proxy.example.com:8080' ) ), 'http:// scheme rejected in proxy host:port' );

		// Publisher private proxy requires hostname, username, and password.
		$publisher = new ApiClay_Publisher( $client );
		$token     = $publisher->rotate_token();
		$pcfg      = $publisher->get_settings();
		$pcfg['enabled']    = true;
		$pcfg['post_types'] = array( 'post' );
		update_option( APICLAY_PUBLISHER_OPTION_KEY, $pcfg );
		$missing_pass = $publisher->publish_to_apiclay(
			array(
				'name'                  => 'Test API',
				'short_title'           => 'Test',
				'version'               => '1.0',
				'about'                 => 'Test about',
				'category'              => 'Data',
				'tags'                  => 'wp',
				'pay_as_you_go_price'   => '0.01',
				'status'                => 'private',
				'is_active'             => false,
				'proxy_visibility'      => 'private',
				'custom_proxy_hostname' => 'proxy.example.com:8080',
				'custom_proxy_username' => 'user1',
				'custom_proxy_password' => '',
				'publisher_token'       => $token,
			)
		);
		apiclay_assert( is_wp_error( $missing_pass ) && 'apiclay_invalid_proxy' === $missing_pass->get_error_code(), 'Publisher private proxy requires password' );
	}
);

// 15. Red-team security hardening, redirect/size/cache isolation, MCP error shapes, and live /v1/ REST companion coverage.
apiclay_test(
	'Enforces proxy password isolation, redirect=0, response cap, API-key cache isolation, MCP error safety, and live REST companions',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_key_alpha' ) );
		$client     = new ApiClay_Client();
		$mcp        = new ApiClay_MCP( $client );
		$settings   = new ApiClay_Settings( $client );
		$shortcodes = new ApiClay_Shortcodes( $client );
		$blocks     = new ApiClay_Blocks( $client, $shortcodes );

		// 1. Proxy host validation failure must NOT overwrite previous host password or leave orphaned password.
		$saved_a = $settings->sanitize_settings(
			array(
				'extract_proxy_mode'     => 'custom',
				'extract_proxy_hostname' => 'ProxyA.Example.com:8080',
				'extract_proxy_username' => 'alice',
				'extract_proxy_password' => 'secretA',
			)
		);
		apiclay_assert_same( 'proxya.example.com:8080', $saved_a['extract_proxy_hostname'], 'proxy hostname normalized to lowercase' );
		update_option( APICLAY_OPTION_KEY, $saved_a );

		$invalid_submit = $settings->sanitize_settings(
			array(
				'extract_proxy_hostname' => 'not-a-valid-host-no-port',
				'extract_proxy_username' => 'mallory',
				'extract_proxy_password' => 'secretB',
			)
		);
		apiclay_assert_same( 'proxya.example.com:8080', $invalid_submit['extract_proxy_hostname'], 'invalid host keeps previous host' );
		apiclay_assert_same( 'alice', $invalid_submit['extract_proxy_username'], 'invalid host keeps previous username' );
		apiclay_assert_same( 'secretA', $invalid_submit['extract_proxy_password'], 'invalid host does not overwrite previous password' );

		// Clearing hostname while submitting autofilled password must clear ALL fields (zero orphaned password).
		$cleared_with_pw = $settings->sanitize_settings(
			array(
				'extract_proxy_hostname' => '',
				'extract_proxy_username' => 'autofill-user',
				'extract_proxy_password' => 'autofill-secret',
			)
		);
		apiclay_assert_same( '', $cleared_with_pw['extract_proxy_hostname'], 'cleared hostname is empty' );
		apiclay_assert_same( '', $cleared_with_pw['extract_proxy_username'], 'cleared username is empty' );
		apiclay_assert_same( '', $cleared_with_pw['extract_proxy_password'], 'cleared password is empty (no orphan)' );

		// 2. Gateway request enforces redirection=0, limit_response_size, and API-key cache isolation.
		$last_req_args = null;
		$call_count    = 0;
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$last_req_args, &$call_count ) {
			$last_req_args = $args;
			$call_count++;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'call' => $call_count, 'auth' => $args['headers']['Authorization'] ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_key_alpha' ) );
		$r1 = $client->request( 'weather', 'forecast', array( 'cache_ttl' => 300 ) );
		apiclay_assert_same( 0, $last_req_args['redirection'], 'gateway request sets redirection=0' );
		apiclay_assert_same( ApiClay_Client::MAX_RESPONSE_BYTES, $last_req_args['limit_response_size'], 'gateway request sets limit_response_size' );
		apiclay_assert_same( 1, $r1['data']['call'], 'first call hits network' );

		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_key_beta' ) );
		$r2 = $client->request( 'weather', 'forecast', array( 'cache_ttl' => 300 ) );
		apiclay_assert_same( 2, $r2['data']['call'], 'different API key does not reuse cached transient from old key' );

		// 3. HTTP 403 without AUTH_FAILED code is not misattributed as apiclay_auth_failed.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 403 ),
				'body'     => json_encode( array( 'error' => 'WAF blocked request' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$waf_403 = $client->get_account_status();
		apiclay_assert( is_wp_error( $waf_403 ) && 'apiclay_auth_failed' !== $waf_403->get_error_code(), 'non-AUTH_FAILED 403 is not mislabeled apiclay_auth_failed' );

		// 4. Pricing catalog never caches available=false and preserves global options when filtering by country.
		$pricing_hits = 0;
		ApiClay_WP_Test_State::$http_handler = function () use ( &$pricing_hits ) {
			$pricing_hits++;
			if ( 1 === $pricing_hits ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'available' => false, 'message' => 'Maintenance' ) ),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'available' => true,
						'options'   => array(
							array( 'type' => 'residential', 'country' => 'US', 'price_per_gb' => 2.0 ),
							array( 'type' => 'datacenter', 'country' => '', 'price_per_gb' => 0.4 ),
							array( 'type' => 'isp', 'country' => 'DE', 'price_per_gb' => 1.5 ),
						),
					)
				),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$p1 = $client->get_pricing_catalog();
		$p2 = $client->get_pricing_catalog( array( 'country' => 'US' ) );
		apiclay_assert_same( false, $p1['data']['available'], 'first pricing call returns available=false' );
		apiclay_assert_same( 2, $pricing_hits, 'available=false response was not cached' );
		apiclay_assert_same( 2, count( $p2['data']['options'] ), 'country filter keeps matching US option plus global option' );

		// 5. Malformed percent-encoding rejected across vendor, path, and bridge_id.
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_vendor( 'bad%ZZvendor' ) ), 'malformed %ZZ rejected in vendor' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_path( 'items/%2' ) ), 'incomplete %2 rejected in path' );
		apiclay_assert( is_wp_error( ApiClay_Client::sanitize_bridge_id( 'mon_%ZZ' ) ), 'malformed %ZZ rejected in bridge_id' );

		// 6. Gutenberg block ignores stale body when method is GET.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode( array( 'temp' => '21C' ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$blk_html = $blocks->render_data_block(
			array(
				'mode'     => 'gateway',
				'vendor'   => 'weather',
				'path'     => 'now',
				'method'   => 'GET',
				'body'     => '{"stale":"payload"}',
				'field'    => 'temp',
				'cacheTtl' => 0,
			)
		);
		apiclay_assert( false !== strpos( $blk_html, '21C' ), 'Gutenberg gateway block ignores stale body on GET' );

		// 7. MCP flat-string error handling, api_create status merge, set_monitor_active, and strict web_origins.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'result'  => array(
							'isError'           => true,
							'structuredContent' => array( 'error' => 'Flat error string from bridge' ),
						),
					)
				),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$flat_err = $mcp->search_apis( array( 'query' => 'test' ) );
		apiclay_assert( is_wp_error( $flat_err ) && false !== strpos( $flat_err->get_error_message(), 'Flat error string' ), 'MCP isError handles flat string error without offset hazard' );

		$bad_origin = ApiClay_MCP::sanitize_web_origins( array( 'https://example.com/with-path' ) );
		apiclay_assert( is_wp_error( $bad_origin ), 'web_origins rejects URLs containing paths' );
		$ok_origin = ApiClay_MCP::sanitize_web_origins( array( 'https://Example.COM:8443' ) );
		apiclay_assert_same( array( 'https://example.com:8443' ), $ok_origin, 'web_origins normalizes valid origin host' );

		// 8. Live /v1/ REST companion endpoints (Async runs, Monitors, Websets, Automations, Batch extract).
		$seen_rest = array();
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$seen_rest ) {
			$seen_rest[] = array( 'method' => $args['method'], 'url' => $url, 'headers' => $args['headers'], 'body' => isset( $args['body'] ) ? $args['body'] : null, 'limit_response_size' => isset( $args['limit_response_size'] ) ? $args['limit_response_size'] : null );
			if ( 'POST' === $args['method'] && false !== strpos( $url, '/v1/api/apiclay/extract' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'url' => 'https://example.com/a', 'status' => 200, 'result' => array( 'price' => 10 ) ) ) . "\n"
						. json_encode( array( 'url' => 'https://example.com/b', 'status' => 200, 'result' => array( 'price' => 20 ) ) ) . "\n",
					'headers'  => array( 'content-type' => 'application/x-ndjson' ),
				);
			}
			if ( 'GET' === $args['method'] && false !== strpos( $url, '/v1/monitors/mon_1/deliveries' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'deliveries' => array(
								array( 'id' => 'd1' ),
								array( 'id' => 'd2' ),
								array( 'id' => 'd3' ),
							),
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			if ( 'GET' === $args['method'] && false !== strpos( $url, '/v1/monitors/mon_1' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'monitor_id' => 'mon_1',
							'name'       => 'Price Watch',
							'active'     => true,
							'state'      => array( 'runs' => 5 ),
							'webhook'    => array( 'url' => '', 'secret_set' => true ),
							'target'     => array( 'vendor' => 'shop', 'path' => '/p' ),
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

		$batch_res = $client->extract_urls_batch(
			array( 'https://example.com/a', 'https://example.com/b' ),
			array( 'extract' => array( 'fields' => array( 'price' => '.price' ) ) )
		);
		apiclay_assert( ! is_wp_error( $batch_res ), 'extract_urls_batch succeeds' );
		apiclay_assert( is_array( $batch_res['data'] ) && 2 === count( $batch_res['data'] ), 'NDJSON multi-URL batch parsed into 2 decoded records' );
		apiclay_assert_same( 20, $batch_res['data'][1]['result']['price'], 'NDJSON second record decoded accurately' );

		apiclay_assert( ! is_wp_error( $client->get_async_run( 'run_123' ) ), 'get_async_run succeeds' );
		apiclay_assert( ! is_wp_error( $client->cancel_async_run( 'run_123', true ) ), 'cancel_async_run succeeds' );
		apiclay_assert( ! is_wp_error( $client->approve_async_run( 'run_123' ) ), 'approve_async_run with default empty body succeeds' );
		apiclay_assert( ! is_wp_error( $client->approve_async_run( 'run_123', array( 'confirm' => true ) ) ), 'approve_async_run with object body succeeds' );
		apiclay_assert( ! is_wp_error( $client->set_monitor_active( 'mon_1', false ) ), 'set_monitor_active read-modify-write succeeds' );
		apiclay_assert( ! is_wp_error( $client->run_monitor( 'mon_1' ) ), 'run_monitor succeeds' );
		$deliveries_res = $client->list_monitor_deliveries( 'mon_1', array( 'limit' => 2 ) );
		apiclay_assert( ! is_wp_error( $deliveries_res ), 'list_monitor_deliveries succeeds' );
		apiclay_assert_same( 2, count( $deliveries_res['data']['deliveries'] ), 'list_monitor_deliveries slices deliveries client-side to limit=2' );
		apiclay_assert( ! is_wp_error( $client->resume_webset( 'ws_1', array( 'max_cost_credits' => 2.5 ) ) ), 'resume_webset with max_cost_credits succeeds' );
		apiclay_assert( ! is_wp_error( $client->list_automations() ), 'list_automations succeeds' );

		$batch_call = $seen_rest[0];
		$batch_body = json_decode( (string) $batch_call['body'], true );
		apiclay_assert( isset( $batch_body['extract']['fields']['price'] ), 'extract_urls_batch sends extract spec inside JSON body' );
		apiclay_assert( ! isset( $batch_call['headers']['X-ApiClay-Extract'] ), 'extract_urls_batch does not send ignored X-ApiClay-Extract header' );
		apiclay_assert( false !== strpos( $seen_rest[2]['url'], 'only_approving=true' ), 'cancel_async_run forwards only_approving=true query param' );
		apiclay_assert_same( null, $seen_rest[3]['body'], 'approve_async_run default omits body instead of sending []' );
		apiclay_assert_same( '{"confirm":true}', $seen_rest[4]['body'], 'approve_async_run forwards non-empty JSON object body' );

		$deliv_call = null;
		foreach ( $seen_rest as $entry ) {
			if ( false !== strpos( $entry['url'], '/deliveries' ) ) {
				$deliv_call = $entry;
			}
		}
		apiclay_assert( null !== $deliv_call && false === strpos( $deliv_call['url'], 'limit=' ), 'list_monitor_deliveries does not send ignored ?limit= query param' );

		$put_mon = null;
		foreach ( $seen_rest as $entry ) {
			if ( 'PUT' === $entry['method'] && false !== strpos( $entry['url'], '/v1/monitors/mon_1' ) ) {
				$put_mon = json_decode( (string) $entry['body'], true );
			}
		}
		apiclay_assert( is_array( $put_mon ) && false === $put_mon['active'], 'set_monitor_active PUTs active=false' );
		apiclay_assert( ! isset( $put_mon['state'] ) && ! isset( $put_mon['monitor_id'] ) && ! isset( $put_mon['webhook'] ), 'set_monitor_active strips read-only fields and empty webhook' );
	}
);

// 16. Second-pass red-team regressions: /extract async rejection, limit_response_size on MCP/test_connection, CI header dedupe, HEAD binary, proxy guards.
apiclay_test(
	'Enforces /extract async rejection, MCP/ping response cap, case-insensitive header dedupe, HEAD caching, and proxy validation',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_r2_key' ) );
		$client   = new ApiClay_Client();
		$mcp      = new ApiClay_MCP( $client );
		$settings = new ApiClay_Settings( $client );

		// 1. Unsupported async on /extract (GET & POST) rejected with clear error; non-object extract spec rejected.
		$ext_async = $client->extract( 'https://example.com', array( 'async' => true ) );
		apiclay_assert( is_wp_error( $ext_async ) && 'apiclay_async_not_supported' === $ext_async->get_error_code(), 'extract() rejects unsupported async=true' );
		$batch_async = $client->extract_urls_batch( array( 'https://example.com' ), array( 'async' => true ) );
		apiclay_assert( is_wp_error( $batch_async ) && 'apiclay_async_not_supported' === $batch_async->get_error_code(), 'extract_urls_batch() rejects unsupported async=true' );
		$bad_extract_spec = $client->extract_urls_batch( array( 'https://example.com' ), array( 'extract' => 'plain string' ) );
		apiclay_assert( is_wp_error( $bad_extract_spec ) && 'apiclay_invalid_extract_spec' === $bad_extract_spec->get_error_code(), 'extract_urls_batch() rejects non-object extract spec' );

		// 2. test_connection() and ApiClay_MCP::call_tool() both enforce limit_response_size.
		$captured = array();
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$captured ) {
			$captured[] = $args;
			if ( false !== strpos( $url, '/v1/mcp' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode( array( 'jsonrpc' => '2.0', 'id' => 1, 'result' => array( 'structuredContent' => array( 'results' => array() ), 'isError' => false ) ) ),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			}
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
				'headers'  => array( 'content-type' => 'image/png' ),
			);
		};
		$ping_res = $client->test_connection();
		apiclay_assert( ! is_wp_error( $ping_res ), 'test_connection succeeds' );
		apiclay_assert_same( ApiClay_Client::MAX_RESPONSE_BYTES, $captured[0]['limit_response_size'], 'test_connection sets limit_response_size' );
		$mcp->search_apis( array( 'query' => 'weather' ) );
		apiclay_assert_same( ApiClay_Client::MAX_RESPONSE_BYTES, $captured[1]['limit_response_size'], 'ApiClay_MCP::call_tool sets limit_response_size' );

		// 3. Lowercase x-apiclay-async disables GET caching; lowercase accept/content-type deduped; proxy-authorization blocked.
		$async_hits = 0;
		$last_hdrs  = array();
		ApiClay_WP_Test_State::$http_handler = function ( $url, $args ) use ( &$async_hits, &$last_hdrs ) {
			$async_hits++;
			$last_hdrs = $args['headers'];
			return array(
				'response' => array( 'code' => 202 ),
				'body'     => json_encode( array( 'run_id' => 'run_' . $async_hits ) ),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$a1 = $client->request(
			'vendor',
			'slow',
			array(
				'method'    => 'GET',
				'cache_ttl' => 300,
				'headers'   => array(
					'x-apiclay-async'     => 'true',
					'accept'              => 'text/plain',
					'proxy-authorization' => 'Basic evil',
				),
			)
		);
		$a2 = $client->request(
			'vendor',
			'slow',
			array(
				'method'    => 'GET',
				'cache_ttl' => 300,
				'headers'   => array( 'x-apiclay-async' => 'true' ),
			)
		);
		apiclay_assert_same( 2, $async_hits, 'lowercase x-apiclay-async prevents GET transient caching' );
		apiclay_assert( ! isset( $last_hdrs['proxy-authorization'] ) && ! isset( $last_hdrs['Proxy-Authorization'] ), 'proxy-authorization stripped' );

		// Verify Accept was deduplicated (only 1 accept key, not Accept + accept).
		$client->request( 'vendor', 'slow', array( 'method' => 'POST', 'body' => 'raw', 'headers' => array( 'accept' => 'text/plain', 'content-type' => 'text/plain' ) ) );
		$lower_keys = array_map( 'strtolower', array_keys( $last_hdrs ) );
		apiclay_assert_same( count( $lower_keys ), count( array_unique( $lower_keys ) ), 'merged headers have zero case-insensitive duplicate keys' );

		// 4. HEAD on binary Content-Type (image/png) is NOT misclassified as binary and caches cleanly.
		$head_hits = 0;
		ApiClay_WP_Test_State::$http_handler = function () use ( &$head_hits ) {
			$head_hits++;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
				'headers'  => array( 'content-type' => 'image/png' ),
			);
		};
		$h1 = $client->request( 'vendor', 'img', array( 'method' => 'HEAD', 'cache_ttl' => 300 ) );
		$h2 = $client->request( 'vendor', 'img', array( 'method' => 'HEAD', 'cache_ttl' => 300 ) );
		apiclay_assert( ! is_wp_error( $h1 ) && false === $h1['binary'], 'HEAD on image/png is not misclassified as binary' );
		apiclay_assert_same( 1, $head_hits, 'HEAD on image/png cached cleanly' );
		apiclay_assert_same( true, $h2['cached'], 'second HEAD returned cached response' );

		// 5. Proxy validation on build_extract_proxy_header override, ApiClay_MCP::extract_url, and legacy JSON password control chars.
		$bad_override = $client->build_extract_proxy_header( array( 'hostname' => 'http://bad-proxy:8080' ) );
		apiclay_assert( is_wp_error( $bad_override ), 'build_extract_proxy_header validates override hostname' );
		$bad_mcp_host = $mcp->extract_url( array( 'url' => 'https://example.com', 'hostname' => 'bad:99999' ) );
		apiclay_assert( is_wp_error( $bad_mcp_host ), 'ApiClay_MCP::extract_url validates hostname port' );
		$bad_mcp_pw = $mcp->extract_url( array( 'url' => 'https://example.com', 'hostname' => 'proxy.example.com:8080', 'password' => "bad\r\npw" ) );
		apiclay_assert( is_wp_error( $bad_mcp_pw ), 'ApiClay_MCP::extract_url rejects control chars in password' );

		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_r2_key', 'extract_proxy_mode' => 'custom' ) );
		$missing_custom = $mcp->extract_url( array( 'url' => 'https://example.com' ) );
		apiclay_assert( is_wp_error( $missing_custom ) && 'apiclay_missing_custom_proxy' === $missing_custom->get_error_code(), 'ApiClay_MCP::extract_url returns error when custom proxy mode has no saved proxy' );

		$bad_legacy = $settings->sanitize_settings(
			array(
				'extract_custom_proxy' => json_encode( array( 'hostname' => 'proxy.example.com:8080', 'password' => "bad\npw" ) ),
			)
		);
		apiclay_assert_same( '', isset( $bad_legacy['extract_proxy_password'] ) ? $bad_legacy['extract_proxy_password'] : '', 'legacy extract_custom_proxy rejects control chars in password' );
	}
);

// 17. Live-gateway POLICY_LIMIT_EXCEEDED (429 vs 405/413) and SOURCE_UNAVAILABLE (upstream vs ApiClay) error contract.
apiclay_test(
	'Gates POLICY_LIMIT_EXCEEDED to 429 and attributes SOURCE_UNAVAILABLE on /extract to upstream while preserving genuine ApiClay codes',
	function () {
		update_option( APICLAY_OPTION_KEY, array( 'api_key' => 'apiclay_contract_key' ) );
		$client = new ApiClay_Client();

		// 1. Non-429 POLICY_LIMIT_EXCEEDED (HTTP 405 and 413) must NOT map to apiclay_rate_limited or hardcode status 429.
		foreach ( array( 405, 413 ) as $policy_status ) {
			ApiClay_WP_Test_State::$http_handler = function () use ( $policy_status ) {
				return array(
					'response' => array( 'code' => $policy_status ),
					'body'     => json_encode(
						array(
							'error'   => 'POLICY_LIMIT_EXCEEDED',
							'code'    => 'POLICY_LIMIT_EXCEEDED',
							'message' => 'Request rejected by policy',
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			};
			$err = $client->request( 'vendor', 'items', array( 'cache_ttl' => 0 ) );
			apiclay_assert( is_wp_error( $err ), "HTTP {$policy_status} POLICY_LIMIT_EXCEEDED returns WP_Error" );
			apiclay_assert( 'apiclay_rate_limited' !== $err->get_error_code(), "HTTP {$policy_status} POLICY_LIMIT_EXCEEDED is not classified as rate limit" );
			apiclay_assert_same( $policy_status, $err->get_error_data()['status'], "HTTP {$policy_status} POLICY_LIMIT_EXCEEDED preserves actual status" );
			apiclay_assert_same( 'apiclay', $err->get_error_data()['source'], "HTTP {$policy_status} POLICY_LIMIT_EXCEEDED stays source=apiclay" );
		}

		// 2. HTTP 429 POLICY_LIMIT_EXCEEDED IS classified as apiclay_rate_limited with source=apiclay.
		ApiClay_WP_Test_State::$http_handler = function () {
			return array(
				'response' => array( 'code' => 429 ),
				'body'     => json_encode(
					array(
						'error'   => 'POLICY_LIMIT_EXCEEDED',
						'code'    => 'POLICY_LIMIT_EXCEEDED',
						'message' => 'Too many requests',
					)
				),
				'headers'  => array( 'content-type' => 'application/json' ),
			);
		};
		$err_429 = $client->request( 'vendor', 'items', array( 'cache_ttl' => 0 ) );
		apiclay_assert_same( 'apiclay_rate_limited', $err_429->get_error_code(), 'HTTP 429 POLICY_LIMIT_EXCEEDED maps to apiclay_rate_limited' );
		apiclay_assert_same( 429, $err_429->get_error_data()['status'], 'HTTP 429 POLICY_LIMIT_EXCEEDED status is 429' );
		apiclay_assert_same( 'apiclay', $err_429->get_error_data()['source'], 'HTTP 429 POLICY_LIMIT_EXCEEDED source is apiclay' );

		// 3. Target webpage 401/402/403/429 SOURCE_UNAVAILABLE on /v1/api/apiclay/extract maps to upstream apiclay_called_api_error.
		foreach ( array( 401, 402, 403, 429 ) as $target_status ) {
			ApiClay_WP_Test_State::$http_handler = function () use ( $target_status ) {
				return array(
					'response' => array( 'code' => $target_status ),
					'body'     => json_encode(
						array(
							'error'   => 'SOURCE_UNAVAILABLE',
							'code'    => 'SOURCE_UNAVAILABLE',
							'message' => 'Upstream answered HTTP ' . $target_status,
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			};
			$ext_err = $client->extract( 'https://example.com/protected', array( 'cache_ttl' => 0 ) );
			apiclay_assert( is_wp_error( $ext_err ), "Extract HTTP {$target_status} SOURCE_UNAVAILABLE returns WP_Error" );
			apiclay_assert_same( 'apiclay_called_api_error', $ext_err->get_error_code(), "Extract HTTP {$target_status} SOURCE_UNAVAILABLE maps to apiclay_called_api_error" );
			apiclay_assert_same( $target_status, $ext_err->get_error_data()['status'], "Extract HTTP {$target_status} SOURCE_UNAVAILABLE preserves status" );
			apiclay_assert_same( 'upstream', $ext_err->get_error_data()['source'], "Extract HTTP {$target_status} SOURCE_UNAVAILABLE maps to source=upstream" );
		}

		// 4. Genuine ApiClay refusal codes (ROUTE_NOT_ALLOWED, DOMAIN_NOT_ALLOWED) remain source=apiclay.
		foreach ( array( 'ROUTE_NOT_ALLOWED', 'DOMAIN_NOT_ALLOWED' ) as $refusal_code ) {
			ApiClay_WP_Test_State::$http_handler = function () use ( $refusal_code ) {
				return array(
					'response' => array( 'code' => 403 ),
					'body'     => json_encode(
						array(
							'error'   => $refusal_code,
							'code'    => $refusal_code,
							'message' => 'Blocked by ApiClay policy',
						)
					),
					'headers'  => array( 'content-type' => 'application/json' ),
				);
			};
			$ref_err = $client->request( 'vendor', 'items', array( 'cache_ttl' => 0 ) );
			apiclay_assert( is_wp_error( $ref_err ), "{$refusal_code} returns WP_Error" );
			apiclay_assert( 'apiclay_called_api_error' !== $ref_err->get_error_code(), "{$refusal_code} is not blamed on upstream" );
			apiclay_assert_same( 'apiclay', $ref_err->get_error_data()['source'], "{$refusal_code} stays source=apiclay" );
		}
	}
);

// Update existing products.

/**
 * Put products in the test store.
 *
 * @param array $products List of WC_Product.
 * @return ApiClay_Product_Updates
 */
function apiclay_updates_store( $products ) {
	global $wpdb;
	$wpdb = new ApiClay_Stub_WPDB(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	ApiClay_WP_Test_State::$caps['edit_post'] = true;
	update_option( 'woocommerce_manage_stock', 'yes' );
	update_option( 'woocommerce_weight_unit', 'kg' );
	foreach ( $products as $product ) {
		ApiClay_WP_Test_State::$wc_products[ $product->get_id() ] = $product;
	}
	return new ApiClay_Product_Updates( new ApiClay_Client() );
}

/**
 * Preview of one value for product 1.
 *
 * @param ApiClay_Product_Updates $updates Tool.
 * @param string                  $target  Save to.
 * @param mixed                   $value   Value of the answer.
 * @param array                   $rule    Price rule.
 * @param string                  $money   Currency next to the price.
 * @return array
 */
function apiclay_updates_check( $updates, $target, $value, $rule = array(), $money = '' ) {
	$answer = $updates->check(
		array(
			'lines' => array( array( 'target' => $target, 'rule' => $rule, 'key' => 'Material' ) ),
			'items' => array( array( 'id' => 1, 'values' => array( array( 0, $value, $money ) ) ) ),
		)
	);
	return $answer['items'][0]['changes'][0];
}

/**
 * Save values of one product.
 *
 * @param ApiClay_Product_Updates $updates Tool.
 * @param string                  $run     Number of the update.
 * @param int                     $id      Product ID.
 * @param array                   $values  Place => exact value.
 * @return array
 */
function apiclay_updates_save( $updates, $run, $id, $values ) {
	$list = array();
	foreach ( $values as $target => $value ) {
		$list[] = array( 'target' => $target, 'key' => 'Material', 'value' => $value );
	}
	$answer = $updates->save( array( 'run' => $run, 'items' => array( array( 'id' => $id, 'values' => $list ) ) ) );
	return $answer['items'][0];
}

apiclay_test(
	'Updates: prices are read, changed and refused as in the Shopify app',
	function () {
		$updates = apiclay_updates_store( array( new WC_Product( 1, array( 'regular_price' => '10.00' ) ) ) );
		$cases   = array(
			array( 10, array( 'percent' => '40', 'ending' => '0.99' ), '14.99' ),
			array( "1.299,00 \xE2\x82\xAC", array( 'rate' => '1.0001' ), '1299.13' ),
			array( '$1,299.00', array(), '1299.00' ),
			array( 12.5, array(), '12.50' ),
		);
		foreach ( $cases as $case ) {
			$change = apiclay_updates_check( $updates, 'price', $case[0], $case[1] );
			apiclay_assert_same( $case[2], isset( $change['exact'] ) ? $change['exact'] : $change['note'], 'price ' . $case[0] );
		}
		apiclay_assert_same( 1299.0, ApiClay_Pricing::read_price( "1.299,00 \xE2\x82\xAC" ), 'European writing' );
		foreach ( array( 'call us', null, '', 0, true ) as $bad ) {
			apiclay_assert( ! empty( apiclay_updates_check( $updates, 'price', $bad )['note'] ), 'refused: ' . wp_json_encode( $bad ) );
		}
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'price', 5, array( 'amount' => '-5' ) )['note'] ), 'a price of 0 is refused' );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'price', 12, array(), 'EUR' )['note'] ), 'another currency needs a rate' );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'price', "12 \xE2\x82\xAC" )['note'] ), 'a sign of another currency needs a rate' );
		apiclay_assert_same( '24.00', apiclay_updates_check( $updates, 'price', 12, array( 'rate' => '2' ), 'EUR' )['exact'], 'rate for another currency' );
		apiclay_assert_same( '12.00', apiclay_updates_check( $updates, 'price', 12, array( 'rate' => '2' ), 'USD' )['exact'], 'no rate for the own currency' );
		apiclay_assert_same( true, apiclay_updates_check( $updates, 'price', '10' )['same'], 'equal prices' );
		apiclay_assert_same( true, apiclay_updates_check( $updates, 'price', '21' )['far'], 'more than double' );
		apiclay_assert_same( true, apiclay_updates_check( $updates, 'price', '4.99' )['far'], 'less than half' );
		apiclay_assert_same( 0, ApiClay_WP_Test_State::$wc_products[1]->saves, 'a preview saves nothing' );
		apiclay_assert_same( '10.00', ApiClay_WP_Test_State::$wc_products[1]->get_regular_price(), 'a preview changes nothing' );
	}
);

apiclay_test(
	'Updates: a currency sign in the price counts when no currency is given',
	function () {
		$updates = apiclay_updates_store( array( new WC_Product( 1, array( 'regular_price' => '10.00' ) ) ) );
		$signs   = array(
			'EUR' => "\xE2\x82\xAC",
			'GBP' => "\xC2\xA3",
			'INR' => "\xE2\x82\xB9",
		);
		foreach ( $signs as $code => $sign ) {
			$change = apiclay_updates_check( $updates, 'price', $sign . '12.00' );
			apiclay_assert_same( "This price is in {$code} and your store sells in USD. Fill in the exchange rate.", $change['note'], $code . ' without a rate' );
			apiclay_assert_same( '24.00', apiclay_updates_check( $updates, 'price', $sign . '12.00', array( 'rate' => '2' ) )['exact'], $code . ' with a rate' );
			apiclay_assert_same( '12.00', apiclay_updates_check( $updates, 'price', $sign . '12.00', array( 'rate' => '2' ), 'USD' )['exact'], 'the currency field counts more than the sign' );
		}
		foreach ( array( '$12.00', '12.00 kr' ) as $unknown ) {
			apiclay_assert_same( '12.00', apiclay_updates_check( $updates, 'price', $unknown )['exact'], 'unknown: ' . $unknown );
			apiclay_assert_same( '24.00', apiclay_updates_check( $updates, 'price', $unknown, array( 'rate' => '2' ) )['exact'], 'unknown with a rate: ' . $unknown );
		}
	}
);

apiclay_test(
	'Updates: weights, stock and barcodes are read with care',
	function () {
		$updates = apiclay_updates_store( array( new WC_Product( 1 ) ) );
		apiclay_assert_same( '0.5', apiclay_updates_check( $updates, 'weight', '500 g' )['exact'], 'grams to kilograms' );
		apiclay_assert_same( '1.5', apiclay_updates_check( $updates, 'weight', '1,5 kg' )['exact'], 'decimal comma' );
		apiclay_assert_same( '100', apiclay_updates_check( $updates, 'weight', 100 )['exact'], 'zeros of a whole number stay' );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'weight', '1,299' )['note'] ), 'two meanings' );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'weight', '3 stone' )['note'] ), 'unknown unit' );
		apiclay_assert_same( '1200', apiclay_updates_check( $updates, 'stock', '1,200' )['exact'], 'thousands' );
		apiclay_assert_same( '0', apiclay_updates_check( $updates, 'stock', 0 )['exact'], 'sold out is a value' );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'stock', -2 )['note'] ), 'negative stock' );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'stock', 'in stock' )['note'] ), 'stock in words' );
		apiclay_assert_same( '4006381333931', apiclay_updates_check( $updates, 'barcode', ' 4006381333931 ' )['exact'], 'barcode' );
	}
);

apiclay_test(
	'Updates: a sale price stays below the regular price',
	function () {
		$updates = apiclay_updates_store( array( new WC_Product( 1, array( 'regular_price' => '10.00', 'sale_price' => '8.00' ) ) ) );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'sale_price', 10 )['note'] ), 'sale price as high as the price' );
		apiclay_assert( ! empty( apiclay_updates_check( $updates, 'price', 8 )['note'] ), 'price as low as the sale price' );
		$done = apiclay_updates_save( $updates, 'r1', 1, array( 'price' => '20.00', 'sale_price' => '15.00' ) );
		apiclay_assert_same( 2, $done['saved'], 'both together' );
		apiclay_assert_same( '15.00', wc_get_product( 1 )->get_sale_price(), 'sale price saved' );
		$done = apiclay_updates_save( $updates, 'r1', 1, array( 'sale_price' => '25.00', 'title' => 'New' ) );
		apiclay_assert_same( 1, $done['saved'], 'only the title' );
		apiclay_assert_same( 1, count( $done['problems'] ), 'the sale price has its reason' );
		apiclay_assert_same( 'New', wc_get_product( 1 )->get_name(), 'title saved' );
	}
);

apiclay_test(
	'Updates: a buy price needs the setting of WooCommerce and leaves the selling price alone',
	function () {
		$updates = apiclay_updates_store( array( new WC_Product( 1, array( 'regular_price' => '10.00' ) ) ) );
		apiclay_updates_save( $updates, 'r1', 1, array( 'cost' => '4.00' ) );
		apiclay_assert_same( 4.0, wc_get_product( 1 )->get_cogs_value(), 'cost saved' );
		apiclay_assert_same( '10.00', wc_get_product( 1 )->get_regular_price(), 'price untouched' );
		$updates->undo();
		apiclay_assert_same( null, wc_get_product( 1 )->get_cogs_value(), 'no cost again' );

		ApiClay_Stub_WC_Features::$on = false;
		$answer                       = $updates->check( array( 'lines' => array( array( 'target' => 'cost' ) ), 'items' => array() ) );
		ApiClay_Stub_WC_Features::$on = true;
		apiclay_assert( is_wp_error( $answer ), 'refused while it is off' );
	}
);

apiclay_test(
	'Updates: codes are found with one query, in any case, with sizes and doubles',
	function () {
		global $wpdb;
		$updates = apiclay_updates_store(
			array(
				new WC_Product( 1, array( 'sku' => 'ABC-1' ) ),
				new WC_Product_Variation( 2, array( 'sku' => 'abc-2', 'parent_id' => 9 ), 'variation' ),
				new WC_Product( 3, array( 'sku' => 'TWO' ) ),
				new WC_Product( 4, array( 'sku' => 'two' ) ),
				new WC_Product( 5, array( 'sku' => '77' ) ),
			)
		);
		$found   = $updates->find( array( 'by' => 'sku', 'codes' => array( ' abc-1', 'ABC-2', 'Two', 77, 'gone', '' ) ) )['found'];
		apiclay_assert_same( 1, count( $wpdb->queries ), 'one query' );
		apiclay_assert_same( array( 1, 2, 3, 4, 5 ), array_column( $found, 'id' ), 'found products' );
		apiclay_assert_same( 9, $found[1]['parent'], 'product of a size' );
		apiclay_assert( is_wp_error( $updates->find( array( 'codes' => array_fill( 0, 201, 'a' ) ) ) ), 'too many codes' );
	}
);

apiclay_test(
	'Updates: a second save keeps the first old value, and undo puts every value back',
	function () {
		$updates = apiclay_updates_store(
			array(
				new WC_Product( 1, array( 'name' => 'Old', 'regular_price' => '10.00', 'description' => '<p>Old \\ text</p>', 'sku' => 'A' ) ),
				new WC_Product_Variation( 2, array( 'regular_price' => '5.00', 'parent_id' => 9 ), 'variation' ),
			)
		);
		$values  = array( 'title' => 'New', 'price' => '12.00', 'description' => '<p>New</p>', 'stock' => '7', 'meta' => 'Wool', 'weight' => '2' );
		$done    = apiclay_updates_save( $updates, 'r1', 1, $values );
		apiclay_assert_same( array(), $done['problems'], 'no problems' );
		apiclay_assert_same( 6, $done['saved'], 'all saved' );
		apiclay_assert_same( 'Wool', wc_get_product( 1 )->get_meta( 'Material' ), 'custom field' );
		apiclay_assert_same( true, wc_get_product( 1 )->get_manage_stock(), 'stock is counted' );
		$saves = wc_get_product( 1 )->saves;

		$again = apiclay_updates_save( $updates, 'r1', 1, $values );
		apiclay_assert_same( 6, $again['saved'], 'the second try says saved' );
		apiclay_assert_same( $saves, wc_get_product( 1 )->saves, 'the second try writes nothing' );
		apiclay_updates_save( $updates, 'r1', 1, array( 'price' => '13.00' ) );
		apiclay_updates_save( $updates, 'r1', 2, array( 'price' => '6.00' ) );
		apiclay_assert_same( array( 9 ), WC_Product_Variable::$synced, 'the product of a size is refreshed' );

		$undo = $updates->undo();
		apiclay_assert_same( array( 'back' => 2, 'left' => 0, 'skipped' => array() ), $undo, 'undo' );
		$product = wc_get_product( 1 );
		apiclay_assert_same( array( 'Old', '10.00', '<p>Old \\ text</p>', '', false ), array( $product->get_name(), $product->get_regular_price(), $product->get_description(), $product->get_weight(), $product->get_manage_stock() ), 'old values' );
		apiclay_assert_same( false, $product->meta_exists( 'Material' ), 'a new custom field is gone' );
		apiclay_assert_same( '5.00', wc_get_product( 2 )->get_regular_price(), 'old price of a size' );
		apiclay_assert_same( '', get_post_meta( 1, ApiClay_Product_Updates::UNDO_META, true ), 'kept values are gone' );
		apiclay_assert_same( false, get_option( ApiClay_Product_Updates::RUN_OPTION ), 'nothing left to undo' );
	}
);

apiclay_test(
	'Updates: undo leaves values that somebody else changed, and a new update replaces the old one',
	function () {
		$updates = apiclay_updates_store( array( new WC_Product( 1, array( 'name' => 'Old', 'regular_price' => '10.00' ) ), new WC_Product( 2, array( 'regular_price' => '10.00' ) ) ) );
		apiclay_updates_save( $updates, 'r1', 2, array( 'price' => '11.00' ) );
		apiclay_updates_save( $updates, 'r2', 1, array( 'price' => '12.00', 'title' => 'New' ) );
		apiclay_assert_same( '', get_post_meta( 2, ApiClay_Product_Updates::UNDO_META, true ), 'only the last update is kept' );
		wc_get_product( 1 )->set_regular_price( '15.00' );
		$undo = $updates->undo();
		apiclay_assert_same( 1, count( $undo['skipped'] ), 'the price is named' );
		apiclay_assert_same( '15.00', wc_get_product( 1 )->get_regular_price(), 'the price of somebody else stays' );
		apiclay_assert_same( 'Old', wc_get_product( 1 )->get_name(), 'the title is back' );
		apiclay_assert_same( '11.00', wc_get_product( 2 )->get_regular_price(), 'the earlier update stays' );
	}
);

apiclay_test(
	'Updates: wrong targets, other people and used SKUs are refused',
	function () {
		$updates = apiclay_updates_store( array( new WC_Product( 1, array( 'sku' => 'A' ) ), new WC_Product( 2, array( 'sku' => 'B' ) ), new WC_Product_Variation( 3, array( 'parent_id' => 9 ), 'variation' ) ) );
		apiclay_assert_same( 0, apiclay_updates_save( $updates, 'r1', 1, array( 'sku' => 'B' ) )['saved'], 'SKU of another product' );
		apiclay_assert_same( 0, apiclay_updates_save( $updates, 'r1', 3, array( 'title' => 'X' ) )['saved'], 'title of a size' );
		apiclay_assert_same( 0, apiclay_updates_save( $updates, 'r1', 1, array( 'status' => 'draft' ) )['saved'], 'unknown place' );
		apiclay_assert_same( 0, apiclay_updates_save( $updates, 'r1', 1, array( 'title' => ' ' ) )['saved'], 'an empty value' );
		$hidden = $updates->save( array( 'run' => 'r1', 'items' => array( array( 'id' => 1, 'values' => array( array( 'target' => 'meta', 'key' => '_price', 'value' => '1' ) ) ) ) ) );
		apiclay_assert_same( 0, $hidden['items'][0]['saved'], 'a hidden field' );
		ApiClay_WP_Test_State::$caps['edit_post'] = false;
		apiclay_assert_same( 0, apiclay_updates_save( $updates, 'r1', 1, array( 'title' => 'X' ) )['saved'], 'no right to edit' );
		apiclay_assert_same( 0, wc_get_product( 1 )->saves, 'nothing was saved' );
		apiclay_assert_same( false, get_option( ApiClay_Product_Updates::RUN_OPTION ), 'no update was started' );
	}
);

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
