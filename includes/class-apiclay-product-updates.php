<?php
/**
 * "Update existing products": finds products by SKU, shows old and new values, saves them, and puts them back.
 *
 * The page sends some products at a time. A preview changes nothing. Saving takes exact values, not rules,
 * so sending the same request twice changes nothing the second time.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Changes products that are in the store already.
 */
class ApiClay_Product_Updates {

	/**
	 * Old values, kept on the product itself. One option with thousands of descriptions would be too large.
	 */
	const UNDO_META     = '_apiclay_update_undo';
	const RUN_OPTION    = 'apiclay_update_run';
	const AT_ONCE       = 50;
	const UNDO_AT_ONCE  = 25;
	const CODES_AT_ONCE = 200;
	const MAX_FIELDS    = 20;

	/**
	 * Values that a size or colour has itself.
	 */
	const OWN = array( 'price', 'sale_price', 'cost', 'sku', 'barcode', 'weight', 'length', 'width', 'height', 'stock', 'meta' );

	/**
	 * Values that belong to the whole product.
	 */
	const WHOLE = array( 'title', 'description', 'short_description', 'category', 'tag', 'brand', 'detail' );

	const MONEY = array( 'price', 'sale_price', 'cost' );
	const SIZES = array( 'weight', 'length', 'width', 'height' );

	/**
	 * Gateway client.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Other product tools.
	 *
	 * @var ApiClay_Store
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client $client Gateway client.
	 */
	public function __construct( ApiClay_Client $client ) {
		$this->client = $client;
		$this->store  = new ApiClay_Store( $client );
	}

	/**
	 * What this store can save, for the page.
	 *
	 * @return array
	 */
	public static function features() {
		return array(
			'cost'    => self::has_cost(),
			'barcode' => self::has_barcode(),
			'brand'   => taxonomy_exists( 'product_brand' ),
			'undo'    => '' !== (string) get_option( self::RUN_OPTION, '' ),
		);
	}

	/**
	 * True when WooCommerce keeps a buy price. The shop owner turns this on in WooCommerce.
	 *
	 * Before WooCommerce 9.7 the feature was a test and a size or colour kept its cost in another way.
	 *
	 * @return bool
	 */
	private static function has_cost() {
		return method_exists( 'WC_Product_Variation', 'get_cogs_value_is_additive' )
			&& class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' )
			&& \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'cost_of_goods_sold' );
	}

	/**
	 * True when WooCommerce has a barcode field (since 9.2).
	 *
	 * @return bool
	 */
	private static function has_barcode() {
		return method_exists( 'WC_Product', 'set_global_unique_id' );
	}

	/**
	 * SKU or barcode in the form that is compared: small and capital letters are the same.
	 *
	 * @param mixed $code SKU or barcode.
	 * @return string
	 */
	private static function code_key( $code ) {
		return is_scalar( $code ) ? wc_strtolower( trim( (string) $code ) ) : '';
	}

	/**
	 * Find products and their sizes or colours by SKU or barcode. Free.
	 *
	 * A code that is on two products is returned twice, so the page can say so.
	 *
	 * @param array $input codes, by (sku or barcode), which, value.
	 * @return array|WP_Error
	 */
	public function find( $input ) {
		global $wpdb;
		$barcode = isset( $input['by'] ) && 'barcode' === $input['by'];
		if ( $barcode && ! self::has_barcode() ) {
			return new WP_Error( 'apiclay_no_barcode', __( 'Your WooCommerce version has no barcode field.', 'apiclay' ) );
		}
		$raw = isset( $input['codes'] ) && is_array( $input['codes'] ) ? $input['codes'] : array();
		if ( count( $raw ) > self::CODES_AT_ONCE ) {
			return new WP_Error( 'apiclay_too_many', __( 'Too many products in one request.', 'apiclay' ) );
		}
		$codes = array();
		foreach ( $raw as $code ) {
			$key = self::code_key( $code );
			if ( '' !== $key && strlen( $key ) <= 200 ) {
				$codes[ $key ] = trim( (string) $code );
			}
		}
		if ( empty( $codes ) ) {
			return array( 'found' => array() );
		}
		// WooCommerce's own table for these lookups. One of two fixed column names.
		$column = $barcode ? 'global_unique_id' : 'sku';
		$places = implode( ', ', array_fill( 0, count( $codes ), '%s' ) );
		// The number of %s follows the number of codes, so the checker cannot count them.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT posts.ID AS id, posts.post_parent AS parent, posts.post_type AS type, lookup.sku AS sku, lookup.%i AS code
				FROM {$wpdb->posts} AS posts
				INNER JOIN {$wpdb->prefix}wc_product_meta_lookup AS lookup ON posts.ID = lookup.product_id
				WHERE posts.post_type IN ( 'product', 'product_variation' )
				AND posts.post_status NOT IN ( 'trash', 'auto-draft' )
				AND lookup.%i IN ( {$places} )
				ORDER BY posts.ID",
				array_merge( array( $column, $column ), array_values( $codes ) )
			)
		);
		// phpcs:enable

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// The database also takes "é" for "e". That is another code.
			if ( ! isset( $codes[ self::code_key( $row->code ) ] ) ) {
				continue;
			}
			$out[] = array(
				'id'     => (int) $row->id,
				'parent' => 'product_variation' === $row->type ? (int) $row->parent : 0,
				'sku'    => (string) $row->sku,
				'code'   => (string) $row->code,
				'chosen' => true,
			);
		}
		$which = isset( $input['which'] ) ? sanitize_key( (string) $input['which'] ) : 'all';
		if ( $out && 'all' !== $which ) {
			$products = array();
			foreach ( $out as $one ) {
				$id              = $one['parent'] ? $one['parent'] : $one['id'];
				$products[ $id ] = $id;
			}
			$args = ApiClay_Store::product_query( $input, 1, count( $products ) );
			if ( is_wp_error( $args ) ) {
				return $args;
			}
			$args['post__in']      = array_values( $products );
			$args['no_found_rows'] = true;
			$query                 = new WP_Query( $args );
			$chosen                = array_flip( array_map( 'intval', $query->posts ) );
			foreach ( $out as $at => $one ) {
				$out[ $at ]['chosen'] = isset( $chosen[ $one['parent'] ? $one['parent'] : $one['id'] ] );
			}
		}
		return array( 'found' => $out );
	}

	/**
	 * Chosen products with the details that a link or an API call needs, one page at a time. Free.
	 *
	 * @param array $input which, value, page, or ids; needs; options for sizes and colours too.
	 * @return array|WP_Error
	 */
	public function products( $input ) {
		$needs = array_intersect( array( 'name', 'sku', 'barcode', 'brand', 'price', 'link', 'id' ), isset( $input['needs'] ) && is_array( $input['needs'] ) ? $input['needs'] : array() );
		$next  = 0;
		if ( isset( $input['ids'] ) && is_array( $input['ids'] ) ) {
			$ids = array_slice( array_filter( array_map( 'absint', array_filter( $input['ids'], 'is_scalar' ) ) ), 0, self::AT_ONCE );
		} else {
			$page = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
			$args = ApiClay_Store::product_query( $input, $page, self::AT_ONCE );
			if ( is_wp_error( $args ) ) {
				return $args;
			}
			$query = new WP_Query( $args );
			$ids   = $query->posts;
			$next  = $page < $query->max_num_pages ? $page + 1 : 0;
		}
		_prime_post_caches( $ids );
		$out = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$out[] = self::details( $product, $needs );
			if ( ! empty( $input['options'] ) && $product->is_type( 'variable' ) ) {
				$children = $product->get_children();
				_prime_post_caches( $children );
				foreach ( array_filter( array_map( 'wc_get_product', $children ) ) as $child ) {
					$out[] = self::details( $child, $needs );
				}
			}
		}
		return array(
			'items'     => $out,
			'next_page' => $next,
		);
	}

	/**
	 * One product for the list of the page.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $needs   Details to add.
	 * @return array
	 */
	private static function details( $product, $needs ) {
		$parent = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;
		$has    = array();
		foreach ( $needs as $need ) {
			if ( 'brand' === $need ) {
				$terms = taxonomy_exists( 'product_brand' ) ? get_the_terms( $parent ? $parent : $product->get_id(), 'product_brand' ) : array();
				$value = is_array( $terms ) && $terms ? $terms[0]->name : '';
			} else {
				$value = ApiClay_Store::product_value( $product, $need );
			}
			if ( 'link' === $need && '' === $value && $parent ) {
				$value = (string) get_post_meta( $parent, ApiClay_Content::SOURCE_META, true );
			}
			$has[ $need ] = mb_substr( (string) $value, 0, 2000 );
		}
		return array(
			'id'     => $product->get_id(),
			'parent' => $parent,
			'title'  => ApiClay_Store::title( $product ),
			'has'    => (object) $has,
		);
	}

	/**
	 * Chosen products without a SKU. Free.
	 *
	 * A product with sizes or colours is left out, because those have the SKUs.
	 *
	 * @param array $input which, value.
	 * @return array|WP_Error
	 */
	public function without_sku( $input ) {
		$args = ApiClay_Store::product_query( $input, 1, 20 );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args['meta_query'] = array(
			'relation' => 'OR',
			array(
				'key'     => '_sku',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'   => '_sku',
				'value' => '',
			),
		);
		$taxes              = isset( $args['tax_query'] ) ? $args['tax_query'] : array();
		$taxes[]            = array(
			'taxonomy' => 'product_type',
			'field'    => 'slug',
			'terms'    => array( 'variable', 'grouped' ),
			'operator' => 'NOT IN',
		);
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		$args['tax_query'] = $taxes;
		$query             = new WP_Query( $args );
		$titles            = array();
		foreach ( $query->posts as $id ) {
			$titles[] = html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, 'UTF-8' );
		}
		return array(
			'total'  => (int) $query->found_posts,
			'titles' => $titles,
		);
	}

	/**
	 * CSS selectors that the person typed, as fields of ApiClay's page reader.
	 *
	 * @param mixed  $raw    List of name, css and attr.
	 * @param string $prefix Start of each name.
	 * @return array|WP_Error
	 */
	private static function selectors( $raw, $prefix = '' ) {
		$out = array();
		foreach ( is_array( $raw ) ? array_slice( $raw, 0, self::MAX_FIELDS ) : array() as $one ) {
			$name = isset( $one['name'] ) && is_string( $one['name'] ) ? $one['name'] : '';
			$css  = isset( $one['css'] ) && is_string( $one['css'] ) ? sanitize_text_field( $one['css'] ) : '';
			$attr = isset( $one['attr'] ) && is_string( $one['attr'] ) ? strtolower( $one['attr'] ) : '';
			if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]{0,39}$/', $name ) || '' === $css || ( '' !== $attr && ! preg_match( '/^[a-z_:][a-z0-9_:.-]{0,63}$/', $attr ) ) ) {
				return new WP_Error( 'apiclay_selector', __( 'Each value needs a name of letters and digits, and a CSS selector.', 'apiclay' ) );
			}
			$out[ $prefix . $name ] = '' === $attr ? array( 'css' => $css ) : array(
				'css'  => $css,
				'attr' => $attr,
			);
		}
		return $out;
	}

	/**
	 * Read one web page: a product, or with "rows" a list of products. Uses credits.
	 *
	 * @param array $input url, how, fields, rows.
	 * @return array|WP_Error
	 */
	public function read_page( $input ) {
		$url = ApiClay_Client::sanitize_extract_url( isset( $input['url'] ) ? (string) $input['url'] : '' );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$args = ApiClay_Store::read_args( isset( $input['how'] ) ? $input['how'] : array(), $this->client );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$many   = isset( $input['rows'] );
		$rows   = $many && is_string( $input['rows'] ) ? sanitize_text_field( $input['rows'] ) : '';
		$fields = self::selectors( isset( $input['fields'] ) ? $input['fields'] : array(), $many ? '' : 'my_' );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		if ( $many && ( '' === $rows || empty( $fields ) ) ) {
			return new WP_Error( 'apiclay_selector', __( 'Enter the CSS selector of one product on the page, and at least one value.', 'apiclay' ) );
		}
		if ( $many ) {
			$spec = array(
				'source' => 'html',
				'lists'  => array(
					'items' => array(
						'rows'   => $rows,
						'fields' => $fields,
					),
				),
			);
		} else {
			$spec           = ApiClay_Product_Reader::fields();
			$spec['fields'] = array_merge( $spec['fields'], $fields );
		}
		$args['format']  = 'json';
		$args['extract'] = $spec;
		$answer          = $this->client->extract( $url, $args );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$read = is_array( $answer['data'] ) ? $answer['data'] : array();
		if ( $many ) {
			return array( 'data' => isset( $read['items'] ) && is_array( $read['items'] ) ? $read['items'] : array() );
		}
		$product = ApiClay_Product_Reader::product( $read, $url );
		$data    = array();
		foreach ( array( 'title', 'description', 'price', 'currency', 'brand', 'sku' ) as $name ) {
			if ( null !== $product[ $name ] && '' !== $product[ $name ] ) {
				$data[ $name ] = $product[ $name ];
			}
		}
		// A value that the person asked for replaces the one that was found by itself.
		foreach ( array_keys( $fields ) as $name ) {
			$data[ substr( $name, 3 ) ] = isset( $read[ $name ] ) ? $read[ $name ] : null;
		}
		return array( 'data' => (object) $data );
	}

	/**
	 * Check one "save to" line.
	 *
	 * @param mixed $raw target, key, rule.
	 * @return array|WP_Error
	 */
	private static function line( $raw ) {
		$target = isset( $raw['target'] ) ? sanitize_key( (string) $raw['target'] ) : '';
		$key    = isset( $raw['key'] ) && is_scalar( $raw['key'] ) ? mb_substr( sanitize_text_field( (string) $raw['key'] ), 0, 100 ) : '';
		if ( ! in_array( $target, array_merge( self::OWN, self::WHOLE ), true ) ) {
			return new WP_Error( 'apiclay_target', __( 'Unknown place to save to.', 'apiclay' ) );
		}
		if ( 'detail' === $target && '' === $key ) {
			return new WP_Error( 'apiclay_target', __( 'Give the product detail or custom field a name.', 'apiclay' ) );
		}
		if ( 'meta' === $target && ( '' === $key || '_' === $key[0] ) ) {
			return new WP_Error( 'apiclay_meta', __( 'Give the custom field a name that does not start with _.', 'apiclay' ) );
		}
		if ( 'cost' === $target && ! self::has_cost() ) {
			return new WP_Error( 'apiclay_no_cost', __( 'Turn on "Cost of Goods Sold" in WooCommerce > Settings > Advanced > Features first.', 'apiclay' ) );
		}
		if ( 'barcode' === $target && ! self::has_barcode() ) {
			return new WP_Error( 'apiclay_no_barcode', __( 'Your WooCommerce version has no barcode field.', 'apiclay' ) );
		}
		if ( 'brand' === $target && ! taxonomy_exists( 'product_brand' ) ) {
			return new WP_Error( 'apiclay_no_brand', __( 'Your store has no brands.', 'apiclay' ) );
		}
		$rule = ApiClay_Pricing::validate_rule( isset( $raw['rule'] ) ? $raw['rule'] : array() );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		return array(
			'target' => $target,
			'key'    => in_array( $target, array( 'detail', 'meta' ), true ) ? $key : '',
			'rule'   => $rule,
		);
	}

	/**
	 * Show old and new values. Nothing is saved, and no category, tag or brand is made. Free.
	 *
	 * @param array $input lines with target, key and rule; items with id and values as [ line, value, currency ].
	 * @return array|WP_Error
	 */
	public function check( $input ) {
		$lines = array();
		foreach ( isset( $input['lines'] ) && is_array( $input['lines'] ) ? array_slice( $input['lines'], 0, self::MAX_FIELDS ) : array() as $raw ) {
			$line = self::line( $raw );
			if ( is_wp_error( $line ) ) {
				return $line;
			}
			$lines[] = $line;
		}
		$items = isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : array();
		if ( count( $items ) > self::AT_ONCE ) {
			return new WP_Error( 'apiclay_too_many', __( 'Too many products in one request.', 'apiclay' ) );
		}
		self::load( $items );
		$out = array();
		foreach ( $items as $item ) {
			$id      = isset( $item['id'] ) && is_scalar( $item['id'] ) ? absint( $item['id'] ) : 0;
			$product = $this->store->editable( $id );
			if ( is_wp_error( $product ) ) {
				$out[] = array(
					'id'      => $id,
					'title'   => '#' . $id,
					'note'    => $product->get_error_message(),
					'changes' => array(),
				);
				continue;
			}
			$changes = array();
			foreach ( isset( $item['values'] ) && is_array( $item['values'] ) ? $item['values'] : array() as $value ) {
				$at = is_array( $value ) && isset( $value[0] ) && is_scalar( $value[0] ) ? absint( $value[0] ) : -1;
				if ( isset( $lines[ $at ] ) ) {
					$changes[ $at ] = self::change( $product, $lines[ $at ], isset( $value[1] ) ? $value[1] : null, isset( $value[2] ) && is_string( $value[2] ) ? $value[2] : '' );
				}
			}
			$changes = self::check_sale( $product, $lines, $changes );
			$shown   = array();
			foreach ( $changes as $at => $change ) {
				$shown[] = is_wp_error( $change )
					? array(
						'line' => $at,
						'note' => $change->get_error_message(),
					)
					: array(
						'line'  => $at,
						'old'   => self::short( $change['old'] ),
						'new'   => self::short( $change['new'] ),
						'exact' => $change['exact'],
						'same'  => $change['same'],
						'far'   => $change['far'],
					);
			}
			$out[] = array(
				'id'      => $id,
				'title'   => ApiClay_Store::title( $product ),
				'note'    => '',
				'changes' => $shown,
			);
		}
		return array( 'items' => $out );
	}

	/**
	 * Load the products of one request with few database queries.
	 *
	 * @param array $items Items with an id.
	 * @return void
	 */
	private static function load( $items ) {
		$ids = array();
		foreach ( $items as $item ) {
			if ( isset( $item['id'] ) && is_scalar( $item['id'] ) ) {
				$ids[] = absint( $item['id'] );
			}
		}
		$ids = array_filter( $ids );
		_prime_post_caches( $ids );
		$parents = array_filter( array_map( 'wp_get_post_parent_id', $ids ) );
		if ( $parents ) {
			_prime_post_caches( array_values( array_unique( $parents ) ) );
		}
	}

	/**
	 * Text for the table.
	 *
	 * @param string $text Text or HTML.
	 * @return string
	 */
	private static function short( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', (string) $text ) ), ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );
		return mb_strlen( $text ) > 200 ? mb_substr( $text, 0, 200 ) . '...' : $text;
	}

	/**
	 * One line of plain text.
	 *
	 * @param mixed $value Value of the answer.
	 * @param int   $max   Most letters.
	 * @return string
	 */
	private static function plain( $value, $max ) {
		if ( is_bool( $value ) || ! is_scalar( $value ) ) {
			return '';
		}
		$text = sanitize_text_field( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) );
		return trim( mb_substr( $text, 0, $max ) );
	}

	/**
	 * Names of categories, tags or brands: a list, records with a name, or a text with commas.
	 *
	 * @param mixed $value  Value of the answer.
	 * @param bool  $commas True when a comma starts the next name.
	 * @return array
	 */
	private static function names( $value, $commas ) {
		if ( ! is_array( $value ) ) {
			$value = $commas && is_string( $value ) ? explode( ',', $value ) : array( $value );
		} elseif ( isset( $value['name'] ) ) {
			$value = array( $value );
		}
		$out = array();
		foreach ( array_slice( $value, 0, 20 ) as $one ) {
			$name = self::plain( is_array( $one ) && isset( $one['name'] ) ? $one['name'] : $one, 100 );
			if ( '' !== $name ) {
				$out[ wc_strtolower( $name ) ] = $name;
			}
		}
		return array_values( $out );
	}

	/**
	 * A weight or length in the unit of the store. Null when it is not clear.
	 *
	 * @param mixed  $value  "1.5", "1,5 kg" or a number.
	 * @param string $target weight, length, width or height.
	 * @return string|null
	 */
	private static function size( $value, $target ) {
		if ( is_bool( $value ) || ! is_scalar( $value ) || ! preg_match( '/^(\d+(?:[.,]\d+)?)\s*([a-z]*)\.?$/i', trim( (string) $value ), $found ) ) {
			return null;
		}
		// "1,299" can be 1299 or 1.299.
		if ( preg_match( '/^[1-9]\d{0,2},\d{3}$/', $found[1] ) ) {
			return null;
		}
		$number = (float) str_replace( ',', '.', $found[1] );
		$unit   = strtolower( $found[2] );
		$words  = 'weight' === $target
			? array(
				'kg'  => 'kg',
				'kgs' => 'kg',
				'g'   => 'g',
				'gr'  => 'g',
				'lb'  => 'lbs',
				'lbs' => 'lbs',
				'oz'  => 'oz',
			)
			: array(
				'm'    => 'm',
				'cm'   => 'cm',
				'mm'   => 'mm',
				'in'   => 'in',
				'inch' => 'in',
				'yd'   => 'yd',
			);
		if ( '' !== $unit ) {
			if ( ! isset( $words[ $unit ] ) ) {
				return null;
			}
			$own = strtolower( (string) get_option( 'weight' === $target ? 'woocommerce_weight_unit' : 'woocommerce_dimension_unit' ) );
			if ( $own !== $words[ $unit ] ) {
				$number = 'weight' === $target ? wc_get_weight( $number, $own, $words[ $unit ] ) : wc_get_dimension( $number, $own, $words[ $unit ] );
			}
		}
		$text = number_format( (float) $number, 4, '.', '' );
		return rtrim( rtrim( $text, '0' ), '.' );
	}

	/**
	 * Currency that the source states, when it is not the store's own.
	 *
	 * @param mixed  $value    Price.
	 * @param string $currency Currency next to the price.
	 * @return string|null Empty for the store's own, null when nothing is stated.
	 */
	private static function other_currency( $value, $currency ) {
		$own   = get_woocommerce_currency();
		$codes = get_woocommerce_currencies();
		$found = strtoupper( trim( $currency ) );
		if ( ! isset( $codes[ $found ] ) && is_string( $value ) && preg_match_all( '/(?<![A-Za-z])[A-Z]{3}(?![A-Za-z])/', $value, $words ) ) {
			$known = array_values( array_intersect( $words[0], array_keys( $codes ) ) );
			$found = $known ? $known[0] : '';
		}
		if ( ! isset( $codes[ $found ] ) && is_string( $value ) && preg_match( '/\x{20AC}|\x{00A3}|\x{20B9}/u', $value, $sign ) ) {
			// "$" and "kr" stand for several currencies, so they say nothing.
			$signs = array(
				"\xE2\x82\xAC" => 'EUR',
				"\xC2\xA3"     => 'GBP',
				"\xE2\x82\xB9" => 'INR',
			);
			$found = $signs[ $sign[0] ];
		}
		if ( isset( $codes[ $found ] ) ) {
			return $found === $own ? '' : $found;
		}
		return null;
	}

	/**
	 * Error for a value that is missing.
	 *
	 * @return WP_Error
	 */
	private static function nothing() {
		return new WP_Error( 'apiclay_empty', __( 'The answer is empty, so nothing was changed.', 'apiclay' ) );
	}

	/**
	 * Old and new value of one line. Changes nothing.
	 *
	 * @param WC_Product $product  Product.
	 * @param array      $line     Checked line.
	 * @param mixed      $raw      Value of the answer, or the exact value when saving.
	 * @param string     $currency Currency next to a price.
	 * @param bool       $exact    True when saving: the value was calculated before.
	 * @return array|WP_Error old, new, exact, same and far.
	 */
	private static function change( $product, $line, $raw, $currency = '', $exact = false ) {
		$target = $line['target'];
		$key    = $line['key'];
		if ( null === $raw || '' === $raw || array() === $raw || ( is_string( $raw ) && '' === trim( $raw ) ) ) {
			return self::nothing();
		}
		if ( $product->is_type( 'variation' ) && in_array( $target, self::WHOLE, true ) ) {
			return new WP_Error( 'apiclay_whole', __( 'This belongs to the whole product, not to one size or colour.', 'apiclay' ) );
		}
		$out = array(
			'old'   => '',
			'new'   => '',
			'exact' => '',
			'same'  => false,
			'far'   => false,
		);
		if ( in_array( $target, self::MONEY, true ) ) {
			if ( $product->is_type( 'cost' === $target ? 'grouped' : array( 'variable', 'grouped' ) ) ) {
				return new WP_Error( 'apiclay_has_options', __( 'This product has options with their own prices. Use the SKU of each option.', 'apiclay' ) );
			}
			if ( 'cost' === $target && $product->is_type( 'variation' ) && $product->get_cogs_value_is_additive() ) {
				return new WP_Error( 'apiclay_cost_added', __( 'The cost of this option is added to the cost of its product. Turn that off on the product first.', 'apiclay' ) );
			}
			$rule = $exact ? array() : $line['rule'];
			if ( $exact ) {
				$raw = is_numeric( $raw ) ? (float) $raw : null;
			} else {
				$other = self::other_currency( $raw, $currency );
				if ( '' === $other ) {
					$rule['rate'] = 1.0;
				} elseif ( null !== $other && 1.0 === $rule['rate'] ) {
					/* translators: 1: currency of the answer, 2: currency of the store. */
					return new WP_Error( 'apiclay_currency', sprintf( __( 'This price is in %1$s and your store sells in %2$s. Fill in the exchange rate.', 'apiclay' ), $other, get_woocommerce_currency() ) );
				}
			}
			$new = ApiClay_Pricing::apply_rule( $raw, $rule );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$old          = (string) self::state( $product, $target, $key );
			$out['old']   = wc_format_localized_price( $old );
			$out['new']   = wc_format_localized_price( $new );
			$out['exact'] = $new;
			$out['same']  = '' !== $old && abs( (float) $old - (float) $new ) < 0.000001;
			$out['far']   = ApiClay_Pricing::is_unlikely( $old, $new );
			return $out;
		}
		if ( in_array( $target, self::SIZES, true ) ) {
			$new = self::size( $raw, $target );
			if ( null === $new ) {
				return new WP_Error( 'apiclay_number', __( 'No clear number was found.', 'apiclay' ) );
			}
			$old          = (string) self::state( $product, $target, $key );
			$out['old']   = $old;
			$out['new']   = $new;
			$out['exact'] = $new;
			$out['same']  = '' !== $old && abs( (float) $old - (float) $new ) < 0.000001;
			return $out;
		}

		switch ( $target ) {
			case 'stock':
				if ( $product->is_type( array( 'grouped', 'external' ) ) ) {
					return new WP_Error( 'apiclay_no_stock', __( 'This kind of product has no stock.', 'apiclay' ) );
				}
				if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
					return new WP_Error( 'apiclay_no_stock', __( 'Turn on stock management in WooCommerce > Settings > Products > Inventory first.', 'apiclay' ) );
				}
				$text = is_scalar( $raw ) && ! is_bool( $raw ) ? trim( (string) $raw ) : '';
				$text = preg_match( '/^\d{1,3}(,\d{3})+$/', $text ) ? str_replace( ',', '', $text ) : $text;
				if ( ! preg_match( '/^\d{1,9}(\.\d+)?$/', $text ) ) {
					return new WP_Error( 'apiclay_number', __( 'No clear number was found.', 'apiclay' ) );
				}
				$new          = (string) wc_stock_amount( $text );
				$now          = self::state( $product, $target, $key );
				$out['old']   = $now['manage'] ? (string) $now['quantity'] : __( 'not counted', 'apiclay' );
				$out['new']   = $new;
				$out['exact'] = $new;
				$out['same']  = $now['manage'] && (float) $now['quantity'] === (float) $new;
				return $out;

			case 'title':
			case 'sku':
				$new = self::plain( $raw, 'title' === $target ? 255 : 100 );
				$old = (string) self::state( $product, $target, $key );
				if ( '' === $new ) {
					return self::nothing();
				}
				if ( 'sku' === $target && $new !== $old && ! wc_product_has_unique_sku( $product->get_id(), $new ) ) {
					/* translators: %s: product code. */
					return new WP_Error( 'apiclay_sku', sprintf( __( 'The SKU %s is used by another product.', 'apiclay' ), $new ) );
				}
				break;

			case 'barcode':
				$new = preg_replace( '/[^0-9Xx\-]/', '', self::plain( $raw, 100 ) );
				$old = (string) self::state( $product, $target, $key );
				if ( '' === $new ) {
					return new WP_Error( 'apiclay_number', __( 'No clear number was found.', 'apiclay' ) );
				}
				break;

			case 'description':
			case 'short_description':
				$new = $exact ? self::clean_html( $raw ) : ApiClay_Content::safe_html( $raw );
				$old = (string) self::state( $product, $target, $key );
				if ( '' === self::short( $new ) ) {
					return self::nothing();
				}
				$out['old']   = $old;
				$out['new']   = $new;
				$out['exact'] = $new;
				// A text saved without paragraphs looks the same in the store as one with them.
				$out['same'] = self::mark( $target, $old ) === self::mark( $target, $new ) || self::mark( $target, ApiClay_Content::safe_html( $old ) ) === self::mark( $target, $new );
				return $out;

			case 'category':
			case 'tag':
			case 'brand':
				$names = self::names( $raw, 'brand' !== $target );
				if ( empty( $names ) ) {
					return self::nothing();
				}
				$old = array();
				foreach ( self::state( $product, $target, $key ) as $term_id ) {
					$term = get_term( $term_id );
					if ( ApiClay_Store::is_term( $term ) ) {
						$name                         = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
						$old[ wc_strtolower( $name ) ] = $name;
					}
				}
				$new = array();
				foreach ( $names as $name ) {
					$new[ wc_strtolower( $name ) ] = $name;
				}
				$out['old']   = implode( ', ', $old );
				$out['exact'] = $names;
				if ( 'brand' === $target ) {
					$out['new']  = implode( ', ', $new );
					$out['same'] = ! array_diff_key( $new, $old ) && ! array_diff_key( $old, $new );
				} else {
					// Categories and tags are added. The present ones stay.
					$out['new']  = implode( ', ', $old + $new );
					$out['same'] = ! array_diff_key( $new, $old );
				}
				return $out;

			case 'detail':
				$all  = $product->get_attributes( 'edit' );
				$slug = sanitize_title( $key );
				if ( isset( $all[ $slug ] ) && ( ! is_object( $all[ $slug ] ) || $all[ $slug ]->get_variation() || $all[ $slug ]->is_taxonomy() ) ) {
					return new WP_Error( 'apiclay_detail', __( 'This product detail is used for its options. Choose another name.', 'apiclay' ) );
				}
				$html = str_replace( array( '</li>', '</p>' ), array( ', </li>', ' </p>' ), ApiClay_Content::safe_html( $raw ) );
				$new  = str_replace( '|', '/', mb_substr( trim( self::one_line( $html ), ' ,' ), 0, 1000 ) );
				$now  = self::state( $product, $target, $key );
				$old  = null === $now ? '' : implode( ', ', $now['options'] );
				if ( '' === $new ) {
					return self::nothing();
				}
				break;

			default:
				$html = str_replace( array( '</li>', '</p>' ), array( ', </li>', ' </p>' ), ApiClay_Content::safe_html( $raw ) );
				$new  = trim( self::one_line( $html ), ' ,' );
				$old  = $product->get_meta( $key, true, 'edit' );
				if ( ! is_scalar( $old ) && null !== $old ) {
					return new WP_Error( 'apiclay_meta', __( 'This custom field holds more than a text, so it was left as it is.', 'apiclay' ) );
				}
				$old = (string) $old;
				if ( '' === $new ) {
					return self::nothing();
				}
		}
		$out['old']   = $old;
		$out['new']   = $new;
		$out['exact'] = $new;
		$out['same']  = stripslashes( html_entity_decode( $old, ENT_QUOTES, 'UTF-8' ) ) === stripslashes( html_entity_decode( $new, ENT_QUOTES, 'UTF-8' ) );
		return $out;
	}

	/**
	 * HTML as one line of text.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function one_line( $html ) {
		return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Clean HTML that was made for the preview, without adding paragraphs a second time.
	 *
	 * @param mixed $html HTML.
	 * @return string
	 */
	private static function clean_html( $html ) {
		$html = is_string( $html ) ? preg_replace( '#<(script|style|iframe|noscript)\b[^>]*>.*?</\1>#is', '', $html ) : '';
		$html = preg_replace( '/<!--.*?(?:-->|$)/s', '', wp_kses_post( (string) $html ) );
		return trim( str_replace( '[', '&#91;', (string) $html ) );
	}

	/**
	 * Keep the sale price below the regular price. WooCommerce would end the sale without a word.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $lines   Lines.
	 * @param array      $changes Change or error of each line.
	 * @return array
	 */
	private static function check_sale( $product, $lines, $changes ) {
		$at = array();
		foreach ( $changes as $line => $change ) {
			if ( ! is_wp_error( $change ) ) {
				$at[ $lines[ $line ]['target'] ] = $line;
			}
		}
		$sale = (string) $product->get_sale_price( 'edit' );
		if ( isset( $at['sale_price'] ) ) {
			$new     = $changes[ $at['sale_price'] ]['exact'];
			$regular = isset( $at['price'] ) ? $changes[ $at['price'] ]['exact'] : (string) $product->get_regular_price( 'edit' );
			if ( '' === $regular || (float) $new >= (float) $regular ) {
				$changes[ $at['sale_price'] ] = new WP_Error(
					'apiclay_sale',
					'' === $regular
						? __( 'This product has no regular price, so it cannot have a sale price.', 'apiclay' )
						/* translators: 1: sale price, 2: regular price. */
						: sprintf( __( 'The sale price %1$s is not below the regular price %2$s.', 'apiclay' ), wc_format_localized_price( $new ), wc_format_localized_price( $regular ) )
				);
			} else {
				$sale = $new;
			}
		}
		if ( isset( $at['price'] ) && '' !== $sale && (float) $changes[ $at['price'] ]['exact'] <= (float) $sale ) {
			$changes[ $at['price'] ] = new WP_Error(
				'apiclay_sale',
				/* translators: 1: new regular price, 2: sale price. */
				sprintf( __( 'The new price %1$s is not above the sale price %2$s. Saving it would end the sale.', 'apiclay' ), wc_format_localized_price( $changes[ $at['price'] ]['exact'] ), wc_format_localized_price( $sale ) )
			);
		}
		return $changes;
	}

	/**
	 * Present value of a product, in a form that can be kept and put back.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $target  One of OWN or WHOLE.
	 * @param string     $key     Name of the detail or custom field.
	 * @return mixed
	 */
	private static function state( $product, $target, $key ) {
		switch ( $target ) {
			case 'price':
				return (string) $product->get_regular_price( 'edit' );
			case 'sale_price':
				return (string) $product->get_sale_price( 'edit' );
			case 'cost':
				$cost = $product->get_cogs_value();
				return null === $cost ? '' : wc_float_to_string( $cost );
			case 'title':
				return (string) $product->get_name( 'edit' );
			case 'barcode':
				return (string) $product->get_global_unique_id( 'edit' );
			case 'stock':
				return array(
					'manage'   => (bool) $product->get_manage_stock( 'edit' ),
					'quantity' => (string) $product->get_stock_quantity( 'edit' ),
					'status'   => (string) $product->get_stock_status( 'edit' ),
				);
			case 'category':
			case 'tag':
				$ids = array_map( 'absint', 'tag' === $target ? $product->get_tag_ids( 'edit' ) : $product->get_category_ids( 'edit' ) );
				sort( $ids );
				return $ids;
			case 'brand':
				$terms = get_the_terms( $product->get_id(), 'product_brand' );
				$ids   = is_array( $terms ) ? array_map( 'absint', wp_list_pluck( $terms, 'term_id' ) ) : array();
				sort( $ids );
				return $ids;
			case 'detail':
				$all  = $product->get_attributes( 'edit' );
				$slug = sanitize_title( $key );
				return isset( $all[ $slug ] ) && is_object( $all[ $slug ] ) ? array(
					'name'     => $all[ $slug ]->get_name(),
					'options'  => array_values( array_map( 'strval', $all[ $slug ]->get_options() ) ),
					'position' => (int) $all[ $slug ]->get_position(),
					'visible'  => (bool) $all[ $slug ]->get_visible(),
				) : null;
			case 'meta':
				return $product->meta_exists( $key ) ? (string) $product->get_meta( $key, true, 'edit' ) : null;
			default:
				// sku, weight, length, width, height, description and short_description.
				return (string) call_user_func( array( $product, 'get_' . $target ), 'edit' );
		}
	}

	/**
	 * Short mark of a value, to see later if it is still the same.
	 *
	 * @param string $target One of OWN or WHOLE.
	 * @param mixed  $state  Value from state().
	 * @return string
	 */
	private static function mark( $target, $state ) {
		if ( in_array( $target, array_merge( self::MONEY, self::SIZES ), true ) ) {
			$text = '' === $state ? '' : number_format( (float) $state, 4, '.', '' );
		} elseif ( 'stock' === $target ) {
			$text = $state['manage'] ? 'counted ' . number_format( (float) $state['quantity'], 4, '.', '' ) : 'not counted';
		} elseif ( 'detail' === $target && null !== $state ) {
			$text = $state['name'] . ': ' . implode( ' | ', $state['options'] );
		} else {
			$text = is_string( $state ) ? $state : (string) wp_json_encode( $state );
		}
		// WordPress drops backslashes and changes line ends when some versions of WooCommerce save a text.
		return md5( trim( preg_replace( '/\s+/', ' ', stripslashes( $text ) ) ) );
	}

	/**
	 * Numbers of these categories, tags or brands. New ones are made.
	 *
	 * @param array  $names    Names.
	 * @param string $taxonomy Taxonomy.
	 * @return array
	 * @throws Exception When one cannot be made, so that a brand is never replaced by nothing.
	 */
	private static function term_ids( $names, $taxonomy ) {
		$ids = array();
		foreach ( $names as $name ) {
			$term = term_exists( $name, $taxonomy );
			$term = $term ? $term : wp_insert_term( $name, $taxonomy );
			if ( is_wp_error( $term ) ) {
				throw new Exception( esc_html( $term->get_error_message() ) );
			}
			$ids[] = (int) $term['term_id'];
		}
		sort( $ids );
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Put a value on the product object. The caller saves the product.
	 *
	 * WooCommerce throws an error for a value that it does not take, such as a SKU of another product.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $target  One of OWN or WHOLE, but not brand.
	 * @param string     $key     Name of the detail or custom field.
	 * @param mixed      $value   Exact value.
	 * @return void
	 */
	private static function put( $product, $target, $key, $value ) {
		switch ( $target ) {
			case 'price':
				$product->set_regular_price( $value );
				break;
			case 'cost':
				$product->set_cogs_value( '' === $value ? null : (float) $value );
				break;
			case 'title':
				$product->set_name( $value );
				break;
			case 'barcode':
				$product->set_global_unique_id( $value );
				break;
			case 'stock':
				$product->set_manage_stock( true );
				$product->set_stock_quantity( $value );
				break;
			case 'category':
				$product->set_category_ids( array_values( array_unique( array_merge( $product->get_category_ids( 'edit' ), self::term_ids( $value, 'product_cat' ) ) ) ) );
				break;
			case 'tag':
				$product->set_tag_ids( array_values( array_unique( array_merge( $product->get_tag_ids( 'edit' ), self::term_ids( $value, 'product_tag' ) ) ) ) );
				break;
			case 'detail':
			case 'meta':
				ApiClay_Store::set_value( $product, $target, $key, $value );
				break;
			default:
				// sale_price, sku, weight, length, width, height, description and short_description.
				call_user_func( array( $product, 'set_' . $target ), $value );
		}
	}

	/**
	 * Put an old value back on the product object.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $target  One of OWN or WHOLE, but not brand.
	 * @param string     $key     Name of the detail or custom field.
	 * @param mixed      $old     Value from state().
	 * @return void
	 */
	private static function put_back( $product, $target, $key, $old ) {
		switch ( $target ) {
			case 'stock':
				$product->set_manage_stock( $old['manage'] );
				$product->set_stock_quantity( $old['quantity'] );
				$product->set_stock_status( $old['status'] );
				break;
			case 'category':
				$product->set_category_ids( $old );
				break;
			case 'tag':
				$product->set_tag_ids( $old );
				break;
			case 'detail':
				$all  = $product->get_attributes( 'edit' );
				$slug = sanitize_title( $key );
				unset( $all[ $slug ] );
				if ( null !== $old ) {
					$attribute = new WC_Product_Attribute();
					$attribute->set_name( $old['name'] );
					$attribute->set_options( $old['options'] );
					$attribute->set_position( $old['position'] );
					$attribute->set_visible( $old['visible'] );
					$attribute->set_variation( false );
					$all[ $slug ] = $attribute;
				}
				$product->set_attributes( $all );
				break;
			case 'meta':
				if ( null === $old ) {
					$product->delete_meta_data( $key );
				} else {
					$product->update_meta_data( $key, $old );
				}
				break;
			default:
				self::put( $product, $target, $key, $old );
		}
	}

	/**
	 * Save exact values. The old values are kept before a product is changed.
	 *
	 * @param array $input run; items with id and values as target, key and value.
	 * @return array|WP_Error
	 */
	public function save( $input ) {
		$items = isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : array();
		$run   = isset( $input['run'] ) ? sanitize_key( (string) $input['run'] ) : '';
		if ( '' === $run ) {
			return new WP_Error( 'apiclay_run', __( 'Show the old and new values again, then save.', 'apiclay' ) );
		}
		if ( count( $items ) > self::AT_ONCE ) {
			return new WP_Error( 'apiclay_too_many', __( 'Too many products in one request.', 'apiclay' ) );
		}
		self::load( $items );
		$out     = array();
		$parents = array();
		foreach ( $items as $item ) {
			$id      = isset( $item['id'] ) && is_scalar( $item['id'] ) ? absint( $item['id'] ) : 0;
			$product = $this->store->editable( $id );
			if ( is_wp_error( $product ) ) {
				$out[] = array(
					'id'       => $id,
					'saved'    => 0,
					'problems' => array( $product->get_error_message() ),
				);
				continue;
			}
			$done  = $this->save_one( $product, isset( $item['values'] ) && is_array( $item['values'] ) ? $item['values'] : array(), $run );
			$out[] = array( 'id' => $id ) + $done;
			if ( $done['saved'] && $product->is_type( 'variation' ) ) {
				$parents[ $product->get_parent_id() ] = true;
			}
		}
		ApiClay_Store::refresh_parents( $parents );
		return array( 'items' => $out );
	}

	/**
	 * Save the values of one product.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $values  Values as target, key and value.
	 * @param string     $run     Number of this update.
	 * @return array saved and problems.
	 */
	private function save_one( $product, $values, $run ) {
		$id       = $product->get_id();
		$lines    = array();
		$changes  = array();
		$problems = array();
		foreach ( array_slice( $values, 0, self::MAX_FIELDS ) as $at => $value ) {
			$line           = self::line( $value );
			$lines[ $at ]   = is_wp_error( $line ) ? array( 'target' => '' ) : $line;
			$changes[ $at ] = is_wp_error( $line ) ? $line : self::change( $product, $line, isset( $value['value'] ) ? $value['value'] : null, '', true );
		}
		$undo   = self::undo_of( $id, $run );
		$saved  = 0;
		$brands = null;
		$write  = false;

		$undo['written'] = array();
		foreach ( self::check_sale( $product, $lines, $changes ) as $at => $change ) {
			if ( is_wp_error( $change ) ) {
				$problems[] = $change->get_error_message();
				continue;
			}
			++$saved;
			if ( $change['same'] ) {
				continue;
			}
			$target = $lines[ $at ]['target'];
			$key    = $lines[ $at ]['key'];
			$before = self::state( $product, $target, $key );
			try {
				if ( 'brand' === $target ) {
					$brands = self::term_ids( $change['exact'], 'product_brand' );
					$after  = $brands;
				} else {
					self::put( $product, $target, $key, $change['exact'] );
					$after = self::state( $product, $target, $key );
				}
			} catch ( Exception $err ) {
				--$saved;
				$problems[] = wp_strip_all_tags( $err->getMessage() );
				continue;
			}
			$write = true;
			$field = '' === $key ? $target : $target . ':' . $key;
			// A second save of the same update keeps the first old value.
			$undo['fields'][ $field ] = array(
				'target' => $target,
				'key'    => $key,
				'old'    => isset( $undo['fields'][ $field ] ) ? $undo['fields'][ $field ]['old'] : $before,
				'new'    => self::mark( $target, $after ),
			);
			$undo['written'][]        = $field;
		}
		if ( $write ) {
			self::start_run( $run );
			update_post_meta( $id, self::UNDO_META, wp_slash( $undo ) );
			try {
				$product->save();
				if ( null !== $brands ) {
					wp_set_object_terms( $id, $brands, 'product_brand' );
				}
				$this->note_saved( $id, $undo );
			} catch ( Exception $err ) {
				$saved      = 0;
				$problems[] = wp_strip_all_tags( $err->getMessage() );
			}
		}
		return array(
			'saved'    => $saved,
			'problems' => $problems,
		);
	}

	/**
	 * WordPress can write a text in another way than it was given, such as "&amp;" for "&". Undo compares with
	 * what is really in the store, or it would think that somebody else changed the product.
	 *
	 * @param int   $id   Product ID.
	 * @param array $undo Kept values.
	 * @return void
	 */
	private function note_saved( $id, $undo ) {
		$product = $this->store->editable( $id );
		if ( is_wp_error( $product ) ) {
			return;
		}
		$noted = $undo;
		foreach ( $undo['written'] as $field ) {
			$one                              = $undo['fields'][ $field ];
			$noted['fields'][ $field ]['new'] = self::mark( $one['target'], self::state( $product, $one['target'], $one['key'] ) );
		}
		if ( $noted !== $undo ) {
			update_post_meta( $id, self::UNDO_META, wp_slash( $noted ) );
		}
	}

	/**
	 * Old values of a product that were kept in this update.
	 *
	 * @param int    $id  Product ID.
	 * @param string $run Number of the update.
	 * @return array
	 */
	private static function undo_of( $id, $run ) {
		$undo = get_post_meta( $id, self::UNDO_META, true );
		// A copy of a product takes this field with it, so the product number is checked too.
		if ( is_array( $undo ) && isset( $undo['run'], $undo['id'], $undo['fields'] ) && $undo['run'] === $run && (int) $undo['id'] === (int) $id && is_array( $undo['fields'] ) ) {
			return $undo;
		}
		return array(
			'run'    => $run,
			'id'     => (int) $id,
			'fields' => array(),
		);
	}

	/**
	 * Only the last update can be undone, so its first save removes the old values of the one before.
	 *
	 * @param string $run Number of the update.
	 * @return void
	 */
	private static function start_run( $run ) {
		if ( get_option( self::RUN_OPTION, '' ) !== $run ) {
			delete_post_meta_by_key( self::UNDO_META );
			update_option( self::RUN_OPTION, $run, false );
		}
	}

	/**
	 * Put the old values of the last update back, some products at a time.
	 *
	 * @return array
	 */
	public function undo() {
		$run     = (string) get_option( self::RUN_OPTION, '' );
		$query   = new WP_Query(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => self::UNDO_AT_ONCE,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'       => self::UNDO_META,
			)
		);
		$ids     = array_map( 'absint', $query->posts );
		$back    = 0;
		$skipped = array();
		$parents = array();
		$kept    = 0;
		foreach ( $ids as $id ) {
			$undo    = self::undo_of( $id, $run );
			$product = $this->store->editable( $id );
			if ( is_wp_error( $product ) ) {
				$skipped[] = '#' . $id . ': ' . $product->get_error_message();
				++$kept;
				continue;
			} elseif ( $undo['fields'] ) {
				$done    = self::undo_one( $product, $undo['fields'] );
				$skipped = array_merge( $skipped, $done['skipped'] );
				if ( $done['failed'] ) {
					// The old values stay, so the button can be pressed again.
					++$kept;
					continue;
				}
				$back += $done['back'] ? 1 : 0;
				if ( $done['back'] && $product->is_type( 'variation' ) ) {
					$parents[ $product->get_parent_id() ] = true;
				}
			}
			// Removed last, so a stop in the middle can be continued.
			delete_post_meta( $id, self::UNDO_META );
		}
		ApiClay_Store::refresh_parents( $parents );
		$left = max( 0, (int) $query->found_posts - count( $ids ) + $kept );
		if ( 0 === $left ) {
			// Products in the trash keep their old values until here.
			delete_post_meta_by_key( self::UNDO_META );
			delete_option( self::RUN_OPTION );
		}
		return array(
			'back'    => $back,
			'left'    => $left,
			'skipped' => $skipped,
		);
	}

	/**
	 * Put the old values of one product back.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $fields  Kept values.
	 * @return array back (number of values), skipped, and failed when the product could not be saved.
	 */
	private static function undo_one( $product, $fields ) {
		$title   = ApiClay_Store::title( $product );
		$back    = 0;
		$skipped = array();
		$brands  = null;
		$failed  = false;
		foreach ( $fields as $field ) {
			$target = $field['target'];
			$label  = '' !== $field['key'] ? $field['key'] : str_replace( '_', ' ', $target );
			if ( ( 'cost' === $target && ! self::has_cost() ) || ( 'barcode' === $target && ! self::has_barcode() ) || ( 'brand' === $target && ! taxonomy_exists( 'product_brand' ) ) ) {
				/* translators: 1: product, 2: name of the value. */
				$skipped[] = sprintf( __( '%1$s: the %2$s cannot be put back, because WooCommerce does not keep it now.', 'apiclay' ), $title, $label );
				continue;
			}
			$now = self::mark( $target, self::state( $product, $target, $field['key'] ) );
			if ( $now !== $field['new'] ) {
				if ( $now !== self::mark( $target, $field['old'] ) ) {
					/* translators: 1: product, 2: name of the value. */
					$skipped[] = sprintf( __( '%1$s: the %2$s was changed since then, so it was left as it is.', 'apiclay' ), $title, $label );
				}
				continue;
			}
			try {
				if ( 'brand' === $target ) {
					$brands = array_map( 'absint', $field['old'] );
				} else {
					self::put_back( $product, $target, $field['key'], $field['old'] );
				}
				++$back;
			} catch ( Exception $err ) {
				$skipped[] = $title . ': ' . wp_strip_all_tags( $err->getMessage() );
			}
		}
		if ( $back ) {
			try {
				$product->save();
				if ( null !== $brands ) {
					wp_set_object_terms( $product->get_id(), $brands, 'product_brand' );
				}
			} catch ( Exception $err ) {
				$back      = 0;
				$failed    = true;
				$skipped[] = $title . ': ' . wp_strip_all_tags( $err->getMessage() );
			}
		}
		return array(
			'back'    => $back,
			'skipped' => $skipped,
			'failed'  => $failed,
		);
	}
}
