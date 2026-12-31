<?php
/**
 * ApiClay shortcodes: [apiclay], [apiclay_extract], and [apiclay_widget].
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and renders ApiClay shortcodes with strict escaping and zero secret leaks.
 */
class ApiClay_Shortcodes {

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
	 * Register shortcodes and frontend asset registrations.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_assets' ) );
		add_shortcode( 'apiclay', array( $this, 'render_gateway_shortcode' ) );
		add_shortcode( 'apiclay_extract', array( $this, 'render_extract_shortcode' ) );
		add_shortcode( 'apiclay_widget', array( $this, 'render_widget_shortcode' ) );
	}

	/**
	 * Register frontend widget script and styles (enqueued on demand only).
	 *
	 * @return void
	 */
	public function register_frontend_assets() {
		wp_register_style(
			'apiclay-widget',
			APICLAY_PLUGIN_URL . 'assets/css/widget.css',
			array(),
			APICLAY_VERSION
		);

		wp_register_script(
			'apiclay-web-sdk',
			APICLAY_PLUGIN_URL . 'assets/js/vendor/apiclay-web.js',
			array(),
			APICLAY_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_register_script(
			'apiclay-client-widget',
			APICLAY_PLUGIN_URL . 'assets/js/client-app-widget.js',
			array( 'apiclay-web-sdk' ),
			APICLAY_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Shortcode: [apiclay vendor="..." path="..." method="GET" query="..." body='{}' cache="300" field="..."]
	 *
	 * Executes server-side via ApiClay_Client so the secret API key never reaches the browser.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Escaped HTML output.
	 */
	public function render_gateway_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'vendor'   => '',
				'path'     => '',
				'method'   => 'GET',
				'query'    => '',
				'body'     => '',
				'cache'    => '',
				'field'    => '',
				'fallback' => '',
				'class'    => '',
			),
			is_array( $atts ) ? $atts : array(),
			'apiclay'
		);

		$cache_ttl    = '' === trim( (string) $atts['cache'] ) ? null : absint( $atts['cache'] );
		$request_body = null;
		$raw_body     = trim( (string) $atts['body'] );
		if ( '' !== $raw_body ) {
			$decoded_body = json_decode( $raw_body, true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded_body ) ) {
				return $this->render_error_output(
					new WP_Error( 'apiclay_invalid_body', __( 'Request body must be valid JSON.', 'apiclay' ) ),
					(string) $atts['fallback']
				);
			}
			$request_body = $decoded_body;
		}

		$response = $this->client->request(
			(string) $atts['vendor'],
			(string) $atts['path'],
			array(
				'method'    => (string) $atts['method'],
				'query'     => (string) $atts['query'],
				'body'      => $request_body,
				'cache_ttl' => $cache_ttl,
				'page_view' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->render_error_output( $response, (string) $atts['fallback'] );
		}

		if ( ! empty( $response['binary'] ) ) {
			return $this->render_binary_notice( $response, (string) $atts['fallback'] );
		}

		$value = $response['data'];
		$field = trim( (string) $atts['field'] );
		if ( '' !== $field ) {
			$value = ApiClay_Client::extract_field( $value, $field );
			if ( null === $value ) {
				return $this->render_fallback_or_empty( (string) $atts['fallback'] );
			}
		}

		wp_enqueue_style( 'apiclay-widget' );

		return $this->format_value_html( $value, 'apiclay-output ' . $this->sanitize_css_classes( (string) $atts['class'] ) );
	}

	/**
	 * Shortcode: [apiclay_extract url="..." format="markdown" render="auto" selector="" cache="3600"]
	 *
	 * Executes server-side against /v1/api/apiclay/extract.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Escaped HTML output.
	 */
	public function render_extract_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'url'      => '',
				'format'   => 'markdown',
				'render'   => 'auto',
				'selector' => '',
				'cache'    => '3600',
				'fallback' => '',
				'class'    => '',
			),
			is_array( $atts ) ? $atts : array(),
			'apiclay_extract'
		);

		$cache_ttl = '' === trim( (string) $atts['cache'] ) ? 3600 : absint( $atts['cache'] );

		$response = $this->client->extract(
			(string) $atts['url'],
			array(
				'format'    => (string) $atts['format'],
				'render'    => (string) $atts['render'],
				'selector'  => (string) $atts['selector'],
				'cache_ttl' => $cache_ttl,
				'page_view' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->render_error_output( $response, (string) $atts['fallback'] );
		}

		if ( ! empty( $response['binary'] ) ) {
			return $this->render_binary_notice( $response, (string) $atts['fallback'] );
		}

		wp_enqueue_style( 'apiclay-widget' );

		$normalized_format = ApiClay_Client::normalize_extract_format( (string) $atts['format'] );
		$extra_class       = 'apiclay-extract-output ' . $this->sanitize_css_classes( (string) $atts['class'] );

		if ( ! is_wp_error( $normalized_format ) && 'markdown' === $normalized_format && is_string( $response['data'] ) ) {
			$safe_html = self::markdown_to_safe_html( $response['data'] );
			return '<div class="' . esc_attr( trim( $extra_class ) ) . '">' . $safe_html . '</div>';
		}

		if ( ! is_wp_error( $normalized_format ) && 'links' === $normalized_format && is_array( $response['data'] ) ) {
			return $this->render_links_html( $response['data'], trim( $extra_class ) );
		}

		return $this->format_value_html( $response['data'], trim( $extra_class ) );
	}

	/**
	 * Shortcode: [apiclay_widget app_id="..." route="..." method="GET" params='{}' field="..." title=""]
	 *
	 * Browser-safe Client Apps widget using ONLY a public App ID (app_...).
	 * Secret API keys (apiclay_*) are explicitly rejected and never rendered.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string Escaped HTML widget container.
	 */
	public function render_widget_shortcode( $atts ) {
		// A widget saved in ApiClay > Widgets. Attributes written in the shortcode come first.
		$saved    = null;
		$saved_id = is_array( $atts ) && isset( $atts['id'] ) ? sanitize_key( (string) $atts['id'] ) : '';
		if ( '' !== $saved_id ) {
			$saved = ApiClay_Widgets::get( $saved_id );
			if ( null === $saved ) {
				return $this->render_error_output( new WP_Error( 'apiclay_widget_deleted', __( 'This ApiClay widget was deleted. Choose another one in ApiClay > Widgets.', 'apiclay' ) ), '' );
			}
			$atts = array_merge(
				array(
					'route'    => $saved['route'],
					'method'   => $saved['method'],
					'params'   => (string) wp_json_encode( $saved['params'] ),
					'field'    => $saved['field'],
					'title'    => $saved['title'],
					'template' => $saved['mode'],
					'refresh'  => (string) $saved['refresh'],
				),
				$atts
			);
		}
		$atts = shortcode_atts(
			array(
				'app_id'   => '',
				'route'    => '',
				'method'   => 'GET',
				'params'   => '{}',
				'field'    => '',
				'title'    => '',
				'template' => 'auto',
				'refresh'  => '0',
				'class'    => '',
			),
			is_array( $atts ) ? $atts : array(),
			'apiclay_widget'
		);

		$raw_app_id = trim( (string) $atts['app_id'] );
		if ( '' === $raw_app_id ) {
			$raw_app_id = $this->client->get_client_app_id();
		}

		$app_id = ApiClay_Client::sanitize_app_id( $raw_app_id );
		if ( is_wp_error( $app_id ) ) {
			return $this->render_error_output( $app_id, '' );
		}

		$route = ApiClay_Client::sanitize_full_route( (string) $atts['route'] );
		if ( is_wp_error( $route ) ) {
			return $this->render_error_output( $route, '' );
		}
		if ( 0 === stripos( $route, 'apiclay/' ) ) {
			return $this->render_error_output(
				new WP_Error(
					'apiclay_client_app_vendor_only',
					__( 'Client App widgets can call vendor APIs only. Platform routes such as apiclay/extract require server-side [apiclay_extract].', 'apiclay' )
				),
				''
			);
		}

		$method = ApiClay_Client::sanitize_method( (string) $atts['method'] );
		if ( is_wp_error( $method ) ) {
			return $this->render_error_output( $method, '' );
		}

		$decoded_params = json_decode( (string) $atts['params'], true );
		$clean_params   = array();
		if ( is_array( $decoded_params ) && ! empty( $decoded_params ) && array_keys( $decoded_params ) !== range( 0, count( $decoded_params ) - 1 ) ) {
			$clean_params = $decoded_params;
		}
		$encoded_params = empty( $clean_params ) ? '{}' : (string) wp_json_encode( $clean_params );

		$template = sanitize_key( (string) $atts['template'] );
		if ( ! in_array( $template, array( 'auto', 'text', 'list', 'json', 'kv', 'template' ), true ) ) {
			$template = 'auto';
		}

		$refresh = absint( $atts['refresh'] );
		if ( $refresh > 0 && $refresh < 10 ) {
			$refresh = 10;
		}

		wp_enqueue_style( 'apiclay-widget' );
		wp_enqueue_script( 'apiclay-client-widget' );

		$classes = trim( 'apiclay-widget ' . $this->sanitize_css_classes( (string) $atts['class'] ) );
		$title   = sanitize_text_field( (string) $atts['title'] );
		$field   = sanitize_text_field( (string) $atts['field'] );

		$html = sprintf(
			'<div class="%s" data-apiclay-base-url="%s" data-apiclay-app-id="%s" data-apiclay-route="%s" data-apiclay-method="%s" data-apiclay-params="%s" data-apiclay-field="%s" data-apiclay-template="%s" data-apiclay-refresh="%d" data-apiclay-version="%s"%s>',
			esc_attr( $classes ),
			esc_attr( $this->client->get_gateway_url() ),
			esc_attr( $app_id ),
			esc_attr( $route ),
			esc_attr( $method ),
			esc_attr( $encoded_params ),
			esc_attr( $field ),
			esc_attr( $template ),
			$refresh,
			esc_attr( APICLAY_VERSION ),
			$this->saved_widget_attributes( $saved )
		);

		if ( '' !== $title ) {
			$html .= '<h3 class="apiclay-widget-title">' . esc_html( $title ) . '</h3>';
		}

		$html .= '<div class="apiclay-widget-body" aria-live="polite"><span class="apiclay-widget-loading">' . esc_html( $saved && '' !== $saved['loading'] ? $saved['loading'] : __( 'Loading…', 'apiclay' ) ) . '</span></div>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * The owner's own words of a saved widget, as escaped HTML attributes.
	 *
	 * @param array|null $saved Saved widget.
	 * @return string
	 */
	private function saved_widget_attributes( $saved ) {
		$out = '';
		foreach ( $saved ? array( 'template' => 'text', 'empty' => 'empty', 'error' => 'error' ) : array() as $key => $name ) {
			if ( '' !== $saved[ $key ] ) {
				$out .= ' data-apiclay-' . $name . '="' . esc_attr( $saved[ $key ] ) . '"';
			}
		}
		return $out;
	}

	/**
	 * Render a scalar, list, or structured value safely as escaped HTML.
	 *
	 * @param mixed  $value Value to render.
	 * @param string $class Wrapper CSS classes.
	 * @return string
	 */
	public function format_value_html( $value, $class = 'apiclay-output' ) {
		$class = trim( (string) $class );

		if ( is_bool( $value ) ) {
			return '<span class="' . esc_attr( $class ) . '">' . esc_html( $value ? 'true' : 'false' ) . '</span>';
		}

		if ( is_scalar( $value ) ) {
			return '<div class="' . esc_attr( $class ) . '">' . nl2br( esc_html( (string) $value ) ) . '</div>';
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			$pretty = wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			return '<pre class="' . esc_attr( $class . ' apiclay-json' ) . '"><code>' . esc_html( (string) $pretty ) . '</code></pre>';
		}

		return '';
	}

	/**
	 * Render extracted links array cleanly as an HTML list.
	 *
	 * @param array  $links Extracted link records.
	 * @param string $class Wrapper CSS classes.
	 * @return string
	 */
	private function render_links_html( $links, $class ) {
		$items = isset( $links['links'] ) && is_array( $links['links'] ) ? $links['links'] : $links;
		$html  = '<ul class="' . esc_attr( $class . ' apiclay-links-list' ) . '">';
		$count = 0;

		foreach ( $items as $item ) {
			if ( is_array( $item ) && ! empty( $item['href'] ) ) {
				$href = esc_url( (string) $item['href'] );
				if ( '' === $href ) {
					continue;
				}
				$label = ! empty( $item['text'] ) ? (string) $item['text'] : $href;
				$html .= '<li><a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a></li>';
				$count++;
			} elseif ( is_string( $item ) ) {
				$href = esc_url( $item );
				if ( '' !== $href ) {
					$html .= '<li><a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . esc_html( $href ) . '</a></li>';
					$count++;
				}
			}
		}

		$html .= '</ul>';
		if ( 0 === $count ) {
			return $this->format_value_html( $links, $class );
		}
		return $html;
	}

	/**
	 * Convert Markdown text to safe, sanitized HTML (wp_kses_post enforced).
	 *
	 * @param string $markdown Markdown text.
	 * @return string Safe HTML.
	 */
	public static function markdown_to_safe_html( $markdown ) {
		$lines  = preg_split( '/\r\n|\r|\n/', (string) $markdown );
		$html   = array();
		$in_ul  = false;
		$in_pre = false;
		$code   = array();

		foreach ( $lines as $line ) {
			$trimmed = trim( $line );

			if ( 0 === strpos( $trimmed, '```' ) ) {
				if ( $in_ul ) {
					$html[] = '</ul>';
					$in_ul  = false;
				}
				if ( $in_pre ) {
					$html[] = '<pre><code>' . esc_html( implode( "\n", $code ) ) . '</code></pre>';
					$code   = array();
					$in_pre = false;
				} else {
					$in_pre = true;
				}
				continue;
			}

			if ( $in_pre ) {
				$code[] = $line;
				continue;
			}

			if ( '' === $trimmed ) {
				if ( $in_ul ) {
					$html[] = '</ul>';
					$in_ul  = false;
				}
				continue;
			}

			if ( preg_match( '/^(#{1,6})\s+(.+)$/', $trimmed, $m ) ) {
				if ( $in_ul ) {
					$html[] = '</ul>';
					$in_ul  = false;
				}
				$level  = min( 6, max( 1, strlen( $m[1] ) ) );
				$html[] = sprintf( '<h%d>%s</h%d>', $level, self::format_inline_markdown( $m[2] ), $level );
				continue;
			}

			if ( preg_match( '/^[-*+]\s+(.+)$/', $trimmed, $m ) ) {
				if ( ! $in_ul ) {
					$html[] = '<ul>';
					$in_ul  = true;
				}
				$html[] = '<li>' . self::format_inline_markdown( $m[1] ) . '</li>';
				continue;
			}

			if ( $in_ul ) {
				$html[] = '</ul>';
				$in_ul  = false;
			}
			$html[] = '<p>' . self::format_inline_markdown( $trimmed ) . '</p>';
		}

		if ( $in_ul ) {
			$html[] = '</ul>';
		}
		if ( $in_pre ) {
			$html[] = '<pre><code>' . esc_html( implode( "\n", $code ) ) . '</code></pre>';
		}

		return wp_kses_post( implode( "\n", $html ) );
	}

	/**
	 * Escape text and apply minimal safe inline Markdown (links, bold, inline code).
	 *
	 * @param string $text Raw inline text.
	 * @return string Escaped inline HTML.
	 */
	private static function format_inline_markdown( $text ) {
		$escaped = esc_html( $text );

		// Inline code: `code`
		$escaped = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $escaped );

		// Bold: **text**
		$escaped = preg_replace( '/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped );

		// Safe http/https links: [label](url)
		$escaped = preg_replace_callback(
			'/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/i',
			static function ( $m ) {
				$url = esc_url( html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $url ) {
					return $m[1];
				}
				return '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">' . $m[1] . '</a>';
			},
			$escaped
		);

		return (string) $escaped;
	}

	/**
	 * Render a safe notice when a shortcode receives a binary file (image, PDF, octet-stream)
	 * instead of garbling raw bytes as inline HTML text.
	 *
	 * @param array  $response Gateway client response envelope.
	 * @param string $fallback Optional visitor fallback text.
	 * @return string
	 */
	private function render_binary_notice( $response, $fallback ) {
		$raw_type = isset( $response['content_type'] ) ? trim( (string) $response['content_type'] ) : '';
		$ctype    = '' !== $raw_type ? trim( (string) explode( ';', $raw_type )[0] ) : 'application/octet-stream';
		$size     = isset( $response['size_bytes'] ) ? (int) $response['size_bytes'] : strlen( isset( $response['raw'] ) ? (string) $response['raw'] : '' );
		return $this->render_error_output(
			new WP_Error(
				'apiclay_binary_response',
				sprintf(
					/* translators: 1: MIME media type, 2: size in bytes. */
					__( 'Received a binary file response (%1$s, %2$d bytes), which cannot be rendered inline as text.', 'apiclay' ),
					$ctype,
					$size
				)
			),
			$fallback
		);
	}

	/**
	 * Render safe fallback or administrator-only error notice.
	 *
	 * @param WP_Error $error    Error object.
	 * @param string   $fallback Optional visitor fallback text.
	 * @return string
	 */
	private function render_error_output( WP_Error $error, $fallback ) {
		if ( current_user_can( 'manage_options' ) ) {
			return '<div class="apiclay-error" role="alert">' . esc_html( $error->get_error_message() ) . '</div>';
		}
		return $this->render_fallback_or_empty( $fallback );
	}

	/**
	 * Render fallback text when present, otherwise empty string.
	 *
	 * @param string $fallback Fallback text.
	 * @return string
	 */
	private function render_fallback_or_empty( $fallback ) {
		$fallback = trim( $fallback );
		if ( '' === $fallback ) {
			return '';
		}
		return '<span class="apiclay-fallback">' . esc_html( $fallback ) . '</span>';
	}

	/**
	 * Sanitize space-separated CSS class names.
	 *
	 * @param string $classes Raw class string.
	 * @return string
	 */
	private function sanitize_css_classes( $classes ) {
		$parts = preg_split( '/\s+/', trim( $classes ) );
		$clean = array();
		foreach ( $parts as $part ) {
			$cls = sanitize_html_class( $part );
			if ( '' !== $cls ) {
				$clean[] = $cls;
			}
		}
		return implode( ' ', $clean );
	}
}
