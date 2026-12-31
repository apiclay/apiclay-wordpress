<?php
/**
 * Price rules: "same price", "+10%", "+5", an exchange rate, and a price ending such as .99.
 *
 * One place for products from links, price changes, bulk filling and monitors. The rules are the same as in
 * ApiClay's Shopify app, but the number of decimals is the store's own.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads prices from text and calculates new ones.
 */
class ApiClay_Pricing {

	const MAX_PRICE = 1000000000;
	const ENDINGS   = array( '', '0.99', '0.95', '0.00' );

	/**
	 * Read one number of a rule.
	 *
	 * @param array  $raw      Submitted rule.
	 * @param string $key      Name of the number.
	 * @param string $label    Words for the error message.
	 * @param float  $fallback Value of an empty field.
	 * @return float|WP_Error
	 */
	private static function rule_number( $raw, $key, $label, $fallback ) {
		$value = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? trim( (string) $raw[ $key ] ) : '';
		if ( '' === $value ) {
			return $fallback;
		}
		$value = str_replace( ',', '.', $value );
		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
			/* translators: %s: name of the field. */
			return new WP_Error( 'apiclay_price_rule', sprintf( __( '%s must be a number.', 'apiclay' ), $label ) );
		}
		return (float) $value;
	}

	/**
	 * Check a price rule.
	 *
	 * @param mixed $raw Submitted rule: percent, amount, rate, ending.
	 * @return array|WP_Error
	 */
	public static function validate_rule( $raw ) {
		$raw    = is_array( $raw ) ? $raw : array();
		$labels = array(
			'percent' => __( 'The percentage', 'apiclay' ),
			'amount'  => __( 'The amount', 'apiclay' ),
			'rate'    => __( 'The exchange rate', 'apiclay' ),
		);
		$rule   = array();
		foreach ( $labels as $key => $label ) {
			$number = self::rule_number( $raw, $key, $label, 'rate' === $key ? 1.0 : 0.0 );
			if ( is_wp_error( $number ) ) {
				return $number;
			}
			$rule[ $key ] = $number;
		}
		$rule['ending'] = isset( $raw['ending'] ) && is_scalar( $raw['ending'] ) ? trim( (string) $raw['ending'] ) : '';
		if ( $rule['percent'] <= -100 ) {
			return new WP_Error( 'apiclay_price_rule', __( 'The percentage must be more than -100.', 'apiclay' ) );
		}
		if ( $rule['rate'] <= 0 ) {
			return new WP_Error( 'apiclay_price_rule', __( 'The exchange rate must be more than 0.', 'apiclay' ) );
		}
		if ( ! in_array( $rule['ending'], self::ENDINGS, true ) ) {
			return new WP_Error( 'apiclay_price_rule', __( 'The price ending must be .99, .95 or .00.', 'apiclay' ) );
		}
		return $rule;
	}

	/**
	 * Read 12.5, "12.50", "$1,299.00", "1.299,00 €" or "Rs. 1,299".
	 *
	 * Null when there is no single clear price: "1.299" is 1299 in much of Europe and 1.299 elsewhere, so the
	 * shop owner decides.
	 *
	 * @param mixed $value Number or text.
	 * @return float|null
	 */
	public static function read_price( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( (float) $value ) && $value > 0 && $value < self::MAX_PRICE ? (float) $value : null;
		}
		if ( ! is_string( $value ) || strlen( $value ) > 500 ) {
			return null;
		}
		$text = str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", "'" ), ' ', $value );
		if ( 1 !== preg_match_all( '/\d(?:[\d.,]|\s(?=\d{3}(?:\D|$)))*/', $text, $found ) ) {
			return null;
		}
		$text  = rtrim( preg_replace( '/\s/', '', $found[0][0] ), '.,' );
		$dot   = strrpos( $text, '.' );
		$comma = strrpos( $text, ',' );
		if ( false !== $dot && false !== $comma ) {
			$text = $dot > $comma ? str_replace( ',', '', $text ) : str_replace( ',', '.', str_replace( '.', '', $text ) );
		} elseif ( false !== $comma ) {
			// "1,299" and "12,34,567" are thousands. "12,50" is a decimal.
			$text = preg_match( '/,\d{3}$/', $text ) ? str_replace( ',', '', $text ) : str_replace( ',', '.', $text );
		} elseif ( substr_count( $text, '.' ) > 1 ) {
			$text = str_replace( '.', '', $text );
		} elseif ( preg_match( '/^\d{1,3}\.\d{3}$/', $text ) ) {
			return null;
		}
		if ( ! is_numeric( $text ) ) {
			return null;
		}
		$number = (float) $text;
		return $number > 0 && $number < self::MAX_PRICE ? $number : null;
	}

	/**
	 * True for less than half or more than double. A mistake in an answer must not sell a product for 0.01.
	 *
	 * @param mixed $current Price now. A product without a price takes any price.
	 * @param mixed $next    New price.
	 * @return bool
	 */
	public static function is_unlikely( $current, $next ) {
		$current = (float) $current;
		$next    = (float) $next;
		return $current > 0 && ( $next < $current / 2 || $next > $current * 2 );
	}

	/**
	 * Calculate the new price, such as "13.99".
	 *
	 * @param mixed    $price    Price to start from.
	 * @param mixed    $raw_rule Price rule.
	 * @param int|null $decimals Number of decimals, or null for the store's own.
	 * @return string|WP_Error
	 */
	public static function apply_rule( $price, $raw_rule, $decimals = null ) {
		$rule = self::validate_rule( $raw_rule );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$base = self::read_price( $price );
		if ( null === $base ) {
			return new WP_Error( 'apiclay_no_price', __( 'No clear price was found.', 'apiclay' ) );
		}
		if ( null === $decimals ) {
			$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		}
		$result = round( $base * $rule['rate'] * ( 1 + $rule['percent'] / 100 ) + $rule['amount'], $decimals );
		// A store without decimals, such as one in yen, cannot use .99.
		if ( '' !== $rule['ending'] && $decimals >= 2 ) {
			$tail  = (float) $rule['ending'];
			$whole = floor( $result );
			// Never below the price that the rule gives.
			if ( $whole + $tail < $result - 0.000000001 ) {
				++$whole;
			}
			$result = $whole + $tail;
		}
		if ( $result <= 0 || $result >= self::MAX_PRICE ) {
			return new WP_Error( 'apiclay_price_rule', __( 'The new price must be more than 0.', 'apiclay' ) );
		}
		return number_format( $result, $decimals, '.', '' );
	}

	/**
	 * Read a price that a person typed, in the store's own writing ("12,50" or "12.50").
	 * A text with two meanings, such as "1.299", is refused unless the store's settings decide it.
	 *
	 * @param mixed $text Typed price.
	 * @return string|WP_Error Price with a dot, as WooCommerce saves it.
	 */
	public static function typed_price( $text ) {
		$text      = is_scalar( $text ) ? preg_replace( "/[\\s'\\x{00a0}\\x{202f}\\x{2019}]/u", '', (string) $text ) : '';
		$point     = wc_get_price_decimal_separator();
		$thousands = wc_get_price_thousand_separator();
		$places    = max( 2, wc_get_price_decimals() );
		$grouped   = '' !== $thousands && $thousands !== $point && preg_match( '/^\d{1,3}(' . preg_quote( $thousands, '/' ) . '\d{3})+(' . preg_quote( $point, '/' ) . '\d{1,' . $places . '})?$/', $text );
		if ( $grouped ) {
			$price = str_replace( array( $thousands, $point ), array( '', '.' ), $text );
		} elseif ( preg_match( '/^\d+(' . preg_quote( $point, '/' ) . '\d{1,' . $places . '})?$/', $text ) ) {
			$price = str_replace( $point, '.', $text );
		} elseif ( preg_match( '/^\d+[.,]\d{1,2}$/', $text ) ) {
			// One or two digits at the end can only be cents.
			$price = str_replace( ',', '.', $text );
		} else {
			$price = '';
		}
		$price = '' === $price ? '' : wc_format_decimal( $price, wc_get_price_decimals() );
		if ( ! is_numeric( $price ) || $price <= 0 || $price >= self::MAX_PRICE ) {
			/* translators: %s: example price. */
			return new WP_Error( 'apiclay_price', sprintf( __( 'The price must be a number such as %s.', 'apiclay' ), wc_format_localized_price( '12.99' ) ) );
		}
		return (string) $price;
	}
}
