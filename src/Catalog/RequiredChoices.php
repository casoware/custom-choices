<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Throwable;

/** Who can tell whether a product can be a part of another one. The quote answers it, so that publishing follows the same rule. */
interface RequiredChoices {
	/**
	 * Whether products can ask the shopper for something of their own, for many at once. Nobody asks for it inside another
	 * product, and how many units one takes is not known, so a product counts that asks only from some number on.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts    Product and variation.
	 * @param Definition|null                $upcoming Answer as if this one was in force, see Targets::for_hosts().
	 * @param bool                           $is_owner_known Whether to leave out who else charges for options. Publishing
	 *                                                 asks that on its own, and always leaves it out for `$upcoming`.
	 * @return array<K, bool|Throwable> By the same key. The error when nobody can say it; such a product may not be a part.
	 */
	public function ask_as_parts( array $hosts, ?Definition $upcoming = null, bool $is_owner_known = false ): array;
}
