<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\BoxNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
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

final class BoxType extends ProductNodeType {
	public function kind(): string {
		return 'box';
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

		self::check_price( $node, $path, $issues );

		if ( $node->fill->min > $node->fill->max || 0 === $node->fill->max ) {
			$issues->add( IssueCode::Unreachable, "$path/fill/max" );
		}
	}

	/**
	 * The units of all chosen products together fill one container.
	 */
	public function validate_answer( Control $control, PriceContext $prices ): array {
		$issues = parent::validate_answer( $control, $prices );
		$filled = $control->filled();

		if ( $control->node instanceof BoxNode && ! $control->node->fill->contains( $filled ) ) {
			$issues[] = new Issue( IssueCode::BoxSize, $control->path, remaining: max( 0, $control->node->fill->min - $filled ) );
		}

		return $issues;
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		$units = $control->units();
		$fill  = $control->node instanceof BoxNode ? array(
			'fill'   => array(
				'min' => $control->node->fill->min,
				'max' => $control->node->fill->max,
			),
			'filled' => $control->filled(),
			'units'  => array(
				'per'     => UnitBasis::Host->value,
				'min'     => $units->min ?? 1,
				'max'     => $units->max ?? $control->node->fill->max,
				'step'    => 1,
				'default' => $units->min ?? 1,
			),
		) : array();

		return new Description( parent::describe( $control, $showcase )->details + $fill );
	}

	protected function is_per_host( ProductNode $node ): bool {
		return true;
	}

	/**
	 * Only a rule limits the units of one product. More than the box holds is said about the box.
	 */
	protected function refuse_units( Control $control, Choice $choice ): ?IssueCode {
		$fits = $control->node instanceof BoxNode && $choice->units <= $control->node->fill->max;

		return $fits && true !== $control->units()?->contains( $choice->units ) ? IssueCode::QuantityRange : null;
	}
}
