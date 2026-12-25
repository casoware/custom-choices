<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use WC_DateTime;

/** What to pick, pack and build for one order. It has no price and nothing about the customer. */
final readonly class OrderSheet {
	/**
	 * @param string         $number As the shop shows it.
	 * @param string         $status Without `wc-`.
	 * @param list<PickLine> $lines  The goods, in the order of the items. Services and what was refunded are left out.
	 * @param list<Build>    $builds
	 * @param list<string>   $notes  What the list does not say by itself, in words.
	 */
	public function __construct(
		public int $id,
		public string $number,
		public ?WC_DateTime $created,
		public string $status,
		public array $lines,
		public array $builds,
		public array $notes,
	) {}
}
