<?php
namespace Cart_Cat;

defined( 'ABSPATH' ) || exit;

/** Shared staff templates containing catalog selections and order defaults. */
final class Order_Patterns {

	const POST_TYPE = 'cart_cat_pattern';
	const MAX_ITEMS = 100;

	public static function register() {
		add_action( 'init', array( self::class, 'register_type' ) );
	}

	public static function register_type() {
		register_post_type( self::POST_TYPE, array(
			'public' => false,
			'publicly_queryable' => false,
			'exclude_from_search' => true,
			'show_ui' => false,
			'show_in_rest' => false,
			'rewrite' => false,
			'query_var' => false,
			'supports' => false,
			'can_export' => false,
			'capabilities' => array(
				'read_post' => 'manage_woocommerce',
				'edit_post' => 'manage_woocommerce',
				'delete_post' => 'manage_woocommerce',
				'create_posts' => 'manage_woocommerce',
			),
			'map_meta_cap' => false,
		) );
	}

	public static function all() {
		if ( ! self::allowed() ) { return self::forbidden(); }
		$query = new \WP_Query( array(
			'post_type' => self::POST_TYPE,
			'post_status' => 'private',
			'posts_per_page' => -1,
			'orderby' => array( 'title' => 'ASC', 'ID' => 'ASC' ),
			'no_found_rows' => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );
		$patterns = array();
		foreach ( $query->posts as $post ) {
			$data = self::decode( $post );
			if ( null !== $data ) { $patterns[] = self::public_pattern( (int) $post->ID, $data ); }
		}
		return array( 'patterns' => $patterns );
	}

	public static function exists( int $id ): bool {
		return $id > 0 && self::allowed() && null !== self::decode( get_post( $id ) );
	}

	public static function save( int $id, array $request ) {
		if ( ! self::allowed() ) { return self::forbidden(); }
		$fields = self::fields( $request );
		if ( is_wp_error( $fields ) ) { return $fields; }
		$version = $request['version'] ?? '';
		if ( $id && ( ! is_string( $version ) || '' === $version ) ) { return self::changed(); }
		$request_id = $id ? '' : ( $request['request_id'] ?? '' );
		if ( ! is_string( $request_id ) || ( '' !== $request_id && ! preg_match( '/\A[a-zA-Z0-9-]{16,80}\z/', $request_id ) ) ) {
			return self::error( 'pattern_request', __( 'The pattern save request is invalid. Try again.', 'cart-cat' ), 422 );
		}
		$slug = '' === $request_id ? '' : 'cc-' . hash( 'sha256', get_current_user_id() . ':' . $request_id );
		if ( ! $id && '' === $slug ) { return self::persist( $id, $fields, '', '' ); }

		global $wpdb;
		$lock = 'cc-pat-' . substr( hash( 'sha256', get_current_blog_id() . ':' . ( $id ?: $slug ) ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return self::error( 'pattern_busy', __( 'This order pattern is being saved. Try again in a moment.', 'cart-cat' ), 409 );
		}
		try {
			return self::persist( $id, $fields, $version, $slug );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function allowed(): bool {
		return get_current_user_id() > 0 && current_user_can( 'manage_woocommerce' );
	}

	private static function forbidden(): \WP_Error {
		return self::error( 'forbidden', __( 'WooCommerce management permission is required.', 'cart-cat' ), 403 );
	}

	private static function changed(): \WP_Error {
		return self::error( 'pattern_changed', __( 'This order pattern changed. Reload it before saving your changes.', 'cart-cat' ), 409 );
	}

	private static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( 'cart_cat_' . $code, $message, array( 'status' => $status ) );
	}

	private static function fields( array $request ) {
		$name = is_string( $request['name'] ?? null ) ? sanitize_text_field( $request['name'] ) : '';
		$length = preg_match_all( '/./us', $name );
		if ( ! $length || $length > 160 ) {
			return self::error( 'pattern_name', __( 'Enter a pattern name of 1 to 160 characters.', 'cart-cat' ), 422 );
		}
		$defaults = array( 'order_type' => 'regular', 'fulfillment' => 'pickup', 'number_start' => 1 );
		$settings = array_replace( $defaults, array_intersect_key( $request, $defaults ) );
		if ( ! Order_Type::valid( $settings['order_type'] ) ) {
			return self::error( 'order_type', __( 'Choose a valid order type.', 'cart-cat' ), 422 );
		}
		if ( ! in_array( $settings['fulfillment'], array( 'pickup', 'shipping' ), true ) ) {
			return self::error( 'fulfillment', __( 'Choose pickup or shipping.', 'cart-cat' ), 422 );
		}
		if ( ! in_array( $settings['number_start'], array( 0, 1, '0', '1' ), true ) ) {
			return self::error( 'pattern_number_start', __( 'Choose whether numbering starts at 0 or 1.', 'cart-cat' ), 422 );
		}
		$rows = $request['items'] ?? null;
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || ! $rows || count( $rows ) > self::MAX_ITEMS ) {
			return self::error( 'pattern_items', __( 'Add between 1 and 100 products to the order pattern.', 'cart-cat' ), 422 );
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$id = is_array( $row ) ? ( $row['product_id'] ?? null ) : null;
			if ( ! is_int( $id ) && ( ! is_string( $id ) || ! ctype_digit( $id ) ) ) {
				return self::error( 'pattern_product', __( 'Choose a valid catalog product for each form row.', 'cart-cat' ), 422 );
			}
			$id = filter_var( $id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
			if ( false === $id ) { return self::error( 'pattern_product', __( 'Choose a valid catalog product for each form row.', 'cart-cat' ), 422 ); }
			$ids[] = $id;
		}
		return array( 'name' => $name, 'order_type' => $settings['order_type'], 'fulfillment' => $settings['fulfillment'], 'number_start' => (int) $settings['number_start'], 'product_ids' => $ids );
	}

	private static function decode( $post ): ?array {
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'private' !== $post->post_status ) { return null; }
		$data = json_decode( $post->post_content, true );
		if ( ! is_array( $data['pattern'] ?? null ) || ! is_string( $data['version'] ?? null ) || ! is_string( $data['fingerprint'] ?? null ) ) { return null; }
		return $data;
	}

	private static function public_pattern( int $id, array $data ): array {
		return array_merge( array( 'id' => $id, 'version' => $data['version'] ), $data['pattern'] );
	}

	private static function persist( int $id, array $fields, string $version, string $slug ) {
		$fingerprint = hash( 'sha256', wp_json_encode( $fields ) );
		$current = null;
		if ( $id ) {
			clean_post_cache( $id );
			$current = self::decode( get_post( $id ) );
			if ( null === $current ) { return self::error( 'pattern_not_found', __( 'This order pattern is no longer available.', 'cart-cat' ), 404 ); }
			if ( $version !== $current['version'] ) {
				if ( $version === ( $current['previous_version'] ?? '' ) && $fingerprint === $current['fingerprint'] ) {
					return array( 'pattern' => self::public_pattern( $id, $current ) );
				}
				return self::changed();
			}
		} elseif ( '' !== $slug ) {
			$existing = get_page_by_path( $slug, OBJECT, array( self::POST_TYPE ) );
			if ( $existing ) {
				$current = self::decode( $existing );
				if ( ! $current || $fingerprint !== ( $current['create_fingerprint'] ?? '' ) || $current['version'] !== ( $current['create_version'] ?? '' ) ) {
					return self::changed();
				}
				return array( 'pattern' => self::public_pattern( (int) $existing->ID, $current ) );
			}
		}

		$items = self::items( $fields['product_ids'] );
		if ( is_wp_error( $items ) ) { return $items; }
		unset( $fields['product_ids'] );
		$fields['items'] = $items;
		$new_version = wp_generate_uuid4();
		$data = array(
			'pattern' => $fields,
			'version' => $new_version,
			'fingerprint' => $fingerprint,
			'previous_version' => $version,
			'create_version' => $current['create_version'] ?? $new_version,
			'create_fingerprint' => $current['create_fingerprint'] ?? $fingerprint,
		);
		$content = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( false === $content ) { return self::save_failed(); }
		$post = array( 'post_title' => $fields['name'], 'post_content' => $content, 'post_type' => self::POST_TYPE, 'post_status' => 'private' );
		if ( $id ) {
			$result = wp_update_post( wp_slash( array_merge( $post, array( 'ID' => $id ) ) ), true );
		} else {
			$post['post_author'] = get_current_user_id();
			if ( '' !== $slug ) { $post['post_name'] = $slug; }
			$result = wp_insert_post( wp_slash( $post ), true );
		}
		if ( ! $result || is_wp_error( $result ) ) { return self::save_failed(); }
		return array( 'pattern' => self::public_pattern( (int) $result, $data ) );
	}

	private static function items( array $ids ) {
		$catalog = array();
		foreach ( array_unique( $ids ) as $id ) {
			$config = Catalog::configuration( $id );
			if ( is_wp_error( $config ) ) { return $config; }
			$product = wc_get_product( $id );
			if ( ! $product || $id !== (int) $config['id'] ) {
				return self::error( 'pattern_product', __( 'Choose the catalog product and select any options when entering the order.', 'cart-cat' ), 422 );
			}
			$catalog[ $id ] = array( 'product_id' => $id, 'name' => $config['name'], 'sku' => $product->get_sku() );
		}
		return array_map( static function ( $id ) use ( $catalog ) { return $catalog[ $id ]; }, $ids );
	}

	private static function save_failed(): \WP_Error {
		return self::error( 'pattern_save_failed', __( 'The order pattern could not be saved. Try again.', 'cart-cat' ), 503 );
	}
}
