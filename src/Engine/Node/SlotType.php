<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\HostIncentive;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;
use Casoware\CustomChoices\Engine\Validation\Issues;
use Casoware\CustomChoices\Engine\Validation\Shape;
use stdClass;

final class SlotType extends ProductNodeType {
	private const REQUIRED = array( 'source', 'select', 'units', 'price', 'link', 'fulfillment' );

	public function kind(): string {
		return 'slot';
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

		self::check_price( $node, $path, $issues );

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

	/**
	 * A chosen number of products outside the range is reported for the slot. None at all is the matter of `required`.
	 */
	public function validate_answer( Control $control, PriceContext $prices ): array {
		$node  = $control->node;
		$count = count( $control->choices );

		if ( $node instanceof SlotNode && ! $node->select->contains( $count ) ) {
			return array( new Issue( IssueCode::SelectionCount, $control->path ), ...parent::validate_answer( $control, $prices ) );
		}

		return parent::validate_answer( $control, $prices );
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		$node  = $control->node;
		$units = $control->units();
		$own   = $node instanceof SlotNode && null !== $units ? array(
			'select' => array(
				'min' => $node->select->min,
				'max' => $node->select->max,
			),
			'units'  => array(
				'per'     => $node->units->per->value,
				'min'     => $units->min,
				'max'     => $units->max,
				'step'    => $node->units->step,
				'default' => $node->units->default,
			),
		) : array();

		return new Description( parent::describe( $control, $showcase )->details + $own );
	}

	protected function is_per_host( ProductNode $node ): bool {
		return $node instanceof SlotNode && UnitBasis::Host === $node->units->per;
	}

	/**
	 * Steps count from the merchant's minimum, also when a rule narrows the range.
	 */
	protected function refuse_units( Control $control, Choice $choice ): ?IssueCode {
		$is_accepted = $control->node instanceof SlotNode && $control->node->units->accepts( $choice->units ) && true === $control->units()?->contains( $choice->units );

		return $is_accepted ? null : IssueCode::QuantityRange;
	}

	protected function is_removable( Control $control ): bool {
		return parent::is_removable( $control ) || ( $control->node instanceof SlotNode && count( $control->choices ) > $control->node->select->min );
	}

	protected function incentive( ProductNode $node ): ?HostIncentive {
		return $node instanceof SlotNode ? $node->incentive : null;
	}
}
