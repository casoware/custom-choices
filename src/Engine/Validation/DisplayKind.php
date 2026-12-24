<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\DisplayNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use stdClass;

final class DisplayKind implements NodeKind {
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
}
