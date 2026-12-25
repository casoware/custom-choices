<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Catalog\VariationPrices;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\PriceList;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Selection\Choice;

/**
 * What the required choices of a host cost at least and at most.
 *
 * It tries no combinations. Choices that no rule touches do not depend on each other, so the cheapest and the dearest
 * answer to each one give the two ends, and the evaluator says what both cost. Whatever does not fit this has no
 * price before the shopper has chosen.
 *
 * @phpstan-type Answer array{answers: array<string, string|bool|list<string>>, attributes: array<string, array<string, string>>, choices: list<Choice>}
 * @phpstan-type Entry array{cost: int, answer: Answer}
 */
final readonly class RequiredCost {
	private const NOTHING = array(
		'answers'    => array(),
		'attributes' => array(),
		'choices'    => array(),
	);

	private PriceText $text;

	/**
	 * @param non-empty-list<Definition> $definitions In the order in which they apply, for which `matters` is true.
	 * @param ShopView                   $view        With the host and every product that the definitions offer.
	 */
	public function __construct(
		private Evaluator $evaluator,
		private array $definitions,
		private ShopView $view,
	) {
		$this->text = new PriceText( $view->prices->decimals );
	}

	/**
	 * Whether something that the shopper has to choose can cost anything. Otherwise the product has its own price.
	 *
	 * @param list<Definition> $definitions
	 */
	public static function matters( array $definitions ): bool {
		foreach ( $definitions as $definition ) {
			$demanded = self::demanded_by_rules( $definition );

			foreach ( $definition->nodes as $node ) {
				if ( self::can_cost( $node, $demanded ) ) {
					return true;
				}
			}
		}

		return false;
	}

	public function of( int $product_id, ?int $variation_id ): PriceRange {
		$definitions = $this->parts();

		return null === $definitions ? PriceRange::unknown() : $this->between( $definitions, $product_id, $variation_id, $variation_id );
	}

	/**
	 * The same for a variable product whose variations all have these definitions. The dearer a variation is, the more
	 * it costs with its choices, so the two ends are enough.
	 */
	public function of_variations( int $product_id, VariationPrices $prices ): PriceRange {
		$definitions = $this->parts();

		// A price list of the customer is not in what WooCommerce keeps.
		if ( null === $definitions || '' !== $this->view->prices->name ) {
			return PriceRange::unknown();
		}

		foreach ( array( $prices->cheapest, $prices->dearest ) as $id ) {
			if ( ! $prices->is_current( $id, $this->view->catalog->product( $id )?->active_price ) ) {
				return PriceRange::unknown();
			}
		}

		foreach ( array_merge( ...array_map( PriceList::host_bases( ... ), $definitions ) ) as $basis ) {
			if ( ! $prices->has_the_same_ends( $basis ) ) {
				return PriceRange::unknown();
			}
		}

		return $this->between( $definitions, $product_id, $prices->cheapest, $prices->dearest );
	}

	/**
	 * @param non-empty-list<Definition> $definitions
	 * @param int|null                   $cheapest    Variation of the product.
	 */
	private function between( array $definitions, int $product_id, ?int $cheapest, ?int $dearest ): PriceRange {
		$least = $this->selections( $definitions, $product_id, $cheapest );
		$most  = $cheapest === $dearest ? $least : $this->selections( $definitions, $product_id, $dearest );

		if ( null === $least || null === $most ) {
			return PriceRange::unknown();
		}

		$from = $this->evaluate( $definitions, $least[0] );
		$to   = $least[0]->canonical_json() === $most[1]->canonical_json() ? $from : $this->evaluate( $definitions, $most[1] );

		return $from->is_valid() && $to->is_valid() ? PriceRange::of( $this->total( $from ), $this->total( $to ), (int) $from->subtotal ) : PriceRange::unknown();
	}

	/**
	 * One piece of the host with the cheapest answers, and with the dearest.
	 *
	 * @param non-empty-list<Definition> $definitions
	 * @return array{Selection, Selection}|null Null when a price is not known.
	 */
	private function selections( array $definitions, int $product_id, ?int $variation_id ): ?array {
		$host       = $this->view->catalog->product( $variation_id ?? $product_id );
		$axes       = null === $host ? array() : $this->view->catalog->parent_of( $host )->axes ?? array();
		$attributes = array();

		// Where the variation accepts any value, the price is the same with each.
		foreach ( $host->attributes ?? array() as $axis => $value ) {
			$attributes[ $axis ] = $value ?? $axes[ $axis ][0] ?? '';
		}

		$revisions = implode( '+', array_map( static fn( Definition $definition ): string => $definition->key(), $definitions ) );
		$select    = static fn( array $answer ): Selection => Selection::of( $product_id, $variation_id, $attributes, 1, $revisions, $answer['answers'], $answer['attributes'], $answer['choices'] );
		$least     = array();
		$most      = array();

		foreach ( $this->evaluate( $definitions, $select( self::NOTHING ) )->form() as $control ) {
			$ends = in_array( $control['kind'], array( 'slot', 'box' ), true ) ? $this->products( $control ) : $this->options( $control );

			if ( null === $ends ) {
				return null;
			}

			$least[] = $ends[0];
			$most[]  = $ends[1];
		}

		return array( $select( self::joined( $least ) ), $select( self::joined( $most ) ) );
	}

	/**
	 * The definitions with only the choices that decide the price.
	 *
	 * @return non-empty-list<Definition>|null Null when one of them can depend on another choice.
	 */
	private function parts(): ?array {
		$parts = array();

		foreach ( $this->definitions as $definition ) {
			if ( self::is_ruled( $definition ) ) {
				return null;
			}

			$needed = array_values( array_filter( $definition->nodes, static fn( Node $node ): bool => $node->visible && $node->required && ( $node instanceof ProductNode || self::has_price( $node ) ) ) );

			foreach ( $needed as $node ) {
				if ( array() !== array_filter( $node->children(), static fn( Node $child ): bool => $child->visible && $child->required ) ) {
					return null;
				}
			}

			if ( array() !== $needed ) {
				$parts[] = $definition->with_nodes( $needed );
			}
		}

		return array() === $parts ? null : $parts;
	}

	/**
	 * Whether a rule changes something that has to be chosen, with or without that rule, or a question about it. What
	 * rules do to optional choices says nothing about the price.
	 */
	private static function is_ruled( Definition $definition ): bool {
		$demanded = self::demanded_by_rules( $definition );
		$open     = array_filter( $definition->nodes, static fn( Node $node ): bool => $node->required || isset( $demanded[ $node->id ] ) );
		$decisive = array();

		while ( array() !== $open ) {
			$node                  = array_shift( $open );
			$decisive[ $node->id ] = true;
			array_push( $open, ...$node->children() );
		}

		foreach ( $definition->rules as $rule ) {
			foreach ( $rule->effects as $effect ) {
				if ( isset( $decisive[ $effect->node ] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param list<Definition> $definitions
	 */
	private function evaluate( array $definitions, Selection $selection ): Plan {
		return $this->evaluator->evaluate( $definitions, $selection, $this->view->catalog, $this->view->prices, Clock::now()->setTimezone( wp_timezone() ) );
	}

	private function total( Plan $plan ): int {
		return array_sum( array_map( fn( Line $line ): int => $this->text->displayed( $line->amount, $line->product->concrete_id() ), $plan->lines ) );
	}

	/**
	 * The cheapest and the dearest products of a slot or box.
	 *
	 * @param array<string, mixed> $control Of the form.
	 * @return array{Answer, Answer}|null Null when its price is not known.
	 */
	private function products( array $control ): ?array {
		// Taken alone, the same product has another price.
		if ( LinkMode::Shopper->value === $control['link'] ) {
			return null;
		}

		$units = $control['units'];
		$first = max( $units['min'], 0 === $units['min'] ? $units['step'] : 1 );
		$last  = $units['min'] + intdiv( $units['max'] - $units['min'], $units['step'] ) * $units['step'];
		$count = $control['select'] ?? array(
			'min' => 1,
			'max' => 1,
		);

		// The units of one product can fill a box.
		if ( isset( $control['fill'] ) ) {
			$first = max( 1, $control['fill']['min'] );
			$last  = $control['fill']['max'];
		}

		return self::ends(
			$this->offered( $control, $first ),
			$this->offered( $control, $last ),
			max( 1, $count['min'] ),
			$count['max']
		);
	}

	/**
	 * @param array<string, mixed> $control
	 * @return list<Entry> Each product that can be had, in this number.
	 */
	private function offered( array $control, int $units ): array {
		$entries = array();

		foreach ( $control['products'] as $product ) {
			if ( $product['available'] && null !== $product['unitAmount'] ) {
				$key       = (string) ( $product['variationId'] ?? $product['productId'] );
				$entries[] = array(
					'cost'   => $this->text->displayed( $product['unitAmount'] * $units, $product['variationId'] ?? $product['productId'] ),
					'answer' => array( 'choices' => array( new Choice( $control['multiple'] ? "{$control['path']}/$key" : $control['path'], $product['productId'], $product['variationId'], self::first_values( $product['ask'] ), $units, null, array() ) ) ) + self::NOTHING,
				);
			}
		}

		return $entries;
	}

	/**
	 * The cheapest and the dearest options of a field.
	 *
	 * @param array<string, mixed> $control Of the form.
	 * @return array{Answer, Answer}|null Null for a field that asks for a text or a number.
	 */
	private function options( array $control ): ?array {
		$is_multiple = in_array( $control['type'], FieldNode::MULTI_CHOICE_TYPES, true );
		$entries     = array();
		// Required, a yes or no has to be yes.
		$options = 'toggle' === $control['type'] ? array( array( 'id' => true ) + $control ) : $control['options'] ?? null;

		if ( null === $options ) {
			return null;
		}

		foreach ( $options as $option ) {
			$cost       = 0;
			$attributes = array();

			foreach ( $option['products'] as $product ) {
				if ( UnitBasis::Answer->value === $product['per'] || ! $product['available'] || null === $product['unitAmount'] ) {
					continue 2;
				}

				$cost += $this->text->displayed( $product['unitAmount'] * $product['count'], $product['variationId'] ?? $product['productId'] );
				$first = self::first_values( $product['ask'] );

				if ( array() !== $first ) {
					$attributes[ $product['role'] ] = $first;
				}
			}

			$entries[] = array(
				'cost'   => $cost,
				'answer' => array(
					'answers'    => array( $control['path'] => $is_multiple ? array( $option['id'] ) : $option['id'] ),
					'attributes' => $attributes,
				) + self::NOTHING,
			);
		}

		return self::ends( $entries, $entries, $is_multiple ? max( 1, (int) $control['minSelected'] ) : 1, $is_multiple ? $control['maxSelected'] ?? count( $entries ) : 1 );
	}

	/**
	 * @param list<Entry> $least With the smallest number of units.
	 * @param list<Entry> $most  With the largest.
	 * @return array{Answer, Answer}|null
	 */
	private static function ends( array $least, array $most, int $min, int $max ): ?array {
		if ( count( $least ) < $min ) {
			return null;
		}

		usort( $least, static fn( array $one, array $other ): int => $one['cost'] <=> $other['cost'] );
		usort( $most, static fn( array $one, array $other ): int => $other['cost'] <=> $one['cost'] );

		return array( self::joined( array_column( array_slice( $least, 0, $min ), 'answer' ) ), self::joined( array_column( array_slice( $most, 0, $max ), 'answer' ) ) );
	}

	/**
	 * @param list<Answer> $answers
	 * @return Answer
	 */
	private static function joined( array $answers ): array {
		return array(
			'answers'    => array_merge_recursive( ...array_column( $answers, 'answers' ) ),
			'attributes' => array_merge( ...array_column( $answers, 'attributes' ) ),
			'choices'    => array_merge( ...array_column( $answers, 'choices' ) ),
		);
	}

	/**
	 * No attribute that the shopper chooses changes the price.
	 *
	 * @param object $ask Values by axis.
	 * @return array<string, string>
	 */
	private static function first_values( object $ask ): array {
		return array_map( static fn( array $values ): string => (string) ( $values[0] ?? '' ), get_object_vars( $ask ) );
	}

	/**
	 * @return array<string, true> By ID of the node.
	 */
	private static function demanded_by_rules( Definition $definition ): array {
		$demanded = array();

		foreach ( $definition->rules as $rule ) {
			foreach ( $rule->effects as $effect ) {
				if ( EffectType::Require === $effect->type ) {
					$demanded[ $effect->node ] = true;
				}
			}
		}

		return $demanded;
	}

	/**
	 * Whether the choice, or a question about the chosen product, has to be made and can cost something.
	 *
	 * @param array<string, true> $demanded Nodes that a rule can require.
	 */
	private static function can_cost( Node $node, array $demanded ): bool {
		if ( ! $node->visible || ! ( $node->required || isset( $demanded[ $node->id ] ) ) ) {
			return false;
		}

		return self::has_price( $node ) || array() !== array_filter( $node->children(), static fn( Node $child ): bool => self::can_cost( $child, $demanded ) );
	}

	/** Whether an answer can change what the build costs. */
	private static function has_price( Node $node ): bool {
		return $node instanceof ProductNode
			? PriceMode::Included !== $node->price->mode || LinkMode::Linked !== $node->link || ( $node instanceof SlotNode && null !== $node->incentive )
			: array() !== array_filter( array_merge( ...$node->binding_sets() ), static fn( Binding $binding ): bool => PriceMode::Included !== $binding->price->mode );
	}
}
