<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\FoundAttribute;
use Casoware\CustomChoices\Catalog\FoundProduct;

/** A product with variations that an option can offer. */
final readonly class Family {
	/**
	 * @param list<FoundProduct> $variations In the order of the shop.
	 */
	public function __construct( public FoundProduct $product, public array $variations ) {}

	/**
	 * Variations that can be sold as a part now.
	 *
	 * @return list<int>
	 */
	public function fitting(): array {
		return array_values( array_map( static fn( FoundProduct $variation ): int => $variation->product->id, array_filter( $this->variations, static fn( FoundProduct $variation ): bool => array() === $variation->problems ) ) );
	}

	/** What the variations differ in, such as "Color / Length". */
	public static function question( FoundProduct $variation ): string {
		return implode( ' / ', array_map( static fn( FoundAttribute $attribute ): string => $attribute->name, $variation->attributes ) );
	}

	/** What a variation is among the others, such as "Black, 2 m". What it leaves open is asked after it. */
	public static function answer( FoundProduct $variation ): string {
		$settled = array_filter( $variation->attributes, static fn( FoundAttribute $attribute ): bool => ! $attribute->is_open );

		return array() === $settled ? $variation->name : implode( ', ', array_map( static fn( FoundAttribute $attribute ): string => implode( $attribute->values ), $settled ) );
	}
}
