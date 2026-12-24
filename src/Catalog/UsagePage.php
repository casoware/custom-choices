<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** One page of the definitions that have to do with a product. */
final readonly class UsagePage {
	/**
	 * @param list<UsedIn>       $uses
	 * @param int                $total    Definitions on all pages.
	 * @param array<int, string> $products Names of the products and variations in the targets and places; missing for one that is gone.
	 * @param array<int, string> $terms    The same for categories and tags.
	 */
	public function __construct(
		public array $uses,
		public int $total,
		public array $products,
		public array $terms,
	) {}
}
