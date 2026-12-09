<?php
namespace Cart_Cat;
defined( 'ABSPATH' ) || exit;

/** Lets staff fill in a product's missing shipping weight and size from Cart Cat. */
final class Shipping_Details {
	private const FIELDS = array( 'weight', 'length', 'width', 'height' );

	/** Quote rows for shipped cart products that lack weight or size. */
	public static function missing( $cart ): array {
		$rows = array();
		foreach ( $cart->get_cart() as $item ) {
			$item_product = $item['data'] ?? null;
			if ( ! $item_product instanceof \WC_Product || ! $item_product->needs_shipping() ) { continue; }
			foreach ( Shipping_Rules::packed_products( $item_product ) as $packed ) {
				$product = $packed[0];
				$missing = Shipping_Rules::missing_fields( $product );
				if ( ! $missing || isset( $rows[ $product->get_id() ] ) ) { continue; }
				$values = array();
				foreach ( self::FIELDS as $field ) { $getter = 'get_' . $field; $values[ $field ] = (string) $product->$getter(); }
				$suggested = Shipping_Rules::suggested_dimensions( $product );
				$rows[ $product->get_id() ] = array(
					'product_id' => $product->get_id(),
					'name' => wp_strip_all_tags( $product === $item_product ? $product->get_name() : sprintf( '%s (in %s)', $product->get_name(), $item_product->get_name() ) ),
					'missing' => $missing,
					'values' => $values,
					'suggested' => $suggested ? $suggested : null,
					'estimated' => $suggested && ! array_diff( $missing, array_keys( $suggested['values'] ) ),
					'can_edit' => current_user_can( 'edit_product', $product->get_parent_id() ?: $product->get_id() ),
				);
			}
		}
		return array_values( $rows );
	}

	public static function units(): array {
		return array( 'weight' => (string) get_option( 'woocommerce_weight_unit', 'lbs' ), 'dimension' => (string) get_option( 'woocommerce_dimension_unit', 'in' ) );
	}

	/** Saves positive values to the product itself (a variation keeps its own fields). */
	public static function save( int $product_id, array $input ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->needs_shipping() ) { return new \WP_Error( 'cart_cat_product', 'This product does not ship.', array( 'status' => 404 ) ); }
		if ( ! current_user_can( 'edit_product', $product->get_parent_id() ?: $product->get_id() ) ) {
			return new \WP_Error( 'cart_cat_forbidden', 'You do not have permission to edit this product.', array( 'status' => 403 ) );
		}
		$changes = array();
		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $input ) || '' === trim( (string) $input[ $field ] ) ) { continue; }
			$value = trim( (string) $input[ $field ] );
			if ( ! is_numeric( $value ) || (float) $value <= 0 || (float) $value > 9999 ) {
				return new \WP_Error( 'cart_cat_dimension', sprintf( 'Enter a %s greater than zero.', $field ), array( 'status' => 400 ) );
			}
			$changes[ $field ] = wc_format_decimal( $value );
		}
		if ( ! $changes ) { return new \WP_Error( 'cart_cat_dimension', 'Enter the missing weight or size.', array( 'status' => 400 ) ); }
		foreach ( $changes as $field => $value ) { $setter = 'set_' . $field; $product->$setter( $value ); }
		$product->save();
		$product = wc_get_product( $product_id );
		$values = array();
		foreach ( self::FIELDS as $field ) { $getter = 'get_' . $field; $values[ $field ] = (string) $product->$getter(); }
		return array( 'product_id' => $product_id, 'values' => $values, 'missing' => Shipping_Rules::missing_fields( $product ) );
	}
}
