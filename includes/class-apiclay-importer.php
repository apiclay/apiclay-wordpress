<?php
/**
 * ApiClay URL-to-Draft Post Importer admin tool.
 *
 * Extracts any public webpage through https://api.apiclay.com/v1/api/apiclay/extract
 * and creates a sanitized WordPress draft post with nonce and edit_others_posts checks.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin tool for extracting webpages into WordPress draft posts.
 */
class ApiClay_Importer {

	/**
	 * Gateway client instance.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Last import status notice for rendering in the current request.
	 *
	 * @var array|null
	 */
	private $notice = null;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client $client Gateway client.
	 */
	public function __construct( ApiClay_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Register WordPress admin hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'register_submenu' ), 20 );
		add_action( 'admin_init', array( $this, 'maybe_handle_post_request' ) );
	}

	/**
	 * Register the URL Importer submenu page under ApiClay (capability: edit_others_posts, Editors and above).
	 *
	 * @return void
	 */
	public function register_submenu() {
		add_submenu_page(
			'apiclay',
			__( 'Extract URL to Draft Post', 'apiclay' ),
			__( 'URL Importer', 'apiclay' ),
			'edit_others_posts',
			'apiclay-importer',
			array( $this, 'render_importer_page' )
		);
	}

	/**
	 * Handle form POST on the URL Importer admin page with nonce and capability checks.
	 *
	 * @return void
	 */
	public function maybe_handle_post_request() {
		if ( ! isset( $_POST['apiclay_import_submit'] ) ) {
			return;
		}

		check_admin_referer( 'apiclay_import_url', 'apiclay_import_nonce' );

		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'You do not have permission to import posts.', 'apiclay' ), 403 );
		}

		$result = $this->import_url_to_draft(
			array(
				'url'         => isset( $_POST['apiclay_url'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_url'] ) ) : '',
				'title'       => isset( $_POST['apiclay_post_title'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_post_title'] ) ) : '',
				'format'      => isset( $_POST['apiclay_format'] ) ? sanitize_key( wp_unslash( $_POST['apiclay_format'] ) ) : 'markdown',
				'render'      => isset( $_POST['apiclay_render'] ) ? sanitize_key( wp_unslash( $_POST['apiclay_render'] ) ) : 'auto',
				'selector'    => isset( $_POST['apiclay_selector'] ) ? sanitize_text_field( wp_unslash( $_POST['apiclay_selector'] ) ) : '',
				'post_type'   => isset( $_POST['apiclay_post_type'] ) ? sanitize_key( wp_unslash( $_POST['apiclay_post_type'] ) ) : 'post',
				'post_status' => isset( $_POST['apiclay_post_status'] ) ? sanitize_key( wp_unslash( $_POST['apiclay_post_status'] ) ) : 'draft',
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->notice = array(
				'type'    => 'error',
				'message' => $result->get_error_message(),
			);
			return;
		}

		// Redirect so that reloading the page does not import (and pay for) the same URL again.
		set_transient(
			'apiclay_import_notice_' . get_current_user_id(),
			array(
				'type'    => 'success',
				'message' => __( 'Draft post created successfully from extracted URL.', 'apiclay' ),
				'post_id' => $result['post_id'],
				'title'   => $result['title'],
			),
			60
		);
		wp_safe_redirect( admin_url( 'admin.php?page=apiclay-importer' ) );
		exit;
	}

	/**
	 * Extract a URL through ApiClay and insert a sanitized draft post.
	 *
	 * @param array $input Import parameters: url, title, format, render, selector, post_type, post_status.
	 * @return array|WP_Error
	 */
	public function import_url_to_draft( $input ) {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return new WP_Error( 'apiclay_forbidden', __( 'You do not have permission to create draft posts.', 'apiclay' ) );
		}

		$input = wp_parse_args(
			is_array( $input ) ? $input : array(),
			array(
				'url'         => '',
				'title'       => '',
				'format'      => 'markdown',
				'render'      => 'auto',
				'selector'    => '',
				'post_type'   => 'post',
				'post_status' => 'draft',
			)
		);

		$clean_url = ApiClay_Client::sanitize_extract_url( (string) $input['url'] );
		if ( is_wp_error( $clean_url ) ) {
			return $clean_url;
		}

		$format = ApiClay_Client::normalize_extract_format( (string) $input['format'] );
		if ( is_wp_error( $format ) ) {
			return $format;
		}

		$render = ApiClay_Client::sanitize_render_mode( (string) $input['render'] );
		if ( is_wp_error( $render ) ) {
			return $render;
		}

		$post_type = sanitize_key( (string) $input['post_type'] );
		$allowed_types = $this->get_importable_post_types();
		if ( ! isset( $allowed_types[ $post_type ] ) ) {
			$post_type = 'post';
		}

		$post_type_obj = get_post_type_object( $post_type );
		if ( $post_type_obj && isset( $post_type_obj->cap->create_posts ) && ! current_user_can( $post_type_obj->cap->create_posts ) ) {
			return new WP_Error( 'apiclay_forbidden_post_type', __( 'You do not have permission to create posts of the selected type.', 'apiclay' ) );
		}

		$post_status = sanitize_key( (string) $input['post_status'] );
		if ( ! in_array( $post_status, array( 'draft', 'pending' ), true ) ) {
			$post_status = 'draft';
		}

		$response = $this->client->extract(
			$clean_url,
			array(
				'format'    => $format,
				'render'    => $render,
				'selector'  => trim( (string) $input['selector'] ),
				'cache_ttl' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( ! empty( $response['binary'] ) ) {
			return new WP_Error(
				'apiclay_binary_response',
				__( 'The extracted response is a binary file and cannot be imported as a text draft post. Choose a text format such as Markdown or Visible text.', 'apiclay' )
			);
		}

		$extracted_title = sanitize_text_field( (string) $input['title'] );
		$post_content    = $this->build_post_content( $response['data'], $format, $clean_url, $extracted_title );

		if ( '' === $extracted_title ) {
			$parsed_host     = wp_parse_url( $clean_url, PHP_URL_HOST );
			$extracted_title = sprintf(
				/* translators: %s: source webpage hostname. */
				__( 'Imported from %s', 'apiclay' ),
				$parsed_host ? $parsed_host : $clean_url
			);
		}

		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_title'   => $extracted_title,
					'post_content' => $post_content,
					'post_status'  => $post_status,
					'post_type'    => $post_type,
					'post_author'  => get_current_user_id(),
				)
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, '_apiclay_source_url', $clean_url );
		update_post_meta( $post_id, '_apiclay_extract_format', $format );
		update_post_meta( $post_id, '_apiclay_imported_at', gmdate( 'c' ) );

		return array(
			'post_id' => (int) $post_id,
			'title'   => $extracted_title,
			'status'  => $post_status,
			'url'     => $clean_url,
		);
	}

	/**
	 * Convert extracted gateway data into sanitized Gutenberg block markup.
	 *
	 * @param mixed  $data            Decoded gateway payload.
	 * @param string $format          Normalized X-ApiClay-Html format.
	 * @param string $source_url      Source webpage URL.
	 * @param string $extracted_title Title passed by reference; filled from H1 if blank.
	 * @return string Sanitized post_content.
	 */
	public function build_post_content( $data, $format, $source_url, &$extracted_title ) {
		$blocks = array();

		if ( 'markdown' === $format && is_string( $data ) ) {
			$blocks = self::markdown_to_blocks( $data, $extracted_title );
		} elseif ( is_string( $data ) ) {
			$paragraphs = preg_split( '/\r?\n\r?\n+/', trim( $data ) );
			foreach ( $paragraphs as $para ) {
				$clean_para = trim( $para );
				if ( '' !== $clean_para ) {
					$blocks[] = "<!-- wp:paragraph -->\n<p>" . self::escape_text( $clean_para ) . "</p>\n<!-- /wp:paragraph -->";
				}
			}
		} else {
			if ( '' === $extracted_title && is_array( $data ) && ! empty( $data['title'] ) && is_string( $data['title'] ) ) {
				$extracted_title = sanitize_text_field( $data['title'] );
			}
			$json     = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$blocks[] = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . self::escape_text( (string) $json ) . "</code></pre>\n<!-- /wp:code -->";
		}

		$attribution_inner = wp_kses_post(
			sprintf(
				'<p class="apiclay-import-attribution">%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
				esc_html__( 'Source:', 'apiclay' ),
				esc_url( $source_url ),
				esc_html( $source_url )
			)
		);
		$blocks[]          = "<!-- wp:paragraph {\"className\":\"apiclay-import-attribution\"} -->\n" . $attribution_inner . "\n<!-- /wp:paragraph -->";

		// Each block's inner HTML is escaped/sanitized individually so Gutenberg
		// block comment delimiters (<!-- wp:... -->) remain intact.
		return implode( "\n\n", $blocks );
	}

	/**
	 * Convert Markdown text into clean, escaped WordPress Gutenberg blocks.
	 *
	 * Supports what ApiClay's Markdown contains: headings, paragraphs, lists (nested items
	 * are flattened), quotes, code, images, links, bold, italic, and strikethrough.
	 *
	 * @param string $markdown        Markdown content.
	 * @param string $extracted_title Title passed by reference; populated from first H1 if empty.
	 * @return array List of Gutenberg block HTML strings.
	 */
	public static function markdown_to_blocks( $markdown, &$extracted_title ) {
		$lines       = preg_split( '/\r\n|\r|\n/', (string) $markdown );
		$blocks      = array();
		$para_buf    = array();
		$quote_buf   = array();
		$list_buf    = array();
		$list_start  = 0; // 0 for a bullet list, otherwise the first number.
		$code_buf    = array();
		$code_fence  = '';
		$code_indent = 0;
		$after_blank = true;

		$flush = static function () use ( &$para_buf, &$quote_buf, &$list_buf, &$list_start, &$blocks ) {
			if ( ! empty( $para_buf ) ) {
				$blocks[] = self::paragraph_block( implode( "\n", $para_buf ) );
				$para_buf = array();
			}
			if ( ! empty( $quote_buf ) ) {
				$no_title  = '-'; // A heading inside a quote is never the post title.
				$inner     = implode( "\n\n", self::markdown_to_blocks( implode( "\n", $quote_buf ), $no_title ) );
				$quote_buf = array();
				if ( '' !== $inner ) {
					$blocks[] = "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">" . $inner . "</blockquote>\n<!-- /wp:quote -->";
				}
			}
			if ( ! empty( $list_buf ) ) {
				$items = array();
				foreach ( $list_buf as $item ) {
					$items[] = "<!-- wp:list-item -->\n<li>" . self::inline_html( $item ) . "</li>\n<!-- /wp:list-item -->";
				}
				$open = '<!-- wp:list -->' . "\n" . '<ul class="wp-block-list">';
				if ( 1 === $list_start ) {
					$open = '<!-- wp:list {"ordered":true} -->' . "\n" . '<ol class="wp-block-list">';
				} elseif ( $list_start > 1 ) {
					$open = sprintf( '<!-- wp:list {"ordered":true,"start":%1$d} -->' . "\n" . '<ol start="%1$d" class="wp-block-list">', $list_start );
				}
				$blocks[] = $open . implode( "\n\n", $items ) . ( $list_start ? '</ol>' : '</ul>' ) . "\n<!-- /wp:list -->";
				$list_buf = array();
			}
		};

		foreach ( $lines as $line ) {
			$trimmed     = trim( $line );
			$indent      = strlen( $line ) - strlen( ltrim( $line ) );
			$was_gap     = $after_blank;
			$after_blank = ( '' === $trimmed );

			if ( '' !== $code_fence ) {
				if ( preg_match( '/^`{3,}$/', $trimmed ) && strlen( $trimmed ) >= strlen( $code_fence ) ) {
					$blocks[]   = self::code_block( $code_buf );
					$code_buf   = array();
					$code_fence = '';
				} else {
					// Code inside a list item carries the item's indentation.
					$code_buf[] = substr( $line, min( $indent, $code_indent ) );
				}
				continue;
			}

			if ( '' !== $trimmed && '>' === $trimmed[0] ) {
				if ( empty( $quote_buf ) ) {
					$flush();
				}
				$quoted = substr( $trimmed, 1 );
				if ( '' !== $quoted && ' ' === $quoted[0] ) {
					$quoted = substr( $quoted, 1 );
				}
				if ( 0 === strpos( ltrim( $quoted ), '>' ) ) {
					$quoted = ltrim( $quoted, "> \t\n\r\0\x0B" ); // Quotes inside quotes become one quote.
				}
				$quote_buf[] = $quoted;
				continue;
			}
			if ( ! empty( $quote_buf ) ) {
				$flush();
			}

			if ( preg_match( '/^(`{3,})[^`]*$/', $trimmed, $m ) ) {
				$flush();
				$code_fence  = $m[1];
				$code_indent = $indent;
				continue;
			}

			if ( '' === $trimmed ) {
				if ( ! empty( $para_buf ) ) {
					$flush();
				}
				continue;
			}

			if ( preg_match( '/^(#{1,6})\s+(.+)$/', $trimmed, $m ) ) {
				$flush();
				$level = strlen( $m[1] );
				$html  = self::inline_html( $m[2] );
				if ( 1 === $level && '' === $extracted_title ) {
					$extracted_title = sanitize_text_field( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
					if ( '' !== $extracted_title ) {
						continue;
					}
				}
				$blocks[] = sprintf(
					"<!-- wp:heading {\"level\":%1\$d} -->\n<h%1\$d class=\"wp-block-heading\">%2\$s</h%1\$d>\n<!-- /wp:heading -->",
					$level,
					$html
				);
				continue;
			}

			if ( '---' === $trimmed ) {
				$flush();
				$blocks[] = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->";
				continue;
			}

			$in_list = ! empty( $list_buf );
			if ( preg_match( '/^(?:[-*+]|(\d{1,9})[.)])\s+(.+)$/', $trimmed, $m ) ) {
				$number = '' === $m[1] ? 0 : max( 1, (int) $m[1] );
				$nested = $in_list && $indent > 0;
				if ( ! $nested && ( ! $in_list || $was_gap || (bool) $number !== (bool) $list_start ) ) {
					$flush();
					$list_start = $number;
				}
				$list_buf[] = $m[2];
				continue;
			}

			// More text of the current list item.
			if ( $in_list && ( $indent > 0 || ! $was_gap ) ) {
				$list_buf[ count( $list_buf ) - 1 ] .= "\n" . $trimmed;
				continue;
			}

			if ( $in_list ) {
				$flush();
			}
			$para_buf[] = $trimmed;
		}

		$flush();
		if ( ! empty( $code_buf ) ) {
			$blocks[] = self::code_block( $code_buf );
		}

		return $blocks;
	}

	/**
	 * Build an image block when the text is only an image (or a linked image), else a paragraph block.
	 *
	 * @param string $text Markdown text.
	 * @return string
	 */
	private static function paragraph_block( $text ) {
		$html = self::inline_html( $text );
		if ( preg_match( '#^(?:<img [^>]*>|<a [^>]*><img [^>]*></a>)$#', $html ) ) {
			$attrs = '<a' === substr( $html, 0, 2 ) ? ' {"linkDestination":"custom"}' : '';
			return '<!-- wp:image' . $attrs . " -->\n<figure class=\"wp-block-image\">" . $html . "</figure>\n<!-- /wp:image -->";
		}
		return "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * Build a code block.
	 *
	 * @param array $code_lines Code lines.
	 * @return string
	 */
	private static function code_block( $code_lines ) {
		return "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . self::escape_text( implode( "\n", $code_lines ) ) . "</code></pre>\n<!-- /wp:code -->";
	}

	/**
	 * Escape text from an outside page. The "[" is encoded too, so that a shortcode
	 * written on that page is shown as text and never runs on this site.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	private static function escape_text( $text ) {
		return str_replace( '[', '&#91;', esc_html( $text ) );
	}

	/**
	 * Convert inline Markdown to escaped HTML. Everything that is not recognised is kept as text.
	 *
	 * @param string $text Markdown text of one block.
	 * @return string
	 */
	private static function inline_html( $text ) {
		// Groups: 1-2 code, 3-4 link or image, 5-6 bold and strikethrough, 7 italic.
		$pattern = '/(?<!`)(`++)(.+?)(?<!`)\1(?!`)'
			. '|!?\[((?:[^\[\]]++|\[[^\[\]]*+\])*+)\]\(((?:[^\s()]++|\([^\s()]*+\))*+)\)'
			. '|(\*\*\*|\*\*|~~)(?=\S)(.+?)\5'
			. '|(?<![A-Za-z0-9*])\*(?=[^\s*])([^*]++)\*(?!\*)/s';

		$html = '';
		$pos  = 0;
		if ( preg_match_all( $pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $m ) {
				list( $whole, $at ) = $m[0];
				$html .= self::escape_text( substr( $text, $pos, $at - $pos ) );
				$pos   = $at + strlen( $whole );

				if ( '`' === $whole[0] ) {
					$html .= '<code>' . self::escape_text( $m[2][0] ) . '</code>';
				} elseif ( '!' === $whole[0] ) {
					$src   = esc_url( $m[4][0], array( 'http', 'https' ) );
					$html .= '' === $src
						? self::escape_text( $m[3][0] )
						: '<img src="' . $src . '" alt="' . str_replace( '[', '&#91;', esc_attr( $m[3][0] ) ) . '"/>';
				} elseif ( '[' === $whole[0] ) {
					$href  = esc_url( $m[4][0], array( 'http', 'https', 'mailto', 'tel' ) );
					$label = preg_replace( '#</?a\b[^>]*>#', '', self::inline_html( $m[3][0] ) ); // No link inside a link.
					$html .= '' === $href ? $label : '<a href="' . $href . '">' . $label . '</a>';
				} elseif ( isset( $m[7] ) ) {
					$html .= '<em>' . self::inline_html( $m[7][0] ) . '</em>';
				} else {
					$inner = self::inline_html( $m[6][0] );
					if ( '~~' === $m[5][0] ) {
						$html .= '<s>' . $inner . '</s>';
					} else {
						$html .= '***' === $m[5][0] ? '<strong><em>' . $inner . '</em></strong>' : '<strong>' . $inner . '</strong>';
					}
				}
			}
		}
		$html .= self::escape_text( substr( $text, $pos ) );

		return str_replace( "\n", '<br>', $html );
	}

	/**
	 * Return public post types that support editor content and can be imported into.
	 *
	 * @return array Map of post_type => label.
	 */
	private function get_importable_post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		$out   = array();

		if ( is_array( $types ) ) {
			foreach ( $types as $slug => $obj ) {
				if ( 'attachment' === $slug ) {
					continue;
				}
				$out[ $slug ] = isset( $obj->labels->singular_name ) ? (string) $obj->labels->singular_name : $slug;
			}
		}

		if ( empty( $out ) ) {
			$out['post'] = __( 'Post', 'apiclay' );
			$out['page'] = __( 'Page', 'apiclay' );
		}

		return $out;
	}

	/**
	 * Render the URL Importer admin page.
	 *
	 * @return void
	 */
	public function render_importer_page() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'apiclay' ) );
		}

		if ( null === $this->notice ) {
			$notice_key   = 'apiclay_import_notice_' . get_current_user_id();
			$saved_notice = get_transient( $notice_key );
			if ( is_array( $saved_notice ) ) {
				$this->notice = $saved_notice;
				delete_transient( $notice_key );
			}
		}

		$post_types = $this->get_importable_post_types();
		?>
		<div class="wrap apiclay-admin-wrap">
			<h1><?php esc_html_e( 'Extract URL to Draft Post', 'apiclay' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Fetch any public webpage via ApiClay and save clean, sanitized content as a WordPress draft post.', 'apiclay' ); ?>
			</p>

			<?php if ( is_array( $this->notice ) ) : ?>
				<div class="notice notice-<?php echo 'success' === $this->notice['type'] ? 'success' : 'error'; ?> is-dismissible">
					<p>
						<?php echo esc_html( $this->notice['message'] ); ?>
						<?php if ( ! empty( $this->notice['post_id'] ) ) : ?>
							<a href="<?php echo esc_url( (string) get_edit_post_link( (int) $this->notice['post_id'] ) ); ?>" class="button button-small">
								<?php esc_html_e( 'Edit Draft Post', 'apiclay' ); ?>
							</a>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>

			<div class="apiclay-card">
				<form method="post" action="">
					<?php wp_nonce_field( 'apiclay_import_url', 'apiclay_import_nonce' ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="apiclay_url"><?php esc_html_e( 'Source URL', 'apiclay' ); ?></label>
							</th>
							<td>
								<input type="url" id="apiclay_url" name="apiclay_url" class="large-text" required placeholder="https://example.com/article" />
								<p class="description"><?php esc_html_e( 'Public http:// or https:// webpage to extract.', 'apiclay' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_post_title"><?php esc_html_e( 'Post Title (Optional)', 'apiclay' ); ?></label>
							</th>
							<td>
								<input type="text" id="apiclay_post_title" name="apiclay_post_title" class="regular-text" placeholder="<?php esc_attr_e( 'Leave blank to detect from page heading', 'apiclay' ); ?>" />
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_format"><?php esc_html_e( 'Output format', 'apiclay' ); ?></label>
							</th>
							<td>
								<select id="apiclay_format" name="apiclay_format">
									<option value="markdown" selected><?php esc_html_e( 'Markdown (best for blog drafts)', 'apiclay' ); ?></option>
									<option value="text"><?php esc_html_e( 'Visible text', 'apiclay' ); ?></option>
									<option value="semantic_tree"><?php esc_html_e( 'Semantic tree', 'apiclay' ); ?></option>
									<option value="json"><?php esc_html_e( 'Structured page DOM (JSON)', 'apiclay' ); ?></option>
									<option value="page_json"><?php esc_html_e( 'Embedded page JSON', 'apiclay' ); ?></option>
									<option value="xhr_json"><?php esc_html_e( 'Captured API JSON (XHR)', 'apiclay' ); ?></option>
									<option value="links"><?php esc_html_e( 'Extracted links', 'apiclay' ); ?></option>
								</select>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_render"><?php esc_html_e( 'Render mode', 'apiclay' ); ?></label>
							</th>
							<td>
								<select id="apiclay_render" name="apiclay_render">
									<option value="auto" selected><?php esc_html_e( 'Auto (uses a browser only when needed)', 'apiclay' ); ?></option>
									<option value="static"><?php esc_html_e( 'Static HTTP (fastest, no browser fee)', 'apiclay' ); ?></option>
									<option value="js"><?php esc_html_e( 'JavaScript headless browser', 'apiclay' ); ?></option>
								</select>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_selector"><?php esc_html_e( 'CSS selector (optional)', 'apiclay' ); ?></label>
							</th>
							<td>
								<input type="text" id="apiclay_selector" name="apiclay_selector" class="regular-text" placeholder="article, main" />
								<p class="description"><?php esc_html_e( 'Limit extraction to a specific HTML element to capture only the main content.', 'apiclay' ); ?></p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_post_type"><?php esc_html_e( 'Target Post Type', 'apiclay' ); ?></label>
							</th>
							<td>
								<select id="apiclay_post_type" name="apiclay_post_type">
									<?php foreach ( $post_types as $slug => $label ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="apiclay_post_status"><?php esc_html_e( 'Initial Post Status', 'apiclay' ); ?></label>
							</th>
							<td>
								<select id="apiclay_post_status" name="apiclay_post_status">
									<option value="draft" selected><?php esc_html_e( 'Draft', 'apiclay' ); ?></option>
									<option value="pending"><?php esc_html_e( 'Pending Review', 'apiclay' ); ?></option>
								</select>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Extract & Create Draft Post', 'apiclay' ), 'primary', 'apiclay_import_submit' ); ?>
				</form>
			</div>
		</div>
		<?php
	}
}
