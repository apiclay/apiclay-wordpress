<?php
/**
 * Finds one product in the data that ApiClay read from a web page.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns the product data of a page into title, price, pictures and description.
 */
class ApiClay_Product_Reader {

	const MAX_IMAGES = 10;

	/**
	 * What ApiClay reads from the page. Most shops describe a product in JSON-LD. The meta tags are for the others.
	 *
	 * @return array
	 */
	public static function fields() {
		$attr = function ( $css, $all = false ) {
			$field = array(
				'css'  => $css,
				'attr' => 'content',
			);
			if ( $all ) {
				$field['all'] = true;
			}
			return $field;
		};
		return array(
			'source'   => 'html',
			'embedded' => array( 'script' => 'ld+json:Product' ),
			'fields'   => array(
				// A product with sizes can be a "ProductGroup". It is read from these blocks.
				'ld_blocks'        => array(
					'css' => 'script[type="application/ld+json"]',
					'all' => true,
				),
				'name'             => array( 'path' => 'name' ),
				'description'      => array( 'path' => 'description' ),
				'image'            => array( 'path' => 'image' ),
				'brand'            => array( 'path' => 'brand' ),
				'sku'              => array( 'path' => 'sku' ),
				'offers'           => array( 'path' => 'offers' ),
				'og_title'         => $attr( 'meta[property="og:title"]' ),
				'h1'               => array( 'css' => 'h1' ),
				'meta_description' => $attr( 'meta[name="description"], meta[property="og:description"]' ),
				'og_images'        => $attr( 'meta[property="og:image"]', true ),
				'meta_price'       => $attr( 'meta[property="product:price:amount"], meta[property="og:price:amount"], meta[itemprop="price"]' ),
				'meta_currency'    => $attr( 'meta[property="product:price:currency"], meta[property="og:price:currency"], meta[itemprop="priceCurrency"]' ),
			),
		);
	}

	/**
	 * True for an array with the keys 0, 1, 2 and so on.
	 *
	 * @param mixed $value Any value.
	 * @return bool
	 */
	public static function is_list( $value ) {
		return is_array( $value ) && ( empty( $value ) || array_keys( $value ) === range( 0, count( $value ) - 1 ) );
	}

	/**
	 * One value or a list, always as a list.
	 *
	 * @param mixed $value Any value.
	 * @return array
	 */
	private static function as_list( $value ) {
		if ( null === $value || '' === $value ) {
			return array();
		}
		return self::is_list( $value ) ? $value : array( $value );
	}

	/**
	 * First of these values that holds text.
	 *
	 * @param array $values Possible values.
	 * @return string
	 */
	private static function first_text( $values ) {
		foreach ( $values as $value ) {
			$text = is_string( $value ) ? trim( wp_strip_all_tags( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) ) ) : '';
			if ( '' !== $text ) {
				return $text;
			}
		}
		return '';
	}

	/**
	 * Picture addresses in any of the forms of schema.org.
	 *
	 * @param mixed $value Text, object or list.
	 * @return array
	 */
	private static function images( $value ) {
		$out = array();
		foreach ( self::as_list( $value ) as $item ) {
			if ( is_array( $item ) ) {
				$item = isset( $item['contentUrl'] ) ? $item['contentUrl'] : ( isset( $item['url'] ) ? $item['url'] : '' );
			}
			if ( is_string( $item ) && '' !== $item ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * Full http(s) address of a link on a page, or an empty text.
	 *
	 * @param string $link     Link.
	 * @param string $page_url Page with the link.
	 * @return string
	 */
	public static function web_address( $link, $page_url = '' ) {
		$link = trim( html_entity_decode( (string) $link, ENT_QUOTES, 'UTF-8' ) );
		if ( '' !== $page_url && ! preg_match( '#^https?://#i', $link ) ) {
			$link = WP_Http::make_absolute_url( $link, $page_url );
		}
		return preg_match( '#^https?://#i', $link ) ? esc_url_raw( $link, array( 'http', 'https' ) ) : '';
	}

	/**
	 * Find a ProductGroup in decoded JSON-LD.
	 *
	 * @param mixed $value Decoded block.
	 * @param int   $depth Present depth.
	 * @return array|null
	 */
	private static function find_group( $value, $depth = 0 ) {
		if ( ! is_array( $value ) || $depth > 4 ) {
			return null;
		}
		if ( self::is_list( $value ) ) {
			foreach ( $value as $item ) {
				$hit = self::find_group( $item, $depth + 1 );
				if ( $hit ) {
					return $hit;
				}
			}
			return null;
		}
		if ( isset( $value['@type'] ) && in_array( 'ProductGroup', self::as_list( $value['@type'] ), true ) ) {
			return $value;
		}
		return isset( $value['@graph'] ) ? self::find_group( $value['@graph'], $depth + 1 ) : null;
	}

	/**
	 * Fields of a ProductGroup in the form of a Product.
	 *
	 * @param mixed $blocks JSON-LD blocks of the page.
	 * @return array
	 */
	private static function group_fields( $blocks ) {
		foreach ( array_slice( self::as_list( $blocks ), 0, 20 ) as $block ) {
			$group = self::find_group( is_string( $block ) ? json_decode( $block, true ) : $block );
			if ( ! $group ) {
				continue;
			}
			$variants = array_values( array_filter( self::as_list( isset( $group['hasVariant'] ) ? $group['hasVariant'] : null ), 'is_array' ) );
			$first    = isset( $variants[0] ) ? $variants[0] : array();
			$images   = isset( $group['image'] ) ? self::images( $group['image'] ) : array();
			$offers   = self::as_list( isset( $group['offers'] ) ? $group['offers'] : null );
			foreach ( $variants as $variant ) {
				$offers = array_merge( $offers, self::as_list( isset( $variant['offers'] ) ? $variant['offers'] : null ) );
				if ( empty( $group['image'] ) && isset( $variant['image'] ) ) {
					$images = array_merge( $images, self::images( $variant['image'] ) );
				}
			}
			return array(
				'name'        => isset( $group['name'] ) ? $group['name'] : '',
				'description' => ! empty( $group['description'] ) ? $group['description'] : ( isset( $first['description'] ) ? $first['description'] : '' ),
				'brand'       => ! empty( $group['brand'] ) ? $group['brand'] : ( isset( $first['brand'] ) ? $first['brand'] : '' ),
				'image'       => $images,
				'offers'      => $offers,
				'has_options' => count( $variants ) > 1,
			);
		}
		return array();
	}

	/**
	 * Turn the fields read from the page into one product.
	 *
	 * @param mixed  $read     Answer of ApiClay.
	 * @param string $page_url Page.
	 * @return array
	 */
	public static function product( $read, $page_url ) {
		$read  = is_array( $read ) ? $read : array();
		$found = empty( $read['name'] ) ? array_merge( $read, self::group_fields( isset( $read['ld_blocks'] ) ? $read['ld_blocks'] : null ) ) : $read;
		$get   = function ( $key ) use ( $found ) {
			return isset( $found[ $key ] ) ? $found[ $key ] : null;
		};

		$offers = array_filter( self::as_list( $get( 'offers' ) ), 'is_array' );
		$nested = array();
		foreach ( $offers as $offer ) {
			if ( isset( $offer['offers'] ) ) {
				$nested = array_merge( $nested, array_filter( self::as_list( $offer['offers'] ), 'is_array' ) );
			}
		}
		$price    = null;
		$currency = '';
		foreach ( array_merge( $offers, $nested ) as $offer ) {
			$specs = self::as_list( isset( $offer['priceSpecification'] ) ? $offer['priceSpecification'] : null );
			$spec  = isset( $specs[0] ) && is_array( $specs[0] ) ? $specs[0] : array();
			foreach ( array( $offer, array( 'price' => isset( $offer['lowPrice'] ) ? $offer['lowPrice'] : null ), $spec ) as $source ) {
				if ( isset( $source['price'] ) ) {
					$price = ApiClay_Pricing::read_price( $source['price'] );
					break;
				}
			}
			$currency = self::first_text( array( isset( $offer['priceCurrency'] ) ? $offer['priceCurrency'] : '', isset( $spec['priceCurrency'] ) ? $spec['priceCurrency'] : '' ) );
			if ( null !== $price ) {
				break;
			}
		}
		if ( null === $price ) {
			$price         = ApiClay_Pricing::read_price( $get( 'meta_price' ) );
			$meta_currency = self::first_text( array( $get( 'meta_currency' ) ) );
			$currency      = '' !== $meta_currency ? $meta_currency : $currency;
		}

		$images = self::images( $get( 'image' ) );
		if ( empty( $images ) ) {
			$images = self::images( $get( 'og_images' ) );
		}
		$addresses = array();
		foreach ( $images as $image ) {
			$address = self::web_address( $image, $page_url );
			if ( '' !== $address ) {
				$addresses[ $address ] = $address;
			}
		}

		$brand = $get( 'brand' );
		$brand = is_array( $brand ) ? ( isset( $brand['name'] ) ? $brand['name'] : '' ) : $brand;
		$sku   = $get( 'sku' );
		return array(
			'url'         => $page_url,
			'title'       => mb_substr( self::first_text( array( $get( 'name' ), $get( 'og_title' ), $get( 'h1' ) ) ), 0, 255 ),
			'description' => self::first_text( array( $get( 'description' ), $get( 'meta_description' ) ) ),
			'brand'       => mb_substr( self::first_text( array( $brand ) ), 0, 255 ),
			'sku'         => mb_substr( self::first_text( array( is_scalar( $sku ) ? (string) $sku : '' ) ), 0, 100 ),
			'images'      => array_slice( array_values( $addresses ), 0, self::MAX_IMAGES ),
			'price'       => $price,
			'currency'    => substr( strtoupper( trim( $currency ) ), 0, 3 ),
			'has_options' => ! empty( $found['has_options'] ),
		);
	}
}
