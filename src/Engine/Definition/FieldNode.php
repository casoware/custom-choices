<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\Decimal;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * A question with an answer.
 */
final readonly class FieldNode extends Node {
	public const TEXT_TYPES          = array( 'text', 'textarea', 'email', 'url' );
	public const NUMBER_TYPES        = array( 'number', 'amount' );
	public const SINGLE_CHOICE_TYPES = array( 'select', 'radio', 'swatch' );
	public const MULTI_CHOICE_TYPES  = array( 'checkboxes', 'multiselect', 'images' );
	public const CHOICE_TYPES        = array( ...self::SINGLE_CHOICE_TYPES, ...self::MULTI_CHOICE_TYPES );

	/**
	 * @param string|bool|list<string>|null $default  Null when the field starts empty.
	 * @param list<Option>                  $options  Of a choice.
	 * @param list<Binding>                 $bindings In force when the field has an answer; never of a choice.
	 * @param bool                          $as_items Whether shoppers see the products that an answer adds as items of their own.
	 */
	public function __construct(
		string $id,
		string $type,
		string $label,
		string $help,
		bool $required,
		bool $visible,
		public string $placeholder,
		public string $privacy,
		public string|bool|array|null $default,
		public Constraints $constraints,
		public array $options,
		public array $bindings,
		public bool $as_items,
	) {
		parent::__construct( $id, 'field', $type, $label, $help, $required, $visible );
	}

	public function is_choice(): bool {
		return in_array( $this->type, self::CHOICE_TYPES, true );
	}

	public function is_multiple(): bool {
		return in_array( $this->type, self::MULTI_CHOICE_TYPES, true );
	}

	public function is_number(): bool {
		return in_array( $this->type, self::NUMBER_TYPES, true );
	}

	public function option( string $id ): ?Option {
		foreach ( $this->options as $option ) {
			if ( $option->id === $id ) {
				return $option;
			}
		}

		return null;
	}

	/**
	 * @return list<Option>
	 */
	public function visible_options(): array {
		return array_values( array_filter( $this->options, static fn( Option $option ): bool => $option->visible ) );
	}

	/**
	 * How many options an answer to this choice has at least.
	 */
	public function least_answers(): int {
		return max( 1, $this->constraints->min_selected ?? 1 );
	}

	public function rule_word(): string {
		return 'field';
	}

	public function refuse_comparison( Operator $operator, string|int|bool|array|null $literal ): ?IssueCode {
		$is_usable = match ( true ) {
			$this->is_multiple() => Operator::Contains === $operator,
			$this->is_number()   => Operator::Contains !== $operator,
			default              => Operator::Contains !== $operator && ! in_array( $operator, Operator::ORDERING, true ),
		};

		if ( ! $is_usable ) {
			return IssueCode::MalformedInput;
		}

		foreach ( Operator::In === $operator ? (array) $literal : array( $literal ) as $value ) {
			$is_typed = match ( true ) {
				$this->is_number()       => is_int( $value ) || ( is_string( $value ) && Decimal::is_canonical( $value ) ),
				'toggle' === $this->type => is_bool( $value ),
				default                  => is_string( $value ),
			};

			if ( ! $is_typed ) {
				return IssueCode::MalformedInput;
			}

			if ( $this->is_choice() && null === $this->option( (string) $value ) ) {
				return IssueCode::InvalidReference;
			}
		}

		return null;
	}

	/**
	 * @return list<array<string, Binding>>
	 */
	public function binding_sets(): array {
		$sets = array();

		foreach ( $this->options as $index => $option ) {
			$sets[] = self::keyed( "options/$index/bindings", $option->bindings );
		}

		if ( $this->is_multiple() ) {
			$sets = array( array_merge( ...$sets ) );
		}

		if ( array() !== $this->bindings ) {
			$sets[] = self::keyed( 'bindings', $this->bindings );
		}

		return $sets;
	}

	/**
	 * @param list<Binding> $bindings
	 * @return array<string, Binding>
	 */
	private static function keyed( string $path, array $bindings ): array {
		$keyed = array();

		foreach ( $bindings as $index => $binding ) {
			$keyed[ "$path/$index" ] = $binding;
		}

		return $keyed;
	}
}
