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
		return $shapes->common() + array(
			'content' => Shape::text(),
			'imageId' => Shape::integer(),
		);
	}

	/**
	 * An image has its picture; nothing else has one.
	 */
	public function shape( DefinitionShapes $shapes ): Shape {
		return $shapes->node_of( $this, array() )->also(
			static fn( stdClass $data, string $path, Issues $issues ) => DefinitionShapes::only_if( 'image' === $data->type, $data, 'imageId', $path, $issues )
		);
	}

	public function read( stdClass $data, DefinitionReader $reader ): Node {
		return new DisplayNode( $data->id, $data->type, $data->label ?? '', $data->help ?? '', $data->visible ?? true, $data->content ?? '', $data->imageId ?? null );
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
		$node = $control->node;

		if ( ! $node instanceof DisplayNode ) {
			return new Description();
		}

		return new Description( array( 'content' => $node->content ) + ( null === $node->image_id ? array() : array( 'imageId' => $node->image_id ) ) );
	}
}
