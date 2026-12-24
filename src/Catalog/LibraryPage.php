<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** One page of the library. */
final readonly class LibraryPage {
	/**
	 * @param list<LibraryItem>  $items
	 * @param int                $total    Definitions on all pages.
	 * @param array<string, int> $counts   By status, whatever status was asked for.
	 * @param array<int, string> $products Names of the products and variations that targets name; missing for one that is gone.
	 * @param array<int, string> $terms    The same for categories and tags.
	 */
	public function __construct(
		public array $items,
		public int $total,
		public array $counts,
		public array $products,
		public array $terms,
	) {}
}
