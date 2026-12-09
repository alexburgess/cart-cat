<?php
namespace Cart_Cat;
defined( 'ABSPATH' ) || exit;

/**
 * Live USPS rates for packages without wine, quoted through the store's
 * Shippo account (the same account On Cloud Wine buys labels from).
 * Add it to a shipping zone; it never offers rates for wine.
 */
class Shipping_Usps extends \WC_Shipping_Method {
	public const ID = 'cart_cat_usps';
	private const ENDPOINT = 'https://api.goshippo.com/shipments/';
	private const SERVICES = array(
		'usps_ground_advantage' => 'USPS Ground Advantage',
		'usps_priority' => 'USPS Priority Mail',
		'usps_priority_express' => 'USPS Priority Mail Express',
	);

	public function __construct( $instance_id = 0 ) {
		$this->id = self::ID;
		$this->instance_id = absint( $instance_id );
		$this->method_title = __( 'USPS (Shippo live rates)', 'cart-cat' );
		$this->method_description = __( 'Live USPS rates from the connected Shippo account for orders without wine. Wine always ships with UPS.', 'cart-cat' );
		$this->supports = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->instance_form_fields = array(
			'title' => array( 'title' => __( 'Title', 'cart-cat' ), 'type' => 'text', 'default' => 'USPS' ),
			'services' => array( 'title' => __( 'Services', 'cart-cat' ), 'type' => 'multiselect', 'class' => 'wc-enhanced-select', 'options' => self::SERVICES, 'default' => array( 'usps_ground_advantage', 'usps_priority' ) ),
			'adjustment_percent' => array( 'title' => __( 'Price adjustment (%)', 'cart-cat' ), 'type' => 'number', 'default' => '0', 'description' => __( 'Added to each Shippo rate, for example to cover packing materials.', 'cart-cat' ), 'custom_attributes' => array( 'step' => '0.1', 'min' => '-50', 'max' => '200' ) ),
			'tax_status' => array( 'title' => __( 'Tax status', 'cart-cat' ), 'type' => 'select', 'default' => 'taxable', 'options' => array( 'taxable' => __( 'Taxable', 'cart-cat' ), 'none' => __( 'None', 'cart-cat' ) ) ),
		);
		$this->title = $this->get_option( 'title', 'USPS' );
		$this->tax_status = $this->get_option( 'tax_status', 'taxable' );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public static function token(): string {
		if ( defined( 'CART_CAT_SHIPPO_TOKEN' ) ) { return (string) CART_CAT_SHIPPO_TOKEN; }
		return defined( 'PUPEL_SHIPPO_TOKEN' ) ? (string) PUPEL_SHIPPO_TOKEN : '';
	}

	public function calculate_shipping( $package = array() ) {
		if ( Shipping_Rules::package_has_wine( $package ) ) { return; }
		$token = self::token();
		$destination = (array) ( $package['destination'] ?? array() );
		if ( '' === $token || 'US' !== ( $destination['country'] ?? '' ) || '' === trim( (string) ( $destination['postcode'] ?? '' ) ) ) { return; }
		$items = array();
		$measured = is_array( $package['cart_cat_parcel'] ?? null ) ? $package['cart_cat_parcel'] : null;
		foreach ( $measured ? array() : (array) ( $package['contents'] ?? array() ) as $item ) {
			$line = $item['data'] ?? null;
			if ( ! $line instanceof \WC_Product || ! $line->needs_shipping() ) { continue; }
			foreach ( Shipping_Rules::packed_products( $line ) as list( $product, $per_line ) ) {
				if ( Shipping_Rules::missing_fields( $product ) ) { return; }
				$row = array( (float) wc_get_dimension( $product->get_length(), 'in' ), (float) wc_get_dimension( $product->get_width(), 'in' ), (float) wc_get_dimension( $product->get_height(), 'in' ), (float) wc_get_weight( $product->get_weight(), 'lbs' ) );
				for ( $i = 0; $i < (int) $item['quantity'] * $per_line; $i++ ) { $items[] = $row; }
			}
		}
		$parcels = $measured ? array( array( 'name' => 'Custom package' ) + $measured ) : Shipping_Rules::pack( $items );
		if ( ! $parcels ) { return; }
		$body = array(
			'address_from' => self::origin(),
			'address_to' => array_filter( array(
				'name' => trim( ( $destination['first_name'] ?? '' ) . ' ' . ( $destination['last_name'] ?? '' ) ) ?: 'Recipient',
				'street1' => (string) ( $destination['address_1'] ?? $destination['address'] ?? '' ),
				'street2' => (string) ( $destination['address_2'] ?? '' ),
				'city' => (string) ( $destination['city'] ?? '' ),
				'state' => (string) ( $destination['state'] ?? '' ),
				'zip' => (string) $destination['postcode'],
				'country' => 'US',
			), 'strlen' ),
			'parcels' => array_map( static function ( $parcel ) {
				return array( 'length' => (string) $parcel['length'], 'width' => (string) $parcel['width'], 'height' => (string) $parcel['height'], 'distance_unit' => 'in', 'weight' => (string) $parcel['weight'], 'mass_unit' => 'lb' );
			}, $parcels ),
			'async' => false,
		);
		$rates = $this->shippo_rates( $token, $body );
		$allowed = (array) $this->get_option( 'services', array( 'usps_ground_advantage', 'usps_priority' ) );
		$adjust = 1 + (float) $this->get_option( 'adjustment_percent', 0 ) / 100;
		foreach ( $rates as $rate ) {
			if ( ! in_array( $rate['token'], $allowed, true ) ) { continue; }
			$this->add_rate( array(
				'id' => $this->get_rate_id( $rate['token'] ),
				'label' => self::SERVICES[ $rate['token'] ] ?? $rate['name'],
				'cost' => round( $rate['amount'] * $adjust, 2 ),
				'package' => $package,
				'meta_data' => array( 'Package' => $parcels[0]['name'] ),
			) );
		}
	}

	/** Woo store address; the same origin staff use for labels. */
	private static function origin(): array {
		$country = explode( ':', (string) get_option( 'woocommerce_default_country', 'US:VA' ) );
		return array_filter( array(
			'name' => get_bloginfo( 'name' ) ?: 'Shipper',
			'street1' => (string) get_option( 'woocommerce_store_address', '' ),
			'street2' => (string) get_option( 'woocommerce_store_address_2', '' ),
			'city' => (string) get_option( 'woocommerce_store_city', '' ),
			'state' => $country[1] ?? '',
			'zip' => (string) get_option( 'woocommerce_store_postcode', '' ),
			'country' => $country[0] ?: 'US',
		), 'strlen' );
	}

	/** Returns [{token,name,amount}] for USPS. Cached briefly; failures offer no USPS rate. */
	private function shippo_rates( string $token, array $body ): array {
		$key = 'cart_cat_usps_' . md5( wp_json_encode( $body ) . hash( 'sha256', $token ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) { return $cached; }
		$response = wp_remote_post( self::ENDPOINT, array(
			'timeout' => 10,
			'headers' => array( 'Authorization' => 'ShippoToken ' . $token, 'Content-Type' => 'application/json' ),
			'body' => wp_json_encode( $body ),
		) );
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$data = $code >= 200 && $code < 300 ? json_decode( (string) wp_remote_retrieve_body( $response ), true ) : null;
		if ( ! is_array( $data ) || ! is_array( $data['rates'] ?? null ) ) {
			error_log( 'Cart Cat: Shippo USPS rates unavailable (HTTP ' . $code . ').' );
			return array();
		}
		$rates = array();
		foreach ( $data['rates'] as $rate ) {
			if ( 'usps' !== strtolower( (string) ( $rate['provider'] ?? '' ) ) || 'USD' !== ( $rate['currency'] ?? '' ) || ! is_numeric( $rate['amount'] ?? null ) ) { continue; }
			$service = sanitize_key( (string) ( $rate['servicelevel']['token'] ?? '' ) );
			if ( '' === $service ) { continue; }
			// Keep the cheapest rate per service.
			if ( isset( $rates[ $service ] ) && $rates[ $service ]['amount'] <= (float) $rate['amount'] ) { continue; }
			$rates[ $service ] = array( 'token' => $service, 'name' => sanitize_text_field( (string) ( $rate['servicelevel']['name'] ?? $service ) ), 'amount' => (float) $rate['amount'] );
		}
		$rates = array_values( $rates );
		// Retry sooner when no USPS rate came back, such as before USPS is enabled in Shippo.
		set_transient( $key, $rates, ( $rates ? 30 : 5 ) * MINUTE_IN_SECONDS );
		return $rates;
	}
}
