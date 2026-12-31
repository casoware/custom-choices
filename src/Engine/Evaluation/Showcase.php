<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Overflow;

/**
 * What a shopper may know about a product inside a form: name, image, open attributes, price and whether it can
 * be had. No SKU, no stock number and no sales policy; of an unpublished product nothing but its ID.
 */
final readonly class Showcase {
	/**
	 * @param Product|null $host Whose price percentages refer to, null while it is not settled.
	 */
	public function __construct( private CatalogSnapshot $catalog, private ?Product $host ) {}

	/**
	 * @return array{productId: int, variationId: int|null, name: string, imageId: int|null, ask: object, unitAmount: int|null, onSale: bool, available: bool}
	 */
	public function product( ProductRef $reference, PriceRule $price ): array {
		$product = $this->catalog->product( $reference->concrete_id() );
		$product = null === $product || ! $this->catalog->is_published( $product ) ? null : $product;

		return array(
			'productId'   => $reference->product_id,
			'variationId' => $reference->variation_id,
			'name'        => $product->name ?? '',
			'imageId'     => $product?->image_id,
			'ask'         => (object) $this->open_axes( $reference, $product ),
			'unitAmount'  => null === $product ? null : $this->unit_amount( $price, $product ),
			'onSale'      => $product->on_sale ?? false,
			'available'   => null !== $product && $this->is_available( $product ),
		);
	}

	/**
	 * What the products of an answer cost when it is given, each as its line is calculated and rounded.
	 *
	 * @param list<Binding> $bindings Of an option, counted for each main product or included.
	 * @param int           $quantity Of the main product.
	 * @return list<array{product: int, amount: int}>|null Null when one has no exact price.
	 */
	public function amounts( array $bindings, int $quantity ): ?array {
		$amounts = array();

		foreach ( $bindings as $binding ) {
			$product = $this->catalog->product( $binding->product->concrete_id() );

			try {
				$amount = null === $product ? null : UnitPrice::of( $binding->price, $product, $this->host )?->times( Money::multiply( $binding->count, $quantity ) )->round();
			} catch ( Overflow ) {
				$amount = null;
			}

			if ( null === $amount ) {
				return null;
			}

			$amounts[] = array(
				'product' => $binding->product->concrete_id(),
				'amount'  => $amount,
			);
		}

		return $amounts;
	}

	/**
	 * What one unit costs as an item of its own, or null when it cannot be bought like that.
	 */
	public function alone_amount( ProductRef $reference ): ?int {
		$product = $this->catalog->product( $reference->concrete_id() );

		return null !== $product && $this->catalog->is_enabled( $product ) && $this->catalog->sells_alone( $product ) ? $product->alone()->active_price : null;
	}

	/**
	 * Attributes that the shopper has to choose, with the values that the product allows.
	 *
	 * @return array<string, list<string>>
	 */
	private function open_axes( ProductRef $reference, ?Product $product ): array {
		$axes = ( null === $product ? null : $this->catalog->parent_of( $product ) )->axes ?? array();
		$open = array_filter( $axes, static fn( string|int $axis ): bool => ! isset( $reference->attributes[ $axis ] ) && ! isset( $product->attributes[ $axis ] ), ARRAY_FILTER_USE_KEY );
		ksort( $open, SORT_STRING );

		return $open;
	}

	private function unit_amount( PriceRule $price, Product $product ): ?int {
		try {
			return UnitPrice::of( $price, $product, $this->host )?->round();
		} catch ( Overflow ) {
			return null;
		}
	}

	private function is_available( Product $product ): bool {
		return ! in_array( $product->type, array( ProductType::Variable, ProductType::Other ), true )
			&& $this->catalog->is_enabled( $product )
			&& $this->catalog->sells_as_component( $product )
			&& ! $this->catalog->has_required_choices( $product )
			&& null !== $product->active_price
			&& $this->catalog->has_stock( $product );
	}
}
