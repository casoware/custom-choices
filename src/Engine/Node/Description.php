<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Plan\Answer;

/**
 * A control in words and values.
 */
final readonly class Description {
	/**
	 * @param array<string, mixed> $details Public properties of this kind, such as options and limits.
	 * @param Answer|null          $answer  For the record; null for a kind that takes no answers.
	 */
	public function __construct(
		public array $details = array(),
		public ?Answer $answer = null,
	) {}
}
