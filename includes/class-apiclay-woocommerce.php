<?php
/**
 * Optional WooCommerce integration for ApiClay.
 *
 * Cleanly gated on class_exists( 'WooCommerce' ) so WordPress sites without
 * WooCommerce incur zero overhead and zero errors.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides product and order enrichment hooks for WooCommerce stores.
 */
class ApiClay_WooCommerce {

	/**
	 * Gateway client instance.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client $client Gateway client.
	 */
	public function __construct( ApiClay_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Register WooCommerce hooks only when WooCommerce is active.
	 *
	 * @return void
	 */
	public function register_hooks() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Programmatic action for themes/plugins to trigger product enrichment on demand.
		add_action( 'apiclay_wc_enrich_product', array( $this, 'handle_product_enrichment_action' ), 10, 4 );

		// Opt-in order enrichment hook (only executes when apiclay_wc_order_enrichment_route filter supplies a route).
		add_action( 'woocommerce_order_status_processing', array( $this, 'handle_order_enrichment' ), 20, 1 );

		// Optional product data tab when configured via filter or product meta.
		add_filter( 'woocommerce_product_tabs', array( $this, 'register_product_tab' ), 30, 1 );
	}

	/**
	 * Enrich a WooCommerce product via an ApiClay gateway route.
	 *
	 * Filters the fetched data via `apiclay_wc_enrich_product_data` and fires
	 * `apiclay_wc_product_enriched` after persisting sanitized enrichment metadata.
	 *
	 * @param int    $product_id WooCommerce product post ID.
	 * @param string $vendor     ApiClay vendor slug.
	 * @param string $path       ApiClay route path.
	 * @param array  $args       Optional request arguments (method, query, body, cache_ttl).
	 * @return array|WP_Error
	 */
	public function enrich_product( $product_id, $vendor, $path, $args = array() ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'apiclay_wc_inactive', __( 'WooCommerce is not active.', 'apiclay' ) );
		}

		$product_id = absint( $product_id );
		if ( $product_id <= 0 ) {
			return new WP_Error( 'apiclay_invalid_product', __( 'Invalid WooCommerce product ID.', 'apiclay' ) );
		}

		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			return new WP_Error( 'apiclay_product_not_found', __( 'WooCommerce product not found.', 'apiclay' ) );
		}

		$default_query = array(
			'product_id' => $product_id,
			'sku'        => method_exists( $product, 'get_sku' ) ? (string) $product->get_sku() : '',
			'name'       => method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '',
		);

		$request_args = wp_parse_args(
			is_array( $args ) ? $args : array(),
			array(
				'method'    => 'GET',
				'query'     => $default_query,
				'cache_ttl' => $this->client->get_default_cache_ttl(),
			)
		);

		/**
		 * Filter the ApiClay request arguments before enriching a WooCommerce product.
		 *
		 * @param array  $request_args Request arguments passed to ApiClay_Client::request().
		 * @param int    $product_id   Product ID.
		 * @param object $product      WC_Product instance.
		 */
		$request_args = apply_filters( 'apiclay_wc_product_enrichment_request', $request_args, $product_id, $product );

		$response = $this->client->request( $vendor, $path, $request_args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! empty( $response['binary'] ) ) {
			return new WP_Error(
				'apiclay_binary_response',
				__( 'Binary file responses cannot be stored as WooCommerce product enrichment metadata.', 'apiclay' )
			);
		}

		/**
		 * Filter the enriched product data returned by ApiClay before saving it.
		 *
		 * @param mixed  $data       Decoded ApiClay response data.
		 * @param int    $product_id Product ID.
		 * @param object $product    WC_Product instance.
		 * @param array  $response   Full gateway response envelope.
		 */
		$enriched_data = apply_filters( 'apiclay_wc_enrich_product_data', $response['data'], $product_id, $product, $response );

		update_post_meta( $product_id, '_apiclay_product_enrichment', $enriched_data );
		update_post_meta( $product_id, '_apiclay_product_enrichment_updated', gmdate( 'c' ) );

		/**
		 * Fires after a WooCommerce product has been enriched with ApiClay data.
		 *
		 * @param int    $product_id    Product ID.
		 * @param mixed  $enriched_data Filtered enrichment payload.
		 * @param object $product       WC_Product instance.
		 */
		do_action( 'apiclay_wc_product_enriched', $product_id, $enriched_data, $product );

		return array(
			'product_id' => $product_id,
			'data'       => $enriched_data,
			'cached'     => ! empty( $response['cached'] ),
		);
	}

	/**
	 * Action callback for `apiclay_wc_enrich_product`.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $vendor     ApiClay vendor.
	 * @param string $path       ApiClay route path.
	 * @param array  $args       Optional request args.
	 * @return void
	 */
	public function handle_product_enrichment_action( $product_id, $vendor, $path, $args = array() ) {
		$this->enrich_product( $product_id, $vendor, $path, $args );
	}

	/**
	 * Opt-in WooCommerce order enrichment hook on `woocommerce_order_status_processing`.
	 *
	 * Does nothing unless a site explicitly returns a route array
	 * (`array( 'vendor' => '...', 'path' => '...', 'method' => 'POST' )`)
	 * from the `apiclay_wc_order_enrichment_route` filter.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array|WP_Error|null
	 */
	public function handle_order_enrichment( $order_id ) {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order ) {
			return null;
		}

		/**
		 * Return an ApiClay route definition to enable automatic order enrichment.
		 *
		 * Example: array( 'vendor' => 'riskapi', 'path' => 'score', 'method' => 'POST' )
		 *
		 * @param array  $route Empty by default (opt-in to protect credits).
		 * @param object $order WC_Order instance.
		 */
		$route = apply_filters( 'apiclay_wc_order_enrichment_route', array(), $order );
		if ( ! is_array( $route ) || empty( $route['vendor'] ) || empty( $route['path'] ) ) {
			return null;
		}

		$payload = array(
			'order_id'        => method_exists( $order, 'get_id' ) ? (int) $order->get_id() : absint( $order_id ),
			'currency'        => method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : '',
			'total'           => method_exists( $order, 'get_total' ) ? (string) $order->get_total() : '',
			'billing_country' => method_exists( $order, 'get_billing_country' ) ? (string) $order->get_billing_country() : '',
			'item_count'      => method_exists( $order, 'get_item_count' ) ? (int) $order->get_item_count() : 0,
		);

		/**
		 * Filter the minimal order payload sent to ApiClay (excludes sensitive PII by default).
		 *
		 * @param array  $payload Order payload.
		 * @param object $order   WC_Order instance.
		 */
		$payload = apply_filters( 'apiclay_wc_order_enrichment_payload', $payload, $order );

		$method = ! empty( $route['method'] ) ? (string) $route['method'] : 'POST';
		$args   = array(
			'method'    => $method,
			'cache_ttl' => 0,
		);

		if ( 'GET' === strtoupper( $method ) ) {
			$args['query'] = $payload;
		} else {
			$args['body'] = $payload;
		}

		$response = $this->client->request( (string) $route['vendor'], (string) $route['path'], $args );
		if ( is_wp_error( $response ) ) {
			/**
			 * Fires when an ApiClay order enrichment call fails.
			 *
			 * @param int      $order_id Order ID.
			 * @param WP_Error $response Error object.
			 * @param object   $order    WC_Order instance.
			 */
			do_action( 'apiclay_wc_order_enrichment_failed', absint( $order_id ), $response, $order );
			return $response;
		}
		if ( ! empty( $response['binary'] ) ) {
			$binary_err = new WP_Error(
				'apiclay_binary_response',
				__( 'Binary file responses cannot be stored as WooCommerce order enrichment metadata.', 'apiclay' )
			);
			do_action( 'apiclay_wc_order_enrichment_failed', absint( $order_id ), $binary_err, $order );
			return $binary_err;
		}

		/**
		 * Filter order enrichment result before storing on the WooCommerce order.
		 *
		 * @param mixed  $data     Decoded ApiClay response.
		 * @param int    $order_id Order ID.
		 * @param object $order    WC_Order instance.
		 */
		$enriched = apply_filters( 'apiclay_wc_order_enrichment_data', $response['data'], absint( $order_id ), $order );

		if ( method_exists( $order, 'update_meta_data' ) && method_exists( $order, 'save' ) ) {
			$order->update_meta_data( '_apiclay_order_enrichment', $enriched );
			$order->update_meta_data( '_apiclay_order_enrichment_updated', gmdate( 'c' ) );
			$order->save();
		} else {
			update_post_meta( absint( $order_id ), '_apiclay_order_enrichment', $enriched );
		}

		/**
		 * Fires after a WooCommerce order has been enriched via ApiClay.
		 *
		 * @param int    $order_id Order ID.
		 * @param mixed  $enriched Filtered enrichment data.
		 * @param object $order    WC_Order instance.
		 */
		do_action( 'apiclay_wc_order_enriched', absint( $order_id ), $enriched, $order );

		return $enriched;
	}

	/**
	 * Optionally register a WooCommerce product tab displaying ApiClay enrichment data.
	 *
	 * @param array $tabs Existing WooCommerce product tabs.
	 * @return array
	 */
	public function register_product_tab( $tabs ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return $tabs;
		}

		global $product;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return $tabs;
		}

		$product_id = absint( $product->get_id() );
		$config     = apply_filters(
			'apiclay_wc_product_tab_config',
			array(
				'vendor' => (string) get_post_meta( $product_id, '_apiclay_product_vendor', true ),
				'path'   => (string) get_post_meta( $product_id, '_apiclay_product_path', true ),
				'title'  => __( 'Live Specifications', 'apiclay' ),
			),
			$product
		);

		if ( empty( $config['vendor'] ) || empty( $config['path'] ) ) {
			return $tabs;
		}

		$tabs['apiclay_data'] = array(
			'title'    => esc_html( ! empty( $config['title'] ) ? $config['title'] : __( 'Live Specifications', 'apiclay' ) ),
			'priority' => 50,
			'callback' => array( $this, 'render_product_tab_content' ),
		);

		return $tabs;
	}

	/**
	 * Render the optional WooCommerce product tab with escaped ApiClay output.
	 *
	 * @return void
	 */
	public function render_product_tab_content() {
		global $product;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return;
		}

		$product_id = absint( $product->get_id() );
		$config     = apply_filters(
			'apiclay_wc_product_tab_config',
			array(
				'vendor' => (string) get_post_meta( $product_id, '_apiclay_product_vendor', true ),
				'path'   => (string) get_post_meta( $product_id, '_apiclay_product_path', true ),
				'field'  => (string) get_post_meta( $product_id, '_apiclay_product_field', true ),
			),
			$product
		);

		if ( empty( $config['vendor'] ) || empty( $config['path'] ) ) {
			return;
		}

		$response = $this->client->request(
			(string) $config['vendor'],
			(string) $config['path'],
			array(
				'method' => 'GET',
				'query'  => array(
					'sku'        => method_exists( $product, 'get_sku' ) ? (string) $product->get_sku() : '',
					'product_id' => $product_id,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p class="apiclay-error">' . esc_html( $response->get_error_message() ) . '</p>';
			}
			return;
		}

		if ( ! empty( $response['binary'] ) ) {
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p class="apiclay-error">' . esc_html__( 'Binary file responses cannot be rendered inline in a WooCommerce product tab.', 'apiclay' ) . '</p>';
			}
			return;
		}

		$value = $response['data'];
		if ( ! empty( $config['field'] ) ) {
			$value = ApiClay_Client::extract_field( $value, (string) $config['field'] );
		}

		if ( is_scalar( $value ) ) {
			echo '<div class="apiclay-wc-tab-output">' . nl2br( esc_html( (string) $value ) ) . '</div>';
		} else {
			echo '<pre class="apiclay-wc-tab-output apiclay-json"><code>' . esc_html( (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</code></pre>';
		}
	}
}
