<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Node\BoxType;
use Casoware\CustomChoices\Engine\Node\ChoiceFieldType;
use Casoware\CustomChoices\Engine\Node\DisplayType;
use Casoware\CustomChoices\Engine\Node\NodeType;
use Casoware\CustomChoices\Engine\Node\NumberFieldType;
use Casoware\CustomChoices\Engine\Node\SlotType;
use Casoware\CustomChoices\Engine\Node\TextFieldType;
use Casoware\CustomChoices\Engine\Node\ToggleFieldType;
use LogicException;

/**
 * The node kinds that definitions may use.
 */
final readonly class NodeKinds {
	/** @var array<string, NodeKind> By kind, or by kind and type. */
	private array $by_key;

	/**
	 * @param list<NodeKind> $kinds
	 */
	private function __construct( private array $kinds ) {
		$by_key = array();

		foreach ( $kinds as $kind ) {
			foreach ( array() === $kind->types() ? array( null ) : $kind->types() as $type ) {
				$key = self::key( $kind->kind(), $type );

				if ( isset( $by_key[ $key ] ) ) {
					throw new LogicException( 'A node kind is registered twice.' );
				}

				$by_key[ $key ] = $kind;
			}
		}

		$this->by_key = $by_key;
	}

	public static function built_in(): self {
		return new self( array( new TextFieldType(), new NumberFieldType(), new ToggleFieldType(), new ChoiceFieldType(), new SlotType(), new BoxType(), new DisplayType() ) );
	}

	public function with( NodeKind ...$kinds ): self {
		return new self( array( ...$this->kinds, ...array_values( $kinds ) ) );
	}

	public function find( string $kind, ?string $type ): ?NodeKind {
		return $this->by_key[ self::key( $kind, $type ) ] ?? null;
	}

	public function of( Node $node ): NodeKind {
		return $this->find( $node->kind, $node->type ) ?? throw new LogicException( 'The node kind is not registered.' );
	}

	/**
	 * How the node behaves in an evaluation.
	 */
	public function type_of( Node $node ): NodeType {
		$kind = $this->of( $node );

		return $kind instanceof NodeType ? $kind : throw new LogicException( 'The node kind can be read but not evaluated.' );
	}

	/**
	 * @return list<string>
	 */
	public function names(): array {
		return array_values( array_unique( array_map( static fn( NodeKind $kind ): string => $kind->kind(), $this->kinds ) ) );
	}

	/**
	 * @return list<string>
	 */
	public function types(): array {
		return array_merge( ...array_map( static fn( NodeKind $kind ): array => $kind->types(), $this->kinds ) );
	}

	/**
	 * Every property that some kind uses. The first kind that names a property describes it.
	 *
	 * @return array<string, Shape>
	 */
	public function properties( DefinitionShapes $shapes ): array {
		$properties = array();

		foreach ( $this->kinds as $kind ) {
			$properties += $kind->properties( $shapes );
		}

		return $properties;
	}

	private static function key( string $kind, ?string $type ): string {
		return null === $type ? $kind : "$kind:$type";
	}
}
