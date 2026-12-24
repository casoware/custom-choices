<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** Which products somebody of the staff looks for. The parts are alternatives; the first one that is given counts. */
final readonly class ProductQuery {
	/**
	 * @param list<int> $ids    Exactly these, in this order, also from the trash.
	 * @param int|null  $parent Every variation of this product, disabled ones included.
	 * @param string    $search Words in any order, each in the name, the attributes or the SKU, or the exact ID. Empty for everything.
	 * @param int       $page   From 1.
	 */
	public function __construct(
		public array $ids = array(),
		public ?int $parent = null,
		public string $search = '',
		public int $page = 1,
		public int $per_page = 20,
	) {}
}
