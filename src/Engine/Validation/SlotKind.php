<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\IssueCode;
use stdClass;

final class SlotKind implements NodeKind {
	private const REQUIRED = array( 'source', 'select', 'units', 'price', 'link', 'fulfillment' );

	public function kind(): string {
		return 'slot';
	}

	public function types(): array {
		return array();
	}

	public function properties( DefinitionShapes $shapes ): array {
		return $shapes->product_node() + array(
			'select'        => $shapes->range(),
			'units'         => $shapes->unit_rule(),
			'hostIncentive' => $shapes->incentive(),
			'children'      => $shapes->children(),
		);
	}

	public function shape( DefinitionShapes $shapes ): Shape {
		return $shapes->node_of(
			$this,
			self::REQUIRED,
			array(
				'price'         => $shapes->usable_price(),
				'hostIncentive' => $shapes->usable_incentive(),
			)
		);
	}

	public function read( stdClass $data, DefinitionReader $reader ): Node {
		return $reader->slot( $data );
	}

	public function check( Node $node, string $path, Issues $issues ): void {
		if ( ! $node instanceof SlotNode ) {
			return;
		}

		ProductNodeCheck::price( $node, $path, $issues );

		if ( $node->select->min > $node->select->max || 0 === $node->select->max ) {
			$issues->add( IssueCode::Unreachable, "$path/select/max" );
		} elseif ( $node->select->min > count( $node->products ) ) {
			$issues->add( IssueCode::Unreachable, "$path/select/min" );
		}

		if ( $node->units->range->min > $node->units->range->max || 0 === $node->units->range->max ) {
			$issues->add( IssueCode::Unreachable, "$path/units/max" );
		} elseif ( ! $node->units->accepts( $node->units->default ) ) {
			$issues->add( IssueCode::InvalidDefault, "$path/units/default" );
		}
	}
}
