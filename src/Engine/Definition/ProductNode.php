<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\IssueCode;

/**
 * A node whose answer is one or more products.
 */
abstract readonly class ProductNode extends Node {
	/**
	 * @param non-empty-list<ProductRef> $products
	 */
	public function __construct(
		string $id,
		string $kind,
		string $label,
		string $help,
		bool $required,
		bool $visible,
		public array $products,
		public PriceRule $price,
		public LinkMode $link,
		public Fulfillment $fulfillment,
	) {
		parent::__construct( $id, $kind, null, $label, $help, $required, $visible );
	}

	/**
	 * Whether more than one product may be chosen. Occurrence paths then end with an instance ID.
	 */
	abstract public function is_multiple(): bool;

	public function rule_word(): string {
		return 'slot';
	}

	public function candidates(): array {
		return $this->products;
	}

	public function has_candidate( int $concrete_id ): bool {
		foreach ( $this->products as $product ) {
			if ( $product->concrete_id() === $concrete_id ) {
				return true;
			}
		}

		return false;
	}

	public function refuse_comparison( Operator $operator, string|int|bool|array|null $literal ): ?IssueCode {
		if ( in_array( $operator, Operator::ORDERING, true ) || ( Operator::Contains === $operator ) !== $this->is_multiple() ) {
			return IssueCode::MalformedInput;
		}

		foreach ( Operator::In === $operator ? (array) $literal : array( $literal ) as $value ) {
			if ( ! is_int( $value ) ) {
				return IssueCode::MalformedInput;
			}

			if ( ! $this->has_candidate( $value ) ) {
				return IssueCode::InvalidReference;
			}
		}

		return null;
	}
}
