<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\DisplayNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;
use Casoware\CustomChoices\Engine\Validation\Issues;
use Casoware\CustomChoices\Engine\Validation\Shape;
use stdClass;

final class DisplayType implements NodeType {
	public function kind(): string {
		return 'display';
	}

	public function types(): array {
		return DisplayNode::TYPES;
	}

	public function properties( DefinitionShapes $shapes ): array {
		return $shapes->common() + array( 'content' => Shape::text() );
	}

	public function shape( DefinitionShapes $shapes ): Shape {
		return $shapes->node_of( $this, array() );
	}

	public function read( stdClass $data, DefinitionReader $reader ): Node {
		return new DisplayNode( $data->id, $data->type, $data->label ?? '', $data->help ?? '', $data->visible ?? true, $data->content ?? '' );
	}

	public function check( Node $node, string $path, Issues $issues ): void {}

	public function normalize( Node $node, string|bool|array $given ): string|bool|array|null {
		return null;
	}

	public function validate_answer( Control $control, PriceContext $prices ): array {
		return array();
	}

	public function lines( Control $control, PriceContext $prices ): array {
		return array();
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		return new Description( $control->node instanceof DisplayNode ? array( 'content' => $control->node->content ) : array() );
	}
}
