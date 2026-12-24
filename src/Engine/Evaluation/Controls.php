<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;

/**
 * The controls of a set of definitions for one selection, in display order.
 *
 * Questions about a chosen product follow its slot, node by node and within a node by instance ID.
 */
final class Controls {
	private const INSTANCE = '~^[A-Za-z0-9_-]{1,64}$~D';

	/** @var list<Control> */
	private array $all = array();

	/** @var array<string, list<Control>> By node ID. */
	private array $by_node = array();

	/** @var array<string, true> Positions in the selection that a control has read. */
	private array $used = array();

	/**
	 * @param list<Node> $nodes Of all definitions, in resolved order.
	 */
	public function __construct( array $nodes, private readonly Selection $selection, private readonly NodeKinds $kinds ) {
		$this->add(
			$nodes,
			array(
				array(
					'scope'    => '',
					'answers'  => $selection->answers,
					'parent'   => null,
					'position' => 'answers',
				),
			)
		);
	}

	/**
	 * @return list<Control>
	 */
	public function all(): array {
		return $this->all;
	}

	/**
	 * @return list<Control>
	 */
	public function of_node( string $id ): array {
		return $this->by_node[ $id ] ?? array();
	}

	/**
	 * Positions in the selection of everything that belongs to no node: answers, then attributes of bindings,
	 * then products, each sorted.
	 *
	 * @return list<string>
	 */
	public function unknown(): array {
		$bindings  = $this->bindings();
		$positions = array(
			...self::positions( 'answers', $this->selection->answers ),
			...self::positions( 'bindingAttributes', array_diff_key( $this->selection->binding_attributes, $bindings ) ),
		);

		foreach ( $this->selection->choices as $index => $choice ) {
			$path = true === $choice->independent && isset( $bindings[ $choice->path ] ) ? array() : array( "choices/$index/path" );
			array_push( $positions, ...$path, ...self::positions( "choices/$index/answers", $choice->answers ) );
		}

		return array_values( array_filter( $positions, fn( string $position ): bool => ! isset( $this->used[ $position ] ) ) );
	}

	/**
	 * Choices that ask for a part of an answer as an item of its own. Only a product of a slot can be one.
	 *
	 * @return list<Choice>
	 */
	public function detached(): array {
		$bindings = $this->bindings();

		return array_values( array_filter( $this->selection->choices, static fn( Choice $choice ): bool => true === $choice->independent && isset( $bindings[ $choice->path ] ) ) );
	}

	/**
	 * @return array<string, true> Path of every part that an answer can bring.
	 */
	private function bindings(): array {
		$bindings = array();

		foreach ( $this->all as $control ) {
			foreach ( array_merge( ...$control->node->binding_sets() ) as $binding ) {
				$bindings[ $control->scope . $binding->role ] = true;
			}
		}

		return $bindings;
	}

	/**
	 * @param list<Node>                                                                                                               $nodes
	 * @param list<array{scope: string, answers: array<string, string|bool|list<string>>, parent: Control|null, position: string}> $places Where the nodes are asked.
	 */
	private function add( array $nodes, array $places ): void {
		foreach ( $nodes as $node ) {
			$inside = array();

			foreach ( $places as $place ) {
				$path    = $place['scope'] . $node->id;
				$choices = $node instanceof ProductNode ? $this->choices( $node, $path ) : array();
				$control = new Control( $node, $this->kinds->type_of( $node ), $path, $place['scope'], $place['parent'], $this->answer( $node, $place['answers'], $place['position'] ), array_values( $choices ) );

				$this->all[]                  = $control;
				$this->by_node[ $node->id ][] = $control;

				foreach ( $choices as $index => $choice ) {
					$this->used[ "choices/$index/path" ] = true;

					$inside[] = array(
						'scope'    => $choice->path . '/',
						'answers'  => $choice->answers,
						'parent'   => $control,
						'position' => "choices/$index/answers",
					);
				}
			}

			$this->add( $node->children(), $inside );
		}
	}

	/**
	 * @param array<string, string|bool|list<string>> $answers
	 * @return string|bool|list<string>|null
	 */
	private function answer( Node $node, array $answers, string $position ): string|bool|array|null {
		if ( ! isset( $answers[ $node->id ] ) || ! $node->takes_input() || 'field' !== $node->rule_word() ) {
			return null;
		}

		$this->used[ "$position/{$node->id}" ] = true;

		return $this->kinds->type_of( $node )->normalize( $node, $answers[ $node->id ] );
	}

	/**
	 * @return array<int, Choice> By position in the selection, sorted by path.
	 */
	private function choices( ProductNode $node, string $path ): array {
		$choices = array_filter(
			$this->selection->choices,
			static fn( Choice $choice ): bool => $node->is_multiple()
				? str_starts_with( $choice->path, "$path/" ) && 1 === preg_match( self::INSTANCE, substr( $choice->path, strlen( $path ) + 1 ) )
				: $choice->path === $path
		);
		uasort( $choices, static fn( Choice $a, Choice $b ): int => strcmp( $a->path, $b->path ) );

		return $choices;
	}

	/**
	 * @param array<string, mixed> $map
	 * @return list<string>
	 */
	private static function positions( string $position, array $map ): array {
		ksort( $map, SORT_STRING );

		return array_map( static fn( string|int $key ): string => "$position/$key", array_keys( $map ) );
	}
}
