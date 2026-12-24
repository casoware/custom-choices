<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

/** What a channel said to a step. */
final readonly class Answer {
	/**
	 * @param list<string>                    $messages What the shopper reads; empty when the step was carried out.
	 * @param list<array<string, mixed>>|null $issues   Null when the channel has only text.
	 */
	public function __construct(
		public array $messages = array(),
		public ?array $issues = array(),
		public ?int $status = null,
	) {}

	public function is_done(): bool {
		return array() === $this->messages;
	}
}
