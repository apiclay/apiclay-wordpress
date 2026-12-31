<?php
/**
 * Saves pages of websites and answers of APIs as drafts.
 *
 * Nothing here publishes: a person checks every draft first.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates draft posts from text, and looks up what was saved from a link before.
 */
class ApiClay_Content {

	const SOURCE_META = '_apiclay_source_url';

	/**
	 * URL importer, which turns Markdown into blocks.
	 *
	 * @var ApiClay_Importer
	 */
	private $importer;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Importer $importer URL importer.
	 */
	public function __construct( ApiClay_Importer $importer ) {
		$this->importer = $importer;
	}

	/**
	 * Post types that a person may save drafts of.
	 *
	 * Products and pictures have their own forms.
	 *
	 * @return array Post type => name.
	 */
	public static function post_types() {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $slug => $type ) {
			if ( ! in_array( $slug, array( 'attachment', 'product' ), true ) && current_user_can( $type->cap->create_posts ) ) {
				$out[ $slug ] = $type->labels->singular_name;
			}
		}
		return $out;
	}

	/**
	 * What was saved from these links before.
	 *
	 * @param array $links Links.
	 * @param array $types Post types to look in.
	 * @return array Link => title and edit link.
	 */
	public static function find_by_source( $links, $types ) {
		$links = array_values( array_filter( array_unique( array_map( 'strval', $links ) ) ) );
		if ( empty( $links ) || empty( $types ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'        => $types,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'numberposts'      => 200,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'       => array(
					array(
						'key'     => self::SOURCE_META,
						'value'   => $links,
						'compare' => 'IN',
					),
				),
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$out[ (string) get_post_meta( $post->ID, self::SOURCE_META, true ) ] = array(
				'id'    => $post->ID,
				'title' => '' !== $post->post_title ? $post->post_title : __( '(no title)', 'apiclay' ),
				'edit'  => (string) get_edit_post_link( $post->ID, 'raw' ),
			);
		}
		return $out;
	}

	/**
	 * Safe HTML of one value of an API: text, HTML, a list or a record.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Present depth.
	 * @return string
	 */
	public static function value_to_html( $value, $depth = 0 ) {
		if ( null === $value || '' === $value || $depth > 4 ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return '<p>' . ( $value ? esc_html__( 'Yes', 'apiclay' ) : esc_html__( 'No', 'apiclay' ) ) . '</p>';
		}
		if ( is_scalar( $value ) ) {
			$text = trim( (string) $value );
			if ( preg_match( '/<\/?[a-z][^>]*>/i', $text ) ) {
				// The words inside a script or style are no content.
				$text = preg_replace( '#<(script|style|iframe|noscript)\b[^>]*>.*?</\1>#is', '', $text );
				return trim( wpautop( wp_kses_post( $text ) ) );
			}
			return trim( wpautop( esc_html( $text ) ) );
		}
		if ( ! is_array( $value ) || empty( $value ) ) {
			return '';
		}
		$items = '';
		$names = ! ApiClay_Product_Reader::is_list( $value );
		foreach ( $value as $key => $item ) {
			$inner = is_array( $item ) ? self::value_to_html( $item, $depth + 1 ) : esc_html( trim( wp_strip_all_tags( is_bool( $item ) ? ( $item ? __( 'Yes', 'apiclay' ) : __( 'No', 'apiclay' ) ) : (string) $item ) ) );
			if ( '' !== $inner ) {
				$items .= '<li>' . ( $names ? '<strong>' . esc_html( self::label( $key ) ) . ':</strong> ' : '' ) . $inner . '</li>';
			}
		}
		return '' === $items ? '' : '<ul>' . $items . '</ul>';
	}

	/**
	 * HTML of a value without block marks and shortcodes, so foreign text cannot start anything on this site.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function safe_html( $value ) {
		$html = preg_replace( '/<!--.*?(?:-->|$)/s', '', self::value_to_html( $value ) );
		return str_replace( '[', '&#91;', (string) $html );
	}

	/**
	 * Turn a field name such as "cook_time" into "Cook time".
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	private static function label( $name ) {
		$name = preg_replace( '/([a-z])([A-Z])/', '$1 $2', str_replace( array( '_', '-' ), ' ', (string) $name ) );
		return ucfirst( trim( $name ) );
	}

	/**
	 * Safe HTML of several values, each with an optional heading.
	 *
	 * @param mixed $parts List of heading and value.
	 * @return array List of heading and html.
	 */
	public static function clean_parts( $parts ) {
		$out = array();
		foreach ( array_slice( is_array( $parts ) ? $parts : array(), 0, 50 ) as $part ) {
			$html = is_array( $part ) && isset( $part['value'] ) ? self::safe_html( $part['value'] ) : '';
			if ( '' !== $html ) {
				$out[] = array(
					'heading' => isset( $part['heading'] ) ? self::label( sanitize_text_field( (string) $part['heading'] ) ) : '',
					'html'    => $html,
				);
			}
		}
		return $out;
	}

	/**
	 * Save one draft.
	 *
	 * @param array $input title, markdown or parts, post_type, source_url, image, allow_second.
	 * @return array|WP_Error
	 */
	public function save_draft( $input ) {
		$input = wp_parse_args(
			$input,
			array(
				'title'        => '',
				'markdown'     => '',
				'parts'        => array(),
				'post_type'    => 'post',
				'source_url'   => '',
				'image'        => '',
				'allow_second' => false,
			)
		);
		$type  = sanitize_key( (string) $input['post_type'] );
		$types = self::post_types();
		if ( ! isset( $types[ $type ] ) ) {
			return new WP_Error( 'apiclay_forbidden_post_type', __( 'You may not create this kind of content.', 'apiclay' ) );
		}
		$source = ApiClay_Product_Reader::web_address( (string) $input['source_url'] );
		if ( '' !== $source && empty( $input['allow_second'] ) ) {
			$before = self::find_by_source( array( $source ), array_keys( $types ) );
			if ( isset( $before[ $source ] ) ) {
				return new WP_Error(
					'apiclay_already_saved',
					/* translators: %s: title of the earlier draft. */
					sprintf( __( 'This link was saved before as "%s".', 'apiclay' ), $before[ $source ]['title'] ),
					$before[ $source ]
				);
			}
		}

		$title = sanitize_text_field( (string) $input['title'] );
		if ( '' !== trim( (string) $input['markdown'] ) ) {
			$content = $this->importer->build_post_content( (string) $input['markdown'], 'markdown', $source, $title );
		} else {
			$blocks = array();
			$parts  = self::clean_parts( $input['parts'] );
			foreach ( $parts as $part ) {
				if ( '' !== $part['heading'] && count( $parts ) > 1 ) {
					$blocks[] = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . esc_html( $part['heading'] ) . "</h2>\n<!-- /wp:heading -->";
				}
				$blocks[] = "<!-- wp:html -->\n" . $part['html'] . "\n<!-- /wp:html -->";
			}
			if ( '' !== $source ) {
				$blocks[] = "<!-- wp:paragraph -->\n<p>" . esc_html__( 'Source:', 'apiclay' ) . ' <a href="' . esc_url( $source ) . '">' . esc_html( $source ) . "</a></p>\n<!-- /wp:paragraph -->";
			}
			$content = implode( "\n\n", $blocks );
		}
		if ( '' === $title ) {
			return new WP_Error( 'apiclay_no_title', __( 'Give the draft a title.', 'apiclay' ) );
		}

		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_title'   => $title,
					'post_content' => $content,
					'post_status'  => 'draft',
					'post_type'    => $type,
					'post_author'  => get_current_user_id(),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		if ( '' !== $source ) {
			update_post_meta( $post_id, self::SOURCE_META, wp_slash( $source ) );
		}
		$warning = '';
		$image   = ApiClay_Product_Reader::web_address( (string) $input['image'] );
		if ( '' !== $image ) {
			$picture = self::add_picture( $image, $post_id, $title );
			if ( is_wp_error( $picture ) ) {
				$warning = __( 'The draft is saved, but its picture could not be downloaded.', 'apiclay' );
			} else {
				set_post_thumbnail( $post_id, $picture );
			}
		}
		return array(
			'id'      => (int) $post_id,
			'title'   => $title,
			'edit'    => (string) get_edit_post_link( $post_id, 'raw' ),
			'warning' => $warning,
		);
	}

	/**
	 * Download a picture to the Media Library.
	 *
	 * WordPress's own function refuses private addresses and files that are no picture.
	 *
	 * @param string $url     Picture address.
	 * @param int    $post_id Post that uses the picture.
	 * @param string $title   Description of the picture.
	 * @return int|WP_Error
	 */
	public static function add_picture( $url, $post_id, $title ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'apiclay_forbidden', __( 'You may not add pictures.', 'apiclay' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$file = download_url( $url, 30 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		// Many picture addresses have no .jpg at the end, so the kind is read from the file.
		$kind  = wp_get_image_mime( $file );
		$kinds = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
			'image/avif' => 'avif',
		);
		if ( ! $kind || ! isset( $kinds[ $kind ] ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'apiclay_not_a_picture', __( 'This address is not a picture.', 'apiclay' ) );
		}
		$name = sanitize_title( mb_substr( $title, 0, 60 ) );
		$id   = media_handle_sideload(
			array(
				'name'     => ( '' !== $name ? $name : 'picture' ) . '.' . $kinds[ $kind ],
				'tmp_name' => $file,
			),
			$post_id,
			$title
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $file );
			return $id;
		}
		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $title ) );
		return $id;
	}
}
