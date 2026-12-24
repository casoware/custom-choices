<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\IssueCode;

/**
 * One control, slot or display element. Each node kind has its own subclass.
 */
abstract readonly class Node {
	/**
	 * @param string|null $type Null for a kind without types.
	 */
	public function __construct(
		public string $id,
		public string $kind,
		public ?string $type,
		public string $label,
		public string $help,
		public bool $required,
		public bool $visible,
	) {}

	/**
	 * The word by which rules name the node: `field` or `slot`.
	 */
	abstract public function rule_word(): string;

	/**
	 * Whether a rule may compare the value of the node like this. Null when it may.
	 *
	 * @param string|int|bool|list<string|int|bool>|null $literal
	 */
	abstract public function refuse_comparison( Operator $operator, string|int|bool|array|null $literal ): ?IssueCode;

	/**
	 * Whether the node takes an answer or a product, so that a rule can read, require or disable it.
	 */
	public function takes_input(): bool {
		return true;
	}

	/**
	 * Nodes inside this one. Their occurrence paths start with the path of the chosen product.
	 *
	 * @return list<Node>
	 */
	public function children(): array {
		return array();
	}

	/**
	 * Products that the shopper can choose from.
	 *
	 * @return list<ProductRef>
	 */
	public function candidates(): array {
		return array();
	}

	/**
	 * Sets of bindings of which at most one is in force, each keyed by the position in the node's document.
	 * A role may return in another set, but not within one.
	 *
	 * @return list<array<string, Binding>>
	 */
	public function binding_sets(): array {
		return array();
	}
}
