<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

/**
 * A change of price that the shopper sees as an entry of its own. It is already part of the amount of its line.
 */
final readonly class Adjustment {
	public const HOST_DEAL = 'hostDeal';

	/**
	 * @param string $id     Such as HOST_DEAL.
	 * @param string $path   Line that it changes.
	 * @param string $source ID of the node that grants it.
	 * @param int    $amount Minor units, below zero for a saving.
	 */
	public function __construct(
		public string $id,
		public string $path,
		public string $source,
		public int $amount,
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'     => $this->id,
			'path'   => $this->path,
			'source' => $this->source,
			'amount' => $this->amount,
		);
	}
}
