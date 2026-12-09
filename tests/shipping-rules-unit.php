<?php
/**
 * Standalone checks for non-wine shipping rules and box choice. Uses small
 * stand-ins for WordPress/WooCommerce; never loads a site or calls a provider.
 * Run: php tests/shipping-rules-unit.php
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['cc_terms'] = array(); $GLOBALS['cc_options'] = array();
	class WP_Error { public function __construct( public $code = '', public $message = '', public $data = array() ) {} }
	class WC_Product {
		public array $d;
		public function __construct( public int $id, array $d, public bool $ships = true, public int $parent = 0 ) { $this->d = $d + array( 'weight' => '', 'length' => '', 'width' => '', 'height' => '', 'name' => 'Item' ); }
		public function get_id() { return $this->id; } public function get_parent_id() { return $this->parent; }
		public function needs_shipping() { return $this->ships; } public function get_name() { return $this->d['name']; }
		public function get_weight() { return $this->d['weight']; } public function get_length() { return $this->d['length']; }
		public function get_width() { return $this->d['width']; } public function get_height() { return $this->d['height']; }
		public function set_weight( $v ) { $this->d['weight'] = $v; } public function set_length( $v ) { $this->d['length'] = $v; }
		public function set_width( $v ) { $this->d['width'] = $v; } public function set_height( $v ) { $this->d['height'] = $v; }
	}
	class Bundle_Bee_Product extends WC_Product { public array $rows = array(); public function get_components(): array { return $this->rows; } }
	function wc_get_product( $id ) { return $GLOBALS['cc_products'][ $id ] ?? false; }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function get_term_by( $f, $v ) { return 'wine' === $v ? (object) array( 'term_id' => 10 ) : false; }
	function get_term_children( $id ) { return 10 === (int) $id ? array( 11, 12 ) : array(); }
	function wp_get_post_terms( $id ) { return $GLOBALS['cc_terms'][ $id ] ?? array(); }
	function apply_filters( $hook, $value ) { return $value; }
	function sanitize_text_field( $v ) { return trim( (string) $v ); }
	function get_option( $k, $d = false ) { return $GLOBALS['cc_options'][ $k ] ?? $d; }
	function wc_format_decimal( $v ) { return (string) ( 0 + $v ); }
	function add_settings_error() {}
	function absint( $v ) { return abs( (int) $v ); }
}
namespace PickUpPelican\Connector {
	final class Shipping_Packaging {
		public static function account() { return 'acct'; }
		public static function catalog() { return array( array( 'id' => str_repeat( 'a', 32 ), 'name' => '3 Bottle Box' ), array( 'id' => str_repeat( 'b', 32 ), 'name' => '1 Bottle Box' ) ); }
		public static function recipes() { return array( str_repeat( 'a', 32 ) => array( 'capacity' => 3 ), str_repeat( 'b', 32 ) => array( 'capacity' => 1 ) ); }
	}
}
namespace {
	require dirname( __DIR__ ) . '/cart-cat/includes/class-shipping-rules.php';
	require dirname( __DIR__ ) . '/cart-cat/includes/class-packaging.php';
	use Cart_Cat\Shipping_Rules; use Cart_Cat\Packaging;
	$checks = 0;
	function check( $ok, $label ) { global $checks; if ( ! $ok ) { fwrite( STDERR, "FAIL: $label\n" ); exit( 1 ); } $checks++; }
	final class Cart { public function __construct( public array $items ) {} public function get_cart() { return $this->items; } }

	$ornament = new WC_Product( 1, array( 'name' => 'Ornament', 'weight' => '0.13', 'length' => '1', 'width' => '1', 'height' => '3' ) );
	$wine = new WC_Product( 2, array( 'name' => 'Nebbiolo', 'weight' => '3', 'length' => '3', 'width' => '3', 'height' => '12' ) );
	$GLOBALS['cc_terms'] = array( 1 => array( 117, 95 ), 2 => array( 12 ) );
	check( ! Shipping_Rules::is_wine( $ornament ), 'ornament is not wine' );
	check( Shipping_Rules::is_wine( $wine ), 'wine subcategory is wine' );
	$GLOBALS['cc_products'] = array( 1 => $ornament, 2 => $wine );
	$wineKit = new \Bundle_Bee_Product( 50, array( 'name' => 'Sparkling Kit' ) ); $wineKit->rows = array( array( 'product_id' => 2, 'quantity' => 2 ), array( 'product_id' => 1, 'quantity' => 1 ) );
	$giftKit = new \Bundle_Bee_Product( 51, array( 'name' => 'Ornament set' ) ); $giftKit->rows = array( array( 'product_id' => 1, 'quantity' => 3 ) );
	check( Shipping_Rules::is_wine( $wineKit ) && ! Shipping_Rules::is_wine( $giftKit ), 'bundles with wine count as wine' );
	$stopper = new WC_Product( 3, array( 'name' => 'Stopper' ) ); $GLOBALS['cc_products'][3] = $stopper;
	$wineKit->rows[] = array( 'product_id' => 3, 'quantity' => 1 );
	check( 3 === count( Shipping_Rules::packed_products( $wineKit ) ) && 2 === Shipping_Rules::packed_products( $wineKit )[0][1], 'bundle packs its components' );
	check( 2 === Packaging::bottles( new Cart( array( array( 'data' => $wineKit, 'quantity' => 1 ) ) ) ), 'bundle bottles counted' );
	$ornaments = array( 'contents' => array( array( 'data' => $ornament, 'quantity' => 3 ) ) );
	$mixed = array( 'contents' => array( array( 'data' => $ornament, 'quantity' => 1 ), array( 'data' => $wine, 'quantity' => 1 ) ) );
	check( ! Shipping_Rules::package_has_wine( $ornaments ) && Shipping_Rules::package_has_wine( $mixed ), 'package wine detection' );

	// Adult signature is removed only without wine.
	$requests = array( array( 'Packaging' => array( 'Code' => '02' ), 'PackageServiceOptions' => array( 'DeliveryConfirmation' => array( 'DCISType' => '3' ) ) ) );
	$stripped = Shipping_Rules::strip_package_signature( $requests, $ornaments );
	check( ! isset( $stripped[0]['PackageServiceOptions'] ) && isset( $stripped[0]['Packaging'] ), 'signature removed for ornaments' );
	check( Shipping_Rules::strip_package_signature( $requests, $mixed ) === $requests, 'signature kept with wine' );
	$shipment = array( 'RateRequest' => array( 'Shipment' => array( 'ShipmentServiceOptions' => array( 'DeliveryConfirmation' => array( 'DCISType' => '2' ), 'SaturdayDelivery' => '' ), 'Package' => array( array( 'PackageServiceOptions' => array( 'DeliveryConfirmation' => array() ) ) ) ) ) );
	$out = Shipping_Rules::strip_shipment_signature( $shipment, array(), $ornaments );
	check( ! isset( $out['RateRequest']['Shipment']['ShipmentServiceOptions']['DeliveryConfirmation'] ) && isset( $out['RateRequest']['Shipment']['ShipmentServiceOptions']['SaturdayDelivery'] ) && ! isset( $out['RateRequest']['Shipment']['Package'][0]['PackageServiceOptions'] ), 'shipment-level signature removed' );

	// Box list parsing and packing.
	check( 2 === count( Shipping_Rules::boxes() ), 'default boxes parse' );
	check( null === Shipping_Rules::parse_box( 'Bad | 9 by 6 | 0.3' ), 'bad box rejected' );
	$parcels = Shipping_Rules::pack( array_fill( 0, 3, array( 1, 1, 3, 0.13 ) ) );
	check( $parcels && 'Small mailer' === $parcels[0]['name'] && abs( $parcels[0]['weight'] - 0.69 ) < 0.001, 'three ornaments fit the small mailer' );
	check( 'Medium box' === Shipping_Rules::pack( array( array( 11, 8, 5, 4 ) ) )[0]['name'], 'larger item uses the medium box' );
	check( null === Shipping_Rules::pack( array( array( 30, 2, 2, 1 ) ) ), 'oversized item has no box' );

	// Box packer: wine boxes replaced only for non-wine packages.
	$packer = new class { public array $boxes = array( 'wine' ); public function clear_boxes() { $this->boxes = array(); } public function add_box( ...$a ) { $this->boxes[] = $a; } };
	Shipping_Rules::note_packing_package( false, $ornament, array(), $ornaments );
	check( 2 === count( Shipping_Rules::non_wine_boxes( $packer )->boxes ), 'non-wine boxes used' );
	$packer->boxes = array( 'wine' );
	Shipping_Rules::note_packing_package( false, $wine, array(), $mixed );
	check( array( 'wine' ) === Shipping_Rules::non_wine_boxes( $packer )->boxes, 'wine boxes kept' );

	// Missing sizes are estimated from a matching Catalog Canary rule, without changing the product.
	$blank = new WC_Product( 3, array( 'name' => 'STW Ornament 2027' ) );
	$GLOBALS['cc_terms'][3] = array( 117 );
	$GLOBALS['cc_options']['catalog_canary_settings'] = array( 'shipping_rules' => array( array( 'enabled' => 1, 'label' => 'Ornaments', 'category_ids' => array( 117 ), 'variation_name' => 'ornament', 'weight' => '0.13', 'length' => '1', 'width' => '1', 'height' => '3' ) ) );
	$packages = Shipping_Rules::estimate_missing_dimensions( array( array( 'contents' => array( 'k' => array( 'data' => $blank, 'quantity' => 1 ) ) ) ) );
	check( '0.13' === $packages[0]['contents']['k']['data']->get_weight() && '' === $blank->get_weight() && array( 'STW Ornament 2027' ) === $packages[0]['cart_cat_estimated'], 'rule sizes estimate a quote' );
	check( 'Ornaments' === Shipping_Rules::suggested_dimensions( $blank )['source'], 'rule suggestion source' );

	// Box choice mirrors On Cloud Wine's automatic pick.
	$cart = new Cart( array( array( 'data' => $wine, 'quantity' => 2 ) ) );
	$auto = Packaging::present( $cart, array( 'mode' => 'automatic' ) );
	check( '3 Bottle Box' === $auto['selected']['name'] && 2 === $auto['wine_bottles'], 'two bottles pick the 3 bottle box' );
	check( 'Custom package' === Packaging::present( new Cart( array( array( 'data' => $ornament, 'quantity' => 3 ) ) ), array( 'mode' => 'automatic' ) )['selected']['name'], 'no wine means a custom package' );
	$small = Packaging::present( $cart, Packaging::normalize( array( 'mode' => 'manual', 'template_id' => str_repeat( 'b', 32 ) ) ) );
	check( '1 Bottle Box' === $small['selected']['name'] && '' !== $small['warning'] && ! $small['invalid'], 'too-small box warns' );
	check( Packaging::present( $cart, Packaging::normalize( array( 'mode' => 'manual', 'template_id' => str_repeat( 'c', 32 ) ) ) )['invalid'], 'unknown box is invalid' );
	check( is_wp_error( Packaging::normalize( array( 'mode' => 'other' ) ) ), 'bad mode rejected' );
	check( array( 'mode' => 'custom' ) === Packaging::normalize( array( 'mode' => 'custom', 'template_id' => 'x' ) ), 'custom choice normalized' );

	// Custom package size: validated, and UPS quotes exactly that package.
	$sized = Packaging::normalize( array( 'mode' => 'custom', 'size' => array( 'length' => '10', 'width' => 8, 'height' => 6, 'weight' => '2.5' ) ) );
	check( array( 'length' => 10.0, 'width' => 8.0, 'height' => 6.0, 'weight' => 2.5 ) === $sized['size'], 'custom size normalized' );
	check( is_wp_error( Packaging::normalize( array( 'mode' => 'custom', 'size' => array( 'length' => 10, 'width' => 0, 'height' => 6, 'weight' => 2 ) ) ) ), 'zero size rejected' );
	check( 'Custom package, 10 × 8 × 6 in, 2.5 lb' === Packaging::present( new Cart( array( array( 'data' => $ornament, 'quantity' => 3 ) ) ), $sized )['selected']['name'], 'custom size shown' );
	$custom = Shipping_Rules::custom_parcel_requests( array(), $ornaments + array( 'cart_cat_parcel' => $sized['size'], 'destination' => array( 'country' => 'US' ) ) );
	check( 1 === count( $custom ) && '10' === $custom[0]['Dimensions']['Length'] && '2.5' === $custom[0]['PackageWeight']['Weight'] && ! isset( $custom[0]['PackageServiceOptions'] ), 'UPS quotes the custom package without signature' );
	$wineCustom = Shipping_Rules::custom_parcel_requests( array(), $mixed + array( 'cart_cat_parcel' => $sized['size'], 'destination' => array( 'country' => 'US' ) ) );
	check( '3' === $wineCustom[0]['PackageServiceOptions']['DeliveryConfirmation']['DCISType'], 'wine custom package keeps adult signature' );
	check( $requests === Shipping_Rules::custom_parcel_requests( $requests, $ornaments ), 'no custom size leaves UPS packing alone' );

	echo "$checks shipping rule checks passed.\n";
}
