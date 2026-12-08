<?php
namespace Cart_Cat;

defined( 'ABSPATH' ) || exit;

final class Admin {
	private static $form_orders_hook;

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 99 );
		add_action( 'admin_init', array( __CLASS__, 'settings' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render_order_type' ) );
	}

	public static function menu() {
		add_menu_page( __( 'Cart Cat', 'cart-cat' ), __( 'Cart Cat', 'cart-cat' ), 'manage_woocommerce', 'cart-cat', array( __CLASS__, 'render' ), 'none', 56 );
		self::$form_orders_hook = add_submenu_page( 'cart-cat', __( 'Form Orders', 'cart-cat' ), __( 'Form Orders', 'cart-cat' ), 'manage_woocommerce', 'cart-cat-form-orders', array( __CLASS__, 'render_form_orders' ) );
		add_submenu_page( 'cart-cat', __( 'Cart Cat settings', 'cart-cat' ), __( 'Settings', 'cart-cat' ), 'manage_options', 'cart-cat-settings', array( __CLASS__, 'render_settings' ) );
	}

	public static function settings() {
		register_setting( 'cart_cat_settings', 'cart_cat_google_maps_browser_key', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => '', 'show_in_rest' => false ) );
		register_setting( 'cart_cat_settings', Shipping_Rules::FALLBACK_OPTION, array( 'type' => 'string', 'sanitize_callback' => array( Shipping_Rules::class, 'sanitize_fallback' ), 'default' => '15.00', 'show_in_rest' => false ) );
		register_setting( 'cart_cat_settings', Shipping_Rules::BOXES_OPTION, array( 'type' => 'string', 'sanitize_callback' => array( Shipping_Rules::class, 'sanitize_boxes' ), 'default' => Shipping_Rules::DEFAULT_BOXES, 'show_in_rest' => false ) );
	}

	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Cart Cat settings', 'cart-cat' ); ?></h1>
			<?php settings_errors(); ?>
			<form action="options.php" method="post">
				<?php settings_fields( 'cart_cat_settings' ); ?>
				<h2><?php esc_html_e( 'Google address search', 'cart-cat' ); ?></h2>
				<p><?php esc_html_e( 'Search Google for billing and shipping addresses while preparing an order. Manual address entry is always available.', 'cart-cat' ); ?></p>
				<table class="form-table" role="presentation"><tr>
					<th scope="row"><label for="cart-cat-google-key"><?php esc_html_e( 'Google Maps browser API key', 'cart-cat' ); ?></label></th>
					<td><input id="cart-cat-google-key" name="cart_cat_google_maps_browser_key" type="text" class="regular-text" value="<?php echo esc_attr( get_option( 'cart_cat_google_maps_browser_key', '' ) ); ?>" autocomplete="off" data-1p-ignore="true" aria-describedby="cart-cat-google-key-help" />
					<p class="description" id="cart-cat-google-key-help"><?php esc_html_e( 'Use a browser key restricted to this website, with Maps JavaScript API and Places API (New) enabled in a Google Cloud project with billing enabled. This key is visible to staff browsers. Leave blank to disable address search.', 'cart-cat' ); ?> <a href="https://developers.google.com/maps/documentation/javascript/get-api-key" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Google setup instructions', 'cart-cat' ); ?></a></p></td>
				</tr></table>
				<h2><?php esc_html_e( 'Shipping without wine', 'cart-cat' ); ?></h2>
				<p><?php esc_html_e( 'Orders without wine are quoted without an adult signature and in these boxes instead of wine shippers. Applies to the website checkout and Cart Cat.', 'cart-cat' ); ?></p>
				<table class="form-table" role="presentation"><tr>
					<th scope="row"><label for="cart-cat-non-wine-boxes"><?php esc_html_e( 'Boxes for items without wine', 'cart-cat' ); ?></label></th>
					<td><textarea id="cart-cat-non-wine-boxes" name="<?php echo esc_attr( Shipping_Rules::BOXES_OPTION ); ?>" rows="5" class="large-text code" aria-describedby="cart-cat-boxes-help"><?php echo esc_textarea( (string) get_option( Shipping_Rules::BOXES_OPTION, Shipping_Rules::DEFAULT_BOXES ) ); ?></textarea>
					<p class="description" id="cart-cat-boxes-help"><?php esc_html_e( 'One box per line: Name | length x width x height (inches) | box weight (lb) | maximum weight (lb). For example: Small mailer | 9 x 6 x 4 | 0.3 | 10. Leave empty to keep using the UPS box list.', 'cart-cat' ); ?></p></td>
				</tr><tr>
					<th scope="row"><label for="cart-cat-fallback-shipping"><?php esc_html_e( 'Fallback shipping charge', 'cart-cat' ); ?></label></th>
					<td><input id="cart-cat-fallback-shipping" name="<?php echo esc_attr( Shipping_Rules::FALLBACK_OPTION ); ?>" type="number" min="0" step="0.01" class="small-text" value="<?php echo esc_attr( (string) get_option( Shipping_Rules::FALLBACK_OPTION, '15.00' ) ); ?>" aria-describedby="cart-cat-fallback-help" />
					<p class="description" id="cart-cat-fallback-help"><?php esc_html_e( 'Offered as “Shipping (estimate)” only when no carrier can quote because a product has no weight or size and no Catalog Canary rule supplies one. The order gets a note to check postage. Leave blank to turn it off.', 'cart-cat' ); ?></p></td>
				</tr></table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public static function enqueue( $hook ) {
		wp_enqueue_style( 'cart-cat-menu-icon', CART_CAT_URL . 'assets/css/menu-icon.css', array(), CART_CAT_VERSION );
		$form_orders = self::$form_orders_hook && self::$form_orders_hook === $hook;
		if ( 'toplevel_page_cart-cat' !== $hook && ! $form_orders ) {
			return;
		}
		// Addify globally enqueues its rule-editor assets (including unscoped details CSS)
		// without Select2. Cart Cat has none of those editor controls.
		wp_dequeue_script( 'addify_csp_admin_js' );
		wp_dequeue_style( 'addify_csp_admin_css' );
		wp_enqueue_style( 'cart-cat-icons', CART_CAT_URL . 'assets/css/icons.css', array(), CART_CAT_VERSION );
		wp_enqueue_style( 'cart-cat-admin', CART_CAT_URL . 'assets/css/admin.css', array(), CART_CAT_VERSION );
		wp_enqueue_script( 'cart-cat-payment', CART_CAT_URL . 'assets/js/payment.js', array(), CART_CAT_VERSION, true );
		wp_enqueue_script( 'cart-cat-catalog-cache', CART_CAT_URL . 'assets/js/catalog-cache.js', array(), CART_CAT_VERSION, true );
		wp_enqueue_script( 'cart-cat-address-autocomplete', CART_CAT_URL . 'assets/js/address-autocomplete.js', array(), CART_CAT_VERSION, true );
		$dependencies = array( 'cart-cat-payment', 'cart-cat-catalog-cache', 'cart-cat-address-autocomplete' );
		if ( $form_orders ) {
			wp_register_script( 'cart-cat-form-orders', CART_CAT_URL . 'assets/js/form-orders.js', array(), CART_CAT_VERSION, true );
			$dependencies[] = 'cart-cat-form-orders';
		}
		wp_enqueue_script( 'cart-cat-admin', CART_CAT_URL . 'assets/js/admin.js', $dependencies, CART_CAT_VERSION, true );
		wp_enqueue_script( 'cart-cat-icons', CART_CAT_URL . 'assets/js/icons.js', array( 'cart-cat-admin' ), CART_CAT_VERSION, true );
		$bootstrap = array(
			'restUrl' => esc_url_raw( rest_url( 'cart-cat/v1/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'square'  => Square::public_config(),
			'currency' => get_woocommerce_currency(),
			'decimals' => wc_get_price_decimals(),
			'hold' => Stock_Hold::config(),
			'countries' => WC()->countries->get_countries(),
			'states' => WC()->countries->get_states(),
			'addressSearch' => array( 'apiKey' => (string) get_option( 'cart_cat_google_maps_browser_key', '' ) ),
		);
		wp_add_inline_script( 'cart-cat-admin', 'window.CartCat = ' . wp_json_encode( $bootstrap ) . ';', 'before' );
	}

	public static function render_order_type( $order ) {
		if ( ! Order_Type::can_edit( $order ) ) {
			return;
		}
		$type = Order_Type::current( $order );
		wp_enqueue_script( 'cart-cat-order-type', CART_CAT_URL . 'assets/js/order-type.js', array(), CART_CAT_VERSION, true );
		?>
		<p class="form-field form-field-wide" id="cart-cat-order-type"
			data-url="<?php echo esc_url( rest_url( 'cart-cat/v1/orders/' . $order->get_id() . '/order-type' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
			data-saved="<?php esc_attr_e( 'Order type saved.', 'cart-cat' ); ?>"
			data-failed="<?php esc_attr_e( 'The order type could not be saved. Try again.', 'cart-cat' ); ?>">
			<label for="cart-cat-order-type-select"><?php esc_html_e( 'Order type', 'cart-cat' ); ?></label>
			<select id="cart-cat-order-type-select">
				<?php foreach ( Order_Type::labels() as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $type, $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="button" class="button" disabled><?php esc_html_e( 'Save order type', 'cart-cat' ); ?></button>
			<span class="description" role="status"></span>
		</p>
		<?php
	}

	public static function render() {
		self::render_builder( false );
	}

	public static function render_form_orders() {
		self::render_builder( true );
	}

	private static function render_builder( bool $form_orders ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to create customer orders.', 'cart-cat' ) );
		}
		require CART_CAT_PATH . 'templates/admin.php';
	}
}
