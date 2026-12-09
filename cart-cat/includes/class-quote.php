<?php
namespace Cart_Cat;
defined( 'ABSPATH' ) || exit;

final class Quote {
	public const SHIPPING_COMPED_META = '_cart_cat_shipping_comped';

	public static function calculate( array $input, bool $fresh = false, bool $retain = false ) {
		return self::with_quote( $input, $fresh, static function ( $quote ) use ( $retain ) {
			if ( ! $retain ) { foreach ( array_keys( $quote ) as $key ) { if ( '_' === substr( $key, 0, 1 ) ) { unset( $quote[ $key ] ); } } }
			return $quote;
		} );
	}
	public static function with_quote( array $input, bool $fresh, callable $callback ) {
		$notes = Order_Notes::normalize( $input );
		if ( is_wp_error( $notes ) ) { return $notes; }
		if ( Order_Notes::is_split( $notes ) ) { unset( $input['order_notes'], $input['order_notes_visible'] ); }
		$input = array_replace( $input, $notes );
		$order_type = array_key_exists( 'order_type', $input ) ? $input['order_type'] : 'regular';
		if ( ! Order_Type::valid( $order_type ) ) { return self::error( 'order_type', 'Choose a valid order type.' ); }
		$input['order_type'] = $order_type;
		$minutes = Stock_Hold::normalize( array_key_exists( 'hold_minutes', $input ) ? $input['hold_minutes'] : Stock_Hold::config()['default_minutes'] );
		if ( is_wp_error( $minutes ) ) { return $minutes; }
		$input['hold_minutes'] = $minutes;
		if ( empty( $input['lines'] ) || ! is_array( $input['lines'] ) || count( $input['lines'] ) > 100 ) { return self::error( 'products', 'Add between 1 and 100 product lines.' ); }
		foreach ( $input['lines'] as &$line ) {
			if ( ! is_array( $line ) ) { return self::error( 'product', 'Invalid product selection.' ); }
			$override = self::normalize_price_override( $line['price_override'] ?? null );
			if ( is_wp_error( $override ) ) { return $override; }
			if ( null === $override ) { unset( $line['price_override'] ); }
			else { $line['price_override'] = $override; }
		}
		unset( $line );
		$discount = (array) ( $input['discount'] ?? array() );
		$amount = $discount['amount'] ?? 0;
		if ( '' === $amount ) { $amount = 0; }
		if ( ! is_numeric( $amount ) || ! is_finite( (float) $amount ) || (float) $amount < 0 || ! in_array( $discount['type'] ?? 'percent', array( 'percent', 'fixed' ), true ) || ! in_array( $discount['mode'] ?? 'add', array( 'add', 'replace' ), true ) ) { return self::error( 'discount', 'Enter a valid discount.' ); }
		$input['discount'] = array( 'type' => $discount['type'] ?? 'percent', 'amount' => wc_format_decimal( $amount ), 'mode' => $discount['mode'] ?? 'add' );
		if ( 'percent' === $input['discount']['type'] && (float) $amount > 100 ) { return self::error( 'discount', 'A percentage discount cannot exceed 100%.' ); }
		$fulfillment = $input['fulfillment'] ?? array();
		if ( ! is_array( $fulfillment ) ) { return self::error( 'fulfillment', 'Choose pickup or shipping.' ); }
		$type = $fulfillment['type'] ?? 'pickup';
		if ( ! in_array( $type, array( 'pickup', 'shipping' ), true ) ) { return self::error( 'fulfillment', 'Choose pickup or shipping.' ); }
		$input['fulfillment']['type'] = $type;
		$comp_shipping = self::normalize_comp_shipping( $fulfillment );
		if ( is_wp_error( $comp_shipping ) ) { return $comp_shipping; }
		if ( ! $comp_shipping ) { unset( $input['fulfillment']['comp_shipping'] ); }
		$package_choice = Packaging::normalize( 'shipping' === $type ? ( $fulfillment['package'] ?? null ) : null );
		if ( is_wp_error( $package_choice ) ) { return $package_choice; }
		if ( 'automatic' === $package_choice['mode'] ) { unset( $input['fulfillment']['package'] ); }
		else { $input['fulfillment']['package'] = $package_choice; }
		if ( class_exists( 'Quantity_Crab_Discounts' ) && ! defined( 'Quantity_Crab_Discounts::CUSTOMER_CONTEXT_VERSION' ) ) { return self::error( 'quantity_compatibility', 'Quantity Crab needs the Cart Cat compatibility update before orders can be calculated.' ); }
		$customer = Customers::resolve( (array) ( $input['customer'] ?? array() ), $fresh );
		if ( is_wp_error( $customer ) ) { return $customer; }
		return Context::run( $customer, $input, static function ( $cart ) use ( $input, $customer, $callback ) {
			foreach ( $input['lines'] as $line ) {
				$result = Catalog::add_to_cart( $cart, $line );
				if ( is_wp_error( $result ) ) { return $result; }
			}
			$stock_error = Catalog::check_bundle_stock( $cart );
			if ( $stock_error ) { return $stock_error; }
			add_filter( 'heat_hold_horse_product_is_wine', array( self::class, 'bundle_has_heat_hold_wine' ), 10, 3 );
			$quote = self::build( $cart, $customer, $input );
			return is_wp_error( $quote ) ? $quote : $callback( $quote );
		} );
	}
	public static function normalize_comp_shipping( array $fulfillment ) {
		if ( array_key_exists( 'comp_shipping', $fulfillment ) && ! is_bool( $fulfillment['comp_shipping'] ) ) {
			return self::error( 'comp_shipping', 'Choose whether to make shipping complimentary.' );
		}
		return 'shipping' === ( $fulfillment['type'] ?? 'pickup' ) && ( $fulfillment['comp_shipping'] ?? false );
	}

	/** Prices use the shop's catalog tax convention, just like native WooCommerce prices. */
	public static function normalize_price_override( $override ) {
		if ( null === $override ) { return null; }
		$type = is_array( $override ) ? ( $override['type'] ?? '' ) : '';
		$value = is_array( $override ) ? ( $override['value'] ?? null ) : null;
		$decimal = is_string( $value ) && preg_match( '/\A(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', trim( $value ) );
		if ( ! in_array( $type, array( 'percent', 'fixed' ), true ) || ! ( is_int( $value ) || is_float( $value ) || $decimal ) ) {
			return self::error( 'price_override', 'Enter a valid item price or percentage discount.' );
		}
		$amount = (float) $value;
		// Keep the unit price within a range that remains representable when multiplied by Woo cart quantities.
		$maximum = 'percent' === $type ? 100 : 99999999;
		if ( ! is_finite( $amount ) || $amount < 0 || $amount > $maximum ) {
			$message = 'percent' === $type ? 'Enter an item discount between 0% and 100%.' : 'Enter an item price between zero and 99,999,999.';
			return self::error( 'price_override', $message );
		}
		$normalized = array( 'type' => $type, 'value' => 'fixed' === $type ? self::money( $amount ) : wc_format_decimal( $amount ) );
		if ( array_key_exists( 'mode', $override ) ) {
			if ( 'percent' !== $type || 'total' !== $override['mode'] ) {
				return self::error( 'price_override', 'Choose a valid item pricing mode.' );
			}
			$normalized['mode'] = 'total';
		}
		return $normalized;
	}
	private static function build( $cart, array $customer, array $input ) {
		$notices = array();
		$pickup = 'pickup' === $input['fulfillment']['type'];
		$needs_shipping = $cart->needs_shipping();
		if ( ! $needs_shipping ) { unset( $input['fulfillment']['comp_shipping'] ); }
		$chosen = (array) ( $input['fulfillment']['rates'] ?? array() );
		$pickup_id = '';
		if ( $pickup ) {
			$locations = (array) get_option( 'pickup_location_pickup_locations', array() );
			$configured_pickup = (string) get_option( 'cart_cat_pickup_rate_id', 'pickup_location:0' );
			foreach ( $locations as $index => $location ) {
				if ( 'pickup_location:' . $index !== $configured_pickup ) { continue; }
				if ( empty( $location['enabled'] ) ) { continue; }
				$address = (array) ( $location['address'] ?? array() );
				if ( 'US' !== ( $address['country'] ?? '' ) || 'VA' !== ( $address['state'] ?? '' ) ) { continue; }
				$pickup_id = 'pickup_location:' . $index;
				Context::pickup( array_merge( array( 'postcode' => '', 'city' => '' ), $address ) );
				break;
			}
			if ( ! $pickup_id ) { return self::error( 'pickup', 'The winery pickup location is unavailable. Check WooCommerce pickup settings.' ); }
			$chosen = array( $pickup_id );
			add_filter( 'woocommerce_shipping_zone_shipping_methods', '__return_empty_array', PHP_INT_MAX );
			add_filter( 'woocommerce_shipping_methods', static function () { return array( 'pickup_location' => '\\Automattic\\WooCommerce\\Blocks\\Shipping\\PickupLocation' ); }, PHP_INT_MAX );
		} elseif ( $needs_shipping ) {
			$address_error = self::validate_address( $customer['shipping'] ?? array() );
			if ( $address_error ) { $notices[] = $address_error; }
			if ( self::vinoshipper_required( $cart, $customer['shipping'] ?? array() ) ) { return self::error( 'vinoshipper', 'This shipment requires Vinoshipper verification. Complete it through the existing website checkout.', array( 'checkout_url' => wc_get_checkout_url() ) ); }
			foreach ( $cart->get_cart() as $item ) {
				if ( $item['data'] instanceof \Bundle_Bee_Product ) {
					add_filter( 'woocommerce_shipping_methods', static function ( $methods ) {
						if ( \WC_Shipping_UPS::class === ( $methods['ups'] ?? null ) && class_exists( \WC_Shipping_UPS::class ) ) {
							$methods['ups'] = Ups_Shipping::class;
						}
						return $methods;
					}, PHP_INT_MAX );
					break;
				}
			}
			// An isolated Woo session has no previous package keys and reruns default selection.
			add_filter( 'woocommerce_shipping_chosen_method', static function ( $default, $rates, $selected ) {
				return is_string( $selected ) && isset( $rates[ $selected ] ) ? $selected : $default;
			}, PHP_INT_MAX, 3 );
		}
		WC()->session->set( 'chosen_shipping_methods', $chosen );
		// Keep eligible provider rates and all existing package eligibility filters.
		add_filter( 'woocommerce_package_rates', static function ( $rates ) use ( $pickup, $pickup_id, $notices ) {
			foreach ( $rates as $key => $rate ) {
				$is_pickup = in_array( $rate->get_method_id(), array( 'pickup_location', 'local_pickup', 'legacy_local_pickup' ), true );
				if ( ( $pickup && $key !== $pickup_id ) || ( ! $pickup && ( $is_pickup || 'vinoshipper' === $rate->get_method_id() || $notices ) ) ) { unset( $rates[ $key ] ); }
			}
			return $rates;
		}, PHP_INT_MAX );
		$waived_rates = array();
		if ( ! empty( $input['fulfillment']['comp_shipping'] ) ) {
			add_filter( 'woocommerce_shipping_packages', static function ( $packages ) use ( &$waived_rates ) {
				$waived_rates = array();
				foreach ( $packages as $index => &$package ) {
					if ( empty( $package['rates'] ) ) { continue; }
					$selected = wc_get_chosen_shipping_method_for_package( $index, $package );
					$rate = $package['rates'][ $selected ] ?? null;
					if ( ! $rate instanceof \WC_Shipping_Rate ) { continue; }
					$cost = (float) $rate->get_cost();
					$taxes = wc_add_number_precision_deep( $rate->get_taxes(), false );
					$tax = (float) wc_remove_number_precision( \WC_Cart_Totals::get_rounded_items_total( $taxes ) );
					if ( 0.0 === $cost && 0.0 === $tax ) { continue; }
					$waived_rates[ $index ][ $selected ] = array( 'cost' => $cost, 'tax' => $tax );
					// Keep the native method and its metadata while leaving the original cached rate intact.
					$rate = clone $rate;
					$rate->set_cost( 0 );
					$rate->set_taxes( array() );
					$rate->add_meta_data( self::SHIPPING_COMPED_META, 'yes' );
					$rate->add_meta_data( '_cart_cat_shipping_original', self::money( $cost ) );
					$rate->add_meta_data( '_cart_cat_shipping_original_tax', self::money( $tax ) );
					$package['rates'][ $selected ] = $rate;
				}
				unset( $package );
				return $packages;
			}, PHP_INT_MAX );
		}
		$discount = $input['discount'];
		$has_total_price_override = (bool) array_filter( $input['lines'], static function ( $line ) {
			return 'total' === ( $line['price_override']['mode'] ?? '' );
		} );
		if ( (float) $discount['amount'] > 0 ) {
			add_filter( 'woocommerce_get_shop_coupon_data', static function ( $data, $code ) use ( $discount ) {
				return 'cart-cat-staff-discount' === $code ? array( 'id' => 0, 'code' => $code, 'discount_type' => 'percent' === $discount['type'] ? 'percent' : 'fixed_cart', 'amount' => $discount['amount'], 'individual_use' => false, 'virtual' => true ) : $data;
			}, 10, 2 );
			if ( $has_total_price_override ) {
				add_filter( 'woocommerce_coupon_get_items_to_apply', static function ( $items, $coupon ) {
					if ( 'cart-cat-staff-discount' !== $coupon->get_code() ) { return $items; }
					return array_filter( $items, static function ( $item ) {
						return 'total' !== ( $item->object['_cart_cat_price_override']['mode'] ?? '' );
					} );
				}, PHP_INT_MAX, 2 );
			}
			$cart->set_applied_coupons( array( 'cart-cat-staff-discount' ) );
		}
		$parcel = $input['fulfillment']['package']['size'] ?? null;
		if ( ! $pickup && is_array( $parcel ) ) {
			// Staff measured the actual package: carriers quote exactly that.
			add_filter( 'woocommerce_cart_shipping_packages', static function ( $packages ) use ( $parcel ) {
				foreach ( $packages as &$package ) { $package['cart_cat_parcel'] = $parcel; }
				unset( $package );
				return $packages;
			}, PHP_INT_MAX );
		}
		$packing_problems = array();
		add_action( 'woocommerce_after_get_rates_for_package', static function ( $package, $method ) use ( &$packing_problems ) {
			if ( 'ups' !== $method->id || ! empty( $method->rates ) ) { return; }
			$fields = 'box_packing' === $method->get_option( 'packing_method', 'per_item' ) ? array( 'weight', 'length', 'width', 'height' ) : array( 'weight' );
			$contents = $method instanceof Ups_Shipping ? $method->packing_contents() : $package['contents'];
			foreach ( $contents as $item ) {
				$product = $item['data']; if ( ! $product->needs_shipping() ) { continue; }
				$missing = array();
				foreach ( $fields as $field ) { $getter = 'get_' . $field; if ( ! (float) $product->$getter() ) { $missing[] = $field; } }
				if ( $missing ) { $packing_problems[] = sprintf( 'UPS cannot quote %s because its shipping %s are missing. Enter them under Shipping details below.', wp_strip_all_tags( $product->get_name() ), implode( ', ', $missing ) ); }
			}
		}, PHP_INT_MAX, 2 );
		$cart->calculate_totals();
		$fixed_discount_limit = (float) $cart->get_subtotal();
		if ( ! $has_total_price_override && 'fixed' === $discount['type'] && (float) $discount['amount'] > $fixed_discount_limit + 0.000001 ) { return self::error( 'discount', 'The discount cannot exceed the product subtotal.' ); }
		$rates = array();
		$packages = WC()->shipping()->get_packages();
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		$shipping_available = ! $needs_shipping || (bool) $packages;
		$shipping_original = 0.0; $shipping_original_tax = 0.0;
		foreach ( $packages as $index => $package ) {
			$options = array();
			foreach ( $package['rates'] as $id => $rate ) {
				$waived = $waived_rates[ $index ][ $id ] ?? null;
				$option = array( 'id' => $id, 'label' => wp_strip_all_tags( $rate->get_label() ), 'cost' => self::money( $waived['cost'] ?? $rate->get_cost() ), 'selected' => ( $chosen[ $index ] ?? '' ) === $id );
				$meta = $rate->get_meta_data();
				if ( ! empty( $meta[ Shipping_Rules::ESTIMATED_META ] ) ) { $option['estimated'] = true; }
				$options[] = $option;
				if ( $waived && ( $chosen[ $index ] ?? '' ) === $id ) {
					$shipping_original += $waived['cost'];
					$shipping_original_tax += $waived['tax'];
				}
			}
			if ( ! $options ) { $notices = array_merge( $notices, $packing_problems ?: array( 'No eligible shipping service is available for this address and order.' ) ); }
			if ( ! isset( $package['rates'][ $chosen[ $index ] ?? '' ] ) ) { $shipping_available = false; }
			if ( isset( $input['fulfillment']['rates'][ $index ] ) && ! isset( $package['rates'][ $input['fulfillment']['rates'][ $index ] ] ) ) { $notices[] = 'The selected shipping service is no longer available. Choose an available service.'; }
			$rates[] = array( 'package_index' => $index, 'rates' => $options );
		}
		if ( $needs_shipping && ! $packages ) { $notices[] = 'Shipping could not be calculated. Please try again.'; }
		// Contact completeness blocks preparation without hiding otherwise valid delivery rates.
		if ( ! $pickup && $needs_shipping ) {
			$notices = array_merge( $notices, self::validate_shipping_contact( $customer['shipping'] ?? array() ) );
		}
		$packaging = null; $shipping_details = array();
		if ( ! $pickup && $needs_shipping ) {
			$packaging = Packaging::present( $cart, $input['fulfillment']['package'] ?? array( 'mode' => 'automatic' ) );
			if ( $packaging['invalid'] ) { $notices[] = $packaging['warning']; }
			$shipping_details = Shipping_Details::missing( $cart );
		}
		$hold = self::heat_hold( $input );
		if ( $hold['required'] && ! in_array( $hold['choice'], array( 'hold', 'ship' ), true ) ) { $notices[] = 'Choose Heat Hold or Ship ASAP before preparing the order.'; }
		$lines = array(); $catalog_total = 0; $automatic = 0; $has_price_override = false; $automatic_discounts = array();
		foreach ( $cart->get_cart() as $key => $item ) {
			$catalog = wc_get_price_excluding_tax( $item['data'], array( 'qty' => $item['quantity'], 'price' => $item['_cart_cat_catalog_unit'] ?? $item['data']->get_price( 'edit' ) ) );
			$before_override = isset( $item['_cart_cat_before_override'] ) ? wc_get_price_excluding_tax( $item['data'], array( 'qty' => $item['quantity'], 'price' => $item['_cart_cat_before_override'] ) ) : $item['line_subtotal'];
			$catalog = max( $catalog, $before_override );
			$savings = max( 0, $catalog - $before_override );
			$catalog_total += $catalog; $automatic += $savings;
			self::collect_automatic_discounts( $automatic_discounts, $item, $savings );
			$meta = apply_filters( 'woocommerce_get_item_data', array(), $item );
			$line = array( 'key' => $key, 'name' => $item['data']->get_name(), 'quantity' => $item['quantity'], 'subtotal' => self::money( $catalog ), 'total' => self::money( $item['line_total'] ), 'tax' => self::money( $item['line_tax'] ), 'automatic_savings' => self::money( $savings ), 'meta' => array_map( static function ( $m ) { return array( 'key' => wp_strip_all_tags( $m['key'] ?? $m['name'] ?? '' ), 'value' => wp_strip_all_tags( $m['display'] ?? $m['value'] ?? '' ) ); }, $meta ) );
			$line['effective_discount_percent'] = self::effective_discount_percent( $item, $discount );
			if ( isset( $item['_cart_cat_price_override'] ) ) {
				$has_price_override = true;
				$baseline = (float) self::money( $before_override );
				$line['automatic_savings'] = self::money( (float) $line['subtotal'] - $baseline );
				$line['price_override'] = $item['_cart_cat_price_override'];
				$line['price_adjustment'] = self::money( (float) self::money( $item['line_subtotal'] ) - $baseline );
				if ( 'fixed' === $discount['type'] && 'total' === ( $line['price_override']['mode'] ?? '' ) ) {
					// Cap applies to the original cart size. Woo may allocate less across eligible lines.
					$subtotals = wc_add_number_precision_deep( array( $before_override, -$item['line_subtotal'] ) );
					$fixed_discount_limit += wc_remove_number_precision( \WC_Cart_Totals::get_rounded_items_total( $subtotals ) );
				}
			}
			$lines[] = $line;
		}
		if ( $has_total_price_override && 'fixed' === $discount['type'] && (float) $discount['amount'] > $fixed_discount_limit + 0.000001 ) { return self::error( 'discount', 'The discount cannot exceed the product subtotal.' ); }
		$quote = array( 'currency' => get_woocommerce_currency(), 'decimals' => wc_get_price_decimals(), 'lines' => $lines, 'totals' => array( 'subtotal' => self::money( $catalog_total ), 'automatic_savings' => self::money( $automatic ), 'discount' => self::money( $cart->get_discount_total() ), 'shipping' => self::money( $cart->get_shipping_total() ), 'fees' => self::money( $cart->get_fee_total() ), 'tax' => self::money( $cart->get_total_tax() ), 'total' => self::money( $cart->get_total( 'edit' ) ) ), 'rates' => $rates, 'heat_hold' => $hold, 'customer' => array( 'name' => trim( ( $customer['first_name'] ?? '' ) . ' ' . ( $customer['last_name'] ?? '' ) ), 'roles' => $customer['roles'], 'sources' => $customer['sources'] ?? array() ), 'can_submit' => ! $notices, 'notices' => array_values( array_unique( $notices ) ) );
		$square_scope = Square::scope();
		if ( $has_price_override ) {
			// Reconcile the displayed components to Woo's subtotal, including its line rounding.
			$subtotal = (float) $quote['totals']['subtotal'] - (float) $quote['totals']['automatic_savings'];
			$quote['totals']['price_adjustment'] = self::money( (float) self::money( $cart->get_subtotal() ) - $subtotal );
		}
		$quote['automatic_discounts'] = self::format_automatic_discounts( $automatic_discounts, $automatic );
		$quote['hold_minutes'] = $input['hold_minutes'];
		$quote['order_type'] = $input['order_type'];
		$quote['shipping_status'] = ! $needs_shipping ? 'not_required' : ( $shipping_available ? 'available' : 'unavailable' );
		if ( $packaging ) { $quote['packaging'] = $packaging; }
		if ( $shipping_details ) { $quote['shipping_details'] = array( 'units' => Shipping_Details::units(), 'products' => $shipping_details ); }
		if ( $shipping_available && ( 0.0 !== $shipping_original || 0.0 !== $shipping_original_tax ) ) {
			$quote['shipping_comped'] = true;
			$quote['shipping_original'] = self::money( $shipping_original );
			$quote['shipping_original_tax'] = self::money( $shipping_original_tax );
		}
		$quote['hash'] = hash_hmac( 'sha256', wp_json_encode( array( $input, $quote, $customer['woo_id'], $customer['roles'], $customer['square_id'] ?? '', $square_scope ) ), wp_salt( 'auth' ) );
		$quote['_square_scope'] = $square_scope;
		$quote['_cart'] = $cart; $quote['_customer'] = $customer; $quote['_input'] = $input; $quote['_packages'] = $packages; $quote['_chosen'] = $chosen;
		return $quote;
	}
	/** Discount on the merchandise component of a single unit after automatic pricing. */
	private static function effective_discount_percent( array $item, array $discount ): string {
		$override = $item['_cart_cat_price_override'] ?? null;
		if ( 'total' === ( $override['mode'] ?? '' ) ) { return $override['value']; }
		if ( null === $override && 'percent' === $discount['type'] ) { return wc_format_decimal( (float) $discount['amount'] ); }
		$unit = (float) $item['data']->get_price( 'edit' );
		$addons = (float) $item['_cart_cat_addon_unit'];
		$baseline = ( $item['_cart_cat_before_override'] ?? $unit ) - $addons;
		if ( $baseline <= 0 ) { return '0'; }
		// Use the realized line discount as the proportional coupon share on merchandise.
		$remaining = $item['line_subtotal'] > 0 ? $item['line_total'] / $item['line_subtotal'] : 1;
		$percent = ( 1 - ( $unit - $addons ) * $remaining / $baseline ) * 100;
		return wc_format_decimal( max( 0, min( 100, $percent ) ) );
	}
	/** Attribute actual pre-tax savings to the native winning price rule. */
	private static function collect_automatic_discounts( array &$discounts, array $item, float $savings ): void {
		if ( $savings <= 0 ) { return; }
		$quantity = (array) ( $item['_quantity_crab_discount'] ?? array() );
		$case_applied = ! empty( $quantity['applied'] );
		// A stronger case price replaces the product's role price. Percentage
		// add-on savings remain attributable to role pricing because Crab preserves them.
		$role_savings = $case_applied ? min( $savings, wc_get_price_excluding_tax( $item['data'], array( 'qty' => $item['quantity'], 'price' => $item['_cart_cat_role_addon_savings_unit'] ?? 0 ) ) ) : $savings;
		foreach ( array(
			array( 'role', (array) ( $item['_cart_cat_role_discount_names'] ?? array() ), $role_savings, 'Automatic customer pricing' ),
			array( 'quantity', (array) ( $quantity['rules'] ?? array() ), $savings - $role_savings, 'Quantity discount' ),
		) as list( $kind, $names, $amount, $fallback ) ) {
			if ( $amount <= 0 ) { continue; }
			$names = array_values( array_unique( array_filter( array_map( static function ( $name ) { return wp_strip_all_tags( (string) $name ); }, $names ) ) ) );
			$label = $names ? implode( ', ', $names ) : $fallback;
			$key = $kind . ':' . $label;
			if ( ! isset( $discounts[ $key ] ) ) { $discounts[ $key ] = array( 'kind' => $kind, 'label' => $label, 'amount' => 0.0 ); }
			$discounts[ $key ]['amount'] += $amount;
		}
	}
	/** Allocate display cents so named savings always sum to Woo's rounded total. */
	private static function format_automatic_discounts( array $discounts, float $total ): array {
		$scale = 10 ** wc_get_price_decimals(); $allocated = 0; $remainders = array();
		foreach ( $discounts as $key => &$discount ) {
			$minor = $discount['amount'] * $scale;
			$discount['minor'] = (int) floor( $minor + 0.00000001 );
			$allocated += $discount['minor']; $remainders[ $key ] = $minor - $discount['minor'];
		}
		unset( $discount );
		arsort( $remainders, SORT_NUMERIC );
		$remaining = max( 0, (int) round( $total * $scale ) - $allocated );
		foreach ( array_keys( $remainders ) as $key ) {
			if ( $remaining <= 0 ) { break; }
			++$discounts[ $key ]['minor']; --$remaining;
		}
		$result = array();
		foreach ( $discounts as $discount ) {
			if ( $discount['minor'] > 0 ) { $result[] = array( 'kind' => $discount['kind'], 'label' => $discount['label'], 'amount' => self::money( $discount['minor'] / $scale ) ); }
		}
		return $result;
	}
	public static function vinoshipper_required( $cart, array $address ) {
		if ( ! class_exists( '\\VinoshipperVole\\Settings' ) ) { return false; }
		$settings = new \VinoshipperVole\Settings();
		if ( ! $settings->enabled() || 'US' !== ( $address['country'] ?? '' ) || ! in_array( $address['state'] ?? '', $settings->states(), true ) ) { return false; }
		$ids = self::wine_categories( (int) $settings->get( 'wine_category_id' ) );
		foreach ( $cart->get_cart() as $item ) {
			if ( has_term( $ids, 'product_cat', $item['product_id'] ) || self::bundle_has_wine( $item['data'] ?? null, $ids ) ) {
				return true;
			}
		}
		return false;
	}

	public static function bundle_has_heat_hold_wine( bool $is_wine, \WC_Product $product, int $category ): bool {
		return $is_wine || ( $category > 0 && $product instanceof \Bundle_Bee_Product && self::bundle_has_wine( $product, self::wine_categories( $category ), true ) );
	}

	private static function wine_categories( int $category ): array {
		$children = get_term_children( $category, 'product_cat' );
		return array_merge( array( $category ), is_wp_error( $children ) ? array() : $children );
	}

	private static function bundle_has_wine( $product, array $categories, bool $shippable_only = false ): bool {
		if ( ! $product instanceof \Bundle_Bee_Product ) {
			return false;
		}
		foreach ( $product->get_components() as $row ) {
			$component = wc_get_product( $row['product_id'] );
			if ( $component && ( ! $shippable_only || $component->needs_shipping() ) && has_term( $categories, 'product_cat', $component->get_parent_id() ?: $component->get_id() ) ) {
				return true;
			}
		}
		return false;
	}

	private static function heat_hold( array $input ) {
		$result = array( 'required' => false, 'choices' => array(), 'choice' => $input['fulfillment']['heat_hold_choice'] ?? '' );
		if ( ! class_exists( 'Heat_Hold_Horse_Checkout' ) || 'shipping' !== $input['fulfillment']['type'] ) { return $result; }
		$settings = \Heat_Hold_Horse_Plugin::instance()->get_settings();
		$checkout = new \Heat_Hold_Horse_Checkout( new \Heat_Hold_Horse_Schedules(), static function () use ( $settings ) { return $settings; } );
		$context = $checkout->get_cart_extension_data();
		$result['required'] = ! empty( $context['required'] );
		foreach ( array( 'hold', 'ship' ) as $choice ) { $result['choices'][] = array( 'value' => $choice, 'label' => $settings[ $choice . '_label' ], 'description' => $settings[ $choice . '_description' ] ); }
		return $result;
	}
	private static function validate_shipping_contact( array $address ) {
		$notices = array();
		if ( ! is_email( $address['email'] ?? '' ) ) { $notices[] = 'Enter a valid shipping recipient email address.'; }
		$phone = $address['phone'] ?? '';
		if ( ! preg_match( '/[0-9]/', $phone ) || ! \WC_Validation::is_phone( $phone ) ) { $notices[] = 'Enter a valid shipping recipient phone number.'; }
		return $notices;
	}
	public static function validate_address( array $address ) {
		foreach ( array( 'country', 'address_1', 'city', 'postcode' ) as $key ) { if ( empty( $address[ $key ] ) ) { return 'Enter the complete shipping address to calculate delivery.'; } }
		$countries = WC()->countries->get_shipping_countries();
		if ( ! isset( $countries[ $address['country'] ] ) ) { return 'Shipping is not available to this country.'; }
		$states = WC()->countries->get_states( $address['country'] );
		if ( is_array( $states ) && $states && ! isset( $states[ $address['state'] ?? '' ] ) ) { return 'Select a valid shipping state.'; }
		if ( ! \WC_Validation::is_postcode( $address['postcode'], $address['country'] ) ) { return 'Enter a valid shipping postcode.'; }
		return '';
	}
	private static function money( $amount ) { return wc_format_decimal( $amount, wc_get_price_decimals() ); }
	private static function error( $code, $message, array $extra = array() ) { return new \WP_Error( 'cart_cat_' . $code, $message, array_merge( array( 'status' => 422 ), $extra ) ); }
}
