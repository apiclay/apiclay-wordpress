<?php
/**
 * ApiClay Gutenberg block registration and server-side render callback.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the apiclay/data-block Gutenberg block.
 */
class ApiClay_Blocks {

	/**
	 * Gateway client instance.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Shortcode renderer reused for consistent escaping and formatting.
	 *
	 * @var ApiClay_Shortcodes
	 */
	private $shortcodes;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client     $client     Gateway client.
	 * @param ApiClay_Shortcodes $shortcodes Shortcodes handler.
	 */
	public function __construct( ApiClay_Client $client, ApiClay_Shortcodes $shortcodes ) {
		$this->client     = $client;
		$this->shortcodes = $shortcodes;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'init', array( $this, 'register_blocks' ) );
	}

	/**
	 * Register the Gutenberg block from blocks/apiclay-data/block.json.
	 *
	 * @return void
	 */
	public function register_blocks() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		register_block_type(
			APICLAY_PLUGIN_DIR . 'blocks/apiclay-data',
			array(
				'render_callback' => array( $this, 'render_data_block' ),
			)
		);
	}

	/**
	 * Server-side render callback for apiclay/data-block.
	 *
	 * Supports three modes:
	 * - gateway: server-side call to /v1/api/<vendor>/<path>
	 * - extract: server-side call to /v1/api/apiclay/extract
	 * - client_app: browser-safe Client Apps widget (public app_* ID only)
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $content    Inner block content (unused).
	 * @return string Escaped HTML output.
	 */
	public function render_data_block( $attributes, $content = '' ) {
		$attrs = wp_parse_args(
			is_array( $attributes ) ? $attributes : array(),
			array(
				'mode'          => 'gateway',
				'vendor'        => '',
				'path'          => '',
				'method'        => 'GET',
				'query'         => '',
				'body'          => '',
				'field'         => '',
				'cacheTtl'      => 300,
				'extractUrl'    => '',
				'extractFormat' => 'markdown',
				'extractRender' => 'auto',
				'selector'      => '',
				'appId'         => '',
				'widgetRoute'   => '',
				'widgetParams'  => '{}',
				'widgetTitle'   => '',
				'widgetId'      => '',
				'fallback'      => '',
			)
		);

		$mode       = sanitize_key( (string) $attrs['mode'] );
		$is_preview = defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' );
		$inner_html = '';

		// A preview in the editor makes a paid call with the site's API key, so it is for Editors and above.
		if ( $is_preview && 'client_app' !== $mode && ! current_user_can( 'edit_others_posts' ) ) {
			return $this->render_placeholder(
				true,
				__( 'Only Editors and Administrators can run a live preview, because it uses the ApiClay credits of this site. Visitors will see the result on the published page.', 'apiclay' )
			);
		}

		if ( 'extract' === $mode ) {
			$url = trim( (string) $attrs['extractUrl'] );
			if ( '' === $url ) {
				$inner_html = $this->render_placeholder(
					$is_preview,
					__( 'Enter a target URL in the ApiClay Data block settings to extract content.', 'apiclay' )
				);
			} else {
				$inner_html = $this->shortcodes->render_extract_shortcode(
					array(
						'url'      => $url,
						'format'   => (string) $attrs['extractFormat'],
						'render'   => (string) $attrs['extractRender'],
						'selector' => (string) $attrs['selector'],
						'cache'    => (string) absint( $attrs['cacheTtl'] ),
						'fallback' => (string) $attrs['fallback'],
					)
				);
			}
		} elseif ( 'client_app' === $mode ) {
			$route    = trim( (string) $attrs['widgetRoute'] );
			$saved_id = sanitize_key( (string) $attrs['widgetId'] );
			if ( '' !== $saved_id ) {
				$saved_atts = array( 'id' => $saved_id );
				if ( '' !== trim( (string) $attrs['widgetTitle'] ) ) {
					$saved_atts['title'] = (string) $attrs['widgetTitle'];
				}
				$inner_html = $this->shortcodes->render_widget_shortcode( $saved_atts );
			} elseif ( '' === $route ) {
				$inner_html = $this->render_placeholder(
					$is_preview,
					__( 'Enter a Client App route (vendor/path) in the block settings.', 'apiclay' )
				);
			} else {
				$inner_html = $this->shortcodes->render_widget_shortcode(
					array(
						'app_id' => (string) $attrs['appId'],
						'route'  => $route,
						'method' => (string) $attrs['method'],
						'params' => (string) $attrs['widgetParams'],
						'field'  => (string) $attrs['field'],
						'title'  => (string) $attrs['widgetTitle'],
					)
				);
			}
		} else {
			$vendor = trim( (string) $attrs['vendor'] );
			$path   = trim( (string) $attrs['path'] );
			if ( '' === $vendor || '' === $path ) {
				$inner_html = $this->render_placeholder(
					$is_preview,
					__( 'Configure an ApiClay vendor and path in the block settings sidebar.', 'apiclay' )
				);
			} else {
				$gateway_method = strtoupper( trim( (string) $attrs['method'] ) );
				$gateway_body   = ( 'GET' === $gateway_method || 'HEAD' === $gateway_method )
					? ''
					: (string) $attrs['body'];

				$inner_html = $this->shortcodes->render_gateway_shortcode(
					array(
						'vendor'   => $vendor,
						'path'     => $path,
						'method'   => $gateway_method,
						'query'    => (string) $attrs['query'],
						'body'     => $gateway_body,
						'field'    => (string) $attrs['field'],
						'cache'    => (string) absint( $attrs['cacheTtl'] ),
						'fallback' => (string) $attrs['fallback'],
					)
				);
			}
		}

		if ( '' === $inner_html ) {
			return '';
		}

		$wrapper_attributes = function_exists( 'get_block_wrapper_attributes' )
			? get_block_wrapper_attributes( array( 'class' => 'apiclay-block apiclay-block--' . esc_attr( $mode ) ) )
			: 'class="wp-block-apiclay-data-block apiclay-block apiclay-block--' . esc_attr( $mode ) . '"';

		return '<div ' . $wrapper_attributes . '>' . $inner_html . '</div>';
	}

	/**
	 * Render a non-billed editor placeholder when required settings are still blank.
	 *
	 * @param bool   $is_preview Whether rendering inside the block editor preview.
	 * @param string $message    Helpful configuration message.
	 * @return string
	 */
	private function render_placeholder( $is_preview, $message ) {
		if ( ! $is_preview && ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return '<div class="apiclay-block-placeholder">' . esc_html( $message ) . '</div>';
	}
}
