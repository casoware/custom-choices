<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Catalog\VariationPrices;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\Rule;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\Evaluation\UnitPrice;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\FollowUps;
use Casoware\CustomChoices\Engine\Overflow;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\PriceList;
use Casoware\CustomChoices\Engine\RequiredParts;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Engine\Ways;
use WC_Product;

/**
 * What the required choices of a host cost at least and at most.
 *
 * Choices that no rule connects do not depend on each other, so the cheapest and the dearest answer to each one give the
 * two ends, and the evaluator says what both cost. Where an answer decides what else is asked, every way is looked at: see
 * Ways. Whatever does not fit this has no price before the shopper has chosen.
 *
 * Answers are compared by the amounts that the shop shows for their lines, each rounded once as the evaluator does it.
 * A price of one unit, or one without its tax, can put them in another order.
 *
 * @phpstan-type Answer array{answers: array<string, string|bool|list<string>>, attributes: array<string, array<string, string>>, choices: list<Choice>}
 * @phpstan-type Entry array{cost: int, answer: Answer}
 * @phpstan-type Part array{definition: Definition, groups: list<list<array{answers: array<string, string|bool|null>, asked: array<string, list<string>>, extra: bool}>>}
 */
final readonly class RequiredCost {
	private const NOTHING = array(
		'answers'    => array(),
		'attributes' => array(),
		'choices'    => array(),
	);

	/** Prices of lines that are worth it to find the ends of one box. */
	private const MAX_PRICES = 2000;

	/** Additions that are worth it. */
	private const MAX_SUMS = 200000;

	private PriceText $text;

	/**
	 * @param non-empty-list<Definition> $definitions In the order in which they apply, for which `matters` is true.
	 * @param ShopView                   $view        With the host and every product that the definitions offer.
	 * @param bool|null                  $with_tax    Amounts with or without tax; null for the ones that the shop shows.
	 */
	public function __construct(
		private Evaluator $evaluator,
		private array $definitions,
		private ShopView $view,
		private ?bool $with_tax = null,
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
			$demanded = RequiredParts::demanded_by_rules( $definition );
			$follow   = FollowUps::of( $definition );

			foreach ( $definition->nodes as $node ) {
				if ( RequiredParts::is_asked( $follow[ $node->id ] ?? $node, $demanded ) && self::can_cost( $node, $demanded ) ) {
					return true;
				}
			}
		}

		return false;
	}

	public function of( int $product_id, ?int $variation_id ): PriceRange {
		$parts = $this->parts();
		$range = null === $parts ? PriceRange::unknown() : $this->between( $parts, $product_id, $variation_id, $variation_id );

		// Answers with the same shown price can have different tax rates.
		return null === $this->with_tax && $range->is_one_price() && PriceRange::needs_taxes()
			? $range->with_taxes(
				( new self( $this->evaluator, $this->definitions, $this->view, true ) )->of( $product_id, $variation_id ),
				( new self( $this->evaluator, $this->definitions, $this->view, false ) )->of( $product_id, $variation_id )
			)
			: $range;
	}

	/**
	 * The same for a variable product whose variations all have these definitions. The dearer a variation is, the more
	 * it costs with its choices, so the two ends are enough.
	 */
	public function of_variations( int $product_id, VariationPrices $prices ): PriceRange {
		$parts = $this->parts();

		// A price list of the customer is not in what WooCommerce keeps.
		if ( null === $parts || '' !== $this->view->prices->name ) {
			return PriceRange::unknown();
		}

		foreach ( array( $prices->cheapest, $prices->dearest ) as $id ) {
			if ( ! $prices->is_current( $id, $this->view->catalog->product( $id )?->active_price ) ) {
				return PriceRange::unknown();
			}
		}

		foreach ( array_merge( ...array_map( PriceList::host_bases( ... ), array_column( $parts, 'definition' ) ) ) as $basis ) {
			if ( ! $prices->has_the_same_ends( $basis ) ) {
				return PriceRange::unknown();
			}
		}

		return $this->between( $parts, $product_id, $prices->cheapest, $prices->dearest );
	}

	/**
	 * @param non-empty-list<Part> $parts    See parts().
	 * @param int|null             $cheapest Variation of the product.
	 */
	private function between( array $parts, int $product_id, ?int $cheapest, ?int $dearest ): PriceRange {
		$least = $this->selections( $parts, $product_id, $cheapest );
		$most  = $cheapest === $dearest ? $least : $this->selections( $parts, $product_id, $dearest );

		if ( null === $least || null === $most ) {
			return PriceRange::unknown();
		}

		$definitions = array_column( $parts, 'definition' );
		$from        = $this->evaluate( $definitions, $least[0] );
		$to          = $least[0]->canonical_json() === $most[1]->canonical_json() ? $from : $this->evaluate( $definitions, $most[1] );

		return $from->is_valid() && $to->is_valid() ? PriceRange::of( $this->total( $from ), $this->total( $to ), (int) $from->subtotal ) : PriceRange::unknown();
	}

	/**
	 * One piece of the host with the cheapest answers, and with the dearest.
	 *
	 * @param non-empty-list<Part> $parts
	 * @return array{Selection, Selection}|null Null when a price is not known.
	 */
	private function selections( array $parts, int $product_id, ?int $variation_id ): ?array {
		$host       = $this->view->catalog->product( $variation_id ?? $product_id );
		$axes       = null === $host ? array() : $this->view->catalog->parent_of( $host )->axes ?? array();
		$attributes = array();

		// Where the variation accepts any value, the price is the same with each.
		foreach ( $host->attributes ?? array() as $axis => $value ) {
			$attributes[ $axis ] = $value ?? $axes[ $axis ][0] ?? '';
		}

		$definitions = array_column( $parts, 'definition' );
		$revisions   = implode( '+', array_map( static fn( Definition $definition ): string => $definition->key(), $definitions ) );
		$select      = static fn( array $answer ): Selection => Selection::of( $product_id, $variation_id, $attributes, 1, $revisions, $answer['answers'], $answer['attributes'], $answer['choices'] );
		$least       = array();
		$most        = array();

		// Without the rules, everything is there with all that it offers.
		$bare  = array_map( static fn( Definition $definition ): Definition => $definition->with_nodes( $definition->nodes ), $definitions );
		$form  = array_column( $this->evaluate( $bare, $select( self::NOTHING ) )->form(), null, 'node' );
		$nodes = array_column( array_merge( ...array_column( $definitions, 'nodes' ) ), null, 'id' );

		foreach ( array_merge( ...array_column( $parts, 'groups' ) ) as $ways ) {
			$ends = $this->ends_of( $ways, $form, $nodes, $host );

			if ( null === $ends ) {
				return null;
			}

			$least[] = $ends[0];
			$most[]  = $ends[1];
		}

		return array( $select( self::joined( $least ) ), $select( self::joined( $most ) ) );
	}

	/**
	 * The cheapest and the dearest of all ways to answer some questions that depend on each other.
	 *
	 * What nobody has to choose can only make the lower end cheaper, by taking something away. Its own price is an extra.
	 *
	 * @param list<array{answers: array<string, string|bool|null>, asked: array<string, list<string>>, extra: bool}> $ways
	 * @param array<string, array<string, mixed>> $form  Controls by ID of the node.
	 * @param array<string, Node>                 $nodes By ID.
	 * @return array{Answer, Answer}|null Null when a price is not known, or when nobody can buy any of them.
	 */
	private function ends_of( array $ways, array $form, array $nodes, ?Product $host ): ?array {
		$known   = array();
		$entries = array();
		$least   = array();
		$most    = array();

		foreach ( $ways as $way ) {
			$low  = array();
			$high = array();

			foreach ( $way['answers'] as $id => $answer ) {
				if ( ! isset( $entries[ $id ] ) && $nodes[ $id ] instanceof FieldNode ) {
					$entries[ $id ] = array_column( $this->entries( $form[ $id ], $nodes[ $id ], $host ), null, 'id' );
				}

				// No is an answer, too. Nothing is not one.
				$entry = in_array( $answer, array( null, false ), true ) ? array(
					'cost'   => 0,
					'answer' => array( 'answers' => null === $answer ? array() : array( $id => $answer ) ) + self::NOTHING,
				) : $entries[ $id ][ (string) $answer ] ?? null;

				if ( null === $entry ) {
					continue 2;
				}

				$low[]  = $entry;
				$high[] = $entry;
			}

			foreach ( $way['asked'] as $id => $refused ) {
				$key             = "$id " . implode( ' ', $refused );
				$node            = $nodes[ $id ];
				$known[ $key ] ??= array(
					match ( true ) {
						$node instanceof ProductNode => $this->products( $form[ $id ], $node, $host ),
						$node instanceof FieldNode   => $this->options( $form[ $id ], $node, $refused, $host ),
						default                      => null,
					},
				);

				$ends = $known[ $key ][0];

				if ( null === $ends ) {
					return null;
				}

				// Nothing that it offers can be sold.
				if ( array() === $ends ) {
					continue 2;
				}

				$low[]  = $ends[0];
				$high[] = $ends[1];
			}

			$least[]                       = self::sum( $low );
			$most[ (int) $way['extra'] ][] = self::sum( $high );
		}

		if ( array() === $least ) {
			return null;
		}

		$most = $most[0] ?? $most[1];
		usort( $least, static fn( array $one, array $other ): int => $one['cost'] <=> $other['cost'] );
		usort( $most, static fn( array $one, array $other ): int => $other['cost'] <=> $one['cost'] );

		return array( $least[0]['answer'], $most[0]['answer'] );
	}

	/**
	 * The definitions with only the choices that decide the price, and the ways in which these go together.
	 *
	 * @return non-empty-list<Part>|null Null when nobody can say so before the shopper has chosen.
	 */
	private function parts(): ?array {
		$parts = array();

		foreach ( $this->definitions as $definition ) {
			$demanded = RequiredParts::demanded_by_rules( $definition );
			$ruled    = array_flip( array_merge( ...array_map( static fn( Rule $rule ): array => array_column( $rule->effects, 'node' ), $definition->rules ) ) );
			$costly   = array_filter( $definition->nodes, static fn( Node $node ): bool => RequiredParts::is_asked( $node, $demanded ) && ( $node instanceof ProductNode || self::has_price( $node ) ) );

			foreach ( $costly as $node ) {
				$inside = array_filter( $node->children(), static fn( Node $child ): bool => ( $child->visible && $child->required ) || isset( $ruled[ $child->id ] ) );

				// The offer for the main product would be there only with some answers.
				if ( array() !== $inside || ( isset( $ruled[ $node->id ] ) && $node instanceof SlotNode && null !== $node->incentive ) ) {
					return null;
				}
			}

			if ( array() === $costly ) {
				continue;
			}

			$groups = Ways::of( $definition, array_column( $costly, 'id' ) );

			if ( null === $groups ) {
				return null;
			}

			$ids     = array_merge( ...array_map( static fn( array $way ): array => array_keys( $way['answers'] ), array_merge( ...$groups ) ), ...array( array_column( $costly, 'id' ) ) );
			$is_part = static fn( Node $node ): bool => in_array( $node->id, $ids, true );
			$parts[] = array(
				'definition' => $definition->with_nodes(
					array_values( array_filter( $definition->nodes, $is_part ) ),
					array_values( array_filter( $definition->rules, static fn( Rule $rule ): bool => array() !== array_intersect( array_column( $rule->effects, 'node' ), $ids ) ) )
				),
				'groups'     => $groups,
			);
		}

		return array() === $parts ? null : $parts;
	}

	/**
	 * @param list<Definition> $definitions
	 */
	private function evaluate( array $definitions, Selection $selection ): Plan {
		return $this->evaluator->evaluate( $definitions, $selection, $this->view->catalog, $this->view->prices, Clock::now()->setTimezone( wp_timezone() ) );
	}

	private function total( Plan $plan ): int {
		return array_sum( array_map( fn( Line $line ): int => $this->displayed( $line->amount, $line->product->concrete_id() ), $plan->lines ) );
	}

	/**
	 * @param int $amount Of a line.
	 */
	private function displayed( int $amount, int $product_id ): int {
		$product = null === $this->with_tax ? null : wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product || 0 === $amount ) {
			return $this->text->displayed( $amount, $product_id );
		}

		$scale = 10 ** $this->view->prices->decimals;
		$price = array(
			'price' => (string) ( $amount / $scale ),
			'qty'   => 1,
		);

		return (int) round( (float) ( $this->with_tax ? wc_get_price_including_tax( $product, $price ) : wc_get_price_excluding_tax( $product, $price ) ) * $scale );
	}

	/**
	 * What a line costs, as the evaluator calculates and rounds it.
	 *
	 * @return int|null As it is displayed. Null when it has no exact price.
	 */
	private function line( PriceRule $rule, int $product_id, int $units, ?Product $host ): ?int {
		$product = $this->view->catalog->product( $product_id );

		try {
			$amount = null === $product ? null : UnitPrice::of( $rule, $product, $host )?->times( $units )->round();
		} catch ( Overflow ) {
			return null;
		}

		return null === $amount ? null : $this->displayed( $amount, $product_id );
	}

	/**
	 * The cheapest and the dearest products of a slot or box.
	 *
	 * @param array<string, mixed> $control Of the form.
	 * @return array{Entry, Entry}|array{}|null Null when its price is not known.
	 */
	private function products( array $control, ProductNode $node, ?Product $host ): ?array {
		// Taken alone, the same product has another price.
		if ( LinkMode::Shopper->value === $control['link'] ) {
			return null;
		}

		$offered = array();

		foreach ( $control['products'] as $product ) {
			if ( $product['available'] && null !== $product['unitAmount'] ) {
				// Bought beside the host, a product has the price that the shop asks for it.
				$offered[] = $product + array( 'rule' => LinkMode::Independent === $node->link ? new PriceRule( PriceMode::Fixed, $product['unitAmount'], PriceBasis::Active, null, false ) : $node->price );
			}
		}

		if ( isset( $control['fill'] ) ) {
			return $this->fillings( $control, $offered, $host );
		}

		$units = $control['units'];
		$first = max( $units['min'], 0 === $units['min'] ? $units['step'] : 1 );
		$last  = $units['min'] + intdiv( $units['max'] - $units['min'], $units['step'] ) * $units['step'];

		return self::ends(
			$this->priced( $control, $offered, $first, $host ),
			$this->priced( $control, $offered, $last, $host ),
			max( 1, $control['select']['min'] ),
			$control['select']['max']
		);
	}

	/**
	 * @param array<string, mixed>       $control
	 * @param list<array<string, mixed>> $offered
	 * @return list<Entry> Each product that has a price, in this number.
	 */
	private function priced( array $control, array $offered, int $units, ?Product $host ): array {
		$entries = array();

		foreach ( $offered as $product ) {
			$cost = $this->line( $product['rule'], $product['variationId'] ?? $product['productId'], $units, $host );

			if ( null !== $cost ) {
				$entries[] = array(
					'cost'   => $cost,
					'answer' => self::chosen( $control, $product, $units ),
				);
			}
		}

		return $entries;
	}

	/**
	 * @param array<string, mixed> $control
	 * @param array<string, mixed> $product
	 * @return Answer
	 */
	private static function chosen( array $control, array $product, int $units ): array {
		$path = $control['multiple'] ? "{$control['path']}/" . ( $product['variationId'] ?? $product['productId'] ) : $control['path'];

		return array( 'choices' => array( new Choice( $path, $product['productId'], $product['variationId'], self::first_values( $product['ask'] ), $units, null, array() ) ) ) + self::NOTHING;
	}

	/**
	 * The cheapest and the dearest way to fill a box. Each product in it is a line, and each line is rounded, so that a
	 * mixture can cost less or more than any product alone.
	 *
	 * @param array<string, mixed>       $control
	 * @param list<array<string, mixed>> $offered
	 * @return array{Entry, Entry}|array{}|null Null when it takes too long to find them.
	 */
	private function fillings( array $control, array $offered, ?Product $host ): ?array {
		$first = max( 1, $control['fill']['min'] );
		$last  = $control['fill']['max'];
		$known = array();
		$lines = array();

		if ( 1 === count( $offered ) || array() === array_filter( $offered, fn( array $product ): bool => ! $this->is_never_rounded( $product['rule'], $product['variationId'] ?? $product['productId'] ) ) ) {
			return self::ends( $this->priced( $control, $offered, $first, $host ), $this->priced( $control, $offered, $last, $host ), 1, 1 );
		}

		foreach ( $offered as $place => $product ) {
			$id   = $product['variationId'] ?? $product['productId'];
			$item = $this->view->catalog->product( $id );
			$sold = wc_get_product( $id );
			$key  = implode( ' ', array( $product['rule']->amount, $item?->active_price, $item?->regular_price, $sold instanceof WC_Product && $sold->is_taxable() ? "taxed {$sold->get_tax_class()}" : '' ) );

			if ( ! isset( $known[ $key ] ) ) {
				if ( ( count( $known ) + 1 ) * $last > self::MAX_PRICES ) {
					return null;
				}

				for ( $units = 1; $units <= $last; $units++ ) {
					$cost = $this->line( $product['rule'], $id, $units, $host );

					if ( null === $cost ) {
						return null;
					}

					$known[ $key ][ $units ] = $cost;
				}
			}

			$lines[ $place ] = $known[ $key ];
		}

		$least = self::cheapest_filling( $lines, $first );
		$most  = self::cheapest_filling( array_map( static fn( array $costs ): array => array_map( static fn( int $cost ): int => -$cost, $costs ), $lines ), $last );
		$fill  = static fn( array $filling ): array => self::sum(
			array_map(
				static fn( int $place, int $units ): array => array(
					'cost'   => $lines[ $place ][ $units ],
					'answer' => self::chosen( $control, $offered[ $place ], $units ),
				),
				array_keys( $filling ),
				$filling
			)
		);

		return null === $least || null === $most ? null : array( $fill( $least ), $fill( $most ) );
	}

	/** Whether any number of units costs exactly as many times the price of one. */
	private function is_never_rounded( PriceRule $rule, int $product_id ): bool {
		$product   = wc_get_product( $product_id );
		$has_taxes = $this->with_tax ?? ( 'incl' === get_option( 'woocommerce_tax_display_shop' ) );

		return in_array( $rule->mode, array( PriceMode::Catalog, PriceMode::Fixed, PriceMode::AmountOff ), true )
			&& $product instanceof WC_Product
			&& ( ! $product->is_taxable() || ( ! $has_taxes && ! wc_prices_include_tax() ) );
	}

	/**
	 * @param array<int, array<int, int>> $lines What each product costs, by its number of units from 1. Negative to find
	 *                                           the dearest filling.
	 * @return array<int, int>|null Units by the key of the product. Null when it takes too long.
	 */
	private static function cheapest_filling( array $lines, int $units ): ?array {
		if ( array() === $lines ) {
			return null;
		}

		$alone = array_map( static fn( array $costs ): int => $costs[ $units ], $lines );
		$best  = min( $alone );
		$found = array( (int) array_search( $best, $alone, true ) => $units );
		$rate  = array( $best, $units );

		foreach ( $lines as $costs ) {
			for ( $count = 1; $count <= $units; $count++ ) {
				if ( $costs[ $count ] * $rate[1] < $rate[0] * $count ) {
					$rate = array( $costs[ $count ], $count );
				}
			}
		}

		// No unit costs less than this rate. What a line costs beyond it is lost, and only a mixture that loses at least one
		// minor unit less than the best product alone is better.
		$loss = static fn( int $cost, int $count ): int => $cost * $rate[1] - $rate[0] * $count;
		$most = $loss( $best, $units ) - $rate[1];
		$ways = array( 0 => array( 0, array() ) );
		$sums = 0;

		foreach ( $lines as $place => $costs ) {
			$useful = array_filter( $costs, static fn( int $cost, int $count ): bool => $count <= $units && $loss( $cost, $count ) <= $most, ARRAY_FILTER_USE_BOTH );
			$next   = $ways;
			$sums  += count( $ways ) * count( $useful );

			if ( $sums > self::MAX_SUMS ) {
				return null;
			}

			foreach ( $ways as $filled => list( $spent, $parts ) ) {
				foreach ( $useful as $count => $cost ) {
					$sum = $filled + $count;

					if ( $sum <= $units && $spent + $cost < ( $next[ $sum ][0] ?? PHP_INT_MAX ) && $loss( $spent + $cost, $sum ) <= $most ) {
						$next[ $sum ] = array( $spent + $cost, $parts + array( $place => $count ) );
					}
				}
			}

			$ways = $next;
		}

		return $ways[ $units ][1] ?? $found;
	}

	/**
	 * The cheapest and the dearest options of a field.
	 *
	 * @param array<string, mixed> $control Of the form.
	 * @param list<string>         $refused IDs of options that are not possible.
	 * @return array{Entry, Entry}|array{}|null Null for a field that asks for a text or a number.
	 */
	private function options( array $control, FieldNode $node, array $refused, ?Product $host ): ?array {
		if ( 'toggle' !== $control['type'] && ! isset( $control['options'] ) ) {
			return null;
		}

		$entries = array_values( array_filter( $this->entries( $control, $node, $host ), static fn( array $entry ): bool => ! in_array( $entry['id'], $refused, true ) ) );

		return $node->is_multiple() ? self::ends( $entries, $entries, $node->least_answers(), $control['maxSelected'] ?? count( $entries ) ) : self::ends( $entries, $entries, 1, 1 );
	}

	/**
	 * Every option that has a price. Required, a yes or no has to be yes.
	 *
	 * @param array<string, mixed> $control Of the form.
	 * @return list<array{id: string, cost: int, answer: Answer}>
	 */
	private function entries( array $control, FieldNode $node, ?Product $host ): array {
		$entries  = array();
		$bindings = array_column( $node->options, 'bindings', 'id' );

		foreach ( 'toggle' === $control['type'] ? array( array( 'id' => true ) + $control ) : $control['options'] as $option ) {
			$cost       = 0;
			$attributes = array();

			foreach ( $option['products'] as $place => $product ) {
				$binding = ( $bindings[ $option['id'] ] ?? $node->bindings )[ $place ];
				$line    = UnitBasis::Answer !== $binding->per && $product['available'] ? $this->line( $binding->price, $binding->product->concrete_id(), $binding->count, $host ) : null;

				if ( null === $line ) {
					continue 2;
				}

				$cost += $line;
				$first = self::first_values( $product['ask'] );

				if ( array() !== $first ) {
					$attributes[ $product['role'] ] = $first;
				}
			}

			$entries[] = array(
				'id'     => (string) $option['id'],
				'cost'   => $cost,
				'answer' => array(
					'answers'    => array( $control['path'] => $node->is_multiple() ? array( $option['id'] ) : $option['id'] ),
					'attributes' => $attributes,
				) + self::NOTHING,
			);
		}

		return $entries;
	}

	/**
	 * @param list<Entry> $least With the smallest number of units.
	 * @param list<Entry> $most  With the largest.
	 * @return array{Entry, Entry}|array{} Nothing when there are not enough of them.
	 */
	private static function ends( array $least, array $most, int $min, int $max ): array {
		if ( count( $least ) < $min ) {
			return array();
		}

		usort( $least, static fn( array $one, array $other ): int => $one['cost'] <=> $other['cost'] );
		usort( $most, static fn( array $one, array $other ): int => $other['cost'] <=> $one['cost'] );

		return array( self::sum( array_slice( $least, 0, $min ) ), self::sum( array_slice( $most, 0, $max ) ) );
	}

	/**
	 * @param list<Entry> $entries
	 * @return Entry
	 */
	private static function sum( array $entries ): array {
		return array(
			'cost'   => array_sum( array_column( $entries, 'cost' ) ),
			'answer' => self::joined( array_column( $entries, 'answer' ) ),
		);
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
