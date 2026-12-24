<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

/** One way for a shopper to change the groups in the cart. Every method is one step of a vector. */
interface Channel {
	/** Look at the price of a selection. */
	public function quote( string $name, string $selection ): void;

	/** Buy what quote() showed under this name, at that price. A second time, repeat the same submission. */
	public function commit( string $name ): Answer;

	/** Change answers of a group at the current price. */
	public function edit( string $group_id, \stdClass $answers ): Answer;

	/** Send a group with one more chosen product, at the current price. */
	public function choose( string $group_id, \stdClass $choice ): Answer;

	public function quantity( string $group_id, int $quantity ): Answer;

	/** Bring back the group that was removed last. */
	public function undo( string $group_id ): Answer;
}
