<?php
/**
 * WooCommerce tools: products from links, price changes, and filling many products with a bulk job.
 *
 * Used only when WooCommerce is active. Products are changed with WooCommerce's own functions.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, creates and changes products for the ApiClay page and for monitors.
 */
class ApiClay_Store {

	const UNDO_OPTION    = 'apiclay_price_undo';
	const JOBS_OPTION    = 'apiclay_fill_jobs';
	const PRICES_AT_ONCE = 50;
	const MAX_ROWS       = 10000;
	const MAX_JOBS       = 20;
	const READ_TIMEOUT   = 125;
	const TARGETS        = array( 'description', 'short_description', 'category', 'tag', 'price', 'detail', 'meta' );

	/**
	 * Gateway client.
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
	 * How a page is read: browser use and proxy.
	 *
	 * @param array          $how    render, proxy_type, country, own_proxy.
	 * @param ApiClay_Client $client Gateway client.
	 * @return array|WP_Error Arguments for ApiClay_Client::extract().
	 */
	public static function read_args( $how, $client ) {
		$how    = is_array( $how ) ? $how : array();
		$render = isset( $how['render'] ) ? sanitize_key( (string) $how['render'] ) : 'auto';
		if ( ! empty( $how['own_proxy'] ) ) {
			$proxy = $client->get_saved_custom_proxy();
			if ( null === $proxy ) {
				return new WP_Error( 'apiclay_missing_custom_proxy', __( 'No own proxy is saved. Add one in the Settings tab first.', 'apiclay' ) );
			}
		} elseif ( ! empty( $how['proxy_type'] ) ) {
			$settings = $client->get_settings();
			$proxy    = array(
				'apiclay'   => sanitize_key( (string) $how['proxy_type'] ),
				'cap_bytes' => max( 1, absint( $settings['extract_proxy_cap_bytes'] ) ),
			);
			$country  = isset( $how['country'] ) ? strtoupper( sanitize_key( (string) $how['country'] ) ) : '';
			if ( '' !== $country ) {
				$proxy['country'] = $country;
			}
		} else {
			// The choice saved in Settings.
			$proxy = null;
		}
		return array(
			'render'    => in_array( $render, array( 'static', 'js' ), true ) ? $render : 'auto',
			'proxy'     => $proxy,
			'cache_ttl' => 0,
			'timeout'   => self::READ_TIMEOUT,
		);
	}

	/**
	 * Read one product from a web page. Uses credits.
	 *
	 * @param array $input url, price_rule, how.
	 * @return array|WP_Error
	 */
	public function read_product( $input ) {
		$url = ApiClay_Client::sanitize_extract_url( isset( $input['url'] ) ? (string) $input['url'] : '' );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$rule = ApiClay_Pricing::validate_rule( isset( $input['price_rule'] ) ? $input['price_rule'] : array() );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$args = self::read_args( isset( $input['how'] ) ? $input['how'] : array(), $this->client );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$args['format']  = 'json';
		$args['extract'] = ApiClay_Product_Reader::fields();
		$answer          = $this->client->extract( $url, $args );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$product = ApiClay_Product_Reader::product( $answer['data'], $url );
		if ( '' === $product['title'] ) {
			return new WP_Error( 'apiclay_no_product', __( 'No product was found on this page.', 'apiclay' ) );
		}

		$currency = get_woocommerce_currency();
		// A price in another currency needs an exchange rate, and a price in the store's own currency must not use it.
		$foreign    = '' !== $product['currency'] && $product['currency'] !== $currency;
		$needs_rate = $foreign && 1.0 === $rule['rate'];
		if ( '' !== $product['currency'] && ! $foreign ) {
			$rule['rate'] = 1.0;
		}
		$new_price = '';
		$too_low   = false;
		if ( null !== $product['price'] && ! $needs_rate ) {
			$result = ApiClay_Pricing::apply_rule( $product['price'], $rule );
			// The page is paid for, so its product is still shown.
			$too_low   = is_wp_error( $result );
			$new_price = $too_low ? '' : $result;
		}
		return array(
			'product'        => $product,
			'store_currency' => $currency,
			'foreign'        => $foreign,
			'needs_rate'     => $needs_rate,
			'too_low'        => $too_low,
			'new_price'      => $new_price,
			'new_price_text' => '' === $new_price ? '' : wc_format_localized_price( $new_price ),
		);
	}

	/**
	 * Create a draft product.
	 *
	 * @param array $input title, price, price_text, description or parts, images, sku, brand, source_url, allow_second.
	 * @return array|WP_Error
	 */
	public function create_product( $input ) {
		if ( ! current_user_can( 'edit_products' ) ) {
			return new WP_Error( 'apiclay_forbidden', __( 'You may not create products.', 'apiclay' ) );
		}
		$input = wp_parse_args(
			$input,
			array(
				'title'        => '',
				'price'        => '',
				'price_text'   => '',
				'description'  => '',
				'markdown'     => '',
				'parts'        => array(),
				'images'       => array(),
				'sku'          => '',
				'brand'        => '',
				'source_url'   => '',
				'allow_second' => false,
			)
		);
		$title = sanitize_text_field( (string) $input['title'] );
		if ( '' === $title ) {
			return new WP_Error( 'apiclay_no_title', __( 'A product needs a title.', 'apiclay' ) );
		}
		$price = '';
		if ( '' !== trim( (string) $input['price'] ) ) {
			$price = ApiClay_Pricing::typed_price( $input['price'] );
			if ( is_wp_error( $price ) ) {
				return $price;
			}
		} elseif ( '' !== $input['price_text'] ) {
			// The price comes from an API, in any country's writing.
			$found = ApiClay_Pricing::apply_rule( $input['price_text'], array() );
			$price = is_wp_error( $found ) ? '' : $found;
		}
		$source = ApiClay_Product_Reader::web_address( (string) $input['source_url'] );
		if ( '' !== $source && empty( $input['allow_second'] ) ) {
			$before = ApiClay_Content::find_by_source( array( $source ), array( 'product' ) );
			if ( isset( $before[ $source ] ) ) {
				return new WP_Error(
					'apiclay_already_saved',
					/* translators: %s: title of the product. */
					sprintf( __( 'This link is already in your store as "%s".', 'apiclay' ), $before[ $source ]['title'] ),
					$before[ $source ]
				);
			}
		}

		$warnings = array();
		$product  = new WC_Product_Simple();
		$product->set_name( $title );
		$product->set_status( 'draft' );
		$html = '';
		foreach ( ApiClay_Content::clean_parts( $input['parts'] ) as $part ) {
			$html .= ( '' !== $part['heading'] && count( (array) $input['parts'] ) > 1 ? '<h2>' . esc_html( $part['heading'] ) . '</h2>' : '' ) . $part['html'];
		}
		if ( '' === $html ) {
			$html = ApiClay_Content::safe_html( (string) $input['description'] );
		}
		$product->set_description( $html );
		if ( '' !== $price ) {
			$product->set_regular_price( $price );
		} else {
			$warnings[] = __( 'No price. Set one before you publish it.', 'apiclay' );
		}
		$sku = sanitize_text_field( (string) $input['sku'] );
		if ( '' !== $sku ) {
			if ( wc_get_product_id_by_sku( $sku ) ) {
				/* translators: %s: product code. */
				$warnings[] = sprintf( __( 'The SKU %s is used by another product, so it was left out.', 'apiclay' ), $sku );
			} else {
				$product->set_sku( $sku );
			}
		}
		if ( '' !== $source ) {
			$product->update_meta_data( ApiClay_Content::SOURCE_META, $source );
		}
		$id = $product->save();
		if ( ! $id ) {
			return new WP_Error( 'apiclay_not_saved', __( 'WooCommerce could not save the product.', 'apiclay' ) );
		}
		$brand = sanitize_text_field( (string) $input['brand'] );
		if ( '' !== $brand && taxonomy_exists( 'product_brand' ) && current_user_can( 'manage_product_terms' ) ) {
			wp_set_object_terms( $id, $brand, 'product_brand' );
		}

		$pictures = array();
		$failed   = 0;
		foreach ( array_slice( is_array( $input['images'] ) ? $input['images'] : array(), 0, ApiClay_Product_Reader::MAX_IMAGES ) as $image ) {
			$address = is_string( $image ) ? ApiClay_Product_Reader::web_address( $image ) : '';
			$picture = '' === $address ? new WP_Error( 'apiclay_not_a_picture' ) : ApiClay_Content::add_picture( $address, $id, $title );
			if ( is_wp_error( $picture ) ) {
				++$failed;
			} else {
				$pictures[] = $picture;
			}
		}
		if ( $pictures ) {
			$product->set_image_id( array_shift( $pictures ) );
			$product->set_gallery_image_ids( $pictures );
			$product->save();
		}
		if ( $failed ) {
			/* translators: %d: number of pictures. */
			$warnings[] = sprintf( _n( '%d picture could not be downloaded.', '%d pictures could not be downloaded.', $failed, 'apiclay' ), $failed );
		}
		return array(
			'id'      => $id,
			'title'   => $title,
			'edit'    => (string) get_edit_post_link( $id, 'raw' ),
			'warning' => implode( ' ', $warnings ),
		);
	}

	/**
	 * Find products by name or SKU for a "choose a product" box.
	 *
	 * @param array $input q, and options for variations too.
	 * @return array
	 */
	public function find_products( $input ) {
		$words = sanitize_text_field( isset( $input['q'] ) ? (string) $input['q'] : '' );
		$out   = array();
		if ( '' === $words ) {
			return array( 'products' => $out );
		}
		$with_options = ! empty( $input['options'] );
		$store        = WC_Data_Store::load( 'product' );
		foreach ( $store->search_products( $words, '', $with_options, false, 20 ) as $id ) {
			$product = $id ? wc_get_product( $id ) : null;
			if ( ! $product || ! current_user_can( 'edit_post', $id ) || ( $with_options && $product->is_type( array( 'variable', 'grouped' ) ) ) ) {
				continue;
			}
			$out[] = array(
				'id'    => $product->get_id(),
				'title' => self::title( $product ),
				'price' => wc_format_localized_price( $product->get_regular_price( 'edit' ) ),
			);
		}
		return array( 'products' => $out );
	}

	/**
	 * Replace the description of a product with text of a page.
	 *
	 * @param array            $input    product_id, markdown.
	 * @param ApiClay_Importer $importer Turns Markdown into HTML.
	 * @return array|WP_Error
	 */
	public function set_description( $input, $importer ) {
		$product = $this->editable( isset( $input['product_id'] ) ? $input['product_id'] : 0 );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$title = $product->get_name();
		$html  = $importer->build_post_content( isset( $input['markdown'] ) ? (string) $input['markdown'] : '', 'markdown', '', $title );
		// The last block names the source of a post. A product description does not show it.
		$html = preg_replace( '/<!-- wp:paragraph \{"className":"apiclay-import-attribution"\} -->.*$/s', '', $html );
		$html = trim( preg_replace( '/<!--.*?-->\s*/s', '', $html ) );
		if ( '' === $html ) {
			return new WP_Error( 'apiclay_empty', __( 'There is no text to save.', 'apiclay' ) );
		}
		$product->set_description( $html );
		$product->save();
		return array(
			'title' => $product->get_name(),
			'edit'  => (string) get_edit_post_link( $product->get_id(), 'raw' ),
		);
	}

	/**
	 * A product that this person may change.
	 *
	 * @param mixed $id         Product ID.
	 * @param bool  $check_user False for a monitor, which has no person.
	 * @return WC_Product|WP_Error
	 */
	public function editable( $id, $check_user = true ) {
		$product = wc_get_product( absint( $id ) );
		if ( ! $product || 'trash' === $product->get_status() ) {
			return new WP_Error( 'apiclay_no_product', __( 'This product does not exist any more.', 'apiclay' ) );
		}
		if ( $check_user && ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return new WP_Error( 'apiclay_forbidden', __( 'You may not change this product.', 'apiclay' ) );
		}
		return $product;
	}

	/**
	 * Name of a product, with the size or colour of a variation.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function title( $product ) {
		$title = wp_strip_all_tags( $product->get_name() );
		if ( $product->is_type( 'variation' ) ) {
			$options = wp_strip_all_tags( wc_get_formatted_variation( $product, true, false ) );
			if ( '' !== $options && false === strpos( $title, $options ) ) {
				$title .= ' (' . $options . ')';
			}
		}
		return html_entity_decode( $title, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Products that the person chose, as a WordPress query.
	 *
	 * @param array $input which, value.
	 * @param int   $page  Page.
	 * @param int   $limit Products on one page.
	 * @return array|WP_Error
	 */
	public static function product_query( $input, $page, $limit ) {
		$which = isset( $input['which'] ) ? sanitize_key( (string) $input['which'] ) : 'all';
		$value = isset( $input['value'] ) ? sanitize_text_field( (string) $input['value'] ) : '';
		$query = array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => $limit,
			'paged'          => max( 1, $page ),
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
		);
		$taxes = array(
			'category' => 'product_cat',
			'tag'      => 'product_tag',
			'brand'    => 'product_brand',
		);
		if ( 'imported' === $which ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$query['meta_key'] = ApiClay_Content::SOURCE_META;
		} elseif ( isset( $taxes[ $which ] ) ) {
			$term = ctype_digit( $value ) && taxonomy_exists( $taxes[ $which ] ) ? get_term( (int) $value, $taxes[ $which ] ) : null;
			if ( ! self::is_term( $term ) ) {
				return new WP_Error( 'apiclay_no_term', __( 'Choose a category, tag or brand from the list.', 'apiclay' ) );
			}
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			$query['tax_query'] = array(
				array(
					'taxonomy' => $taxes[ $which ],
					'terms'    => $term->term_id,
				),
			);
		} elseif ( 'all' !== $which ) {
			return new WP_Error( 'apiclay_which', __( 'Unknown choice of products.', 'apiclay' ) );
		}
		return $query;
	}

	/**
	 * Prices of the chosen products, with the new price of the rule.
	 *
	 * @param array $input which, value, price_rule, from_source, page.
	 * @return array|WP_Error
	 */
	public function list_prices( $input ) {
		$rule = ApiClay_Pricing::validate_rule( isset( $input['price_rule'] ) ? $input['price_rule'] : array() );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$rule['rate'] = 1.0;
		$from_source  = ! empty( $input['from_source'] );
		$page         = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		$args         = self::product_query( $from_source ? array( 'which' => 'imported' ) : $input, $page, 40 );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$query = new WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $id ) {
			$parent = wc_get_product( $id );
			if ( ! $parent || $parent->is_type( 'grouped' ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$source = (string) $parent->get_meta( ApiClay_Content::SOURCE_META, true, 'edit' );
			$priced = $parent->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $parent->get_children() ) ) : array( $parent );
			foreach ( $priced as $product ) {
				$price = (string) $product->get_regular_price( 'edit' );
				$sale  = (string) $product->get_sale_price( 'edit' );
				$new   = $from_source || '' === $price ? '' : ApiClay_Pricing::apply_rule( (float) $price, $rule );
				$new   = is_wp_error( $new ) ? '' : $new;
				$items[] = array(
					'id'         => $product->get_id(),
					'title'      => self::title( $product ),
					'price'      => $price,
					'price_text' => wc_format_localized_price( $price ),
					'sale'       => $sale,
					'sale_text'  => wc_format_localized_price( $sale ),
					'new'        => $new,
					'new_text'   => wc_format_localized_price( $new ),
					'source'     => $source,
				);
			}
		}
		return array(
			'items'     => $items,
			'currency'  => get_woocommerce_currency(),
			'next_page' => $page < $query->max_num_pages ? $page + 1 : 0,
		);
	}

	/**
	 * Save exact prices, not a rule, so sending the same request twice changes nothing the second time.
	 *
	 * @param array $input run, items with id and price.
	 * @return array|WP_Error
	 */
	public function save_prices( $input ) {
		$items = isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : array();
		if ( count( $items ) > self::PRICES_AT_ONCE ) {
			return new WP_Error( 'apiclay_too_many', __( 'Too many prices in one request.', 'apiclay' ) );
		}
		$run  = isset( $input['run'] ) ? sanitize_key( (string) $input['run'] ) : '';
		$undo = get_option( self::UNDO_OPTION, array() );
		if ( ! is_array( $undo ) || ! isset( $undo['run'], $undo['items'] ) || $undo['run'] !== $run ) {
			$undo = array(
				'run'   => $run,
				'time'  => time(),
				'items' => array(),
			);
		}
		$saved   = array();
		$failed  = array();
		$parents = array();
		$ready   = array();
		foreach ( $items as $item ) {
			$id      = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			$product = $this->editable( $id );
			$price   = is_wp_error( $product ) ? $product : ApiClay_Pricing::typed_price( isset( $item['price'] ) ? $item['price'] : '' );
			if ( is_wp_error( $price ) ) {
				$failed[] = array(
					'id'      => $id,
					'message' => $price->get_error_message(),
				);
				continue;
			}
			$old = isset( $undo['items'][ $id ] ) ? $undo['items'][ $id ][0] : (string) $product->get_regular_price( 'edit' );
			// The old price is kept first, so a stop in the middle can still be undone.
			$undo['items'][ $id ] = array( $old, $price );
			$ready[ $id ]         = array( $product, $price );
		}
		update_option( self::UNDO_OPTION, $undo, false );
		foreach ( $ready as $id => $pair ) {
			list( $product, $price ) = $pair;
			$product->set_regular_price( $price );
			$product->save();
			$saved[] = $id;
			if ( $product->is_type( 'variation' ) ) {
				$parents[ $product->get_parent_id() ] = true;
			}
		}
		self::refresh_parents( $parents );
		return array(
			'saved'  => $saved,
			'failed' => $failed,
			'undo'   => count( $undo['items'] ),
		);
	}

	/**
	 * Bring WooCommerce's "from - to" price of products with variations up to date.
	 *
	 * @param array $parents Product ID => true.
	 * @return void
	 */
	public static function refresh_parents( $parents ) {
		foreach ( array_keys( $parents ) as $parent_id ) {
			WC_Product_Variable::sync( $parent_id );
			wc_delete_product_transients( $parent_id );
		}
	}

	/**
	 * Put the old prices of the last change back, some at a time.
	 *
	 * @return array
	 */
	public function undo_prices() {
		$undo    = get_option( self::UNDO_OPTION, array() );
		$items   = isset( $undo['items'] ) && is_array( $undo['items'] ) ? $undo['items'] : array();
		$back    = 0;
		$skipped = array();
		$parents = array();
		foreach ( array_slice( $items, 0, self::PRICES_AT_ONCE, true ) as $id => $pair ) {
			unset( $items[ $id ] );
			$product = $this->editable( $id );
			if ( is_wp_error( $product ) ) {
				$skipped[] = '#' . $id . ': ' . $product->get_error_message();
				continue;
			}
			$now = (string) $product->get_regular_price( 'edit' );
			if ( (float) $now !== (float) $pair[1] ) {
				if ( $now !== $pair[0] ) {
					/* translators: %s: product. */
					$skipped[] = sprintf( __( '%s has another price since then, so it was left as it is.', 'apiclay' ), self::title( $product ) );
				}
				continue;
			}
			$product->set_regular_price( $pair[0] );
			$product->save();
			++$back;
			if ( $product->is_type( 'variation' ) ) {
				$parents[ $product->get_parent_id() ] = true;
			}
		}
		self::refresh_parents( $parents );
		if ( $items ) {
			$undo['items'] = $items;
			update_option( self::UNDO_OPTION, $undo, false );
		} else {
			delete_option( self::UNDO_OPTION );
		}
		return array(
			'back'    => $back,
			'left'    => count( $items ),
			'skipped' => $skipped,
		);
	}

	/**
	 * Save one value on a product. The caller saves the product.
	 *
	 * @param WC_Product $product  Product.
	 * @param string     $target   One of TARGETS.
	 * @param string     $key      Name of the detail or custom field.
	 * @param mixed      $value    Value of the API.
	 * @param array      $rule     Price rule.
	 * @param bool       $any_jump True to allow a price below half or above double.
	 * @param bool       $write    False for a preview: new categories and tags are not made.
	 * @return array|WP_Error old and new text.
	 */
	public static function set_value( $product, $target, $key, $value, $rule = array(), $any_jump = false, $write = true ) {
		if ( 'price' === $target ) {
			$old = (string) $product->get_regular_price( 'edit' );
			$new = ApiClay_Pricing::apply_rule( $value, $rule );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			if ( $product->is_type( array( 'variable', 'grouped' ) ) ) {
				return new WP_Error( 'apiclay_has_options', __( 'This product has options with their own prices. Choose one of its options.', 'apiclay' ) );
			}
			if ( ! $any_jump && ApiClay_Pricing::is_unlikely( $old, $new ) ) {
				/* translators: 1: old price, 2: new price. */
				return new WP_Error( 'apiclay_unlikely', sprintf( __( 'Left out: %1$s to %2$s is less than half or more than double.', 'apiclay' ), wc_format_localized_price( $old ), wc_format_localized_price( $new ) ) );
			}
			$product->set_regular_price( $new );
			return array(
				'old' => wc_format_localized_price( $old ),
				'new' => wc_format_localized_price( $new ),
			);
		}

		$html = ApiClay_Content::safe_html( $value );
		$text = trim( html_entity_decode( wp_strip_all_tags( str_replace( array( '</li>', '</p>' ), array( ', </li>', ' </p>' ), $html ) ), ENT_QUOTES, 'UTF-8' ) );
		$text = trim( preg_replace( '/\s+/', ' ', $text ), " ,\t\n" );
		if ( '' === $text ) {
			return new WP_Error( 'apiclay_empty', __( 'The answer is empty, so nothing was changed.', 'apiclay' ) );
		}
		$short = mb_substr( $text, 0, 200 );
		switch ( $target ) {
			case 'description':
				$old = $product->get_description( 'edit' );
				$product->set_description( $html );
				$new = $text;
				break;
			case 'short_description':
				$old = $product->get_short_description( 'edit' );
				$product->set_short_description( $html );
				$new = $text;
				break;
			case 'category':
			case 'tag':
				$tax   = 'tag' === $target ? 'product_tag' : 'product_cat';
				$ids   = 'tag' === $target ? $product->get_tag_ids( 'edit' ) : $product->get_category_ids( 'edit' );
				$names = is_array( $value ) ? array_filter( $value, 'is_scalar' ) : explode( ',', (string) $value );
				$old   = implode( ', ', wp_list_pluck( array_filter( array_map( 'get_term', $ids ), array( __CLASS__, 'is_term' ) ), 'name' ) );
				foreach ( array_slice( $names, 0, 20 ) as $name ) {
					$name = mb_substr( sanitize_text_field( (string) $name ), 0, 100 );
					if ( '' === $name ) {
						continue;
					}
					$term = term_exists( $name, $tax );
					$term = ! $term && $write ? wp_insert_term( $name, $tax ) : $term;
					if ( $term && ! is_wp_error( $term ) ) {
						$ids[] = (int) $term['term_id'];
					}
				}
				$ids = array_values( array_unique( array_map( 'absint', $ids ) ) );
				if ( 'tag' === $target ) {
					$product->set_tag_ids( $ids );
				} else {
					$product->set_category_ids( $ids );
				}
				$new = $text;
				break;
			case 'detail':
				$name = '' !== $key ? $key : __( 'Info', 'apiclay' );
				$slug = sanitize_title( $name );
				$all  = $product->get_attributes( 'edit' );
				if ( isset( $all[ $slug ] ) && ( ! is_object( $all[ $slug ] ) || $all[ $slug ]->get_variation() ) ) {
					return new WP_Error( 'apiclay_detail', __( 'This product detail is used for its options. Choose another name.', 'apiclay' ) );
				}
				$old       = isset( $all[ $slug ] ) ? implode( ', ', $all[ $slug ]->get_options() ) : '';
				$attribute = new WC_Product_Attribute();
				$attribute->set_name( $name );
				// A bar would split the text into two values.
				$attribute->set_options( array( str_replace( '|', '/', mb_substr( $text, 0, 1000 ) ) ) );
				$attribute->set_position( isset( $all[ $slug ] ) ? $all[ $slug ]->get_position() : count( $all ) );
				$attribute->set_visible( true );
				$attribute->set_variation( false );
				$all[ $slug ] = $attribute;
				$product->set_attributes( $all );
				$new = $text;
				break;
			case 'meta':
				if ( '' === $key || '_' === $key[0] ) {
					return new WP_Error( 'apiclay_meta', __( 'Give the custom field a name that does not start with _.', 'apiclay' ) );
				}
				$old = $product->get_meta( $key, true, 'edit' );
				$old = is_scalar( $old ) ? (string) $old : '';
				$product->update_meta_data( $key, $text );
				$new = $text;
				break;
			default:
				return new WP_Error( 'apiclay_target', __( 'Unknown place to save to.', 'apiclay' ) );
		}
		return array(
			'old' => mb_substr( trim( wp_strip_all_tags( (string) $old ) ), 0, 200 ),
			'new' => mb_substr( $new, 0, 200 ) === $new ? $new : $short . '...',
		);
	}

	/**
	 * True for a term.
	 *
	 * @param mixed $term Term or error.
	 * @return bool
	 */
	public static function is_term( $term ) {
		return $term instanceof WP_Term;
	}

	/**
	 * Save one value from a monitor message on a product.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $target     price, detail or another of TARGETS.
	 * @param string $key        Name of the detail.
	 * @param mixed  $value      Value.
	 * @param array  $rule       Price rule.
	 * @return array|WP_Error
	 */
	public function apply_from_monitor( $product_id, $target, $key, $value, $rule ) {
		$product = $this->editable( $product_id, false );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$done = self::set_value( $product, $target, $key, $value, $rule );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$product->save();
		if ( $product->is_type( 'variation' ) ) {
			self::refresh_parents( array( $product->get_parent_id() => true ) );
		}
		$done['title'] = self::title( $product );
		return $done;
	}

	/**
	 * Value of a product for an input of the API.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $from    Which detail.
	 * @return string
	 */
	public static function product_value( $product, $from ) {
		switch ( $from ) {
			case 'name':
				return self::title( $product );
			case 'sku':
				return (string) $product->get_sku( 'edit' );
			case 'barcode':
				return method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id( 'edit' ) : '';
			case 'price':
				return (string) $product->get_regular_price( 'edit' );
			case 'id':
				return (string) $product->get_id();
			case 'link':
				return (string) $product->get_meta( ApiClay_Content::SOURCE_META, true, 'edit' );
			case 'brand':
				$names = taxonomy_exists( 'product_brand' ) ? wp_get_post_terms( $product->get_id(), 'product_brand', array( 'fields' => 'names' ) ) : array();
				return is_wp_error( $names ) || empty( $names ) ? '' : (string) $names[0];
			default:
				return '';
		}
	}

	/**
	 * Build the rows of a bulk job. Free: nothing is sent to ApiClay here.
	 *
	 * @param array $input which, value, inputs.
	 * @return array|WP_Error rows and skipped.
	 */
	private function fill_rows( $input ) {
		$inputs = array();
		foreach ( isset( $input['inputs'] ) && is_array( $input['inputs'] ) ? array_slice( $input['inputs'], 0, 50 ) : array() as $one ) {
			$name = isset( $one['name'] ) ? sanitize_text_field( (string) $one['name'] ) : '';
			$from = isset( $one['from'] ) ? sanitize_key( (string) $one['from'] ) : 'text';
			$text = isset( $one['value'] ) ? $one['value'] : '';
			if ( '' === $name || ( 'text' === $from && '' === $text ) ) {
				continue;
			}
			$inputs[] = array(
				'name'  => $name,
				'from'  => $from,
				'value' => is_scalar( $text ) ? $text : (string) wp_json_encode( $text ),
			);
		}
		if ( ! array_filter( $inputs, array( __CLASS__, 'is_product_input' ) ) ) {
			return new WP_Error( 'apiclay_fill', __( 'At least one input must take its value from the product, such as its name.', 'apiclay' ) );
		}
		$rows    = array();
		$skipped = 0;
		$page    = 0;
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
			@set_time_limit( 300 );
		}
		// Thousands of products would otherwise fill the memory.
		wp_suspend_cache_addition( true );
		do {
			++$page;
			$args = self::product_query( $input, $page, 200 );
			if ( is_wp_error( $args ) ) {
				wp_suspend_cache_addition( false );
				return $args;
			}
			$query = new WP_Query( $args );
			foreach ( $query->posts as $id ) {
				$product = wc_get_product( $id );
				if ( ! $product || ! current_user_can( 'edit_post', $id ) ) {
					continue;
				}
				$row = array( 'wc_product_id' => $id );
				foreach ( $inputs as $one ) {
					$cell = 'text' === $one['from'] ? $one['value'] : self::product_value( $product, $one['from'] );
					if ( '' === $cell ) {
						$row = null;
						break;
					}
					$row[ $one['name'] ] = is_string( $cell ) ? mb_strcut( $cell, 0, 2000 ) : $cell;
				}
				if ( null === $row ) {
					++$skipped;
				} elseif ( count( $rows ) < self::MAX_ROWS ) {
					$rows[] = $row;
				}
			}
		} while ( $page < $query->max_num_pages && count( $rows ) < self::MAX_ROWS );
		wp_suspend_cache_addition( false );
		if ( empty( $rows ) ) {
			return new WP_Error( 'apiclay_fill', __( 'None of these products has the detail that the API needs.', 'apiclay' ) );
		}
		return array(
			'rows'    => $rows,
			'skipped' => $skipped,
			'names'   => wp_list_pluck( $inputs, 'name' ),
		);
	}

	/**
	 * True for an input that takes its value from the product.
	 *
	 * @param array $one Input.
	 * @return bool
	 */
	public static function is_product_input( $one ) {
		return 'text' !== $one['from'];
	}

	/**
	 * Show the rows that would be sent. Free.
	 *
	 * @param array $input Same as fill_start().
	 * @return array|WP_Error
	 */
	public function fill_preview( $input ) {
		$built = $this->fill_rows( $input );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		return array(
			'total'   => count( $built['rows'] ),
			'skipped' => $built['skipped'],
			'names'   => $built['names'],
			'rows'    => array_slice( $built['rows'], 0, 5 ),
		);
	}

	/**
	 * Start a bulk job. Uses credits, up to the limit.
	 *
	 * @param array $input which, value, route, method, inputs, saves, price_rule, max_credits.
	 * @return array|WP_Error
	 */
	public function fill_start( $input ) {
		$route = ApiClay_Client::sanitize_full_route( isset( $input['route'] ) ? (string) $input['route'] : '' );
		if ( is_wp_error( $route ) ) {
			return $route;
		}
		list( $vendor, $path ) = explode( '/', $route, 2 );
		if ( ! $this->client->is_route_allowed( $vendor, $path ) ) {
			return new WP_Error( 'apiclay_route_not_allowed', __( 'This ApiClay route is not permitted by the site Allowed Routes configuration.', 'apiclay' ) );
		}
		$method = isset( $input['method'] ) && 'POST' === strtoupper( (string) $input['method'] ) ? 'POST' : 'GET';
		$limit  = isset( $input['max_credits'] ) ? str_replace( ',', '.', (string) $input['max_credits'] ) : '';
		if ( ! is_numeric( $limit ) || (float) $limit <= 0 ) {
			return new WP_Error( 'apiclay_fill', __( 'Set the most credits that this job may use.', 'apiclay' ) );
		}
		$rule = ApiClay_Pricing::validate_rule( isset( $input['price_rule'] ) ? $input['price_rule'] : array() );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$saves = array();
		foreach ( isset( $input['saves'] ) && is_array( $input['saves'] ) ? array_slice( $input['saves'], 0, 20 ) : array() as $save ) {
			$target = isset( $save['target'] ) ? sanitize_key( (string) $save['target'] ) : '';
			$key    = isset( $save['key'] ) ? mb_substr( sanitize_text_field( (string) $save['key'] ), 0, 100 ) : '';
			if ( ! in_array( $target, self::TARGETS, true ) ) {
				continue;
			}
			if ( in_array( $target, array( 'detail', 'meta' ), true ) && '' === $key ) {
				return new WP_Error( 'apiclay_fill', __( 'Give the product detail or custom field a name.', 'apiclay' ) );
			}
			$saves[] = array(
				'path'   => isset( $save['path'] ) ? mb_substr( sanitize_text_field( (string) $save['path'] ), 0, 256 ) : '',
				'target' => $target,
				'key'    => $key,
			);
		}
		if ( empty( $saves ) ) {
			return new WP_Error( 'apiclay_fill', __( 'Choose what to save on the products.', 'apiclay' ) );
		}
		$built = $this->fill_rows( $input );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		$mapping = array();
		foreach ( array_unique( $built['names'] ) as $name ) {
			$mapping[] = array(
				'column' => $name,
				'target' => 'POST' === $method ? 'body' : 'query',
				'name'   => $name,
			);
		}
		$name    = mb_substr( 'WooCommerce: ' . $route, 0, 80 );
		$created = $this->client->create_webset(
			array(
				'name'             => $name,
				'kind'             => 'route',
				'rows'             => $built['rows'],
				'target'           => array(
					'vendor' => $vendor,
					'path'   => ApiClay_Client::encode_path( $path ),
					'method' => $method,
				),
				'mapping'          => $mapping,
				'max_cost_credits' => (float) $limit,
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$data = is_array( $created['data'] ) ? $created['data'] : array();
		$id   = isset( $data['webset_id'] ) ? $data['webset_id'] : ( isset( $data['webset']['webset_id'] ) ? $data['webset']['webset_id'] : '' );
		$id   = ApiClay_Client::sanitize_bridge_id( (string) $id, 'webset_id' );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$jobs        = self::jobs();
		$jobs[ $id ] = array(
			'name'    => $name,
			'created' => time(),
			'rows'    => count( $built['rows'] ),
			'saves'   => $saves,
			'rule'    => $rule,
			'written' => 0,
		);
		update_option( self::JOBS_OPTION, array_slice( $jobs, -self::MAX_JOBS, null, true ), false );
		return array(
			'id'   => $id,
			'rows' => count( $built['rows'] ),
		);
	}

	/**
	 * Bulk jobs started here.
	 *
	 * @return array
	 */
	private static function jobs() {
		$jobs = get_option( self::JOBS_OPTION, array() );
		return is_array( $jobs ) ? $jobs : array();
	}

	/**
	 * Bulk jobs started here, with their present state. Free.
	 *
	 * @return array
	 */
	public function fill_jobs() {
		$out = array();
		foreach ( array_reverse( self::jobs(), true ) as $id => $job ) {
			$now  = $this->client->get_webset( $id );
			$info = array();
			if ( ! is_wp_error( $now ) && is_array( $now['data'] ) ) {
				$info = isset( $now['data']['webset'] ) && is_array( $now['data']['webset'] ) ? $now['data']['webset'] : $now['data'];
			}
			$out[] = array(
				'id'      => (string) $id,
				'name'    => $job['name'],
				'created' => (int) $job['created'],
				'rows'    => (int) $job['rows'],
				'written' => (int) $job['written'],
				'info'    => $info,
				'error'   => is_wp_error( $now ) ? $now->get_error_message() : '',
			);
		}
		return array( 'jobs' => $out );
	}

	/**
	 * Pause, continue or cancel a job, or take it off the list.
	 *
	 * @param array $input id, act.
	 * @return array|WP_Error
	 */
	public function fill_control( $input ) {
		$id   = isset( $input['id'] ) ? (string) $input['id'] : '';
		$act  = isset( $input['act'] ) ? sanitize_key( (string) $input['act'] ) : '';
		$jobs = self::jobs();
		if ( ! isset( $jobs[ $id ] ) ) {
			return new WP_Error( 'apiclay_fill', __( 'This job is not in the list any more.', 'apiclay' ) );
		}
		if ( 'forget' === $act ) {
			unset( $jobs[ $id ] );
			update_option( self::JOBS_OPTION, $jobs, false );
			return array( 'ok' => true );
		}
		$calls = array(
			'pause'  => 'pause_webset',
			'resume' => 'resume_webset',
			'cancel' => 'cancel_webset',
		);
		if ( ! isset( $calls[ $act ] ) ) {
			return new WP_Error( 'apiclay_fill', __( 'Unknown action.', 'apiclay' ) );
		}
		$done = call_user_func( array( $this->client, $calls[ $act ] ), $id );
		return is_wp_error( $done ) ? $done : array( 'ok' => true );
	}

	/**
	 * Show or save the results of a job, some products at a time. Reading results is free.
	 *
	 * @param array $input id, offset, limit, any_jump, write.
	 * @return array|WP_Error
	 */
	public function fill_results( $input ) {
		$id   = isset( $input['id'] ) ? (string) $input['id'] : '';
		$jobs = self::jobs();
		if ( ! isset( $jobs[ $id ] ) ) {
			return new WP_Error( 'apiclay_fill', __( 'This job is not in the list any more.', 'apiclay' ) );
		}
		$job    = $jobs[ $id ];
		$write  = ! empty( $input['write'] );
		$offset = isset( $input['offset'] ) ? absint( $input['offset'] ) : 0;
		$limit  = $write ? 20 : 10;
		$answer = $this->client->get_webset_rows(
			$id,
			array(
				'offset' => $offset,
				'limit'  => $limit,
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$rows  = isset( $answer['data']['rows'] ) && is_array( $answer['data']['rows'] ) ? $answer['data']['rows'] : array();
		$total = isset( $answer['data']['total'] ) ? absint( $answer['data']['total'] ) : (int) $job['rows'];
		$items = array();
		$saved = 0;
		foreach ( $rows as $row ) {
			$product = $this->editable( isset( $row['input']['wc_product_id'] ) ? $row['input']['wc_product_id'] : 0 );
			$item    = array(
				'title'   => is_wp_error( $product ) ? '' : self::title( $product ),
				'changes' => array(),
				'note'    => is_wp_error( $product ) ? $product->get_error_message() : '',
			);
			$status  = isset( $row['status'] ) ? strtolower( (string) $row['status'] ) : '';
			if ( '' === $item['note'] && 'ok' !== $status ) {
				$item['note'] = in_array( $status, array( '', 'pending', 'queued', 'running' ), true )
					? __( 'No answer yet.', 'apiclay' )
					: __( 'The API gave no answer for this product.', 'apiclay' );
			}
			if ( '' === $item['note'] ) {
				$result = isset( $row['result'] ) ? $row['result'] : null;
				if ( is_string( $result ) ) {
					$decoded = json_decode( $result, true );
					$result  = null === $decoded ? $result : $decoded;
				}
				// ApiClay keeps 64 KB of an answer. A longer one is cut text, so no value inside it can be read.
				if ( ! empty( $row['truncated'] ) && is_string( $result ) && array_filter( array_column( $job['saves'], 'path' ), 'strlen' ) ) {
					$item['note'] = __( 'This answer is over 64 KB, so the value was cut off.', 'apiclay' );
				}
			}
			if ( '' === $item['note'] ) {
				$changed = false;
				foreach ( $job['saves'] as $save ) {
					$value = self::value_at( $result, $save['path'] );
					$done  = self::set_value( $product, $save['target'], $save['key'], $value, $job['rule'], ! empty( $input['any_jump'] ), $write );
					$label = '' !== $save['key'] ? $save['key'] : str_replace( '_', ' ', $save['target'] );
					if ( is_wp_error( $done ) ) {
						$item['changes'][] = array(
							'label' => $label,
							'note'  => $done->get_error_message(),
						);
						continue;
					}
					$changed           = true;
					$item['changes'][] = array(
						'label' => $label,
						'old'   => $done['old'],
						'new'   => $done['new'],
					);
				}
				if ( $write && $changed ) {
					$product->save();
					++$saved;
				}
			}
			$items[] = $item;
		}
		$next = $offset + count( $rows );
		if ( $write && $saved ) {
			$jobs                   = self::jobs();
			$jobs[ $id ]['written'] = $next;
			update_option( self::JOBS_OPTION, $jobs, false );
		}
		return array(
			'items' => $items,
			'saved' => $saved,
			'total' => $total,
			'next'  => count( $rows ) > 0 && $next < $total ? $next : 0,
		);
	}

	/**
	 * Read "items[0].price" or "items.0.price" from an answer.
	 *
	 * @param mixed  $data Answer.
	 * @param string $path Path, or an empty text for the whole answer.
	 * @return mixed|null
	 */
	public static function value_at( $data, $path ) {
		return ApiClay_Client::extract_field( $data, preg_replace( '/\[(\d+)\]/', '.$1', (string) $path ) );
	}
}
