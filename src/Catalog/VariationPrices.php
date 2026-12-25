<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use WC_Product_Factory;
use WC_Product_Variable;

/**
 * What the variations of a variable product cost by themselves, as WooCommerce keeps it with the product for its price
 * range. For what a page shows; a purchase reads the variation.
 */
final readonly class VariationPrices {
	/** The variation that a page shows with the lowest price. */
	public int $cheapest;

	/** The one with the highest. */
	public int $dearest;

	/**
	 * @param non-empty-array<int, array{shown: int, active: int, regular: int}> $prices Minor units by variation: as the
	 *                                    shop displays them, then as it enters them.
	 */
	private function __construct( private array $prices ) {
		uasort( $prices, static fn( array $one, array $other ): int => array_values( $one ) <=> array_values( $other ) );

		$this->cheapest = (int) array_key_first( $prices );
		$this->dearest  = (int) array_key_last( $prices );
	}

	/**
	 * @param list<int> $ids Products of any type.
	 * @return array<int, self> By product. Only variable ones with a price.
	 */
	public static function read( array $ids ): array {
		$found    = array();
		$decimals = wc_get_price_decimals();
		$ids      = array_values( array_filter( array_unique( $ids ), static fn( int $id ): bool => 'variable' === WC_Product_Factory::get_product_type( $id ) ) );
		ProductRecords::prime_transients( $ids );

		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );

			if ( ! $product instanceof WC_Product_Variable ) {
				continue;
			}

			$shown  = $product->get_variation_prices( true )['price'] ?? array();
			$kept   = $product->get_variation_prices();
			$prices = array();

			foreach ( $shown as $variation_id => $price ) {
				$active = ShopNumber::amount( $kept['price'][ $variation_id ] ?? null, $decimals );
				$price  = ShopNumber::amount( $price, $decimals );

				// A number that an extension put there, and that is no price.
				if ( null === $active || null === $price ) {
					continue 2;
				}

				$prices[ (int) $variation_id ] = array(
					'shown'   => $price,
					'active'  => $active,
					'regular' => ShopNumber::amount( $kept['regular_price'][ $variation_id ] ?? null, $decimals ) ?? $active,
				);
			}

			if ( array() !== $prices ) {
				$found[ $id ] = new self( $prices );
			}
		}

		return $found;
	}

	/**
	 * @return non-empty-list<int> The variations.
	 */
	public function ids(): array {
		return array_keys( $this->prices );
	}

	/** Whether this is what the shop asks for a variation now, for this customer. */
	public function is_current( int $variation_id, ?int $active ): bool {
		return $active === $this->prices[ $variation_id ]['active'];
	}

	/**
	 * Whether the variations with the lowest and the highest shown price are also the ones with the lowest and the highest
	 * of these prices. They are not always: one can be on sale, or taxed in another way.
	 */
	public function has_the_same_ends( PriceBasis $basis ): bool {
		$amounts = array_column( $this->prices, $basis->value );

		return min( $amounts ) === $this->prices[ $this->cheapest ][ $basis->value ] && max( $amounts ) === $this->prices[ $this->dearest ][ $basis->value ];
	}
}
