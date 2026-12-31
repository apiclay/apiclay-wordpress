<?php
/**
 * Plugin Name:       ApiClay - REST API Connector & Web Extractor for WooCommerce
 * Plugin URI:        https://apiclay.com
 * Description:       Show live API data on your pages, turn web pages into drafts, add and update WooCommerce products, and get an email when a price changes.
 * Version:           1.2.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            ApiClay Team
 * Author URI:        https://apiclay.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       apiclay
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'APICLAY_VERSION' ) ) {
	define( 'APICLAY_VERSION', '1.2.0' );
}

if ( ! defined( 'APICLAY_PLUGIN_FILE' ) ) {
	define( 'APICLAY_PLUGIN_FILE', __FILE__ );
}

if ( ! defined( 'APICLAY_PLUGIN_DIR' ) ) {
	define( 'APICLAY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}

if ( ! defined( 'APICLAY_PLUGIN_URL' ) ) {
	define( 'APICLAY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

if ( ! defined( 'APICLAY_GATEWAY_URL' ) ) {
	define( 'APICLAY_GATEWAY_URL', 'https://api.apiclay.com' );
}

if ( ! defined( 'APICLAY_OPTION_KEY' ) ) {
	define( 'APICLAY_OPTION_KEY', 'apiclay_settings' );
}

if ( ! defined( 'APICLAY_PUBLISHER_OPTION_KEY' ) ) {
	define( 'APICLAY_PUBLISHER_OPTION_KEY', 'apiclay_publisher_settings' );
}

if ( ! defined( 'APICLAY_CACHE_VERSION_KEY' ) ) {
	define( 'APICLAY_CACHE_VERSION_KEY', 'apiclay_cache_version' );
}

require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-client.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-mcp.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-settings.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-shortcodes.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-blocks.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-importer.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-publisher.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-woocommerce.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-pricing.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-product-reader.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-content.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-widgets.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-store.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-product-updates.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-monitors.php';
require_once APICLAY_PLUGIN_DIR . 'includes/class-apiclay-tools.php';

/**
 * Main plugin bootstrapper.
 */
final class ApiClay_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var ApiClay_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Gateway HTTP client.
	 *
	 * @var ApiClay_Client
	 */
	public $client;

	/**
	 * Admin-only MCP JSON-RPC client.
	 *
	 * @var ApiClay_MCP
	 */
	public $mcp;

	/**
	 * Settings manager.
	 *
	 * @var ApiClay_Settings
	 */
	public $settings;

	/**
	 * Shortcode handler.
	 *
	 * @var ApiClay_Shortcodes
	 */
	public $shortcodes;

	/**
	 * Gutenberg blocks handler.
	 *
	 * @var ApiClay_Blocks
	 */
	public $blocks;

	/**
	 * URL-to-draft importer.
	 *
	 * @var ApiClay_Importer
	 */
	public $importer;

	/**
	 * Publisher API bridge.
	 *
	 * @var ApiClay_Publisher
	 */
	public $publisher;

	/**
	 * Optional WooCommerce integration.
	 *
	 * @var ApiClay_WooCommerce|null
	 */
	public $woocommerce = null;

	/**
	 * Monitors and their message receiver.
	 *
	 * @var ApiClay_Monitors
	 */
	public $monitors;

	/**
	 * Tabs of the ApiClay page.
	 *
	 * @var ApiClay_Tools
	 */
	public $tools;

	/**
	 * Return singleton instance.
	 *
	 * @return ApiClay_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire components and hooks.
	 */
	private function __construct() {
		$this->client     = new ApiClay_Client();
		$this->mcp        = new ApiClay_MCP( $this->client );
		$this->settings   = new ApiClay_Settings( $this->client, $this->mcp );
		$this->shortcodes = new ApiClay_Shortcodes( $this->client );
		$this->blocks     = new ApiClay_Blocks( $this->client, $this->shortcodes );
		$this->importer   = new ApiClay_Importer( $this->client );
		$this->publisher  = new ApiClay_Publisher( $this->client );
		$this->monitors   = new ApiClay_Monitors( $this->client );
		$this->tools      = new ApiClay_Tools( $this->client, $this->mcp, $this->importer, $this->monitors );

		add_action( 'plugins_loaded', array( $this, 'init_optional_integrations' ), 20 );

		$this->settings->register_hooks();
		$this->shortcodes->register_hooks();
		$this->blocks->register_hooks();
		$this->importer->register_hooks();
		$this->publisher->register_hooks();
		$this->monitors->register_hooks();
		$this->tools->register_hooks();
	}

	/**
	 * Initialize optional third-party integrations cleanly when their plugins are active.
	 *
	 * @return void
	 */
	public function init_optional_integrations() {
		if ( class_exists( 'WooCommerce' ) ) {
			$this->woocommerce = new ApiClay_WooCommerce( $this->client );
			$this->woocommerce->register_hooks();
		}
	}

	/**
	 * Activation hook: seed default options without overwriting existing configuration.
	 *
	 * @return void
	 */
	public static function activate() {
		if ( false === get_option( APICLAY_OPTION_KEY ) ) {
			add_option( APICLAY_OPTION_KEY, ApiClay_Client::default_settings(), '', false );
		}

		if ( false === get_option( APICLAY_PUBLISHER_OPTION_KEY ) ) {
			add_option( APICLAY_PUBLISHER_OPTION_KEY, ApiClay_Publisher::default_settings(), '', false );
		}

		if ( false === get_option( APICLAY_CACHE_VERSION_KEY ) ) {
			add_option( APICLAY_CACHE_VERSION_KEY, 1, '', false );
		}
	}

	/**
	 * Deactivation hook: pause the monitors, so they use no credits, and clear cached answers.
	 *
	 * @return void
	 */
	public static function deactivate() {
		ApiClay_Monitors::pause_all();
		ApiClay_Client::bump_cache_version();
	}
}

register_activation_hook( APICLAY_PLUGIN_FILE, array( 'ApiClay_Plugin', 'activate' ) );
register_deactivation_hook( APICLAY_PLUGIN_FILE, array( 'ApiClay_Plugin', 'deactivate' ) );

/**
 * Global accessor for the ApiClay plugin singleton.
 *
 * @return ApiClay_Plugin
 */
function apiclay() {
	return ApiClay_Plugin::instance();
}

apiclay();
