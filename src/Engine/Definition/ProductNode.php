<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Selection\Choice;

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

	/**
	 * The offered product that a choice means. The same variation can be offered with different fixed attributes.
	 */
	public function candidate( Choice $choice ): ?ProductRef {
		foreach ( $this->products as $product ) {
			$is_meant = $product->product_id === $choice->product_id && $product->variation_id === $choice->variation_id;

			foreach ( $product->attributes as $axis => $value ) {
				$is_meant = $is_meant && ( $choice->attributes[ $axis ] ?? $value ) === $value;
			}

			if ( $is_meant ) {
				return $product;
			}
		}

		return null;
	}

	/**
	 * What the shopper chose together with what the merchant fixed, sorted by axis.
	 *
	 * @return array<string, string>
	 */
	public function attributes_of( Choice $choice ): array {
		$attributes = $choice->attributes + ( $this->candidate( $choice )->attributes ?? array() );
		ksort( $attributes, SORT_STRING );

		return $attributes;
	}

	/**
	 * Whether the chosen product is bought as an ordinary retail row.
	 */
	public function is_independent( Choice $choice ): bool {
		return match ( $this->link ) {
			LinkMode::Linked      => false,
			LinkMode::Independent => true,
			LinkMode::Shopper     => $choice->independent ?? false,
		};
	}

	/**
	 * What the choice says about its link, null when the merchant decided.
	 */
	public function link_choice( Choice $choice ): ?bool {
		return LinkMode::Shopper === $this->link ? $choice->independent ?? false : null;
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
