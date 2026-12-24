<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** Who can tell for which products another plugin charges for options. Such a product cannot get a definition as well. */
interface OtherOwners {
	/**
	 * @param list<int> $product_ids No variations.
	 * @return list<int> Those of them for whose options another plugin charges now.
	 */
	public function charging_for( array $product_ids ): array;
}
