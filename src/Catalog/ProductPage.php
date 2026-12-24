<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** One page of the products that somebody of the staff looks for. */
final readonly class ProductPage {
	/**
	 * @param list<FoundProduct> $products
	 * @param int                $total    On all pages.
	 */
	public function __construct(
		public array $products,
		public int $total,
	) {}
}
