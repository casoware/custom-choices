<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Quote\Offer;

/**
 * A validated change of one group, ready to be written.
 */
final readonly class Edit {
	/**
	 * @param Group|null                                                                       $before   The group as it is; null when it is not in the cart.
	 * @param int                                                                              $version  Of the group afterwards.
	 * @param Offer|null                                                                       $offer    What the group will be; null to remove it.
	 * @param Offer|null                                                                       $whole    The same with the choices that become ordinary rows; null when the
	 *                                                                                                   shopper did not ask for any.
	 * @param array<string, array{int, int}>                                                   $bought   Those that an earlier version of the group bought: product and units
	 *                                                                                                   by path.
	 * @param array{fingerprint: string|null, basis: string, amounts: array<string, int>}|null $accepted Amounts that the shopper accepted earlier and that
	 *                                                                                                   stay in force; null for those of the offer.
	 * @param array<string, mixed>|null                                                        $removed  The state that an undo would bring back, empty for none; null keeps the last one.
	 * @param array<string, array{path: string, label: string, name: string, productId: int, variationId: int|null, units: int}> $apart See Group.
	 */
	public function __construct(
		public ?Group $before,
		public int $version,
		public ?Offer $offer = null,
		public ?Offer $whole = null,
		public array $bought = array(),
		public ?array $accepted = null,
		public ?array $removed = null,
		public array $apart = array(),
	) {}
}
