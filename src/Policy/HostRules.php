<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Throwable;

/**
 * What the purchase guard has to know about definitions.
 */
interface HostRules {
	/**
	 * Whether the shopper has to choose something before a product can be bought, for many products at once.
	 *
	 * All answers are about the same moment. Nothing is kept: the next call reads the store again.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts Product and variation.
	 * @return array<K, bool|Throwable> By the same key. The error when nobody can say it; such a product may not be sold.
	 */
	public function need_configuration( array $hosts ): array;
}
