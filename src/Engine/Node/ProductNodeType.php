<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\HostIncentive;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Engine\Validation\Issues;
use LogicException;

/**
 * What all nodes have in common that offer products: slots and boxes.
 */
abstract class ProductNodeType implements NodeType {
	public function types(): array {
		return array();
	}

	public function normalize( Node $node, string|bool|array $given ): string|bool|array|null {
		return null;
	}

	/**
	 * Every chosen product is offered here, allowed by the rules, chosen once and linked as the merchant says.
	 */
	public function validate_answer( Control $control, PriceContext $prices ): array {
		$node   = self::product_node( $control );
		$seen   = array();
		$issues = array();

		foreach ( $control->choices as $choice ) {
			$candidate = $node->candidate( $choice );
			$product   = array( $choice->concrete_id(), $node->attributes_of( $choice ) );
			$code      = match ( true ) {
				null === $candidate, $control->is_product_refused( $choice->concrete_id() ) => IssueCode::IncompatibleChoice,
				in_array( $product, $seen, true )                                           => IssueCode::MultipleAnswers,
				LinkMode::Linked === $node->link && true === $choice->independent           => IssueCode::LinkedItem,
				default                                                                     => $this->refuse_units( $control, $choice ),
			};
			$seen[] = $product;

			if ( null !== $code ) {
				$issues[] = new Issue( $code, $choice->path );
			}
		}

		return $issues;
	}

	public function lines( Control $control, PriceContext $prices ): array {
		$node = self::product_node( $control );

		return array_map(
			function ( Choice $choice ) use ( $control, $node ): Occurrence {
				$is_independent = $node->is_independent( $choice );

				return new Occurrence(
					$choice->path,
					$control->parent_path(),
					$node->id,
					$node->label,
					$choice->product_id,
					$choice->variation_id,
					$choice->attributes,
					$node->candidate( $choice )->attributes ?? array(),
					$choice->units,
					$this->is_per_host( $node ),
					$node->price,
					$node->fulfillment,
					$is_independent,
					! $control->is_required() && $this->is_removable( $control ),
					$is_independent ? null : $this->incentive( $node ),
					optional: ! $control->is_required()
				);
			},
			$control->choices
		);
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		$node      = self::product_node( $control );
		$incentive = $this->incentive( $node );

		return new Description(
			array(
				'products'      => array_map(
					static fn( ProductRef $product ): array => self::offered( $showcase, $node, $product ) + array(
						'attributes' => (object) $product->attributes,
						'enabled'    => ! $control->is_product_refused( $product->concrete_id() ),
						'reason'     => $control->product_reason( $product->concrete_id() ),
					),
					$node->products
				),
				'multiple'      => $node->is_multiple(),
				'link'          => $node->link->value,
				'fulfillment'   => $node->fulfillment->value,
				'hostIncentive' => null === $incentive ? null : array(
					'percentOffBps' => $incentive->percent_off,
					'amountOff'     => $incentive->amount_off,
				),
			)
		);
	}

	/**
	 * What a shopper may know about a product, with the price that it has with this link.
	 *
	 * @return array<string, mixed>
	 */
	private static function offered( Showcase $showcase, ProductNode $node, ProductRef $reference ): array {
		$product = $showcase->product( $reference, $node->price );
		$alone   = $showcase->alone_amount( $reference );
		$own     = LinkMode::Independent === $node->link ? array(
			'unitAmount' => $alone,
			'available'  => $product['available'] && null !== $alone,
		) : array();

		return $own + $product + array( 'aloneAmount' => $alone );
	}

	/**
	 * Whether the units of a chosen product are for each host unit.
	 */
	abstract protected function is_per_host( ProductNode $node ): bool;

	/**
	 * What is wrong with the units of one chosen product.
	 */
	protected function refuse_units( Control $control, Choice $choice ): ?IssueCode {
		return null;
	}

	/**
	 * Whether an optional node stays valid when one of its chosen products goes.
	 */
	protected function is_removable( Control $control ): bool {
		return 1 === count( $control->choices );
	}

	protected function incentive( ProductNode $node ): ?HostIncentive {
		return null;
	}

	protected static function product_node( Control $control ): ProductNode {
		return $control->node instanceof ProductNode ? $control->node : throw new LogicException( 'The node does not offer products.' );
	}

	/**
	 * Publication check of the price.
	 */
	protected static function check_price( ProductNode $node, string $path, Issues $issues ): void {
		if ( PriceMode::Answer === $node->price->mode ) {
			$issues->add( IssueCode::InvalidReference, "$path/price/mode" );
		}
	}
}
