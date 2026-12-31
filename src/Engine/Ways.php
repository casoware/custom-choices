<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Operand;
use Casoware\CustomChoices\Engine\Definition\OperandSource;
use Casoware\CustomChoices\Engine\Definition\Operator;
use Casoware\CustomChoices\Engine\Definition\Predicate;
use Casoware\CustomChoices\Engine\Definition\Rule;

/**
 * Every way in which the answers go together that decide about other questions, such as "With a shade" and everything
 * that is only asked with it.
 *
 * It looks ahead only at rules that read questions with one answer: a choice of one option, or a yes or no. Such a rule
 * holds or not, whatever else is chosen, so each way says for certain what is asked and which options are left.
 *
 * @phpstan-type Way array{answers: array<string, string|bool|null>, asked: array<string, list<string>>, extra: bool}
 */
final class Ways {
	/** That are worth it, for questions that depend on each other. */
	private const MAX = 1000;

	/** @var array<string, Node> By ID, without the questions about a chosen product. */
	private readonly array $nodes;

	/** @var array<string, list<Rule>> By ID of a node that they change. */
	private readonly array $rules;

	private function __construct( Definition $definition ) {
		$rules = array();

		foreach ( $definition->rules as $rule ) {
			foreach ( array_unique( array_column( $rule->effects, 'node' ) ) as $node ) {
				$rules[ $node ][] = $rule;
			}
		}

		$this->nodes = array_column( $definition->nodes, null, 'id' );
		$this->rules = $rules;
	}

	/**
	 * The ways for each group of questions that depend on each other. One group says nothing about another one.
	 *
	 * A way has the `answers` to the questions that rules read, null for none; the other questions that are `asked` with
	 * them, each with the options that are refused then; and whether an answer in it is an `extra` that nobody has to give.
	 *
	 * @param list<string> $wanted IDs of the questions that matter.
	 * @return list<list<Way>>|null Null when that depends on something else, or when there are too many.
	 */
	public static function of( Definition $definition, array $wanted ): ?array {
		$ways   = new self( $definition );
		$groups = array_combine( $wanted, $wanted );
		$read   = array();

		for ( $open = $wanted; array() !== $open; ) {
			$id = array_shift( $open );

			foreach ( $ways->rules[ $id ] ?? array() as $rule ) {
				$names = $ways->is_plain( $rule, $id ) ? $ways->read_by( $rule ) : null;

				if ( null === $names ) {
					return null;
				}

				foreach ( $names as $name ) {
					$read[ $name ] = true;

					if ( ! isset( $groups[ $name ] ) ) {
						$groups[ $name ] = $name;
						$open[]          = $name;
					}

					$groups = array_map( static fn( string $group ): string => $group === $groups[ $name ] ? $groups[ $id ] : $group, $groups );
				}
			}
		}

		$found = array();

		foreach ( array_unique( $groups ) as $group ) {
			$ids   = array_map( strval( ... ), array_keys( $groups, $group, true ) );
			$first = array_values( array_filter( $ids, static fn( string $id ): bool => isset( $read[ $id ] ) ) );
			$some  = $ways->through( $first, array_values( array_diff( $ids, $first ) ) );

			if ( null === $some ) {
				return null;
			}

			$found[] = $some;
		}

		return $found;
	}

	/**
	 * Questions that are only asked with some answers to one other question, or that some of its answers take away.
	 *
	 * @return array<string, array{field: FieldNode, answers: list<string|true>, first: bool}> By ID of what follows: that
	 *                       other question, its answers with which this one is asked, and whether it is asked without any.
	 */
	public static function after_one( Definition $definition ): array {
		$ways  = new self( $definition );
		$found = array();

		foreach ( $definition->nodes as $node ) {
			$names = array();
			$hides = false;

			foreach ( $ways->rules[ $node->id ] ?? array() as $rule ) {
				$types = array_column( array_filter( $rule->effects, static fn( object $effect ): bool => $effect->node === $node->id && null === $effect->option && in_array( $effect->type, array( EffectType::Hide, EffectType::Disable ), true ) ), 'type' );

				if ( array() !== $types ) {
					array_push( $names, ...$ways->read_by( $rule ) ?? array( '', $node->id ) );
					$hides = $hides || in_array( EffectType::Hide, $types, true );
				}
			}

			$names = array_values( array_unique( $names ) );
			$field = $ways->nodes[ $names[0] ?? '' ] ?? null;

			if ( ! $hides || ! $node->visible || ! $node->required || 1 !== count( $names ) || ! $field instanceof FieldNode ) {
				continue;
			}

			$given              = 'toggle' === $field->type ? array( true ) : array_column( $field->visible_options(), 'id' );
			$found[ $node->id ] = array(
				'field'   => $field,
				'answers' => array_values( array_filter( $given, static fn( string|bool $answer ): bool => $ways->state( $node->id, array( $field->id => $answer ) )['open'] ) ),
				'first'   => $ways->state( $node->id, array( $field->id => null ) )['open'],
			);
		}

		return $found;
	}

	/**
	 * @param list<string> $read   IDs of the questions of a group that rules read.
	 * @param list<string> $others Those that no rule reads.
	 * @return list<Way>|null
	 */
	private function through( array $read, array $others ): ?array {
		$ways = array(
			array(
				'answers' => array(),
				'asked'   => array(),
				'extra'   => false,
			),
		);

		while ( array() !== $read ) {
			// What a rule reads has to be known before what it changes.
			$ready = array_filter( $read, fn( string $id ): bool => array() === array_intersect( $this->read_before( $id ), $read ) );
			$id    = reset( $ready );

			if ( false === $id ) {
				return null;
			}

			$read = array_values( array_diff( $read, array( $id ) ) );
			$next = array();

			foreach ( $ways as $way ) {
				$state = $this->state( $id, $way['answers'] );

				foreach ( $this->answers( $id, $state ) as $answer ) {
					$next[] = array(
						'answers' => $way['answers'] + array( $id => $answer ),
						'asked'   => array(),
						'extra'   => $way['extra'] || ( ! $state['required'] && ! in_array( $answer, array( null, false ), true ) ),
					);
				}
			}

			if ( count( $next ) > self::MAX ) {
				return null;
			}

			$ways = $next;
		}

		$found = array();

		foreach ( $ways as $way ) {
			foreach ( $others as $id ) {
				$state = $this->state( $id, $way['answers'] );

				// Nobody can buy it like this.
				if ( $state['required'] && ! $state['open'] ) {
					continue 2;
				}

				if ( $state['required'] ) {
					$way['asked'][ $id ] = $state['refused'];
				}
			}

			$found[] = $way;
		}

		return $found;
	}

	/**
	 * What the rules make of a question.
	 *
	 * @param array<string, string|bool|null> $answers To every question that they read.
	 * @return array{open: bool, required: bool, refused: list<string>} Whether it can be answered, whether it has to be, and
	 *                                                                 the options that are not possible.
	 */
	private function state( string $id, array $answers ): array {
		$node     = $this->nodes[ $id ];
		$required = $node->required;
		$hidden   = ! $node->visible;
		$disabled = false;
		$refused  = array();

		foreach ( $this->rules[ $id ] ?? array() as $rule ) {
			if ( true !== $rule->when->evaluate( static fn( Operand $operand ): string|bool|null => $answers[ $operand->name ] ?? null, null ) ) {
				continue;
			}

			foreach ( $rule->effects as $effect ) {
				if ( $effect->node !== $id ) {
					continue;
				}

				if ( null !== $effect->option ) {
					$refused[] = $effect->option;
				}

				$hidden   = $hidden || ( null === $effect->option && EffectType::Hide === $effect->type );
				$disabled = $disabled || ( null === $effect->option && EffectType::Disable === $effect->type );
				$required = $required || EffectType::Require === $effect->type;
			}
		}

		return array(
			'open'     => ! $hidden && ! $disabled,
			'required' => ! $hidden && $required,
			'refused'  => $refused,
		);
	}

	/**
	 * @param array{open: bool, required: bool, refused: list<string>} $state
	 * @return list<string|bool|null> None when an answer is needed and there is none.
	 */
	private function answers( string $id, array $state ): array {
		$node  = $this->nodes[ $id ];
		$given = array();

		if ( $state['open'] && $node instanceof FieldNode ) {
			// Only yes is an answer to what is required.
			$given = 'toggle' === $node->type ? ( $state['required'] ? array( true ) : array( false, true ) ) : array_values( array_diff( array_column( $node->visible_options(), 'id' ), $state['refused'] ) );
		}

		return $state['required'] ? $given : array( null, ...$given );
	}

	/** Whether everything that a rule does to a node can be said without knowing its products and their number. */
	private function is_plain( Rule $rule, string $id ): bool {
		return array() === array_filter( $rule->effects, static fn( object $effect ): bool => $effect->node === $id && ! in_array( $effect->type, array( EffectType::Hide, EffectType::Disable, EffectType::Require ), true ) );
	}

	/**
	 * @return list<string> IDs of the questions that have to be answered before this one.
	 */
	private function read_before( string $id ): array {
		return array_merge( ...array_map( fn( Rule $rule ): array => $this->read_by( $rule ) ?? array(), $this->rules[ $id ] ?? array() ) );
	}

	/**
	 * @return list<string>|null IDs of the questions that a rule reads. Null when it reads something else as well.
	 */
	private function read_by( Rule $rule ): ?array {
		$names = array();

		foreach ( $rule->when->operands() as $operand ) {
			$node = OperandSource::Field === $operand->source ? $this->nodes[ $operand->name ] ?? null : null;

			if ( ! $node instanceof FieldNode || ! ( 'toggle' === $node->type || ( $node->is_choice() && ! $node->is_multiple() ) ) ) {
				return null;
			}

			$names[] = $operand->name;
		}

		return self::reads_a_date( $rule->when ) ? null : array_values( array_unique( $names ) );
	}

	private static function reads_a_date( Predicate $when ): bool {
		return Operator::Between === $when->operator || array() !== array_filter( $when->parts, self::reads_a_date( ... ) );
	}
}
