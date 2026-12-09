<?php
namespace Cart_Cat;
defined( 'ABSPATH' ) || exit;

/** Give native UPS packing the individual products without altering the Woo cart. */
final class Ups_Shipping extends \WC_Shipping_UPS {
	private array $packing_contents = array();

	public function calculate_shipping( $package = array() ) {
		$package['contents'] = $this->packing_contents = self::project_contents( $package['contents'] ?? array() );
		if ( ! $this->packing_contents ) {
			return;
		}

		// Native per-item packing can return the parcels it built before a missing weight.
		// Require all weights so Cart Cat cannot offer a partial quote.
		if ( 'box_packing' !== $this->get_option( 'packing_method', 'per_item' ) ) {
			foreach ( $this->packing_contents as $item ) {
				$product = $item['data'];
				if ( $product->needs_shipping() && (float) $product->get_weight() <= 0 ) {
					return;
				}
			}
		}
		parent::calculate_shipping( $package );
	}

	public function packing_contents(): array {
		return $this->packing_contents;
	}

	private static function project_contents( array $contents ): array {
		$projected = array();
		foreach ( $contents as $key => $item ) {
			$bundle = $item['data'];
			if ( ! $bundle instanceof \Bundle_Bee_Product ) {
				$projected[ $key ] = $item;
				continue;
			}

			$recipe = $item[ \Bundle_Bee_Cart::RECIPE_KEY ] ?? null;
			$components = $bundle->resolve_components();
			if ( is_wp_error( $components ) || ! \Bundle_Bee_Cart::recipe_matches( $bundle, $recipe ) ) {
				throw new \RuntimeException( 'Bundle contents changed while calculating UPS shipping.' );
			}
			$recipe = array_values( $recipe );
			$weight_total = 0.0;
			foreach ( $recipe as $row ) {
				$weight_total += (float) $row['weight'] * $row['quantity'];
			}

			// UPS reads each product's unit price for declared value. Allocate
			// the kit price in minor currency units, including any staff price change.
			$declared_value = (int) round( wc_add_number_precision( (float) $bundle->get_price() ) );
			if ( $declared_value > 0 && $weight_total <= 0 ) {
				throw new \RuntimeException( 'The bundle price cannot be allocated to its UPS shipping contents.' );
			}
			$covered_share = 0.0;
			$allocated = 0;
			foreach ( $components as $index => $row ) {
				$unit_share = $weight_total > 0 ? (float) $recipe[ $index ]['weight'] / $weight_total : 0.0;
				$covered_share += $unit_share * $row['quantity'];
				$covered_value = (int) round( $declared_value * $covered_share );
				$component_value = $covered_value - $allocated;
				$allocated = $covered_value;
				if ( ! $row['product']->needs_shipping() ) {
					continue;
				}

				// When a recipe has multiple units of the same product, some
				// units can carry one extra cent to keep the kit total exact.
				$unit_value = intdiv( $component_value, $row['quantity'] );
				$remainder = $component_value % $row['quantity'];
				foreach ( array( $row['quantity'] - $remainder, $remainder ) as $extra_cent => $count ) {
					if ( ! $count ) {
						continue;
					}
					$product = clone $row['product'];
					$product->set_price( wc_remove_number_precision( $unit_value + $extra_cent ) );
					$line_share = $unit_share * $count;
					$component_key = $key . ':bundle:' . $index . ':' . $extra_cent;
					$parent_id = $product->get_parent_id();
					$projected[ $component_key ] = array(
						'key'           => $component_key,
						'data'          => $product,
						'product_id'    => $parent_id ?: $product->get_id(),
						'variation_id'  => $parent_id ? $product->get_id() : 0,
						'variation'     => $parent_id ? $product->get_variation_attributes() : array(),
						'quantity'      => $count * $item['quantity'],
						'line_total'    => $item['line_total'] * $line_share,
						'line_subtotal' => $item['line_subtotal'] * $line_share,
					);
				}
			}
		}
		return $projected;
	}
}
