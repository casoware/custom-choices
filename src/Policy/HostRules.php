<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Throwable;

/**
 * What the purchase guard has to know about definitions.
 */
interface HostRules {
	/**
	 * Whether the shopper has to choose something before that many units of a product can be bought, for many products at
	 * once.
	 *
	 * All answers are about the same moment. Nothing is kept: the next call reads the store again.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts Product and variation.
	 * @param array<K, int|float>            $units By the same key. A rule can ask for a part only from some number on.
	 * @return array<K, bool|Throwable> By the same key. The error when nobody can say it, and an UnclearHost, never false,
	 *                                  while its definition is on hold; such a product may not be sold.
	 */
	public function need_configuration( array $hosts, array $units ): array;

	/**
	 * Whether products would lack a part when they are sold as they are, without the choices that have to be made. A
	 * question that brings no product does not count.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts Product and variation.
	 * @return array<K, bool|Throwable> By the same key. The error when nobody can say it, or when their definition is on hold.
	 */
	public function lack_parts( array $hosts ): array;
}
