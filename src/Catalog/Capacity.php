<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\KitCapacity;
use WC_Product;
use WC_Product_Variation;

/**
 * Tells WooCommerce how many of a kit there can be, for its text about the stock and for its quantity fields.
 *
 * The number is the same for every visitor, because the page can come from a cache: the cart does not count. It
 * promises nothing. Every change of the cart and every checkout is evaluated, and WooCommerce takes from the stock.
 */
final readonly class Capacity {
	public function __construct(
		private Targets $targets,
		private SnapshotBuilder $catalog,
	) {}

	public function register(): void {
		add_filter( 'woocommerce_quantity_input_max', array( $this, 'limit' ), 10, 2 );
		add_filter( 'woocommerce_get_availability', array( $this, 'describe' ), 10, 2 );
	}

	/**
	 * @return int|null Null for a product that is no kit with fixed parts, and when the stock is enough for any number.
	 */
	public function of( WC_Product $product ): ?int {
		$definitions = $this->definitions( $product );

		if ( array() === $definitions ) {
			return null;
		}

		return KitCapacity::of( $definitions, $product->get_id(), $this->catalog->build( array( $product->get_id(), ...ProductResolver::offered( $definitions ) ) )->catalog );
	}

	/**
	 * @param mixed $max     Below 1 when there is no limit.
	 * @param mixed $product Null for a field that belongs to none.
	 */
	public function limit( mixed $max, mixed $product ): mixed {
		$capacity = $product instanceof WC_Product ? $this->of( $product ) : null;

		if ( null === $capacity ) {
			return $max;
		}

		// WooCommerce takes 0 for "no limit". That there is none, the text says and the evaluation.
		$capacity = max( 1, $capacity );

		return is_numeric( $max ) && $max > 0 ? min( $max, $capacity ) : $capacity;
	}

	/**
	 * @param mixed $availability Text and class.
	 */
	public function describe( mixed $availability, WC_Product $product ): mixed {
		// Out of stock or on backorder by itself, whatever is in it.
		if ( ! is_array( $availability ) || 'in-stock' !== ( $availability['class'] ?? null ) ) {
			return $availability;
		}

		$capacity = $this->of( $product );

		if ( null === $capacity ) {
			return $availability;
		}

		if ( 0 === $capacity ) {
			return array(
				'availability' => __( 'Out of stock', 'casoware-custom-choices' ),
				'class'        => 'out-of-stock',
			) + $availability;
		}

		// The shop decides in its settings when a number is shown.
		$counted = clone $product;
		$counted->set_manage_stock( true );
		$counted->set_stock_quantity( $capacity );
		$counted->set_backorders( 'no' );

		return array( 'availability' => wc_format_stock_for_display( $counted ) ) + $availability;
	}

	/**
	 * Each look at the store is a statement, and WooCommerce asks about every product of a list and every row of a
	 * cart. So only the main product of a group in the cart is looked up, all of them together, and a product
	 * whose own page or form this is.
	 *
	 * @return list<Definition> None also when nobody can say which.
	 */
	private function definitions( WC_Product $product ): array {
		$rows  = null === WC()->cart ? array() : WC()->cart->get_cart_contents();
		$hosts = array_filter( array_column( array_filter( $rows, static fn( array $row ): bool => 'host' === ( $row['cwchoice']['path'] ?? null ) ), 'data' ), static fn( mixed $record ): bool => $record instanceof WC_Product );

		if ( ! in_array( $product, $hosts, true ) && ! self::is_on_offer( $product ) ) {
			return array();
		}

		$found = $this->targets->shown( array( self::host( $product ), ...array_map( self::host( ... ), array_values( $hosts ) ) ) )[0];

		return $found instanceof UnclearHost ? array() : $found;
	}

	/**
	 * Whether the request shows the page of the product, an add form, or the variation that a shopper chose. The
	 * templates of the form write the stock, and the limits of all variations, before they announce the form.
	 */
	private static function is_on_offer( WC_Product $product ): bool {
		return ( is_product() && get_queried_object_id() === self::host( $product )[0] )
			|| did_action( 'woocommerce_before_add_to_cart_form' ) > did_action( 'woocommerce_after_add_to_cart_form' )
			|| doing_action( 'woocommerce_simple_add_to_cart' )
			|| doing_action( 'woocommerce_variable_add_to_cart' )
			|| doing_action( 'wc_ajax_get_variation' );
	}

	/**
	 * @return array{int, int|null}
	 */
	private static function host( WC_Product $product ): array {
		return $product instanceof WC_Product_Variation ? array( $product->get_parent_id(), $product->get_id() ) : array( $product->get_id(), null );
	}
}
