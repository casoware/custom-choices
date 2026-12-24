<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\PriceContext;

/**
 * The shop as one customer sees it at one moment: the products, and for whom and in what their prices are.
 * The two belong together, so the evaluator gets both from the same view.
 */
final readonly class ShopView {
	public function __construct(
		public CatalogSnapshot $catalog,
		public PriceContext $prices,
	) {}
}
