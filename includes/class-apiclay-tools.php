<?php
/**
 * The tabs of the ApiClay page: Home, Widgets, Read websites, Content, WooCommerce, Monitors and Settings.
 *
 * The page calls one address for all of its tools. Only administrators can use it.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows the tabs and answers their requests.
 */
class ApiClay_Tools {

	const PAGE_HOOK = 'toplevel_page_apiclay';

	/**
	 * Gateway client.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Client for the marketplace.
	 *
	 * @var ApiClay_MCP
	 */
	private $mcp;

	/**
	 * URL importer.
	 *
	 * @var ApiClay_Importer
	 */
	private $importer;

	/**
	 * Monitors.
	 *
	 * @var ApiClay_Monitors
	 */
	private $monitors;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client   $client   Gateway client.
	 * @param ApiClay_MCP      $mcp      Client for the marketplace.
	 * @param ApiClay_Importer $importer URL importer.
	 * @param ApiClay_Monitors $monitors Monitors.
	 */
	public function __construct( ApiClay_Client $client, ApiClay_MCP $mcp, ApiClay_Importer $importer, ApiClay_Monitors $monitors ) {
		$this->client   = $client;
		$this->mcp      = $mcp;
		$this->importer = $importer;
		$this->monitors = $monitors;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_page' ), 20 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor' ) );
		add_action( 'wp_ajax_apiclay_tool', array( $this, 'answer' ) );
	}

	/**
	 * Tabs of the page.
	 *
	 * @return array Tab => name and icon.
	 */
	public static function tabs() {
		$tabs = array(
			'home'     => array( __( 'Home', 'apiclay' ), 'admin-home' ),
			'widgets'  => array( __( 'Widgets', 'apiclay' ), 'screenoptions' ),
			'websites' => array( __( 'Read websites', 'apiclay' ), 'admin-site-alt3' ),
			'content'  => array( __( 'Content', 'apiclay' ), 'media-document' ),
			'store'    => array( __( 'WooCommerce', 'apiclay' ), 'cart' ),
			'monitors' => array( __( 'Monitors', 'apiclay' ), 'bell' ),
			'settings' => array( __( 'Settings', 'apiclay' ), 'admin-generic' ),
		);
		if ( ! class_exists( 'WooCommerce' ) ) {
			unset( $tabs['store'] );
		}
		return $tabs;
	}

	/**
	 * Tab that the address asks for.
	 *
	 * @return string
	 */
	private static function current_tab() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// After saving, WordPress returns here with its message, which is in the Settings tab.
		$tab = '' === $tab && isset( $_GET['settings-updated'] ) ? 'settings' : $tab;
		// phpcs:enable
		$tabs = self::tabs();
		return isset( $tabs[ $tab ] ) ? $tab : 'home';
	}

	/**
	 * Print the head, the tabs, and the start of the Settings tab.
	 *
	 * @return void
	 */
	public static function render_start() {
		$current = self::current_tab();
		$tabs    = self::tabs();
		?>
		<div class="apiclay-tools">
			<svg class="ac-backdrop" viewBox="0 0 1200 800" preserveAspectRatio="xMidYMid slice" aria-hidden="true" focusable="false"><path class="b1" d="M0 0h1200v260C980 360 820 160 560 250S180 420 0 300z"/><path class="b2" d="M1200 330v300c-160 60-300-40-420-20S600 480 760 420s300-10 440-90z"/><path class="b3" d="M0 520c160-80 320 20 420 90s120 190-40 190H0z"/></svg>
			<header class="ac-hero">
				<div>
					<h1><?php esc_html_e( 'ApiClay', 'apiclay' ); ?></h1>
					<p><?php esc_html_e( 'Live data for your site: widgets, content, products and alerts.', 'apiclay' ); ?></p>
				</div>
				<dl class="ac-stats" id="ac-stats" hidden></dl>
			</header>
			<hr class="wp-header-end">
			<div class="ac-tabs" role="tablist" aria-label="<?php esc_attr_e( 'ApiClay', 'apiclay' ); ?>">
				<?php foreach ( $tabs as $id => $tab ) : ?>
					<button type="button" role="tab" id="ac-tab-<?php echo esc_attr( $id ); ?>" data-tab="<?php echo esc_attr( $id ); ?>" aria-controls="ac-panel-<?php echo esc_attr( $id ); ?>" aria-selected="<?php echo $current === $id ? 'true' : 'false'; ?>" tabindex="<?php echo $current === $id ? '0' : '-1'; ?>">
						<span class="dashicons dashicons-<?php echo esc_attr( $tab[1] ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $tab[0] ); ?>
					</button>
				<?php endforeach; ?>
			</div>
			<noscript><p><?php esc_html_e( 'These tools need JavaScript. The settings below work without it.', 'apiclay' ); ?></p><style>#ac-panel-settings{display:block!important}</style></noscript>
			<?php foreach ( array_keys( $tabs ) as $id ) : ?>
				<?php if ( 'settings' !== $id ) : ?>
					<div class="ac-panel" role="tabpanel" id="ac-panel-<?php echo esc_attr( $id ); ?>" aria-labelledby="ac-tab-<?php echo esc_attr( $id ); ?>" tabindex="-1"<?php echo $current === $id ? '' : ' hidden'; ?>></div>
				<?php endif; ?>
			<?php endforeach; ?>
			<div class="ac-panel" role="tabpanel" id="ac-panel-settings" aria-labelledby="ac-tab-settings" tabindex="-1"<?php echo 'settings' === $current ? '' : ' hidden'; ?>>
		<?php
	}

	/**
	 * Print the end of the Settings tab.
	 *
	 * @return void
	 */
	public static function render_end() {
		echo '</div></div>';
	}

	/**
	 * Load the files of the page.
	 *
	 * @param string $hook Present admin page.
	 * @return void
	 */
	public function enqueue_page( $hook ) {
		if ( self::PAGE_HOOK !== $hook ) {
			return;
		}
		wp_enqueue_style( 'apiclay-tools', APICLAY_PLUGIN_URL . 'assets/css/tools.css', array( 'apiclay-admin', 'dashicons' ), APICLAY_VERSION );
		wp_enqueue_script( 'apiclay-picker', APICLAY_PLUGIN_URL . 'assets/js/api-picker.js', array( 'wp-i18n' ), APICLAY_VERSION, true );
		wp_enqueue_script( 'apiclay-tools', APICLAY_PLUGIN_URL . 'assets/js/tools.js', array( 'apiclay-picker', 'wp-i18n' ), APICLAY_VERSION, true );
		wp_set_script_translations( 'apiclay-picker', 'apiclay' );
		wp_set_script_translations( 'apiclay-tools', 'apiclay' );

		$types = array();
		foreach ( ApiClay_Content::post_types() as $slug => $name ) {
			$types[] = array( $slug, $name );
		}
		$settings = $this->client->get_settings();
		$webhook  = ApiClay_Monitors::webhook_url();
		$data     = array(
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( 'apiclay_tool' ),
			'pageUrl'      => admin_url( 'admin.php?page=apiclay' ),
			'connected'    => '' !== $this->client->get_api_key(),
			'store'        => class_exists( 'WooCommerce' ),
			'postTypes'    => $types,
			'ownProxy'     => null !== $this->client->get_saved_custom_proxy(),
			'capBytes'     => absint( $settings['extract_proxy_cap_bytes'] ),
			'monitorError' => is_wp_error( $webhook ) ? $webhook->get_error_message() : '',
		);
		if ( $data['store'] ) {
			$undo             = get_option( ApiClay_Store::UNDO_OPTION, array() );
			$data['currency'] = get_woocommerce_currency();
			$data['decimals'] = wc_get_price_decimals();
			$data['undo']     = isset( $undo['items'] ) && is_array( $undo['items'] ) ? count( $undo['items'] ) : 0;
			$data['terms']    = array(
				'category' => self::term_choices( 'product_cat' ),
				'tag'      => self::term_choices( 'product_tag' ),
				'brand'    => self::term_choices( 'product_brand' ),
			);
			$data['update']   = ApiClay_Product_Updates::features();
		}
		wp_add_inline_script( 'apiclay-tools', 'window.apiclayTools = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * The categories, tags or brands: number and name. Two may have the same name, so a category shows its parents.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array
	 */
	private static function term_choices( $taxonomy ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => true,
				'number'     => 500,
			)
		);
		$out   = array();
		foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
			$names = array( $term->name );
			foreach ( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) as $parent_id ) {
				$parent = get_term( $parent_id, $taxonomy );
				if ( $parent instanceof WP_Term ) {
					array_unshift( $names, $parent->name );
				}
			}
			$out[] = array( (string) $term->term_id, wp_specialchars_decode( implode( ' > ', $names ), ENT_QUOTES ) );
		}
		return $out;
	}

	/**
	 * Give the block the saved widgets, and administrators the API search.
	 *
	 * @return void
	 */
	public function enqueue_editor() {
		$widgets = array();
		foreach ( ApiClay_Widgets::all() as $id => $widget ) {
			$widgets[] = array(
				'value' => (string) $id,
				'label' => $widget['name'],
			);
		}
		$data = array( 'widgets' => $widgets );
		if ( current_user_can( 'manage_options' ) && '' !== $this->client->get_api_key() ) {
			$data['ajaxUrl'] = admin_url( 'admin-ajax.php' );
			$data['nonce']   = wp_create_nonce( 'apiclay_tool' );
		}
		$handle = generate_block_asset_handle( 'apiclay/data-block', 'editorScript' );
		wp_add_inline_script( $handle, 'window.apiclayBlock = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/**
	 * Answer a request of the page.
	 *
	 * @return void
	 */
	public function answer() {
		check_ajax_referer( 'apiclay_tool', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'apiclay' ) ), 403 );
		}
		$tool = isset( $_POST['tool'] ) ? sanitize_key( wp_unslash( $_POST['tool'] ) ) : '';
		// JSON. Every tool cleans the fields that it uses.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$input = isset( $_POST['input'] ) ? json_decode( wp_unslash( $_POST['input'] ), true ) : array();
		$input = is_array( $input ) ? $input : array();

		$tools   = array(
			'status'         => 'tool_status',
			'prices'         => 'tool_prices',
			'search'         => 'tool_search',
			'describe'       => 'tool_describe',
			'call'           => 'tool_call',
			'allow_route'    => 'tool_allow_route',
			'read_page'      => 'tool_read_page',
			'known_links'    => 'tool_known_links',
			'save_draft'     => 'tool_save_draft',
			'widget_list'    => 'tool_widget_list',
			'widget_save'    => 'tool_widget_save',
			'widget_delete'  => 'tool_widget_delete',
			'monitor_list'   => 'tool_monitor_list',
			'monitor_create' => 'tool_monitor_create',
			'monitor_do'     => 'tool_monitor_do',
		);
		$store   = array(
			'product_read'   => 'read_product',
			'product_create' => 'create_product',
			'product_find'   => 'find_products',
			'price_list'     => 'list_prices',
			'price_save'     => 'save_prices',
			'price_undo'     => 'undo_prices',
			'fill_preview'   => 'fill_preview',
			'fill_start'     => 'fill_start',
			'fill_jobs'      => 'fill_jobs',
			'fill_do'        => 'fill_control',
			'fill_results'   => 'fill_results',
		);
		$updates = array(
			'update_find'   => 'find',
			'update_list'   => 'products',
			'update_no_sku' => 'without_sku',
			'update_page'   => 'read_page',
			'update_check'  => 'check',
			'update_save'   => 'save',
			'update_undo'   => 'undo',
		);

		// Reading a page can take up to two minutes.
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
			@set_time_limit( 180 );
		}
		if ( isset( $tools[ $tool ] ) ) {
			$result = call_user_func( array( $this, $tools[ $tool ] ), $input );
		} elseif ( class_exists( 'WooCommerce' ) && 'product_text' === $tool ) {
			$shop   = new ApiClay_Store( $this->client );
			$result = $shop->set_description( $input, $this->importer );
		} elseif ( class_exists( 'WooCommerce' ) && isset( $store[ $tool ] ) ) {
			$result = call_user_func( array( new ApiClay_Store( $this->client ), $store[ $tool ] ), $input );
		} elseif ( class_exists( 'WooCommerce' ) && isset( $updates[ $tool ] ) ) {
			$result = call_user_func( array( new ApiClay_Product_Updates( $this->client ), $updates[ $tool ] ), $input );
		} else {
			$result = new WP_Error( 'apiclay_unknown', __( 'Unknown action.', 'apiclay' ) );
		}

		if ( is_wp_error( $result ) ) {
			$more = $result->get_error_data();
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'edit'    => is_array( $more ) && isset( $more['edit'] ) ? $more['edit'] : '',
				)
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Credits left and use of the last 7 days. Free.
	 *
	 * @return array|WP_Error
	 */
	private function tool_status() {
		$account = $this->client->get_account_status( array( 'days' => 7 ) );
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		$data     = is_array( $account['data'] ) ? $account['data'] : array();
		$used     = null;
		if ( isset( $data['days'] ) && is_array( $data['days'] ) ) {
			// The totals in the answer always cover 30 days, so the daily rows are added up instead.
			$used = round( array_sum( wp_list_pluck( $data['days'], 'debit' ) ) - array_sum( wp_list_pluck( $data['days'], 'refund' ) ), 6 );
		}
		$monitors = $this->client->list_monitors();
		$active   = null;
		if ( ! is_wp_error( $monitors ) && isset( $monitors['data']['monitors'] ) && is_array( $monitors['data']['monitors'] ) ) {
			$active = count( array_filter( wp_list_pluck( $monitors['data']['monitors'], 'active' ) ) );
		}
		return array(
			'balance'  => isset( $data['balance'] ) ? $data['balance'] : null,
			'used'     => $used,
			'monitors' => $active,
		);
	}

	/**
	 * Prices of proxies and browser use. Free.
	 *
	 * @return array|WP_Error
	 */
	private function tool_prices() {
		$answer = $this->client->get_pricing_catalog();
		return is_wp_error( $answer ) ? $answer : $answer['data'];
	}

	/**
	 * Search the marketplace. Free.
	 *
	 * @param array $input q.
	 * @return array|WP_Error
	 */
	private function tool_search( $input ) {
		$words = isset( $input['q'] ) && is_string( $input['q'] ) ? trim( $input['q'] ) : '';
		if ( preg_match( '/apiclay_[a-z0-9]/i', $words ) ) {
			return new WP_Error( 'apiclay_key', __( 'This looks like an API key, so it was not searched.', 'apiclay' ) );
		}
		return $this->mcp->search_apis(
			array(
				'query' => mb_substr( $words, 0, 100 ),
				'limit' => 20,
			)
		);
	}

	/**
	 * Routes of one API. Free.
	 *
	 * @param array $input vendor.
	 * @return array|WP_Error
	 */
	private function tool_describe( $input ) {
		return $this->mcp->describe_api( isset( $input['vendor'] ) ? (string) $input['vendor'] : '' );
	}

	/**
	 * Call an API once. Uses credits.
	 *
	 * @param array $input route, method, params.
	 * @return array|WP_Error
	 */
	private function tool_call( $input ) {
		$route = ApiClay_Client::sanitize_full_route( isset( $input['route'] ) ? (string) $input['route'] : '' );
		if ( is_wp_error( $route ) ) {
			return $route;
		}
		list( $vendor, $path ) = explode( '/', $route, 2 );
		$post                  = isset( $input['method'] ) && 'POST' === strtoupper( (string) $input['method'] );
		$params                = isset( $input['params'] ) && is_array( $input['params'] ) ? $input['params'] : array();
		$answer                = $this->client->request(
			$vendor,
			$path,
			array(
				'method'                  => $post ? 'POST' : 'GET',
				$post ? 'body' : 'query' => $params,
				'cache_ttl'               => 0,
				'timeout'                 => ApiClay_Store::READ_TIMEOUT,
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( ! empty( $answer['binary'] ) ) {
			return new WP_Error( 'apiclay_binary', __( 'This API answers with a file, which cannot be shown here.', 'apiclay' ) );
		}
		return array( 'data' => $answer['data'] );
	}

	/**
	 * Add a route to the list of allowed routes.
	 *
	 * @param array $input route.
	 * @return array|WP_Error
	 */
	private function tool_allow_route( $input ) {
		$route = ApiClay_Client::sanitize_full_route( isset( $input['route'] ) ? (string) $input['route'] : '' );
		if ( is_wp_error( $route ) ) {
			return $route;
		}
		$settings = $this->client->get_settings();
		$lines    = array_filter( array_map( 'trim', explode( "\n", (string) $settings['allowed_routes'] ) ) );
		if ( $lines && ! in_array( $route, $lines, true ) ) {
			$lines[]                    = $route;
			$settings['allowed_routes'] = implode( "\n", $lines );
			update_option( APICLAY_OPTION_KEY, $settings, false );
		}
		return array( 'ok' => true );
	}

	/**
	 * Read one web page. Uses credits.
	 *
	 * @param array $input url, format, selector, how.
	 * @return array|WP_Error
	 */
	private function tool_read_page( $input ) {
		$args = ApiClay_Store::read_args( isset( $input['how'] ) ? $input['how'] : array(), $this->client );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$args['format']   = isset( $input['format'] ) ? sanitize_key( (string) $input['format'] ) : 'markdown';
		$args['selector'] = isset( $input['selector'] ) ? sanitize_text_field( (string) $input['selector'] ) : '';
		$answer           = $this->client->extract( isset( $input['url'] ) ? (string) $input['url'] : '', $args );
		return is_wp_error( $answer ) ? $answer : array( 'data' => $answer['data'] );
	}

	/**
	 * Which links were saved before. Free.
	 *
	 * @param array $input links, product.
	 * @return array
	 */
	private function tool_known_links( $input ) {
		$links = array();
		foreach ( isset( $input['links'] ) && is_array( $input['links'] ) ? array_slice( $input['links'], 0, 200 ) : array() as $link ) {
			$links[] = ApiClay_Product_Reader::web_address( is_string( $link ) ? $link : '' );
		}
		$types = ! empty( $input['product'] ) ? array( 'product' ) : array_keys( ApiClay_Content::post_types() );
		return array( 'known' => (object) ApiClay_Content::find_by_source( $links, $types ) );
	}

	/**
	 * Save a draft.
	 *
	 * @param array $input See ApiClay_Content::save_draft().
	 * @return array|WP_Error
	 */
	private function tool_save_draft( $input ) {
		$content = new ApiClay_Content( $this->importer );
		return $content->save_draft( $input );
	}

	/**
	 * Saved widgets.
	 *
	 * @return array
	 */
	private function tool_widget_list() {
		return array(
			'widgets' => (object) ApiClay_Widgets::all(),
			'app_id'  => $this->client->get_client_app_id(),
			'site'    => ApiClay_MCP::detect_site_origin(),
		);
	}

	/**
	 * Save a widget.
	 *
	 * @param array $input Fields of the widget.
	 * @return array|WP_Error
	 */
	private function tool_widget_save( $input ) {
		$widgets = new ApiClay_Widgets( $this->client, $this->mcp );
		return $widgets->save( $input );
	}

	/**
	 * Delete a widget.
	 *
	 * @param array $input id.
	 * @return array
	 */
	private function tool_widget_delete( $input ) {
		return ApiClay_Widgets::delete( isset( $input['id'] ) ? (string) $input['id'] : '' );
	}

	/**
	 * Monitors. Free.
	 *
	 * @return array|WP_Error
	 */
	private function tool_monitor_list() {
		return $this->monitors->all();
	}

	/**
	 * Create a monitor.
	 *
	 * @param array $input Fields of the monitor.
	 * @return array|WP_Error
	 */
	private function tool_monitor_create( $input ) {
		return $this->monitors->create( $input );
	}

	/**
	 * Run, pause, continue or delete a monitor.
	 *
	 * @param array $input id, act.
	 * @return array|WP_Error
	 */
	private function tool_monitor_do( $input ) {
		return $this->monitors->control( $input );
	}
}
