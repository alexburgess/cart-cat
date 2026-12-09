<?php
namespace Cart_Cat;
defined( 'ABSPATH' ) || exit;

/**
 * Store-wide shipping rules for packages without wine.
 *
 * WooCommerce UPS applies one signature setting and one box list to every
 * package. Wine needs an adult signature and wine shippers; other products
 * do not. These rules run for the website checkout and Cart Cat quotes alike.
 */
final class Shipping_Rules {
	public const BOXES_OPTION = 'cart_cat_non_wine_boxes';
	public const FALLBACK_OPTION = 'cart_cat_fallback_shipping_cost';
	public const FALLBACK_METHOD = 'cart_cat_estimate';
	public const ESTIMATED_META = '_cart_cat_estimated_dimensions';
	public const DEFAULT_BOXES = "Small mailer | 9 x 6 x 4 | 0.3 | 10\nMedium box | 12 x 10 x 6 | 0.6 | 20";
	private static $packing_wine = null;

	public static function register() {
		add_filter( 'woocommerce_cart_shipping_packages', array( self::class, 'estimate_missing_dimensions' ), 50 );
		add_filter( 'woocommerce_shipping_ups_skip_item_box_packing', array( self::class, 'note_packing_package' ), 10, 4 );
		add_filter( 'woocommerce_shipping_ups_boxpack_before_pack', array( self::class, 'non_wine_boxes' ) );
		add_filter( 'woocommerce_shipping_ups_package_requests', array( self::class, 'custom_parcel_requests' ), 5, 2 );
		add_filter( 'woocommerce_shipping_ups_package_requests', array( self::class, 'strip_package_signature' ), 10, 2 );
		add_filter( 'woocommerce_shipping_ups_request', array( self::class, 'strip_shipment_signature' ), 10, 3 );
		add_filter( 'woocommerce_package_rates', array( self::class, 'package_rates' ), 50, 2 );
		add_filter( 'woocommerce_shipping_methods', static function ( $methods ) {
			$methods[ Shipping_Usps::ID ] = Shipping_Usps::class;
			return $methods;
		} );
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( self::class, 'mark_order_estimate' ), 10, 4 );
	}

	/** Same classification as On Cloud Wine: the Wine category tree, plus site rules that add wine. */
	public static function is_wine( $product, $item = array() ): bool {
		if ( ! $product instanceof \WC_Product ) { return false; }
		static $ids = null;
		if ( null === $ids ) {
			$wine = get_term_by( 'slug', 'wine', 'product_cat' );
			$children = $wine ? get_term_children( $wine->term_id, 'product_cat' ) : array();
			$ids = $wine ? array_map( 'intval', array_merge( array( $wine->term_id ), is_wp_error( $children ) ? array() : $children ) ) : array();
		}
		// A Bundle Bee kit is wine when any bottle inside it is wine; the kit itself is often uncategorized.
		if ( $product instanceof \Bundle_Bee_Product ) {
			foreach ( $product->get_components() as $row ) {
				$component = wc_get_product( (int) ( $row['product_id'] ?? 0 ) );
				if ( $component && ! $component instanceof \Bundle_Bee_Product && self::is_wine( $component ) ) { return true; }
			}
		}
		$id = $product->get_parent_id() ?: $product->get_id();
		$categories = wp_get_post_terms( $id, 'product_cat', array( 'fields' => 'ids' ) );
		$detected = ! is_wp_error( $categories ) && (bool) array_intersect( $ids, array_map( 'intval', $categories ) );
		return $detected || true === apply_filters( 'pupel_shipping_product_contains_wine', false, $product, $item ) || true === apply_filters( 'cart_cat_product_contains_wine', false, $product );
	}

	/**
	 * The products that are physically packed for one cart line, each with its quantity per line.
	 * A Bundle Bee kit ships as its bottles and items, so its own size does not matter.
	 */
	public static function packed_products( $product ): array {
		if ( ! $product instanceof \Bundle_Bee_Product ) { return $product instanceof \WC_Product ? array( array( $product, 1 ) ) : array(); }
		$rows = array();
		foreach ( $product->get_components() as $row ) {
			$component = wc_get_product( (int) ( $row['product_id'] ?? 0 ) );
			if ( $component instanceof \WC_Product && ! $component instanceof \Bundle_Bee_Product && $component->needs_shipping() ) { $rows[] = array( $component, max( 1, (int) ( $row['quantity'] ?? 1 ) ) ); }
		}
		return $rows;
	}

	public static function package_has_wine( array $package ): bool {
		foreach ( (array) ( $package['contents'] ?? array() ) as $item ) {
			$product = $item['data'] ?? null;
			if ( $product instanceof \WC_Product && $product->needs_shipping() && self::is_wine( $product, $item ) ) { return true; }
		}
		return false;
	}

	public static function missing_fields( $product ): array {
		$missing = array();
		foreach ( array( 'weight', 'length', 'width', 'height' ) as $field ) {
			$getter = 'get_' . $field;
			if ( ! (float) $product->$getter() ) { $missing[] = $field; }
		}
		return $missing;
	}

	/**
	 * Suggested weight and size from the first matching Catalog Canary shipping
	 * rule. Prefill only: the rule's own matching remains authoritative there.
	 */
	public static function suggested_dimensions( $product ): array {
		$settings = get_option( 'catalog_canary_settings', array() );
		$rules = is_array( $settings ) ? (array) ( $settings['shipping_rules'] ?? array() ) : array();
		if ( ! $rules || ! $product instanceof \WC_Product ) { return array(); }
		$id = $product->get_parent_id() ?: $product->get_id();
		$categories = wp_get_post_terms( $id, 'product_cat', array( 'fields' => 'ids' ) );
		$categories = is_wp_error( $categories ) ? array() : array_map( 'intval', $categories );
		$haystack = strtolower( $product->get_name() );
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) { continue; }
			$rule_categories = array();
			foreach ( array_map( 'absint', (array) ( $rule['category_ids'] ?? array() ) ) as $term_id ) {
				$children = get_term_children( $term_id, 'product_cat' );
				$rule_categories = array_merge( $rule_categories, array( $term_id ), is_wp_error( $children ) ? array() : array_map( 'intval', $children ) );
			}
			if ( $rule_categories && ! array_intersect( $categories, $rule_categories ) ) { continue; }
			$filter = strtolower( trim( (string) ( $rule['variation_name'] ?? '' ) ) );
			if ( '' !== $filter ) {
				$terms = array_filter( array_map( 'trim', explode( ',', $filter ) ) );
				if ( ! array_filter( $terms, static function ( $term ) use ( $haystack ) { return false !== strpos( $haystack, $term ); } ) ) { continue; }
			}
			$values = array();
			foreach ( array( 'weight', 'length', 'width', 'height' ) as $field ) {
				$value = (string) ( $rule[ $field ] ?? '' );
				if ( is_numeric( $value ) && (float) $value > 0 ) { $values[ $field ] = wc_format_decimal( $value ); }
			}
			if ( $values ) { return array( 'source' => trim( (string) ( $rule['label'] ?? '' ) ) ?: 'Catalog Canary rule', 'values' => $values ); }
		}
		return array();
	}

	/**
	 * Quote items without saved weight or size using the Catalog Canary rule
	 * for their category. Products are cloned, never saved. The package is
	 * flagged so its rates are shown as estimates and staff are told to check.
	 */
	public static function estimate_missing_dimensions( $packages ) {
		foreach ( (array) $packages as $index => $package ) {
			$estimated = array();
			foreach ( (array) ( $package['contents'] ?? array() ) as $key => $item ) {
				$product = $item['data'] ?? null;
				if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() ) { continue; }
				$missing = self::missing_fields( $product );
				if ( ! $missing ) { continue; }
				$suggested = self::suggested_dimensions( $product )['values'] ?? array();
				if ( array_diff( $missing, array_keys( $suggested ) ) ) { continue; }
				$copy = clone $product;
				foreach ( $missing as $field ) { $setter = 'set_' . $field; $copy->$setter( $suggested[ $field ] ); }
				$packages[ $index ]['contents'][ $key ]['data'] = $copy;
				$estimated[] = $product->get_name();
			}
			if ( $estimated ) { $packages[ $index ]['cart_cat_estimated'] = array_values( array_unique( $estimated ) ); }
		}
		return $packages;
	}

	/** The UPS packer offers no package context, so remember it while items are added. */
	public static function note_packing_package( $skip, $product, $cart_item, $package ) {
		self::$packing_wine = self::package_has_wine( (array) $package );
		return $skip;
	}

	public static function non_wine_boxes( $boxpack ) {
		$wine = self::$packing_wine;
		self::$packing_wine = null;
		if ( false !== $wine || ! is_object( $boxpack ) || ! method_exists( $boxpack, 'clear_boxes' ) ) { return $boxpack; }
		$boxes = self::boxes();
		if ( ! $boxes ) { return $boxpack; }
		$boxpack->clear_boxes();
		foreach ( $boxes as $box ) {
			$boxpack->add_box( $box['length'], $box['width'], $box['height'], $box['box_weight'], $box['max_weight'] );
		}
		return $boxpack;
	}

	/**
	 * A measured custom package (Cart Cat) replaces UPS's own packing with one
	 * package of that size. Signature and insurance options are kept, or the
	 * adult signature is added for wine if packing could not run.
	 */
	public static function custom_parcel_requests( $requests, $package ) {
		$parcel = $package['cart_cat_parcel'] ?? null;
		if ( ! is_array( $parcel ) ) { return $requests; }
		$first = is_array( $requests ) && isset( $requests[0] ) && is_array( $requests[0] ) ? $requests[0] : array();
		$request = array(
			'PackagingType' => array( 'Code' => '02', 'Description' => 'Package/customer supplied' ),
			'Dimensions' => array( 'UnitOfMeasurement' => array( 'Code' => 'IN' ), 'Length' => (string) max( 1, round( $parcel['length'] ) ), 'Width' => (string) max( 1, round( $parcel['width'] ) ), 'Height' => (string) max( 1, round( $parcel['height'] ) ) ),
			'PackageWeight' => array( 'UnitOfMeasurement' => array( 'Code' => 'LBS' ), 'Weight' => (string) $parcel['weight'] ),
		);
		if ( isset( $first['PackageServiceOptions'] ) ) { $request['PackageServiceOptions'] = $first['PackageServiceOptions']; }
		elseif ( self::package_has_wine( (array) $package ) && 'US' === ( $package['destination']['country'] ?? '' ) ) { $request['PackageServiceOptions'] = array( 'DeliveryConfirmation' => array( 'DCISType' => '3' ) ); }
		return array( $request );
	}

	/** Adult signature belongs to wine shipments only. */
	public static function strip_package_signature( $requests, $package ) {
		if ( ! is_array( $requests ) || self::package_has_wine( (array) $package ) ) { return $requests; }
		foreach ( $requests as &$request ) {
			if ( ! is_array( $request ) ) { continue; }
			unset( $request['PackageServiceOptions']['DeliveryConfirmation'] );
			if ( isset( $request['PackageServiceOptions'] ) && array() === $request['PackageServiceOptions'] ) { unset( $request['PackageServiceOptions'] ); }
		}
		unset( $request );
		return $requests;
	}

	public static function strip_shipment_signature( $request, $package_requests, $package ) {
		if ( ! is_array( $request ) || self::package_has_wine( (array) $package ) ) { return $request; }
		foreach ( array( 'RateRequest', 'ShipmentRequest' ) as $root ) {
			if ( ! isset( $request[ $root ]['Shipment'] ) || ! is_array( $request[ $root ]['Shipment'] ) ) { continue; }
			$shipment = &$request[ $root ]['Shipment'];
			unset( $shipment['ShipmentServiceOptions']['DeliveryConfirmation'] );
			if ( isset( $shipment['ShipmentServiceOptions'] ) && array() === $shipment['ShipmentServiceOptions'] ) { unset( $shipment['ShipmentServiceOptions'] ); }
			if ( isset( $shipment['Package'] ) && is_array( $shipment['Package'] ) ) {
				$list = isset( $shipment['Package'][0] ) ? $shipment['Package'] : array( $shipment['Package'] );
				foreach ( $list as &$pkg ) {
					if ( is_array( $pkg ) ) { unset( $pkg['PackageServiceOptions']['DeliveryConfirmation'] ); }
					if ( isset( $pkg['PackageServiceOptions'] ) && array() === $pkg['PackageServiceOptions'] ) { unset( $pkg['PackageServiceOptions'] ); }
				}
				unset( $pkg );
				$shipment['Package'] = isset( $shipment['Package'][0] ) ? $list : $list[0];
			}
			unset( $shipment );
		}
		return $request;
	}

	/**
	 * Label estimated rates, and offer the fallback charge when no carrier can
	 * quote because product weight or size is still missing.
	 */
	public static function package_rates( $rates, $package ) {
		$estimated = (array) ( $package['cart_cat_estimated'] ?? array() );
		if ( $estimated ) {
			foreach ( $rates as $rate ) {
				if ( $rate instanceof \WC_Shipping_Rate ) { $rate->add_meta_data( self::ESTIMATED_META, implode( ', ', $estimated ) ); }
			}
		}
		foreach ( $rates as $rate ) {
			if ( $rate instanceof \WC_Shipping_Rate && ! in_array( $rate->get_method_id(), array( 'pickup_location', 'local_pickup', 'legacy_local_pickup' ), true ) ) { return $rates; }
		}
		// Wine always needs a real carrier quote with the adult signature, never an estimate.
		if ( self::package_has_wine( $package ) ) { return $rates; }
		$missing = array();
		foreach ( (array) ( $package['contents'] ?? array() ) as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() ) { continue; }
			foreach ( self::packed_products( $product ) as $row ) {
				if ( self::missing_fields( $row[0] ) ) { $missing[] = $row[0]->get_name(); }
			}
		}
		$cost = self::fallback_cost();
		if ( ! $missing || null === $cost ) { return $rates; }
		$taxes = wc_tax_enabled() ? \WC_Tax::calc_shipping_tax( $cost, \WC_Tax::get_shipping_tax_rates() ) : array();
		$rate = new \WC_Shipping_Rate( self::FALLBACK_METHOD . ':0', __( 'Shipping (estimate)', 'cart-cat' ), $cost, $taxes, self::FALLBACK_METHOD, 0 );
		$rate->add_meta_data( self::ESTIMATED_META, implode( ', ', array_unique( $missing ) ) );
		$rates[ $rate->get_id() ] = $rate;
		return $rates;
	}

	/** Website orders charged an estimate get a staff note to check postage before buying the label. */
	public static function mark_order_estimate( $item, $package_key, $package, $order ) {
		$names = (string) $item->get_meta( self::ESTIMATED_META );
		if ( '' === $names ) { return; }
		$order->update_meta_data( self::ESTIMATED_META, $names );
		$order->add_order_note( sprintf( 'Shipping was estimated because weight or size is missing for: %s. Check the postage before buying the label.', $names ) );
	}

	/** Null disables the fallback charge. */
	public static function fallback_cost() {
		$value = get_option( self::FALLBACK_OPTION, '15.00' );
		return is_numeric( $value ) && (float) $value >= 0 && '' !== trim( (string) $value ) ? (float) $value : null;
	}

	/** Parses "Name | L x W x H | box weight | max weight" lines (inches and pounds). */
	public static function boxes( $text = null ): array {
		$text = null === $text ? (string) get_option( self::BOXES_OPTION, self::DEFAULT_BOXES ) : (string) $text;
		$boxes = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$box = self::parse_box( $line );
			if ( $box ) { $boxes[] = $box; }
		}
		return $boxes;
	}

	public static function parse_box( string $line ) {
		$parts = array_map( 'trim', explode( '|', $line ) );
		if ( count( $parts ) < 3 || '' === $parts[0] ) { return null; }
		if ( ! preg_match( '/^(\d+(?:\.\d+)?)\s*[x×]\s*(\d+(?:\.\d+)?)\s*[x×]\s*(\d+(?:\.\d+)?)$/iu', $parts[1], $size ) ) { return null; }
		$box_weight = $parts[2];
		$max_weight = $parts[3] ?? '50';
		if ( ! is_numeric( $box_weight ) || ! is_numeric( $max_weight ) || (float) $max_weight <= 0 ) { return null; }
		$dims = array( (float) $size[1], (float) $size[2], (float) $size[3] );
		if ( min( $dims ) <= 0 ) { return null; }
		return array( 'name' => sanitize_text_field( $parts[0] ), 'length' => $dims[0], 'width' => $dims[1], 'height' => $dims[2], 'box_weight' => (float) $box_weight, 'max_weight' => (float) $max_weight );
	}

	public static function sanitize_boxes( $text ) {
		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			if ( '' === trim( $line ) ) { continue; }
			if ( ! self::parse_box( $line ) ) {
				add_settings_error( self::BOXES_OPTION, 'cart_cat_box', sprintf( 'Skipped “%s”. Use: Name | 9 x 6 x 4 | 0.3 | 10.', sanitize_text_field( $line ) ) );
				continue;
			}
			$lines[] = sanitize_text_field( $line );
		}
		return implode( "\n", $lines );
	}

	public static function sanitize_fallback( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) { return ''; }
		if ( ! is_numeric( $value ) || (float) $value < 0 ) {
			add_settings_error( self::FALLBACK_OPTION, 'cart_cat_fallback', 'Enter a fallback shipping charge of zero or more, or leave it blank to turn it off.' );
			return get_option( self::FALLBACK_OPTION, '15.00' );
		}
		return wc_format_decimal( $value, 2 );
	}

	/**
	 * Packs items into the configured non-wine boxes for USPS quotes. Items are
	 * [length,width,height,weight] in inches and pounds. Returns parcels or null.
	 */
	public static function pack( array $items ) {
		$boxes = self::boxes();
		if ( ! $items ) { return null; }
		usort( $boxes, static function ( $a, $b ) { return $a['length'] * $a['width'] * $a['height'] <=> $b['length'] * $b['width'] * $b['height']; } );
		$volume = 0; $weight = 0; $largest = array( 0, 0, 0 );
		foreach ( $items as $item ) {
			$dims = array_slice( $item, 0, 3 ); rsort( $dims );
			foreach ( $dims as $i => $d ) { $largest[ $i ] = max( $largest[ $i ], $d ); }
			$volume += $item[0] * $item[1] * $item[2]; $weight += $item[3];
		}
		foreach ( $boxes as $box ) {
			$inner = array( $box['length'], $box['width'], $box['height'] ); rsort( $inner );
			$fits = $largest[0] <= $inner[0] && $largest[1] <= $inner[1] && $largest[2] <= $inner[2];
			// Leave room for packing material: items may fill at most 85% of the box.
			if ( $fits && $volume <= 0.85 * $inner[0] * $inner[1] * $inner[2] && $weight + $box['box_weight'] <= $box['max_weight'] ) {
				return array( array( 'name' => $box['name'], 'length' => $box['length'], 'width' => $box['width'], 'height' => $box['height'], 'weight' => round( $weight + $box['box_weight'], 3 ) ) );
			}
		}
		return null;
	}
}
