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
	 * @param int|null       $revision How often it has changed what there is to pick and to build, from 1. Null when it
	 *                                 could not be found out.
	 * @param array<int, list<WorkOrderChange>> $changes What came with a revision, by its number, the latest first.
	 * @param list<string>   $open_refunds IDs of the builds with a refund that nobody has settled. The order may not have
	 *                                     them any more. It is for people and no part of the revision.
	 */
	public function __construct(
		public string $number,
		public ?WC_DateTime $created,
		public string $status,
		public array $lines,
		public array $builds,
		public array $notes,
		public ?int $revision = null,
		public array $changes = array(),
		public array $open_refunds = array(),
	) {}

	public function at( WorkOrderRevision $revision ): self {
		return new self( $this->number, $this->created, $this->status, $this->lines, $this->builds, $this->notes, $revision->number, $revision->changes, $this->open_refunds );
	}
}
