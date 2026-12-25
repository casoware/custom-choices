<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

/** One configured product of an order: what to put together, and how. */
final readonly class Build {
	/**
	 * @param string                    $id         UUID of the group.
	 * @param int                       $revision   One more after every edit in the cart.
	 * @param bool                      $is_known   Whether the record of the purchase can be read. Otherwise there are only
	 *                                              the items of the order.
	 * @param string                    $definition Which choices it was made with, such as `cable@7`.
	 * @param string                    $locale     Language of the labels, which is that of the customer.
	 * @param string                    $name       Of the main product.
	 * @param int|float                 $quantity   Finished products that the customer still gets.
	 * @param list<PickLine>            $parts      The main product first, then in the order of the choices. Services included.
	 * @param array<string, int|float>  $each       Units in every finished product, by path. A part that is there once for
	 *                                              all of them is missing.
	 * @param list<BuildAnswer>         $answers
	 * @param list<string>              $notes      What is different from the purchase, in words.
	 */
	public function __construct(
		public string $id,
		public int $revision,
		public bool $is_known,
		public string $definition,
		public string $locale,
		public string $name,
		public int|float $quantity,
		public array $parts,
		public array $each,
		public array $answers,
		public array $notes,
	) {}
}
