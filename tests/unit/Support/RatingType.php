<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Support;

use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Node\Description;
use Casoware\CustomChoices\Engine\Node\NodeType;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;
use Casoware\CustomChoices\Engine\Validation\Issues;
use Casoware\CustomChoices\Engine\Validation\Shape;
use stdClass;

/**
 * A kind of node that the plugin does not have: one to five stars, each of which buys the bound products once.
 */
final class RatingType implements NodeType {
	private const BEST = 5;

	public function kind(): string {
		return 'rating';
	}

	public function types(): array {
		return array();
	}

	public function properties( DefinitionShapes $shapes ): array {
		return $shapes->common() + array(
			'required' => Shape::boolean(),
			'bindings' => Shape::list_of( $shapes->binding() ),
		);
	}

	public function shape( DefinitionShapes $shapes ): Shape {
		return $shapes->node_of( $this, array( 'bindings' ) );
	}

	public function read( stdClass $data, DefinitionReader $reader ): Node {
		return new RatingNode( $data->id, $data->label, $data->required, array_map( $reader->binding( ... ), $data->bindings ) );
	}

	public function check( Node $node, string $path, Issues $issues ): void {}

	public function normalize( Node $node, string|bool|array $given ): string|bool|array|null {
		return '' === $given ? null : $given;
	}

	public function validate_answer( Control $control, PriceContext $prices ): array {
		return in_array( $control->value, array_map( strval( ... ), range( 1, self::BEST ) ), true ) ? array() : array( new Issue( IssueCode::OutOfRange, $control->path ) );
	}

	public function lines( Control $control, PriceContext $prices ): array {
		$bindings = $control->node instanceof RatingNode ? $control->node->bindings : array();

		return array_map( static fn( Binding $binding ): Occurrence => Occurrence::of_binding( $binding, $control, (int) $control->value ), $bindings );
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		return new Description( array( 'best' => self::BEST ) );
	}
}
