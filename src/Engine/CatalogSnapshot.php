<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;

/**
 * Everything the evaluator knows about products: plain data, read live for one evaluation.
 *
 * It has to hold every product that the definitions or the selection name, the parent of every variation and the
 * pool of every stock owner. A product that is not in it counts as deleted.
 */
final readonly class CatalogSnapshot {
	/**
	 * @param array<int, Product>   $products   By product or variation ID.
	 * @param array<int, StockPool> $pools      By stock owner.
	 * @param array<int, int>       $cart_demand Units per stock owner that other cart rows need. The rows of the group
	 *                                          that is being edited or evaluated again do not count.
	 * @param array<int, int>       $cart_units Units per product or variation in those rows, tracked or not.
	 */
	public function __construct(
		public array $products,
		public array $pools = array(),
		public array $cart_demand = array(),
		public array $cart_units = array(),
	) {}

	public function product( int $id ): ?Product {
		return $this->products[ $id ] ?? null;
	}

	public function parent_of( Product $product ): ?Product {
		return null === $product->parent_id ? null : $this->product( $product->parent_id );
	}

	/**
	 * A variation is published together with its parent.
	 */
	public function is_published( Product $product ): bool {
		return $product->published && ( null === $product->parent_id || true === $this->parent_of( $product )?->published );
	}

	/**
	 * Published, enabled and not refused by the shop.
	 */
	public function is_enabled( Product $product ): bool {
		return $product->purchasable && $this->is_published( $product );
	}

	/**
	 * Whether the product may be bought on its own. A parent limits what its variations permit.
	 */
	public function sells_standalone( Product $product ): bool {
		$parent = $this->parent_of( $product );

		return in_array( $product->sales_mode ?? SalesMode::Retail, SalesMode::STANDALONE, true )
			&& ( null === $parent || in_array( $parent->sales_mode ?? SalesMode::Retail, SalesMode::STANDALONE, true ) );
	}

	/**
	 * Whether the product may be part of a group. Without a policy it has not been approved for that.
	 */
	public function sells_as_component( Product $product ): bool {
		$parent = $this->parent_of( $product );
		$own    = $product->sales_mode ?? ( null === $parent ? SalesMode::Retail : null );

		return ( null === $own || in_array( $own, SalesMode::COMPONENT, true ) ) && ( null === $parent || in_array( $parent->sales_mode ?? SalesMode::Retail, SalesMode::COMPONENT, true ) );
	}

	/**
	 * Whether at least one more unit could be bought now. The evaluator checks exact numbers.
	 */
	public function has_stock( Product $product ): bool {
		$pool = null === $product->stock_owner_id ? null : $this->pools[ $product->stock_owner_id ] ?? null;

		if ( null === $pool ) {
			return null === $product->stock_owner_id && StockStatus::OutOfStock !== $product->stock_status;
		}

		return Backorders::No !== $pool->backorders || ( StockStatus::OutOfStock !== $product->stock_status && $pool->quantity > ( $this->cart_demand[ $pool->owner_id ] ?? 0 ) );
	}
}
