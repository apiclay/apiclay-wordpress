<?php
/**
 * ApiClay URL-to-Draft Post Importer admin tool.
 *
 * Extracts any public webpage through https://api.apiclay.com/v1/api/apiclay/extract
 * and creates a sanitized WordPress draft post with nonce and edit_posts checks.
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
	 * Register the URL Importer submenu page under ApiClay (capability: edit_posts).
	 *
	 * @return void
	 */
	public function register_submenu() {
		add_submenu_page(
			'apiclay',
			__( 'Extract URL to Draft Post', 'apiclay' ),
			__( 'URL Importer', 'apiclay' ),
			'edit_posts',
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

		if ( ! current_user_can( 'edit_posts' ) ) {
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

		$this->notice = array(
			'type'    => 'success',
			'message' => __( 'Draft post created successfully from extracted URL.', 'apiclay' ),
			'post_id' => $result['post_id'],
			'title'   => $result['title'],
		);
	}

	/**
	 * Extract a URL through ApiClay and insert a sanitized draft post.
	 *
	 * @param array $input Import parameters: url, title, format, render, selector, post_type, post_status.
	 * @return array|WP_Error
	 */
	public function import_url_to_draft( $input ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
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
					$blocks[] = "<!-- wp:paragraph -->\n<p>" . esc_html( $clean_para ) . "</p>\n<!-- /wp:paragraph -->";
				}
			}
		} else {
			if ( '' === $extracted_title && is_array( $data ) && ! empty( $data['title'] ) && is_string( $data['title'] ) ) {
				$extracted_title = sanitize_text_field( $data['title'] );
			}
			$json     = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$blocks[] = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . esc_html( (string) $json ) . "</code></pre>\n<!-- /wp:code -->";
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
	 * @param string $markdown        Markdown content.
	 * @param string $extracted_title Title passed by reference; populated from first H1 if empty.
	 * @return array List of Gutenberg block HTML strings.
	 */
	public static function markdown_to_blocks( $markdown, &$extracted_title ) {
		$lines     = preg_split( '/\r\n|\r|\n/', (string) $markdown );
		$blocks    = array();
		$list_buf  = array();
		$code_buf  = array();
		$in_code   = false;

		$flush_list = static function () use ( &$list_buf, &$blocks ) {
			if ( empty( $list_buf ) ) {
				return;
			}
			$items = '';
			foreach ( $list_buf as $item ) {
				$items .= '<li>' . esc_html( $item ) . '</li>';
			}
			$blocks[] = "<!-- wp:list -->\n<ul>" . $items . "</ul>\n<!-- /wp:list -->";
			$list_buf = array();
		};

		foreach ( $lines as $line ) {
			$trimmed = trim( $line );

			if ( 0 === strpos( $trimmed, '```' ) ) {
				$flush_list();
				if ( $in_code ) {
					$blocks[] = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . esc_html( implode( "\n", $code_buf ) ) . "</code></pre>\n<!-- /wp:code -->";
					$code_buf = array();
					$in_code  = false;
				} else {
					$in_code = true;
				}
				continue;
			}

			if ( $in_code ) {
				$code_buf[] = $line;
				continue;
			}

			if ( '' === $trimmed ) {
				$flush_list();
				continue;
			}

			if ( preg_match( '/^(#{1,6})\s+(.+)$/', $trimmed, $m ) ) {
				$flush_list();
				$level = min( 6, max( 1, strlen( $m[1] ) ) );
				$text  = trim( $m[2] );
				if ( 1 === $level && '' === $extracted_title ) {
					$extracted_title = sanitize_text_field( $text );
					continue;
				}
				$blocks[] = sprintf(
					"<!-- wp:heading {\"level\":%d} -->\n<h%d>%s</h%d>\n<!-- /wp:heading -->",
					$level,
					$level,
					esc_html( $text ),
					$level
				);
				continue;
			}

			if ( preg_match( '/^[-*+]\s+(.+)$/', $trimmed, $m ) ) {
				$list_buf[] = trim( $m[1] );
				continue;
			}

			$flush_list();
			$blocks[] = "<!-- wp:paragraph -->\n<p>" . esc_html( $trimmed ) . "</p>\n<!-- /wp:paragraph -->";
		}

		$flush_list();
		if ( $in_code && ! empty( $code_buf ) ) {
			$blocks[] = "<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>" . esc_html( implode( "\n", $code_buf ) ) . "</code></pre>\n<!-- /wp:code -->";
		}

		return $blocks;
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
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'apiclay' ) );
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
									<option value="auto" selected><?php esc_html_e( 'Auto (static first, promotes to JS browser if needed)', 'apiclay' ); ?></option>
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
