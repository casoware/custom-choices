<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** One cause, and what it is about. */
final readonly class Doubt {
	/**
	 * @param string $about Number of a refund or name of an item. Empty when the cause says everything.
	 */
	public function __construct(
		public Cause $cause,
		public string $about = '',
	) {}

	/**
	 * What is still certain.
	 *
	 * @return list<Way>
	 */
	public function ways(): array {
		return match ( $this->cause ) {
			// How much was paid for a unit is unclear, how much is left of each line is not.
			Cause::OffSchedule                 => array( Way::Whole ),
			// The lines are clear, their sum is more than the customer paid. Only a person can say how much of it goes back.
			Cause::Deduction, Cause::Exhausted => array( Way::Amount ),
			default                            => array(),
		};
	}
}
