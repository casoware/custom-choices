<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

final readonly class Rule {
	/**
	 * @param non-empty-list<Effect> $effects
	 */
	public function __construct(
		public string $id,
		public Predicate $when,
		public array $effects,
		public string $reason,
	) {}
}
