<?php
namespace Cart_Cat;
defined( 'ABSPATH' ) || exit;

/**
 * Shows the On Cloud Wine shipping box for a Cart Cat order and lets staff
 * change it. The choice is saved in On Cloud Wine's own order field, which
 * its label screen already reads; Cart Cat only reads On Cloud Wine's box
 * catalog and never changes its settings.
 */
final class Packaging {
	public const ORDER_META = '_pupel_shipping_package';
	private const PELICAN = '\\PickUpPelican\\Connector\\Shipping_Packaging';
	public const MODES = array( 'automatic', 'manual', 'custom' );

	public static function available(): bool {
		return class_exists( self::PELICAN ) && method_exists( self::PELICAN, 'catalog' ) && method_exists( self::PELICAN, 'account' );
	}

	/** Input shape: {mode: automatic|manual|custom, template_id?: string}. */
	public static function normalize( $choice ) {
		if ( null === $choice || array() === $choice ) { return array( 'mode' => 'automatic' ); }
		if ( ! is_array( $choice ) || ! in_array( $choice['mode'] ?? '', self::MODES, true ) ) {
			return new \WP_Error( 'cart_cat_package', 'Choose a valid shipping box.', array( 'status' => 400 ) );
		}
		if ( 'custom' === $choice['mode'] ) {
			if ( ! isset( $choice['size'] ) || null === $choice['size'] ) { return array( 'mode' => 'custom' ); }
			$size = self::normalize_size( $choice['size'] );
			return is_wp_error( $size ) ? $size : array( 'mode' => 'custom', 'size' => $size );
		}
		if ( 'manual' !== $choice['mode'] ) { return array( 'mode' => $choice['mode'] ); }
		$id = (string) ( $choice['template_id'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) ) { return new \WP_Error( 'cart_cat_package', 'Choose a valid shipping box.', array( 'status' => 400 ) ); }
		return array( 'mode' => 'manual', 'template_id' => $id );
	}

	/** Custom package size in inches and pounds: {length,width,height,weight}, all required and positive. */
	public static function normalize_size( $size ) {
		$limits = array( 'length' => 108, 'width' => 108, 'height' => 108, 'weight' => 150 );
		if ( ! is_array( $size ) ) { return new \WP_Error( 'cart_cat_package_size', 'Enter the package length, width, height and weight.', array( 'status' => 400 ) ); }
		$out = array();
		foreach ( $limits as $field => $max ) {
			$value = $size[ $field ] ?? null;
			if ( ! is_numeric( $value ) || (float) $value <= 0 || (float) $value > $max ) {
				return new \WP_Error( 'cart_cat_package_size', sprintf( 'Enter a package %s between 0 and %d %s.', $field, $max, 'weight' === $field ? 'lb' : 'in' ), array( 'status' => 400 ) );
			}
			$out[ $field ] = round( (float) $value, 2 );
		}
		return $out;
	}

	public static function size_label( array $size ): string {
		return sprintf( '%s × %s × %s in, %s lb', $size['length'] + 0, $size['width'] + 0, $size['height'] + 0, $size['weight'] + 0 );
	}

	/** Boxes known to On Cloud Wine, smallest first, with their bottle capacity. */
	public static function options(): array {
		if ( ! self::available() ) { return array(); }
		$class = self::PELICAN;
		$recipes = method_exists( $class, 'recipes' ) ? (array) $class::recipes() : array();
		$options = array();
		foreach ( (array) $class::catalog() as $template ) {
			if ( ! is_array( $template ) || ! is_string( $template['id'] ?? null ) ) { continue; }
			$options[] = array( 'id' => $template['id'], 'name' => sanitize_text_field( (string) ( $template['name'] ?? 'Box' ) ), 'bottle_capacity' => (int) ( $recipes[ $template['id'] ]['capacity'] ?? 0 ) );
		}
		usort( $options, static function ( $a, $b ) { return ( $a['bottle_capacity'] <=> $b['bottle_capacity'] ) ?: strnatcasecmp( $a['name'], $b['name'] ); } );
		return $options;
	}

	/** Wine bottles in the cart, counted the same way as On Cloud Wine (one unit is one bottle). */
	public static function bottles( $cart ): int {
		$count = 0;
		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() ) { continue; }
			if ( ! $product instanceof \Bundle_Bee_Product ) { if ( Shipping_Rules::is_wine( $product, $item ) ) { $count += (int) $item['quantity']; } continue; }
			// A bundle counts each wine bottle inside it.
			foreach ( Shipping_Rules::packed_products( $product ) as list( $component, $per_line ) ) {
				if ( Shipping_Rules::is_wine( $component ) ) { $count += (int) $item['quantity'] * $per_line; }
			}
		}
		return $count;
	}

	/**
	 * Quote presentation: the box On Cloud Wine would choose automatically, the
	 * staff choice and the alternatives. Unknown or retired boxes return a notice.
	 */
	public static function present( $cart, array $choice ): array {
		$options = self::options();
		$bottles = self::bottles( $cart );
		$automatic = null;
		if ( $bottles > 0 ) {
			foreach ( $options as $option ) {
				if ( $option['bottle_capacity'] >= $bottles && ( null === $automatic || $option['bottle_capacity'] < $automatic['bottle_capacity'] ) ) { $automatic = $option; }
			}
		}
		$auto = $automatic ? array( 'mode' => 'manual', 'template_id' => $automatic['id'], 'name' => $automatic['name'] ) : array( 'mode' => 'custom', 'template_id' => null, 'name' => 'Custom package' );
		$selected = $auto; $notice = '';
		if ( 'custom' === $choice['mode'] ) {
			$selected = array( 'mode' => 'custom', 'template_id' => null, 'name' => isset( $choice['size'] ) ? 'Custom package, ' . self::size_label( $choice['size'] ) : 'Custom package' );
			if ( isset( $choice['size'] ) ) { $selected['size'] = $choice['size']; }
		}
		if ( 'manual' === $choice['mode'] ) {
			$match = array_values( array_filter( $options, static function ( $option ) use ( $choice ) { return $option['id'] === $choice['template_id']; } ) );
			if ( $match ) {
				$selected = array( 'mode' => 'manual', 'template_id' => $match[0]['id'], 'name' => $match[0]['name'] );
				if ( $match[0]['bottle_capacity'] > 0 && $bottles > $match[0]['bottle_capacity'] ) { $notice = sprintf( '%s holds %d bottles, but this order has %d.', $match[0]['name'], $match[0]['bottle_capacity'], $bottles ); }
			} else {
				$notice = 'The chosen box is no longer available in On Cloud Wine. Choose another box.';
			}
		}
		return array(
			'available' => self::available(),
			'mode' => $choice['mode'],
			'template_id' => $choice['template_id'] ?? null,
			'size' => $choice['size'] ?? null,
			'wine_bottles' => $bottles,
			'automatic' => $auto,
			'selected' => $selected,
			'options' => $options,
			'warning' => $notice,
			'invalid' => 'manual' === $choice['mode'] && ! array_filter( $options, static function ( $option ) use ( $choice ) { return $option['id'] === $choice['template_id']; } ),
		);
	}

	/** Saves a staff box choice where On Cloud Wine reads it. Automatic leaves On Cloud Wine to decide. */
	public static function apply( $order, array $input ): void {
		$choice = (array) ( $input['fulfillment']['package'] ?? array( 'mode' => 'automatic' ) );
		$shipping = 'shipping' === ( $input['fulfillment']['type'] ?? '' );
		if ( ! self::available() || ! $shipping || 'automatic' === ( $choice['mode'] ?? 'automatic' ) ) {
			if ( self::is_cart_cat_choice( $order ) ) { $order->delete_meta_data( self::ORDER_META ); $order->delete_meta_data( '_cart_cat_package_choice' ); }
			$order->delete_meta_data( '_cart_cat_package_size' );
			return;
		}
		// On Cloud Wine stores no size, so staff copy this into its custom package fields.
		if ( 'custom' === $choice['mode'] && isset( $choice['size'] ) ) {
			$label = self::size_label( $choice['size'] );
			if ( $label !== $order->get_meta( '_cart_cat_package_size' ) ) {
				$order->update_meta_data( '_cart_cat_package_size', $label );
				$order->add_order_note( 'Custom package quoted in Cart Cat: ' . $label . '. Enter this size in On Cloud Wine when buying the label.' );
			}
		}
		else { $order->delete_meta_data( '_cart_cat_package_size' ); }
		$class = self::PELICAN;
		$order->update_meta_data( self::ORDER_META, array( 'account' => $class::account(), 'mode' => $choice['mode'], 'template_id' => 'manual' === $choice['mode'] ? (string) $choice['template_id'] : '' ) );
		$order->update_meta_data( '_cart_cat_package_choice', 'yes' );
	}

	/** Never remove a choice staff made later in On Cloud Wine itself. */
	private static function is_cart_cat_choice( $order ): bool {
		return 'yes' === $order->get_meta( '_cart_cat_package_choice' );
	}
}
