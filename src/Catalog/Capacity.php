<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\KitCapacity;
use Casoware\CustomChoices\ErrorText;
use Casoware\CustomChoices\Storage\Transaction;
use Throwable;
use WC_Data;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

/**
 * Tells WooCommerce how many of a kit there can be, for its text about the stock and for its quantity fields.
 *
 * The number is the same for every visitor, because the page can come from a cache: the cart does not count. It
 * promises nothing. Every change of the cart and every checkout is evaluated, and WooCommerce takes from the stock.
 */
final class Capacity {
	/** @var array<int, int|null> For what a page shows, by the ID of what is sold. */
	private array $kept = array();

	/** What the kept numbers depend on. */
	private string $basis = '';

	public function __construct(
		private readonly Targets $targets,
		private readonly SnapshotBuilder $catalog,
	) {}

	public function register(): void {
		add_filter( 'woocommerce_quantity_input_max', array( $this, 'limit' ), 10, 2 );
		add_filter( 'woocommerce_get_availability', array( $this, 'describe' ), 10, 2 );
		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'offer' ), 10, 2 );
	}

	/**
	 * It never fails, because every product page asks.
	 *
	 * @return int|null Null for a product that is no kit with fixed parts, when the stock is enough for any number, and
	 *                  when it cannot be said.
	 */
	private function of( WC_Product $product ): ?int {
		$id       = $product->get_id();
		$in_cart  = self::in_cart();
		$is_shown = self::is_on_offer( $product );

		// Of a variable product, the shopper has to choose a variation first.
		if ( $product instanceof WC_Product_Variable || ( ! $is_shown && ! in_array( $product, $in_cart, true ) ) ) {
			return null;
		}

		// WooCommerce writes a balance without a word to WordPress.
		$basis = Targets::basis() . ' ' . did_action( 'woocommerce_updated_product_stock' );

		if ( $basis !== $this->basis ) {
			$this->kept  = array();
			$this->basis = $basis;
		}

		if ( $is_shown && array_key_exists( $id, $this->kept ) ) {
			return $this->kept[ $id ];
		}

		$found = $this->count( array( $id => self::host( $product ) ) + ( $is_shown ? self::siblings( $product ) : array() ), array_map( self::host( ... ), $in_cart ) );

		// What a transaction has written can still be taken back.
		if ( $is_shown && ! Transaction::is_open() ) {
			$this->kept = $found + $this->kept;
		}

		return $found[ $id ];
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

		// A copy like those that WooCommerce keeps, for which it does not read the metadata once more.
		$mode = $product->get_clone_mode();
		$product->set_clone_mode( WC_Data::CLONE_MODE_CACHE );
		$counted = clone $product;
		$product->set_clone_mode( $mode );

		// The shop decides in its settings when a number is shown.
		$counted->set_manage_stock( true );
		$counted->set_stock_quantity( $capacity );
		$counted->set_backorders( 'no' );

		return array( 'availability' => wc_format_stock_for_display( $counted ) ) + $availability;
	}

	/**
	 * What search engines read about the stock is what the page says.
	 *
	 * @param mixed $offer Of schema.org.
	 */
	public function offer( mixed $offer, mixed $product ): mixed {
		if ( ! is_array( $offer ) || ! $product instanceof WC_Product || 0 !== $this->of( $product ) ) {
			return $offer;
		}

		// WooCommerce has no link to the checkout for what is out of stock.
		return array( 'availability' => 'https://schema.org/OutOfStock' ) + array_diff_key( $offer, array( 'checkoutPageURLTemplate' => true ) );
	}

	/**
	 * Only kits with fixed parts are read, all of them together.
	 *
	 * @param non-empty-array<int, array{int, int|null}> $hosts   Product and variation by the ID of what is sold.
	 * @param list<array{int, int|null}>                 $in_cart Hosts whose definitions are needed soon.
	 * @return non-empty-array<int, int|null> By the same key.
	 */
	private function count( array $hosts, array $in_cart ): array {
		$found = array_map( static fn(): null => null, $hosts );
		$kits  = array();

		try {
			$definitions = $this->targets->shown( array( ...array_values( $hosts ), ...$in_cart ) );

			foreach ( array_keys( $hosts ) as $index => $id ) {
				if ( is_array( $definitions[ $index ] ) && KitCapacity::has_fixed_parts( $definitions[ $index ] ) ) {
					$kits[ $id ] = $definitions[ $index ];
				}
			}

			if ( array() !== $kits ) {
				$catalog = $this->catalog->build( array_values( array_unique( array( ...array_keys( $kits ), ...ProductResolver::offered( array_merge( ...array_values( $kits ) ) ) ) ) ) )->catalog;

				foreach ( $kits as $id => $of_kit ) {
					$found[ $id ] = KitCapacity::of( $of_kit, $id, $catalog );
				}
			}
		} catch ( Throwable $error ) {
			// WooCommerce then says what it knows of the main product. The cart is checked in any case.
			wc_get_logger()->error( 'How many kits are in stock could not be counted: ' . ErrorText::of( $error ), array( 'source' => 'casoware-custom-choices' ) );
		}

		return $found;
	}

	/**
	 * WooCommerce asks about every product of a list and every row of a cart. Of a cart, only the main product of a group
	 * can be a kit.
	 *
	 * @return list<WC_Product>
	 */
	private static function in_cart(): array {
		$rows = null === WC()->cart ? array() : WC()->cart->get_cart_contents();

		return array_values( array_filter( array_column( array_filter( $rows, static fn( array $row ): bool => 'host' === ( $row['cwchoice']['path'] ?? null ) ), 'data' ), static fn( mixed $record ): bool => $record instanceof WC_Product ) );
	}

	/**
	 * The page of a variable product asks about each of its variations. When a shopper has chosen one, it is only this.
	 *
	 * @return array<int, array{int, int|null}> By variation.
	 */
	private static function siblings( WC_Product $product ): array {
		$parent = $product instanceof WC_Product_Variation && ! doing_action( 'wc_ajax_get_variation' ) ? wc_get_product( $product->get_parent_id() ) : null;
		$hosts  = array();

		foreach ( $parent instanceof WC_Product_Variable ? $parent->get_visible_children() : array() as $id ) {
			$hosts[ $id ] = array( $parent->get_id(), $id );
		}

		return $hosts;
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
