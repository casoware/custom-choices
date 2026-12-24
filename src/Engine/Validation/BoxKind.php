<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\BoxNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\IssueCode;
use stdClass;

final class BoxKind implements NodeKind {
	public function kind(): string {
		return 'box';
	}

	public function types(): array {
		return array();
	}

	public function properties( DefinitionShapes $shapes ): array {
		return $shapes->product_node() + array( 'fill' => $shapes->range() );
	}

	public function shape( DefinitionShapes $shapes ): Shape {
		return $shapes->node_of( $this, array( 'source', 'fill', 'price', 'fulfillment' ), array( 'price' => $shapes->usable_price() ) );
	}

	public function read( stdClass $data, DefinitionReader $reader ): Node {
		return $reader->box( $data );
	}

	public function check( Node $node, string $path, Issues $issues ): void {
		if ( ! $node instanceof BoxNode ) {
			return;
		}

		ProductNodeCheck::price( $node, $path, $issues );

		if ( $node->fill->min > $node->fill->max || 0 === $node->fill->max ) {
			$issues->add( IssueCode::Unreachable, "$path/fill/max" );
		}
	}
}
