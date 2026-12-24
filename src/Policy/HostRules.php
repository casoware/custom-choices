<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

/**
 * What the purchase guard has to know about definitions.
 */
interface HostRules {
	/**
	 * Whether the shopper has to choose something before the product can be bought.
	 */
	public function needs_configuration( int $product_id, ?int $variation_id ): bool;
}
