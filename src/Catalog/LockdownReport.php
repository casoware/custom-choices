<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** Which products would be for sale on their own without this plugin, although the policy says no. */
final readonly class LockdownReport {
	/**
	 * @param int              $open     Products and variations that somebody could buy.
	 * @param int              $locked   Those that a lockdown took off sale and that can be restored.
	 * @param list<OpenProduct> $products The first ones of the open ones.
	 */
	public function __construct(
		public int $open,
		public int $locked,
		public array $products,
	) {}
}
