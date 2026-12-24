<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

use Casoware\CustomChoices\Engine\Catalog\Backorders;

/**
 * What the group takes from one stock owner. Products whose quantity is not tracked have none.
 */
final readonly class StockDemand {
	/**
	 * @param int          $units     Of the group.
	 * @param int          $elsewhere Of other rows in the cart.
	 * @param int          $available Balance that all of them share.
	 * @param list<string> $paths     Lines that draw from the owner.
	 */
	public function __construct(
		public int $owner_id,
		public int $units,
		public int $elsewhere,
		public int $available,
		public Backorders $backorders,
		public array $paths,
	) {}

	/**
	 * Units that the group could have at most; not below zero.
	 */
	public function remaining(): int {
		return max( 0, $this->available - $this->elsewhere );
	}

	public function is_covered(): bool {
		return $this->units <= $this->available - $this->elsewhere;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'owner'      => $this->owner_id,
			'units'      => $this->units,
			'elsewhere'  => $this->elsewhere,
			'available'  => $this->available,
			'backorders' => $this->backorders->value,
			'paths'      => $this->paths,
		);
	}
}
