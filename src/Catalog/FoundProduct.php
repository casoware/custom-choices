<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\IssueCode;

/** A product or variation with everything that decides whether it fits into a definition. */
final readonly class FoundProduct {
	/**
	 * @param string                 $name       For a variation with its attributes.
	 * @param string                 $status     Of the post, such as `publish`. A disabled variation is `private`.
	 * @param bool                   $is_hidden  Whether no list of the shop shows it.
	 * @param string                 $sku        The own one, or the one of the parent.
	 * @param SalesMode              $mode       What its own mode and the one of its parent come to.
	 * @param StockPool|null         $pool       Units that can be sold now, null when they are not counted.
	 * @param int                    $image_id   0 without one.
	 * @param list<FoundAttribute>   $attributes Those in which variations differ.
	 * @param list<IssueCode>        $problems   What keeps it from being a part, by the rules of the publication. Empty when it fits.
	 */
	public function __construct(
		public Product $product,
		public string $name,
		public string $status,
		public bool $is_hidden,
		public string $sku,
		public SalesMode $mode,
		public ?StockPool $pool,
		public int $image_id,
		public array $attributes,
		public array $problems,
	) {}
}
