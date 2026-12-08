<?php
namespace Cart_Cat;

defined( 'ABSPATH' ) || exit;

final class Order_Notes {
	public static function is_split( array $input ): bool {
		return array_key_exists( 'staff_notes', $input ) || array_key_exists( 'customer_note', $input );
	}

	public static function reload_required(): \WP_Error {
		return new \WP_Error( 'cart_cat_notes_reload', __( 'Reload Cart Cat to review the separate staff and customer notes before continuing.', 'cart-cat' ), array( 'status' => 409 ) );
	}

	public static function normalize( array $input ) {
		if ( self::is_split( $input ) ) {
			$staff = self::normalize_text( $input, 'staff_notes', 'Enter staff notes of 2,000 characters or fewer.' );
			if ( is_wp_error( $staff ) ) { return $staff; }
			$customer = self::normalize_text( $input, 'customer_note', 'Enter a note to the customer of 2,000 characters or fewer.' );
			if ( is_wp_error( $customer ) ) { return $customer; }
			return array( 'staff_notes' => $staff, 'customer_note' => $customer );
		}
		$notes = self::normalize_text( $input, 'order_notes', 'Enter an order note of 2,000 characters or fewer.' );
		if ( is_wp_error( $notes ) ) { return $notes; }
		$visible = array_key_exists( 'order_notes_visible', $input ) ? $input['order_notes_visible'] : false;
		if ( ! is_bool( $visible ) ) {
			return new \WP_Error( 'cart_cat_order_notes_visible', 'Choose whether the order note is visible to the customer.', array( 'status' => 422 ) );
		}
		return array( 'order_notes' => $notes, 'order_notes_visible' => $visible );
	}

	/** Expose legacy text in one field, while preserving the legacy request shape. */
	public static function separate( array $input ): array {
		if ( self::is_split( $input ) ) {
			return array( 'staff_notes' => (string) ( $input['staff_notes'] ?? '' ), 'customer_note' => (string) ( $input['customer_note'] ?? '' ) );
		}
		$notes = (string) ( $input['order_notes'] ?? '' );
		$visible = true === ( $input['order_notes_visible'] ?? false );
		return $visible ? array( 'staff_notes' => '', 'customer_note' => $notes ) : array( 'staff_notes' => $notes, 'customer_note' => '' );
	}

	private static function normalize_text( array $input, string $key, string $message ) {
		$notes = array_key_exists( $key, $input ) ? $input[ $key ] : '';
		if ( is_string( $notes ) && strlen( $notes ) <= 8000 ) {
			$notes = sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", $notes ) );
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $notes, 'UTF-8' ) : preg_match_all( '/./us', $notes );
			if ( false !== $length && $length <= 2000 ) { return $notes; }
		}
		return new \WP_Error( 'cart_cat_' . $key, $message, array( 'status' => 422 ) );
	}
}
