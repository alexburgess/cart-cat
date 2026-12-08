<?php
namespace Cart_Cat;
defined( 'ABSPATH' ) || exit;

final class Order_Type {
	private const META_KEY = '_pupel_order_type';
	private const CART_CAT_CLUB = 'cart_cat_club';
	private const VALUES = array( 'regular', 'somminar', 'club' );

	public static function labels(): array {
		return array(
			'regular' => __( 'Regular Order', 'cart-cat' ),
			'somminar' => __( 'SOMMinar Order', 'cart-cat' ),
			'club' => __( 'Club Order', 'cart-cat' ),
		);
	}

	public static function valid( $type ): bool {
		return in_array( $type, self::VALUES, true );
	}

	public static function set( $order, string $type ): void {
		// Cart Cat retains responsibility for payment and fulfillment on these orders.
		$order->update_meta_data( self::META_KEY, 'club' === $type ? self::CART_CAT_CLUB : $type );
	}

	public static function current( $order ): string {
		$type = $order->get_meta( self::META_KEY, true, 'edit' );
		return self::CART_CAT_CLUB === $type ? 'club' : ( 'somminar' === $type ? 'somminar' : 'regular' );
	}

	public static function can_edit( $order ): bool {
		return $order instanceof \WC_Order
			&& $order->get_id() > 0
			&& 'shop_order' === $order->get_type()
			&& current_user_can( 'manage_woocommerce' )
			&& '1' === $order->get_meta( '_cart_cat_order', true, 'edit' )
			&& in_array( (string) $order->get_meta( '_pupel_club_release_id', true, 'edit' ), array( '', '0' ), true )
			&& '1' !== (string) $order->get_meta( '_pupel_club_order', true, 'edit' )
			&& in_array( $order->get_meta( self::META_KEY, true, 'edit' ), array( '', 'regular', 'somminar', self::CART_CAT_CLUB ), true );
	}

	public static function save( int $id, $type ) {
		if ( ! self::valid( $type ) ) {
			return self::error( 'order_type_invalid', __( 'Choose a valid order type.', 'cart-cat' ), 400 );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return self::error( 'order_type_forbidden', __( 'You do not have permission to edit this order.', 'cart-cat' ), 403 );
		}

		// Serialize alongside payment and Cart Cat's whole-order prepare flow.
		$lease = Payment_Lock::acquire( $id );
		if ( is_wp_error( $lease ) ) {
			return self::error( 'order_type_busy', __( 'This order is being updated. Try again in a moment.', 'cart-cat' ), 409 );
		}
		try {
			$order = Orders::load( $id );
			if ( is_wp_error( $order ) ) {
				return $order;
			}
			$order->read_meta_data( true );
			if ( ! self::can_edit( $order ) ) {
				return self::error( 'order_type_unavailable', __( 'The order type cannot be changed on this order.', 'cart-cat' ), 409 );
			}
			if ( self::current( $order ) === $type ) {
				return array( 'order_type' => $type );
			}

			// HPOS normally calls the full order save after a metadata update.
			$meta_only = static function () { return false; };
			add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $meta_only, PHP_INT_MAX );
			try {
				self::set( $order, $type );
				$order->save_meta_data();
			} finally {
				remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $meta_only, PHP_INT_MAX );
			}

			$order->read_meta_data( true );
			if ( self::current( $order ) !== $type ) {
				return self::error( 'order_type_save_failed', __( 'The order type could not be saved. Try again.', 'cart-cat' ), 500 );
			}
			return array( 'order_type' => $type );
		} finally {
			Payment_Lock::release( $lease );
		}
	}

	private static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( 'cart_cat_' . $code, $message, array( 'status' => $status ) );
	}
}
