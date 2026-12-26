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
	 * @param list<int>             $unfinished Products and variations that nobody can buy alone as they are, because they
	 *                                          have required choices of their own.
	 * @param list<int>             $asking     Those that have required choices of their own, or may have some. Inside another
	 *                                          product nobody asks for them, so they cannot be a part either.
	 */
	public function __construct(
		public array $products,
		public array $pools = array(),
		public array $cart_demand = array(),
		public array $cart_units = array(),
		public array $unfinished = array(),
		public array $asking = array(),
	) {}

	/**
	 * The same catalog when more is known about some products.
	 *
	 * @param list<int> $unfinished See the constructor.
	 * @param list<int> $asking     See the constructor.
	 */
	public function with_unfinished( array $unfinished, array $asking ): self {
		return new self( $this->products, $this->pools, $this->cart_demand, $this->cart_units, $unfinished, $asking );
	}

	/** The same catalog with enough of everything and an empty cart, to know a price whatever the stock is. */
	public function without_stock(): self {
		return new self( array_map( static fn( Product $product ): Product => $product->untracked(), $this->products ), unfinished: $this->unfinished, asking: $this->asking );
	}

	/**
	 * The same catalog as if some products were published. Variations that are switched off stay it.
	 *
	 * @param list<int> $ids No variations.
	 */
	public function with_published( array $ids ): self {
		$products = $this->products;

		foreach ( array_intersect_key( $products, array_flip( $ids ) ) as $id => $product ) {
			$products[ $id ] = new Product( ...array( 'published' => true ) + get_object_vars( $product ) );
		}

		return new self( $products, $this->pools, $this->cart_demand, $this->cart_units, $this->unfinished, $this->asking );
	}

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
		return SalesMode::sells_standalone( $product->sales_mode, $this->parent_of( $product )?->sales_mode );
	}

	/**
	 * Whether the product can leave a group and become an ordinary row of the cart.
	 */
	public function sells_alone( Product $product ): bool {
		return $this->sells_standalone( $product ) && ! in_array( $product->id, $this->unfinished, true );
	}

	/**
	 * Whether the product may be part of a group. Without a policy it has not been approved for that.
	 */
	public function sells_as_component( Product $product ): bool {
		$parent = $this->parent_of( $product );

		return SalesMode::sells_as_component( $product->sales_mode, $parent?->sales_mode, null !== $parent );
	}

	/** Whether the product has, or may have, required choices of its own, so that it can only be bought on its own page. */
	public function has_required_choices( Product $product ): bool {
		return in_array( $product->id, $this->asking, true );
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
